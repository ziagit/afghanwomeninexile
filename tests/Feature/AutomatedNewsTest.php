<?php

namespace Tests\Feature;

use App\Models\News;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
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
        ]);
    }

    public function test_command_researches_with_gemini_publishes_to_site_and_shares_to_facebook(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse()),
            'graph.facebook.com/*' => Http::response(['id' => '111_555']),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('Published news #')
            ->expectsOutputToContain('Shared to Facebook: https://www.facebook.com/111_555')
            ->assertExitCode(0);

        $news = News::firstOrFail();
        $this->assertTrue($news->is_automated);
        $this->assertSame('UN Rights Experts Renew Urgent Call to Protect Afghan Women in Exile', $news->title);
        $this->assertSame('کارشناسان حقوق بشر سازمان ملل خواستار حمایت فوری از زنان افغان در تبعید شدند', $news->title_fa);
        $this->assertSame('#AfghanWomen #HumanRights #MAWIE', $news->hashtags);
        $this->assertSame('111_555', $news->facebook_post_id);
        $this->assertCount(2, $news->credibleSources());

        Http::assertSent(function (Request $request): bool {
            if (! str_contains($request->url(), 'generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent')) {
                return false;
            }

            $body = $request->data();

            return $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && isset($body['tools'][0]['google_search'])
                && ! empty($body['system_instruction']['parts'][0]['text']);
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
            ->assertSee('<h4 class="news-detail__heading" dir="auto">Summary of the Event</h4>', false)
            ->assertSee('UNAMA — Experts call for protection')
            ->assertSee('https://unama.unmissions.org/example-story', false)
            ->assertSee('https://amu.tv/afghan-women-example', false)
            ->assertSee('#AfghanWomen');

        $this->get(route('fa.media.show', $news))
            ->assertOk()
            ->assertSee('خلاصه رویداد')
            ->assertSee('منابع معتبر')
            ->assertSee('#AfghanWomen');
    }

    public function test_dry_run_does_not_save_or_share_to_facebook(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse()),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated --dry-run')
            ->expectsOutputToContain('[DRY RUN]')
            ->expectsOutputToContain('UN Rights Experts Renew Urgent Call to Protect Afghan Women in Exile')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 0);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_command_skips_when_automated_news_already_published_today_unless_forced(): void
    {
        News::create([
            'title' => 'Already published today',
            'body' => 'Existing automated article.',
            'published_at' => today(),
            'is_automated' => true,
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse()),
            'graph.facebook.com/*' => Http::response(['id' => '111_777']),
            '*' => Http::response('', 404),
        ]);

        $this->artisan('news:publish-automated')
            ->expectsOutputToContain('already published today')
            ->assertExitCode(0);

        Http::assertNothingSent();
        $this->assertDatabaseCount('news', 1);

        $this->artisan('news:publish-automated --force --no-facebook')
            ->expectsOutputToContain('Published news #')
            ->assertExitCode(0);

        $this->assertDatabaseCount('news', 2);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_admin_can_trigger_automated_news_generation(): void
    {
        $this->actingAs(User::factory()->create());

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($this->fakeGeminiResponse()),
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

    /** @return array<string, mixed> */
    private function fakeGeminiResponse(): array
    {
        $json = json_encode([
            'found' => true,
            'title' => 'UN Rights Experts Renew Urgent Call to Protect Afghan Women in Exile',
            'title_fa' => 'کارشناسان حقوق بشر سازمان ملل خواستار حمایت فوری از زنان افغان در تبعید شدند',
            'body' => "## Summary of the Event\n\nUnited Nations human rights experts issued an urgent statement urging host countries to halt forced deportations of Afghan women activists and refugees.\n\n## Impact on the Community\n\nFor Afghan women living in exile, legal uncertainty and threats of return deepen daily risks to their safety and education.",
            'body_fa' => "## خلاصه رویداد\n\nکارشناسان حقوق بشر سازمان ملل با نشر بیانیه‌ای خواستار توقف اخراج اجباری زنان فعال افغان شدند.\n\n## پیامدها برای جامعه\n\nبرای زنان افغان در تبعید، بی‌سرنوشتی حقوقی خطرها را افزایش می‌دهد.",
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
