<?php

namespace App\Console\Commands;

use App\Journal\Journal;
use App\Journal\Seo\Sitemap;
use App\Models\Article;
use App\Models\Issue;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * One step for the server: puts the final PDF of an article that is already on
 * the site in place of its early-online copy. Each folder in
 * database/import/articles holds
 *
 *  - article.pdf   the final PDF,
 *  - thumb.webp    its first page, 600px wide (the server has no poppler),
 *  - meta.json     "issue", "title" (finds the article), "number" (its number
 *                  from now on), "move_existing_to" (the number for the article
 *                  that has that number now), "pdf_pages" and "fields": the
 *                  metadata read from the PDF (authors, pages, doi, abstract…).
 *
 * The PDF and thumbnail are stored under the new number; the old files are
 * removed. The DOI is left unregistered, to deposit from the DOI page.
 * Folders already done are skipped, so it is safe to run again.
 */
class ReplaceArticles extends Command
{
    protected $signature = 'journal:replace-articles
        {--dry-run : Only list what would change}';

    protected $description = 'Put the final PDFs in database/import/articles in place of the early-online copies';

    private const FIELDS = ['authors', 'affiliations', 'type', 'pages', 'doi', 'abstract', 'keywords', 'history', 'received_at', 'accepted_at'];

    public function handle(): int
    {
        $folders = File::directories(database_path('import/articles'));
        sort($folders);
        $failed = 0;
        $done = 0;

        foreach ($folders as $folder) {
            $name = basename($folder);

            try {
                if ($this->replace($folder)) {
                    $done++;
                }
            } catch (Throwable $e) {
                $this->error("{$name}: {$e->getMessage()}");
                $failed++;
            }
        }

        if ($done > 0) {
            Journal::flush();
            Sitemap::flush();
        }

        $this->info(($this->option('dry-run') ? 'Would replace' : 'Replaced').": {$done}".($failed ? ", failed: {$failed}" : ''));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function replace(string $folder): bool
    {
        $name = basename($folder);
        $meta = json_decode((string) @file_get_contents("{$folder}/meta.json"), true);

        if (! is_array($meta) || empty($meta['issue']) || empty($meta['title']) || empty($meta['number']) || ! is_array($meta['fields'] ?? null)) {
            throw new RuntimeException('meta.json (with "issue", "title", "number" and "fields") is missing.');
        }

        $pdf = "{$folder}/article.pdf";

        if (! is_file($pdf) || file_get_contents($pdf, length: 5) !== '%PDF-') {
            throw new RuntimeException('article.pdf is missing.');
        }

        $issue = Issue::where('slug', $meta['issue'])->first() ?? throw new RuntimeException("Issue {$meta['issue']} not found.");
        $number = (string) $meta['number'];
        $bytes = (int) filesize($pdf);

        $article = $issue->articles()->where('title', $meta['title'])->first()
            ?? throw new RuntimeException("No article \"{$meta['title']}\" in {$issue->slug}.");

        if ($article->number === $number && $article->pdf_bytes === $bytes && $article->doi === ($meta['fields']['doi'] ?? null)) {
            $this->line("{$name}: already in place, skipped.");

            return false;
        }

        $other = $issue->articles()->where('number', $number)->whereKeyNot($article->id)->first();
        $moveTo = isset($meta['move_existing_to']) ? (string) $meta['move_existing_to'] : null;

        if ($other && $moveTo === null) {
            throw new RuntimeException("{$issue->slug}/{$number} is taken by \"{$other->title}\" and meta.json has no \"move_existing_to\".");
        }

        if ($other && $issue->articles()->where('number', $moveTo)->whereKeyNot($article->id)->exists()) {
            throw new RuntimeException("{$issue->slug}/{$moveTo} is taken as well.");
        }

        if ($this->option('dry-run')) {
            $this->info("{$name}: {$issue->slug}/{$article->number} \"{$article->title}\" would get the new PDF as {$issue->slug}/{$number}"
                .($other ? "; \"{$other->title}\" would move to {$issue->slug}/{$moveTo}" : '').'.');

            return true;
        }

        $disk = Storage::disk('journal');
        $folderPath = $article->pdf ? dirname($article->pdf) : "volumes/Volume {$issue->volume}_{$issue->number}";
        $pdfPath = fn (string $n) => "{$folderPath}/{$issue->volume}_".($issue->kind === Issue::KIND_SUPPLEMENT ? 'S' : '')."{$issue->number}_{$n}.pdf";
        $thumbPath = fn (string $n) => "media/thumbs/{$issue->slug}/{$n}.webp";

        DB::transaction(function () use ($disk, $folder, $pdf, $bytes, $meta, $issue, $article, $other, $moveTo, $number, $pdfPath, $thumbPath) {
            $position = $article->position;

            // First move the article that has the number out of the way, files included.
            if ($other) {
                $position = $other->position;

                $other->forceFill([
                    'number' => $moveTo,
                    'position' => $article->position,
                    'pdf' => self::move($disk, $other->pdf, $pdfPath($moveTo)),
                    'pdf_thumb' => self::move($disk, $other->pdf_thumb, $thumbPath($moveTo)),
                ])->save();
            }

            $target = $pdfPath($number);

            if ($article->pdf && $article->pdf !== $target) {
                $disk->delete($article->pdf);
            }

            if ($article->pdf_thumb) {
                $disk->delete($article->pdf_thumb);
            }

            $disk->put($target, (string) file_get_contents($pdf));

            $thumb = null;

            if (is_file("{$folder}/thumb.webp")) {
                // A new name, so that browsers do not keep showing the cached early-online one.
                $thumb = "media/thumbs/{$issue->slug}/{$number}-".substr((string) md5_file("{$folder}/thumb.webp"), 0, 8).'.webp';
                $disk->put($thumb, (string) file_get_contents("{$folder}/thumb.webp"));
            }

            $article->forceFill([
                ...array_intersect_key($meta['fields'], array_flip(self::FIELDS)),
                'number' => $number,
                'position' => $position,
                'pdf' => $target,
                'pdf_bytes' => $bytes,
                'pdf_pages' => $meta['pdf_pages'] ?? null,
                'pdf_thumb' => $thumb,
                'authors_source' => 'pdf',
                'extracted_at' => now(),
                // Deposited from the DOI page, as the editorial office decides.
                'doi_registered' => empty($meta['fields']['doi']) ? null : false,
                'doi_resolvable' => null,
            ])->save();

            $this->info(basename($folder).": {$issue->slug}/{$number} now has the final PDF"
                .($other ? "; \"{$other->title}\" moved to {$issue->slug}/{$moveTo}" : '').'.');
        });

        return true;
    }

    /** Moves a stored file to its path under the new number; null when there is none. */
    private static function move(Filesystem $disk, ?string $from, string $to): ?string
    {
        if ($from === null || ! $disk->exists($from)) {
            return null;
        }

        if ($from !== $to) {
            $disk->delete($to);
            $disk->move($from, $to);
        }

        return $to;
    }
}
