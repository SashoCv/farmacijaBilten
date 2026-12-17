<?php

namespace App\Console\Commands;

use App\Enums\Role;
use App\Manuscripts\ManuscriptImport;
use App\Manuscripts\ManuscriptPresenter;
use App\Manuscripts\Publishing;
use App\Manuscripts\Rendering\PdfRenderer;
use App\Models\Issue;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Brings a paper accepted outside the system into the back-office (see
 * ManuscriptImport), places it in an issue and, with --publish, publishes it
 * online on the journal template. --preview only writes the PDF and keeps
 * nothing.
 */
class ImportManuscript extends Command
{
    protected $signature = 'journal:import-manuscript
        {folder : Folder with content.json, meta.json and the figure images}
        {--issue= : Issue slug, e.g. 73-1 (default: "issue" in meta.json)}
        {--editor= : E-mail of the admin the import is recorded under (default: the first admin)}
        {--publish : Publish it online at once (the PDF is made on the journal template)}
        {--no-pages : Publish without page numbers (early online, before the issue is paged)}
        {--preview= : Only write the PDF to this path; nothing is saved}';

    protected $description = 'Import an accepted paper into the back-office and publish it on the journal template';

    public function handle(ManuscriptImport $import, Publishing $publishing, PdfRenderer $renderer): int
    {
        $meta = json_decode((string) @file_get_contents(rtrim((string) $this->argument('folder'), '/').'/meta.json'), true);
        $slug = (string) ($this->option('issue') ?: (is_array($meta) ? ($meta['issue'] ?? '') : ''));
        $issue = Issue::where('slug', $slug)->first();
        $admin = $this->option('editor')
            ? User::where('email', (string) $this->option('editor'))->first()
            : User::withRole(Role::Admin)->active()->orderBy('id')->first();

        if ($issue === null || $issue->is_published) {
            $this->error('Give an open issue with --issue (e.g. --issue=73-1).');

            return self::FAILURE;
        }

        if ($admin === null || ! $admin->hasRole(Role::Admin)) {
            $this->error('Give the e-mail of an admin with --editor.');

            return self::FAILURE;
        }

        $preview = $this->option('preview');

        // A preview runs in a transaction that is rolled back: nothing stays.
        if ($preview) {
            DB::beginTransaction();
        }

        try {
            $m = $import->import((string) $this->argument('folder'), $admin);
        } catch (Throwable $e) {
            if ($preview) {
                DB::rollBack();
            }

            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($preview) {
            try {
                $m->forceFill(['volume' => $issue->volume, 'issue' => (string) $issue->number, 'publication_year' => $issue->year]);
                $path = $renderer->render($m, ManuscriptPresenter::content($m));
                rename($path, (string) $preview);
                $this->info("Preview: {$preview} ({$renderer->pages} pages)");
            } finally {
                DB::rollBack();
                Storage::disk('local')->deleteDirectory("manuscripts/{$m->public_id}");
            }

            return self::SUCCESS;
        }

        try {
            $publishing->assign($m, $issue, $admin);

            if ($this->option('publish')) {
                $article = $publishing->publish($m->refresh(), null, $admin, paginate: ! $this->option('no-pages'), notify: false);
                $this->info("Published {$m->reference} as {$issue->slug} article {$article->number}: {$article->pdf}");

                return self::SUCCESS;
            }
        } catch (ValidationException $e) {
            $this->error(implode(' ', $e->validator->errors()->all()));
            $this->line("The manuscript {$m->reference} was imported; publish it from the back-office.");

            return self::FAILURE;
        }

        $this->info("Imported {$m->reference} into {$issue->slug}; publish it from the back-office.");

        return self::SUCCESS;
    }
}
