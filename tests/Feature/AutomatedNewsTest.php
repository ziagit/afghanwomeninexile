<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AutomatedNewsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gemini.key' => 'test-gemini-key',
            'services.gemini.model' => 'gemini-2.5-flash',
            'services.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'services.meta.graph_version' => 'v27.0',
            'services.meta.page_id' => '111',
            'services.meta.page_access_token' => 'page-token',
            'mawie.automated_news.post_days' => ['mon', 'wed', 'fri'],
            'mawie.automated_news.post_times' => ['11:00'],
            'mawie.automated_news.min_hours_between_posts' => 24,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-04 12:00:00', 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_command_researches_with_gemini_publishes_to_site_and_shares_to_facebook(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(),
            ...$this->fakeSourcePages(),
            'graph.facebook.com/*' => Http::response(['id' => '111_555']),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('Published news #')
            ->expectsOutputToContain('Fact-check: approved with 96% confidence')
            ->expectsOutputToContain('Shared to Facebook: https://www.facebook.com/111_555')
            ->assertExitCode(0);

        $news = News::firstOrFail();
        $this->assertTrue($news->is_automated);
        $this->assertSame('UN Rights Experts Renew Urgent Call to Protect Afghan Women in Exile', $news->title);
        $this->assertSame('کارشناسان حقوق بشر سازمان ملل خواستار حمایت فوری از زنان افغان در تبعید شدند', $news->title_fa);
        $this->assertSame('#AfghanWomen #HumanRights #MAWIE', $news->hashtags);
        $this->assertSame('111_555', $news->facebook_post_id);
        $this->assertCount(2, $news->credibleSources());
        $this->assertSame(96, $news->fact_check['confidence']);
        $this->assertStringStartsWith('UN human rights experts urged', (string) $news->summary);

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent')) {
                return false;
            }

            $body = $request->data();

            return $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && isset($body['tools'][0]['google_search'])
                && ! empty($body['system_instruction']['parts'][0]['text']);
        });

        // The fact-check works from the fetched source article text, without web search.
        Http::assertSent(function (Request $request): bool {
            $body = $request->data();

            return str_contains((string) ($body['system_instruction']['parts'][0]['text'] ?? ''), 'strict fact-checker')
                && ! isset($body['tools'])
                && str_contains((string) $body['contents'][0]['parts'][0]['text'], 'forced deportations of Afghan women activists');
        });

        Http::assertSent(function (Request $request) use ($news): bool {
            if ($request->url() !== 'https://graph.facebook.com/v27.0/111/feed') {
                return false;
            }

            $message = (string) $request['message'];

            return $request['link'] === route('fa.media.show', $news)
                && str_contains($message, (string) $news->title_fa)
                && str_contains($message, 'کارشناسان حقوق بشر سازمان ملل با نشر بیانیه‌ای')
                && ! str_contains($message, $news->title)
                && str_contains($message, '#AfghanWomen #HumanRights #MAWIE')
                && ! str_contains($message, '##');
        });

        $this->get(route('media.show', $news))
            ->assertOk()
            ->assertSee('<meta name="description" content="UN human rights experts urged', false)
            ->assertSee('"@type":"NewsArticle"', false)
            ->assertSee('<h4 class="news-detail__heading" dir="auto">Experts call on host countries</h4>', false)
            ->assertSee('UNAMA — Experts call for protection')
            ->assertSee('https://unama.unmissions.org/example-story', false)
            ->assertSee('https://amu.tv/afghan-women-example', false)
            ->assertSee('#AfghanWomen');

        $this->get(route('fa.media.show', $news))
            ->assertOk()
            ->assertSee('کارشناسان از کشورهای میزبان خواستند')
            ->assertSee('منابع معتبر')
            ->assertSee('#AfghanWomen');
    }

    public function test_dry_run_does_not_save_or_share_to_facebook(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(),
            ...$this->fakeSourcePages(),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated --dry-run')
            ->expectsOutputToContain('[DRY RUN]')
            ->expectsOutputToContain('UN Rights Experts Renew Urgent Call to Protect Afghan Women in Exile')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 0);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_command_waits_for_the_next_post_day_unless_forced(): void
    {
        // Thursday: Monday's and Wednesday's stories are out, Friday's is not due yet.
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00', 'UTC'));
        $this->automatedStoryAt('2026-11-30 11:05');
        $this->automatedStoryAt('2026-12-02 11:04');

        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(),
            ...$this->fakeSourcePages(),
            'graph.facebook.com/*' => Http::response(['id' => '111_777']),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('The next post time is Friday 11:00 UTC.')
            ->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertDatabaseCount('news', 2);

        $this->artisan('news:publish-automated --force --no-facebook')
            ->expectsOutputToContain('Published news #')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 3);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_command_publishes_at_most_three_stories_a_week(): void
    {
        foreach (['2026-11-30 11:05', '2026-12-01 09:00', '2026-12-02 11:05'] as $time) {
            $this->automatedStoryAt($time);
        }

        Http::fake(['*' => Http::response('', 404)]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('All 3 automated stories for this week are already published.')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_command_catches_up_on_a_missed_post_day_but_keeps_posts_apart(): void
    {
        // Wednesday's story only went out on Thursday evening, so Friday's waits a full day after it.
        $this->automatedStoryAt('2026-11-30 11:05');
        $this->automatedStoryAt('2026-12-03 20:00');

        Http::fake(['*' => Http::response('', 404)]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('waiting at least 24 hours between stories')
            ->assertExitCode(0);

        Http::assertNothingSent();
    }

    public function test_story_that_fails_the_fact_check_is_not_published_or_shared(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini([
                'approved' => false,
                'confidence' => 40,
                'issues' => ['"halt forced deportations" — the source does not say who issued the statement.'],
            ]),
            ...$this->fakeSourcePages(),
            'graph.facebook.com/*' => Http::response(['id' => '111_999']),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('Draft rejected, nothing was published')
            ->expectsOutputToContain('the source does not say who issued the statement')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 0);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com'));
        // The editor was asked to fix the flagged problem before the final rejection.
        Http::assertSent(fn (Request $request) => str_contains((string) ($request->data()['system_instruction']['parts'][0]['text'] ?? ''), 'senior editor'));
    }

    public function test_draft_corrected_after_a_failed_fact_check_is_published_once_it_passes(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(
                ['approved' => false, 'confidence' => 60, 'issues' => ['The Dari text adds a date the English does not have.']],
                ['approved' => true, 'confidence' => 94, 'issues' => []],
            ),
            ...$this->fakeSourcePages(),
            'graph.facebook.com/*' => Http::response(['id' => '111_321']),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('Fact-check: approved with 94% confidence')
            ->assertExitCode(0);

        $news = News::firstOrFail();
        $this->assertTrue($news->fact_check['revised']);
        $this->assertSame('111_321', $news->facebook_post_id);
    }

    public function test_approved_verdict_below_the_confidence_bar_is_rejected(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(['approved' => true, 'confidence' => 70, 'issues' => []]),
            ...$this->fakeSourcePages(),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('Fact-check confidence 70 is below the required 90.')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 0);
    }

    public function test_story_from_an_already_covered_source_is_rejected_without_fact_checking(): void
    {
        News::create([
            'title' => 'Older story on the same report',
            'body' => 'Existing article.',
            'sources' => [['title' => 'UNAMA', 'url' => 'https://unama.unmissions.org/example-story']],
            'published_at' => today()->subDays(2),
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(),
            ...$this->fakeSourcePages(),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('This source article was already covered')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 1);
        Http::assertNotSent(fn (Request $request) => str_contains((string) ($request->data()['system_instruction']['parts'][0]['text'] ?? ''), 'strict fact-checker'));
    }

    public function test_story_without_readable_source_material_is_rejected(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('No readable source material was available')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 0);
    }

    public function test_admin_can_trigger_automated_news_generation(): void
    {
        $this->actingAs(User::factory()->create());

        Http::fake([
            'generativelanguage.googleapis.com/*' => $this->fakeGemini(),
            ...$this->fakeSourcePages(),
            'graph.facebook.com/*' => Http::response(['id' => '111_888']),
            '*' => Http::response('', 404),
        ]);

        $this->post(route('admin.news.generate'))
            ->assertRedirect(route('admin.news.index'))
            ->assertSessionHas('status');

        $news = News::firstOrFail();
        $this->assertTrue($news->is_automated);
        $this->assertSame('111_888', $news->facebook_post_id);
    }

    /**
     * Answers the writer with the drafted story and the fact-checker with each verdict in turn
     * (the last one repeats).
     *
     * @param  array<string, mixed>  ...$verdicts
     */
    private function automatedStoryAt(string $time): News
    {
        $news = News::create([
            'title' => 'Earlier automated story ' . $time,
            'body' => 'Existing automated article.',
            'published_at' => today(),
            'is_automated' => true,
        ]);
        $news->forceFill(['created_at' => Carbon::parse($time, 'UTC')])->save();

        return $news;
    }

    private function fakeGemini(array ...$verdicts): \Closure
    {
        $verdicts = $verdicts ?: [['approved' => true, 'confidence' => 96, 'issues' => []]];

        return function (Request $request) use (&$verdicts) {
            $system = (string) ($request->data()['system_instruction']['parts'][0]['text'] ?? '');

            if (str_contains($system, 'strict fact-checker')) {
                $verdict = count($verdicts) > 1 ? array_shift($verdicts) : $verdicts[0];

                return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($verdict)]]]]]]);
            }

            return Http::response($this->fakeGeminiResponse());
        };
    }

    /** @return array<string, \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface> */
    private function fakeSourcePages(): array
    {
        $page = '<html><head><meta property="og:description" content="UN experts urge protection for Afghan women in exile."></head><body>'
            . '<h1>Experts call for protection of Afghan women in exile</h1>'
            . '<p>United Nations human rights experts on Thursday urged host countries to halt forced deportations of Afghan women activists and refugees, warning that those returned face persecution under the Taliban.</p>'
            . '<p>The experts said women human rights defenders, journalists and former officials were at particular risk, and asked governments to review pending removal orders.</p>'
            . '</body></html>';

        return [
            'unama.unmissions.org/*' => Http::response($page),
            'amu.tv/*' => Http::response($page),
        ];
    }

    /** @return array<string, mixed> */
    private function fakeGeminiResponse(): array
    {
        $paragraph = 'United Nations human rights experts on Thursday urged host countries to halt forced deportations of Afghan women activists and refugees, warning that women who are sent back face persecution under the Taliban. They said women human rights defenders, journalists and former officials were at particular risk and asked governments to review pending removal orders before anyone else is deported.';

        $json = json_encode([
            'found' => true,
            'title' => 'UN Rights Experts Renew Urgent Call to Protect Afghan Women in Exile',
            'title_fa' => 'کارشناسان حقوق بشر سازمان ملل خواستار حمایت فوری از زنان افغان در تبعید شدند',
            'summary' => 'UN human rights experts urged host countries to stop deporting Afghan women activists and refugees, who face persecution if returned.',
            'summary_fa' => 'کارشناسان حقوق بشر سازمان ملل از کشورهای میزبان خواستند اخراج زنان فعال افغان را متوقف کنند.',
            'body' => "## Experts call on host countries\n\n" . implode("\n\n", array_fill(0, 4, $paragraph)),
            'body_fa' => "## کارشناسان از کشورهای میزبان خواستند\n\nکارشناسان حقوق بشر سازمان ملل با نشر بیانیه‌ای خواستار توقف اخراج اجباری زنان فعال افغان شدند.\n\nبرای زنان افغان در تبعید، بی‌سرنوشتی حقوقی خطرها را افزایش می‌دهد.",
            'sources' => [
                ['title' => 'UNAMA — Experts call for protection', 'url' => 'https://unama.unmissions.org/example-story'],
            ],
            'hashtags' => ['#AfghanWomen', 'HumanRights', '#MAWIE', '#AfghanWomen'],
        ], JSON_UNESCAPED_UNICODE);

        return [
            'candidates' => [
                [
                    'content' => [
                        'parts' => [
                            ['thought' => true, 'text' => 'Searching credible news...'],
                            ['text' => "```json\n{$json}\n```"],
                        ],
                    ],
                    'groundingMetadata' => [
                        'groundingChunks' => [
                            [
                                'web' => [
                                    'title' => 'Amu TV — Afghan women rights update',
                                    'uri' => 'https://amu.tv/afghan-women-example',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
