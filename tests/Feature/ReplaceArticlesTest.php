<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Issue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * journal:replace-articles with the folder in the project: the final CFTR
 * paper takes 72-2/005 and the article that had it moves to 72-2/008.
 */
class ReplaceArticlesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_final_pdf_takes_its_number_and_the_other_article_moves(): void
    {
        $disk = Storage::fake('journal');
        $issue = Issue::create(['slug' => '72-2', 'volume' => 72, 'kind' => 'issue', 'number' => 2, 'year' => 2026, 'is_published' => false]);

        $article = fn (string $number, int $position, string $title) => Article::create([
            'issue_id' => $issue->id, 'number' => $number, 'position' => $position, 'title' => $title, 'authors' => ['A. Author'],
            'pdf' => "volumes/Volume 72_2/72_2_{$number}.pdf", 'pdf_thumb' => "media/thumbs/72-2/{$number}.webp", 'pdf_bytes' => 10,
        ]);

        $plants = $article('005', 5, 'Medical plants with potential wound-healing properties');
        $cftr = $article('007', 7, 'CFTR modulators and the changing natural history of cystic fibrosis');
        $disk->put('volumes/Volume 72_2/72_2_005.pdf', 'plants');
        $disk->put('media/thumbs/72-2/005.webp', 'plants-thumb');
        $disk->put('volumes/Volume 72_2/72_2_007.pdf', 'old cftr');
        $disk->put('media/thumbs/72-2/007.webp', 'old-thumb');

        $this->artisan('journal:replace-articles')->expectsOutputToContain('Replaced: 1')->assertSuccessful();

        $cftr->refresh();
        $plants->refresh();

        $this->assertSame(['005', 5, '57–70', '10.33320/maced.pharm.bull.2026.72.02.005', false, 14], [$cftr->number, $cftr->position, $cftr->pages, $cftr->doi, $cftr->doi_registered, $cftr->pdf_pages]);
        $this->assertSame('volumes/Volume 72_2/72_2_005.pdf', $cftr->pdf);
        $this->assertSame(filesize(database_path('import/articles/72-2_005/article.pdf')), $cftr->pdf_bytes);
        $this->assertStringStartsWith('%PDF-', $disk->get($cftr->pdf));
        $this->assertSame('2026-09-01', $cftr->accepted_at?->toDateString());
        $this->assertContains('Cystic fibrosis', $cftr->keywords);
        $this->assertStringContainsString('cystic fibrosis', (string) $cftr->search_text);

        $this->assertSame(['008', 7, 'volumes/Volume 72_2/72_2_008.pdf', 'media/thumbs/72-2/008.webp'], [$plants->number, $plants->position, $plants->pdf, $plants->pdf_thumb]);
        $this->assertSame('plants', $disk->get('volumes/Volume 72_2/72_2_008.pdf'));
        $this->assertSame('plants-thumb', $disk->get('media/thumbs/72-2/008.webp'));
        $disk->assertMissing('volumes/Volume 72_2/72_2_007.pdf');
        $disk->assertMissing('media/thumbs/72-2/007.webp');
        $disk->assertMissing('media/thumbs/72-2/005.webp');
        $this->assertMatchesRegularExpression('#^media/thumbs/72-2/005-[0-9a-f]{8}\.webp$#', (string) $cftr->pdf_thumb);
        $disk->assertExists((string) $cftr->pdf_thumb);

        // The pages follow: the article page is under the new numbers, the old one is gone.
        $this->get('/articles/72-2/005')->assertOk();
        $this->get('/articles/72-2/008')->assertOk();
        $this->get('/articles/72-2/007')->assertNotFound();

        $this->artisan('journal:replace-articles')->expectsOutputToContain('already in place')->expectsOutputToContain('Replaced: 0')->assertSuccessful();
    }
}
