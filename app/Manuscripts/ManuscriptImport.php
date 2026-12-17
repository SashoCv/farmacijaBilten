<?php

namespace App\Manuscripts;

use App\Enums\ManuscriptStatus;
use App\Models\Manuscript;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * A paper reviewed and accepted outside the system (by e-mail, before the
 * back-office) brought into it as an accepted manuscript, so it is published
 * on the journal template like any other: content.json (ManuscriptContent;
 * figures name their image file in attrs.image) and meta.json (type,
 * language, received, accepted) in one folder with the figure images.
 */
final class ManuscriptImport
{
    public function __construct(private ImageStore $images) {}

    public function import(string $dir, User $admin): Manuscript
    {
        $dir = rtrim($dir, '/');
        $meta = $this->json("{$dir}/meta.json");
        $content = $this->json("{$dir}/content.json");
        $type = (string) ($meta['type'] ?? '');
        $language = (string) ($meta['language'] ?? 'en');

        if (! in_array($type, Template::typeKeys(), true)) {
            throw new InvalidArgumentException("Unknown article type '{$type}'.");
        }

        $files = $this->figureFiles($content);

        foreach ($files as $file) {
            if (basename($file) !== $file || ! is_file("{$dir}/{$file}")) {
                throw new InvalidArgumentException("Figure image '{$file}' is missing from the folder.");
            }
        }

        $received = $this->date($meta['received'] ?? null);
        $accepted = $this->date($meta['accepted'] ?? null);

        $m = DB::transaction(function () use ($admin, $type, $language, $content, $received, $accepted) {
            $m = new Manuscript(['submitter_id' => $admin->id, 'type' => $type, 'language' => $language]);
            $m->forceFill([
                'status' => ManuscriptStatus::Accepted,
                'reference' => ReferenceNumber::next($received ?? now()),
                'current_round' => 1,
                'received_at' => $received,
                'submitted_at' => $received ?? now(),
                'accepted_at' => $accepted ?? now(),
                'title' => mb_substr(Rich::text($content['title'] ?? null), 0, 500),
                'submission_data' => Content::blankSubmission(),
            ])->save();

            $m->draft()->create(['content' => Content::normalise($content), 'updated_by' => $admin->id]);

            return $m;
        });

        try {
            // Store each figure (re-encoded, metadata dropped) and point the content at it.
            $ids = [];

            foreach ($files as $file) {
                $upload = new UploadedFile("{$dir}/{$file}", $file, null, null, true);
                $ids[$file] = $this->images->store($m, $upload, $admin)->public_id;
            }

            $content = Content::normalise($this->swapImages($content, $ids));
        } catch (\Throwable $e) {
            $this->discard($m);

            throw $e;
        }

        DB::transaction(function () use ($m, $admin, $content) {
            $m->draft()->firstOrFail()->forceFill(['content' => $content, 'updated_by' => $admin->id])->save();

            $m->versions()->create([
                'number' => 1,
                'round' => 1,
                'kind' => 'submission',
                'content' => $content,
                'content_hash' => hash('sha256', (string) json_encode($content)),
                'created_by' => $admin->id,
            ]);

            $m->events()->create([
                'actor_id' => $admin->id,
                'type' => 'imported',
                'from_status' => null,
                'to_status' => ManuscriptStatus::Accepted,
                'payload' => ['version' => 1],
            ]);
        });

        return $m->refresh();
    }

    /** Remove a manuscript this import created (its files, rows and draft). */
    public function discard(Manuscript $m): void
    {
        Storage::disk('local')->deleteDirectory("manuscripts/{$m->public_id}");

        DB::transaction(function () use ($m) {
            $m->images()->delete();
            $m->draft()->delete();
            $m->delete();
        });
    }

    /** @return array<string, mixed> */
    private function json(string $path): array
    {
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($data)) {
            throw new InvalidArgumentException("{$path} is missing or not valid JSON.");
        }

        return $data;
    }

    /** "2026-03" or "2026-03-15". */
    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return Carbon::parse(preg_match('/^\d{4}-\d{2}$/', $value) ? "{$value}-01" : $value)->setTime(12, 0);
    }

    /**
     * @param  array<string, mixed>  $content
     * @return list<string>
     */
    private function figureFiles(array $content): array
    {
        $files = [];

        $walk = function (mixed $node) use (&$walk, &$files) {
            if (! is_array($node)) {
                return;
            }

            if (($node['type'] ?? null) === 'figure') {
                $files[] = (string) ($node['attrs']['image'] ?? '');
            }

            foreach ($node as $child) {
                $walk($child);
            }
        };
        $walk($content);

        return array_values(array_unique($files));
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, string>  $ids
     * @return array<string, mixed>
     */
    private function swapImages(array $node, array $ids): array
    {
        if (($node['type'] ?? null) === 'figure') {
            $node['attrs']['image'] = $ids[(string) ($node['attrs']['image'] ?? '')] ?? '';
        }

        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $node[$key] = $this->swapImages($child, $ids);
            }
        }

        return $node;
    }
}
