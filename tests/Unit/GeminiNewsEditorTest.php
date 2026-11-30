<?php

namespace Tests\Unit;

use App\Jobs\ShareToFacebook;
use App\Models\News;
use App\Services\GeminiNewsEditor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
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
        ]);

        $this->assertNull(app(GeminiNewsEditor::class)->draftTopStory());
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
        ]);

        $this->assertNull(app(GeminiNewsEditor::class)->draftTopStory());
    }

    public function test_news_content_blocks_and_facebook_message_formatting(): void
    {
        $news = new News([
            'title' => 'Headline',
            'title_fa' => 'عنوان دری',
            'body' => "## Summary\n\nFirst paragraph.\n\n## Impact\n\nSecond paragraph.",
            'hashtags' => '#AfghanWomen #MAWIE',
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
        $this->assertSame(['#AfghanWomen', '#MAWIE'], $news->hashtagList());

        $job = new ShareToFacebook($news);
        $method = new \ReflectionMethod($job, 'message');
        $message = $method->invoke($job);

        $this->assertSame("Headline\n\nFirst paragraph.\n\nSecond paragraph.\n\nعنوان دری\n\n#AfghanWomen #MAWIE", $message);

        // Plain news without hashtags keeps exact legacy format.
        $plain = new News([
            'title' => 'New office opened',
            'title_fa' => 'دفتر تازه',
            'body' => "First paragraph.\n\nSecond paragraph.\n\nThird paragraph.",
        ]);
        $plainMessage = $method->invoke(new ShareToFacebook($plain));
        $this->assertSame("New office opened\n\nFirst paragraph.\n\nSecond paragraph.\n\nدفتر تازه", $plainMessage);
    }
}
