<?php

namespace App\Console\Commands;

use App\Manuscripts\Rich;
use App\Models\Article;
use App\Models\Manuscript;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * One step for the server: every paper folder in database/import/manuscripts
 * (content.json, meta.json with "issue", figures; see journal:import-manuscript)
 * that is not in the system yet is imported and published online, early
 * online without pages unless --pages. Folders already done are skipped, so
 * it is safe to run again after each deploy.
 */
class PublishImports extends Command
{
    protected $signature = 'journal:publish-imports
        {--pages : Give the articles page numbers (default: early online, without pages)}
        {--dry-run : Only list what would be published}';

    protected $description = 'Import and publish the papers in database/import/manuscripts that are not on the site yet';

    public function handle(): int
    {
        $folders = File::directories(database_path('import/manuscripts'));
        sort($folders);
        $failed = 0;
        $done = 0;

        foreach ($folders as $folder) {
            $name = basename($folder);
            $content = json_decode((string) @file_get_contents("{$folder}/content.json"), true);
            $meta = json_decode((string) @file_get_contents("{$folder}/meta.json"), true);

            if (! is_array($content) || ! is_array($meta) || empty($meta['issue'])) {
                $this->error("{$name}: content.json or meta.json (with \"issue\") is missing.");
                $failed++;

                continue;
            }

            $title = mb_substr(Rich::text($content['title'] ?? null), 0, 500);

            if (Manuscript::where('title', $title)->exists() || Article::where('title', $title)->exists()) {
                $this->line("{$name}: already in the system, skipped.");

                continue;
            }

            if ($this->option('dry-run')) {
                $this->info("{$name}: would be published in {$meta['issue']}.");

                continue;
            }

            $code = $this->call('journal:import-manuscript', array_filter([
                'folder' => $folder,
                '--issue' => (string) $meta['issue'],
                '--publish' => true,
                '--no-pages' => ! $this->option('pages'),
            ]));

            $code === self::SUCCESS ? $done++ : $failed++;
        }

        $this->info("Published: {$done}".($failed ? ", failed: {$failed}" : ''));

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
