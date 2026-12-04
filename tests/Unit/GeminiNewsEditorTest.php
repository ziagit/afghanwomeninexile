<?php

namespace Tests\Unit;

use App\Jobs\ShareToFacebook;
use App\Models\News;
use App\Services\GeminiNewsEditor;
use App\Services\SourceImageDownloader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GeminiNewsEditorTest extends TestCase
{
    public function test_draft_top_story_uses_google_search_grounding_and_merges_only_approved_sources(): void
    {
        config([
            'services.gemini.key' => 'test-gemini-key',
            'services.gemini.model' => 'gemini-2.5-flash',
            'services.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
        ]);

        $json = json_encode([
            'found' => true,
            'title' => 'UNAMA and Amu TV Report Urgent Calls to Protect Afghan Women',
            'title_fa' => 'یوناما و تلویزیون آمو خواستار حمایت فوری از زنان افغان شدند',
            'body' => "## Summary of the Event\n\nUNAMA and Amu TV reported urgent appeals for Afghan women's rights.\n\n## Impact on the Community\n\nAfghan women in exile face growing risks.",
            'body_fa' => "## خلاصه رویداد\n\nیوناما و تلویزیون آمو درخواست فوری صادر کردند.",
            'sources' => [
                ['title' => 'Amu TV — Report', 'url' => 'https://amu.tv/12345'],
                ['title' => 'Unapproved Outlet', 'url' => 'https://www.reuters.com/world/afghan-women'],
            ],
            'hashtags' => ['#AfghanWomen', 'HumanRights', '#AfghanWomen'],
        ], JSON_UNESCAPED_UNICODE);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['thought' => true, 'text' => 'Researching...'],
                                ['text' => "```json\n{$json}\n```"],
                            ],
                        ],
                        'groundingMetadata' => [
                            'groundingChunks' => [
                                ['web' => ['title' => 'UNAMA', 'uri' => 'https://unama.unmissions.org/report']],
                                ['web' => ['title' => 'bbc.com', 'uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc123']],
                                ['web' => ['title' => 'randomblog.example', 'uri' => 'https://vertexaisearch.cloud.google.com/grounding-api-redirect/xyz999']],
                                ['web' => ['title' => 'Duplicate', 'uri' => 'https://amu.tv/12345/']],
                            ],
                        ],
                    ],
                ],
            ]),
            '*' => Http::response('', 404),
        ]);

        $draft = app(GeminiNewsEditor::class)->draftTopStory(['Older Published Headline']);

        $this->assertNotNull($draft);
        $this->assertSame('UNAMA and Amu TV Report Urgent Calls to Protect Afghan Women', $draft['title']);
        $this->assertSame('#AfghanWomen #HumanRights', $draft['hashtags']);
        $this->assertCount(3, $draft['sources']);
        $this->assertSame('https://amu.tv/12345', $draft['sources'][0]['url']);
        $this->assertSame('https://unama.unmissions.org/report', $draft['sources'][1]['url']);
        $this->assertSame('https://vertexaisearch.cloud.google.com/grounding-api-redirect/abc123', $draft['sources'][2]['url']);

        Http::assertSent(function (Request $request): bool {
            $body = $request->data();
            $systemText = (string) ($body['system_instruction']['parts'][0]['text'] ?? '');
            $userText = (string) ($body['contents'][0]['parts'][0]['text'] ?? '');

            foreach ([
                'Amu TV',
                'Hasht-e Subh',
                'Afghanistan International',
                'Etilaat Roz',
                'AWNA',
                'BBC',
                'UN Women',
                'OCHA',
                'UNAMA',
                'Amnesty International',
                'Human Rights Watch',
            ] as $sourceName) {
                if (! str_contains($systemText, $sourceName)) {
                    return false;
                }
            }

            return $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && isset($body['tools'][0]['google_search'])
                && str_contains($userText, 'amu.tv')
                && str_contains($userText, 'Older Published Headline');
        });
    }

    public function test_draft_top_story_rejects_story_with_only_unapproved_sources(): void
    {
        config(['services.gemini.key' => 'test-gemini-key']);

        $json = json_encode([
            'found' => true,
            'title' => 'Story From Unapproved Source',
            'body' => "## Summary\n\nDetails from an unapproved blog.",
            'sources' => [
                ['title' => 'Random Blog', 'url' => 'https://randomblog.example/post'],
            ],
            'hashtags' => ['#AfghanWomen'],
        ]);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => ['parts' => [['text' => $json]]],
                        'groundingMetadata' => [
                            'groundingChunks' => [
                                ['web' => ['title' => 'Other Outlet', 'uri' => 'https://example.org/news']],
                            ],
                        ],
                    ],
                ],
            ]),
            '*' => Http::response('', 404),
        ]);

        $this->assertNull(app(GeminiNewsEditor::class)->draftTopStory());
    }

    public function test_falls_back_to_ai_gateway_with_verified_rss_feeds_when_gemini_free_tier_is_unavailable(): void
    {
        config([
            'services.gemini.key' => 'restricted-gemini-key',
            'services.ai_gateway.url' => 'https://gateway.test',
            'services.ai_gateway.key' => 'gateway-key',
            'services.ai_gateway.model' => 'free-model',
        ]);

        $recentPubDate = now('UTC')->subHours(3)->toRfc2822String();
        $oldPubDate = now('UTC')->subDays(3)->toRfc2822String();

        $amuFeed = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
    <item>
        <title>Afghan women activists call for renewed protection of girls education</title>
        <link>https://amu.tv/2026/afghan-women-education-appeal</link>
        <pubDate>{$recentPubDate}</pubDate>
        <description>Rights advocates urged international support for Afghan women and girls barred from secondary schools.</description>
    </item>
    <item>
        <title>Old article about Afghan women from three days ago</title>
        <link>https://amu.tv/2026/old-story</link>
        <pubDate>{$oldPubDate}</pubDate>
        <description>Older story outside 24 hours.</description>
    </item>
</channel></rss>
XML;

        $draftJson = json_encode([
            'found' => true,
            'title' => 'Afghan Women Activists Renew Urgent Call for Girls Education',
            'title_fa' => 'فعالان زن افغان خواستار حمایت فوری از آموزش دختران شدند',
            'body' => "## Summary of the Event\n\nAccording to Amu TV, Afghan women activists urged international leaders to protect girls' access to education.\n\n## Impact on the Community\n\nContinued restrictions deepen the crisis facing millions of Afghan girls.",
            'body_fa' => "## خلاصه رویداد\n\nبه گزارش تلویزیون آمو، فعالان زن افغان خواستار حمایت از آموزش دختران شدند.",
            'sources' => [
                ['title' => 'Amu TV — Afghan women activists call for renewed protection', 'url' => 'https://amu.tv/2026/afghan-women-education-appeal'],
            ],
            'hashtags' => ['#AfghanWomen', '#LetAfghanGirlsLearn', '#MAWIE'],
        ], JSON_UNESCAPED_UNICODE);

        Http::fake([
            'https://amu.tv/feed/' => Http::response($amuFeed, 200),
            'generativelanguage.googleapis.com/*' => Http::response([
                'error' => ['message' => 'The Gemini API free tier is not available for this project.'],
            ], 403),
            'gateway.test/v1/chat/completions' => Http::response([
                'choices' => [
                    ['message' => ['content' => $draftJson]],
                ],
            ], 200),
            '*' => Http::response('', 404),
        ]);

        $draft = app(GeminiNewsEditor::class)->draftTopStory();

        $this->assertNotNull($draft);
        $this->assertStringStartsWith('AiGateway (fallback', $draft['provider']);
        $this->assertSame('Afghan Women Activists Renew Urgent Call for Girls Education', $draft['title']);
        $this->assertSame('https://amu.tv/2026/afghan-women-education-appeal', $draft['sources'][0]['url']);
        $this->assertSame('#AfghanWomen #LetAfghanGirlsLearn #MAWIE', $draft['hashtags']);

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'https://gateway.test/v1/chat/completions') {
                return false;
            }

            $userMessage = (string) ($request['messages'][1]['content'] ?? '');

            return str_contains($userMessage, 'https://amu.tv/2026/afghan-women-education-appeal')
                && ! str_contains($userMessage, 'old-story');
        });
    }

    public function test_feed_story_sources_come_only_from_cited_feed_articles_never_invented_links(): void
    {
        config([
            'services.gemini.key' => null,
            'services.ai_gateway.url' => 'https://gateway.test',
            'services.ai_gateway.key' => 'gateway-key',
        ]);

        $pubDate = now('UTC')->subHours(2)->toRfc2822String();
        $amuFeed = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0"><channel>
    <item>
        <title>Afghan women activists call for protection of girls education</title>
        <link>https://amu.tv/2026/afghan-women-education-appeal</link>
        <pubDate>{$pubDate}</pubDate>
        <description>Rights advocates urged support for Afghan women and girls barred from schools.</description>
    </item>
</channel></rss>
XML;

        $draftJson = json_encode([
            'found' => true,
            'title' => 'Afghan Women Activists Call for Protection of Girls Education',
            'title_fa' => 'فعالان زن افغان خواستار حمایت از آموزش دختران شدند',
            'body' => 'According to Amu TV, Afghan women activists urged support for girls barred from schools.',
            'body_fa' => 'به گزارش تلویزیون آمو، فعالان زن افغان خواستار حمایت شدند.',
            'source_ids' => [1, 7],
            'sources' => [['title' => 'Amu TV', 'url' => 'https://amu.tv/2026/invented-story']],
        ], JSON_UNESCAPED_UNICODE);

        Http::fake([
            'https://amu.tv/feed/' => Http::response($amuFeed, 200),
            'gateway.test/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => $draftJson]]]]),
            '*' => Http::response('', 404),
        ]);

        $draft = app(GeminiNewsEditor::class)->draftTopStory();

        $this->assertNotNull($draft);
        $this->assertSame(['https://amu.tv/2026/afghan-women-education-appeal'], array_column($draft['sources'], 'url'));
        $this->assertArrayHasKey('https://amu.tv/2026/afghan-women-education-appeal', $draft['feed_evidence']);
    }

    public function test_draft_top_story_returns_null_when_no_verified_story_found(): void
    {
        config(['services.gemini.key' => 'test-gemini-key']);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => '{"found": false}']]]],
                ],
            ]),
            '*' => Http::response('', 404),
        ]);

        $this->assertNull(app(GeminiNewsEditor::class)->draftTopStory());
    }

    public function test_news_content_blocks_and_facebook_message_formatting(): void
    {
        $news = new News([
            'title' => 'Headline',
            'title_fa' => 'عنوان دری',
            'body' => "## Summary\n\nFirst paragraph.\n\n## Impact\n\nSecond paragraph.",
            'body_fa' => "## خلاصه\n\nپاراگراف اول دری.\n\n## پیامد\n\nپاراگراف دوم دری.",
            'hashtags' => '#زنان_افغان #حقوق_بشر',
            'sources' => [
                ['title' => 'BBC', 'url' => 'https://www.bbc.com/news'],
                ['title' => 'Unsafe', 'url' => 'javascript:alert(1)'],
            ],
        ]);

        $this->assertSame([
            ['type' => 'heading', 'text' => 'Summary'],
            ['type' => 'paragraph', 'text' => 'First paragraph.'],
            ['type' => 'heading', 'text' => 'Impact'],
            ['type' => 'paragraph', 'text' => 'Second paragraph.'],
        ], $news->contentBlocks());

        $this->assertSame(['First paragraph.', 'Second paragraph.'], $news->paragraphs());
        $this->assertSame([['title' => 'BBC', 'url' => 'https://www.bbc.com/news']], $news->credibleSources());
        $this->assertSame(['#زنان_افغان', '#حقوق_بشر'], $news->hashtagList());

        $job = new ShareToFacebook($news);
        $method = new \ReflectionMethod($job, 'message');
        $message = $method->invoke($job);

        // When Dari exists, Facebook receives ONLY the Dari headline, Dari excerpt, and hashtags.
        $this->assertSame("عنوان دری\n\nپاراگراف اول دری.\n\nپاراگراف دوم دری.\n\n#زنان_افغان #حقوق_بشر", $message);
        $this->assertStringNotContainsString('Headline', $message);
        $this->assertStringNotContainsString('First paragraph', $message);

        // English-only post (no Dari entered) still falls back to English cleanly.
        $englishOnly = new News([
            'title' => 'New office opened',
            'body' => "First paragraph.\n\nSecond paragraph.\n\nThird paragraph.",
        ]);
        $englishMessage = $method->invoke(new ShareToFacebook($englishOnly));
        $this->assertSame("New office opened\n\nFirst paragraph.\n\nSecond paragraph.", $englishMessage);
    }

    public function test_source_image_downloader_fetches_og_image_and_saves_optimized_jpeg(): void
    {
        Storage::fake('public');

        $gd = imagecreatetruecolor(1600, 900);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 90, 40, 80));
        ob_start();
        imagepng($gd);
        $pngBytes = (string) ob_get_clean();
        imagedestroy($gd);

        $tiny = imagecreatetruecolor(80, 80);
        ob_start();
        imagepng($tiny);
        $tinyBytes = (string) ob_get_clean();
        imagedestroy($tiny);

        Http::fake([
            'https://www.afintl.com/en/story-1' => Http::response(
                '<html><head><meta property="og:image" content="https://i.afintl.com/photo.png?w=1600&amp;h=900"></head></html>',
                200,
            ),
            'https://i.afintl.com/photo.png?w=1600&h=900' => Http::response($pngBytes, 200, ['Content-Type' => 'image/png']),
            'https://amu.tv/tiny.png' => Http::response($tinyBytes, 200, ['Content-Type' => 'image/png']),
            '*' => Http::response('', 404),
        ]);

        $downloader = app(SourceImageDownloader::class);

        $stored = $downloader->downloadFromSources([
            ['title' => 'Afghanistan International', 'url' => 'https://www.afintl.com/en/story-1'],
        ]);

        $this->assertNotNull($stored);
        $this->assertStringStartsWith('admin/news/auto-', $stored);
        $this->assertStringEndsWith('.jpg', $stored);
        Storage::disk('public')->assertExists($stored);

        // Verify oversized 1600x900 PNG was resized to max 1200px wide JPEG.
        $savedBytes = Storage::disk('public')->get($stored);
        $savedImage = imagecreatefromstring($savedBytes);
        $this->assertNotFalse($savedImage);
        $this->assertSame(1200, imagesx($savedImage));
        $this->assertSame(675, imagesy($savedImage));
        imagedestroy($savedImage);

        // Tiny icons below minimum dimensions are rejected cleanly.
        $rejected = $downloader->downloadFromSources([], ['https://amu.tv/tiny.png']);
        $this->assertNull($rejected);
    }
}
