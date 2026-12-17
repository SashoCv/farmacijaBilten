<?php

namespace Tests\Feature;

use App\Enums\ManuscriptStatus;
use App\Manuscripts\Rendering\PdfRenderer;
use App\Models\Article;
use App\Models\Issue;
use App\Models\Manuscript;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * journal:import-manuscript: a paper accepted outside the system becomes an
 * accepted manuscript and, with --publish, an article on the journal
 * template (here without DOI and without pages, as early online).
 */
class ManuscriptImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/mpb-import-'.uniqid();
        File::ensureDirectoryExists($this->dir);

        $doc = fn (string $text) => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];

        File::put("{$this->dir}/meta.json", json_encode(['type' => 'review_paper', 'language' => 'en', 'received' => '2026-10', 'accepted' => '2026-12']));
        File::put("{$this->dir}/content.json", json_encode([
            'title' => $doc('Lactase persistence in Europe'),
            'abstract' => $doc('A review.'),
            'keywords' => ['lactase', 'LCT'],
            'authors' => [['id' => 'au-1', 'givenName' => 'Ljubica', 'familyName' => 'Adzi-Andov', 'email' => 'l@example.org', 'affiliations' => ['af-1'], 'corresponding' => true]],
            'affiliations' => [['id' => 'af-1', 'text' => 'Faculty of Medical Sciences, Shtip']],
            'sections' => [['key' => 'introduction', 'heading' => 'Introduction', 'body' => ['type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Text.']]],
                ['type' => 'figure', 'attrs' => ['image' => 'fig1.png', 'alt' => '', 'width' => 75], 'content' => [['type' => 'figureCaption', 'content' => [['type' => 'text', 'text' => 'A map']]]]],
            ]]]],
            'references' => $doc('Itan, Y., 2009. PLoS Comput. Biol. 5, e1000491.'),
        ]));

        $png = imagecreatetruecolor(20, 10);
        imagepng($png, "{$this->dir}/fig1.png");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function fakeRenderer(): object
    {
        $fake = new class extends PdfRenderer
        {
            /** @var list<int|null> */
            public array $firstPages = [];

            public function render(Manuscript $m, array $content, bool $anonymous = false): string
            {
                $this->firstPages[] = $m->first_page;
                $this->pages = 3;
                $path = (string) tempnam(sys_get_temp_dir(), 'mpb-test-');
                file_put_contents($path, "%PDF-1.7\n%%EOF");

                return $path;
            }
        };
        $this->app->instance(PdfRenderer::class, $fake);

        return $fake;
    }

    public function test_it_imports_and_publishes_without_doi_and_pages(): void
    {
        Storage::fake('journal');
        Storage::fake('local');
        Notification::fake();
        $admin = User::factory()->admin()->create();
        $issue = Issue::create(['slug' => '73-1', 'volume' => 73, 'kind' => 'issue', 'number' => 1, 'year' => 2027, 'is_published' => false]);
        Article::create(['issue_id' => $issue->id, 'number' => '004', 'position' => 4, 'title' => 'Earlier', 'authors' => ['A. B.'], 'pages' => '11–16', 'pdf' => 'x.pdf']);
        $fake = $this->fakeRenderer();

        $this->artisan('journal:import-manuscript', [
            'folder' => $this->dir, '--issue' => '73-1', '--editor' => $admin->email, '--publish' => true, '--no-pages' => true,
        ])->assertSuccessful();

        $m = Manuscript::sole();
        $this->assertSame(ManuscriptStatus::Published, $m->status);
        $this->assertSame('2026-10-01', $m->received_at?->toDateString());
        $this->assertSame('2026-12-01', $m->accepted_at?->toDateString());
        $this->assertNull($m->doi);
        $this->assertSame([null], $fake->firstPages);
        $this->assertSame(['imported', 'assigned_to_issue', 'published'], $m->events()->orderBy('id')->pluck('type')->all());

        // The figure points at the stored image, not the file name.
        $image = $m->images()->sole();
        $figure = $m->latestVersion()->content['sections'][0]['body']['content'][1];
        $this->assertSame($image->public_id, $figure['attrs']['image']);
        Storage::disk('local')->assertExists($image->path);

        $article = Article::where('number', '005')->sole();
        $this->assertNull($article->doi);
        $this->assertNull($article->pages);
        $this->assertSame(['Ljubica Adzi-Andov'], $article->authors);
        $this->assertSame('Review paper', $article->type);
        $this->assertSame('volumes/Volume 73_1/73_1_005.pdf', $article->pdf);
        Storage::disk('journal')->assertExists($article->pdf);

        // The office imported it: no e-mail to the "submitter" (the editor).
        Notification::assertNothingSent();
    }

    public function test_preview_keeps_nothing(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        Issue::create(['slug' => '73-1', 'volume' => 73, 'kind' => 'issue', 'number' => 1, 'year' => 2027, 'is_published' => false]);
        $this->fakeRenderer();
        $out = "{$this->dir}/preview.pdf";

        $this->artisan('journal:import-manuscript', [
            'folder' => $this->dir, '--issue' => '73-1', '--editor' => $admin->email, '--preview' => $out,
        ])->assertSuccessful();

        $this->assertFileExists($out);
        $this->assertSame(0, Manuscript::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_it_refuses_a_missing_figure_and_a_closed_issue(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();
        Issue::create(['slug' => '73-1', 'volume' => 73, 'kind' => 'issue', 'number' => 1, 'year' => 2027, 'is_published' => false]);
        Issue::create(['slug' => '72-2', 'volume' => 72, 'kind' => 'issue', 'number' => 2, 'year' => 2026, 'is_published' => true]);
        unlink("{$this->dir}/fig1.png");

        $this->artisan('journal:import-manuscript', ['folder' => $this->dir, '--issue' => '73-1', '--editor' => $admin->email])
            ->expectsOutputToContain('fig1.png')
            ->assertFailed();

        $this->artisan('journal:import-manuscript', ['folder' => $this->dir, '--issue' => '72-2', '--editor' => $admin->email])
            ->assertFailed();

        $this->assertSame(0, Manuscript::count());
    }

    public function test_publish_imports_publishes_the_papers_in_the_project_once(): void
    {
        Storage::fake('journal');
        Storage::fake('local');
        Notification::fake();
        User::factory()->admin()->create();
        $this->fakeRenderer();

        foreach (['72-1' => [72, 1, 2026], '73-1' => [73, 1, 2027]] as $slug => [$volume, $number, $year]) {
            $issue = Issue::create(['slug' => $slug, 'volume' => $volume, 'kind' => 'issue', 'number' => $number, 'year' => $year, 'is_published' => false]);
            Article::create(['issue_id' => $issue->id, 'number' => $slug === '72-1' ? '008' : '004', 'position' => 1, 'title' => 'Earlier', 'authors' => ['A. B.'], 'pdf' => 'x.pdf']);
        }

        $this->artisan('journal:publish-imports')->assertSuccessful();

        $this->assertSame(
            ['72_1_009', '73_1_005', '73_1_006'],
            Article::where('title', '!=', 'Earlier')->orderBy('id')->get()->map(fn (Article $a) => basename($a->pdf, '.pdf'))->all(),
        );
        $this->assertSame(6, Manuscript::where('title', 'like', 'Formulation%')->sole()->images()->count());
        $this->assertSame(0, Article::whereNotNull('doi')->where('title', '!=', 'Earlier')->count());

        // Run again after the next deploy: nothing is published twice.
        $this->artisan('journal:publish-imports')->expectsOutputToContain('Published: 0')->assertSuccessful();
        $this->assertSame(3, Manuscript::count());
    }
}
