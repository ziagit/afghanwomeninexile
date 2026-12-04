<?php

namespace Tests\Unit;

use App\Services\SourceArticleReader;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SourceArticleReaderTest extends TestCase
{
    public function test_reads_only_the_story_itself_not_next_stories_or_related_cards(): void
    {
        $paragraph = static fn (string $text): string => '<p>' . $text . ' This sentence pads the paragraph to a realistic length.</p>';

        $html = '<html><head><meta property="og:description" content="Disability report summary."></head><body>'
            . '<article itemType="https://schema.org/NewsArticle"><h1>Access to health care shrinks for people with disabilities</h1>'
            . $paragraph('Only 36 percent of women with disabilities can reach health services, the group said.')
            . '<article class="card">' . $paragraph('Related card: an unrelated older story about something else entirely.') . '</article>'
            . '</article>'
            . $paragraph('Girls with disabilities cannot attend school after sixth grade, according to the report.')
            . '<article class="card--inline"><a href="/other">Short related link</a></article>'
            . '<article data-article-id="next"><h2>Dutch parliament backs gender apartheid motion</h2>'
            . $paragraph('The motion passed with 122 votes in favour and 27 against in the Dutch parliament.')
            . '</article></body></html>';

        Http::fake(['example-news.test/*' => Http::response($html)]);

        $page = app(SourceArticleReader::class)->read('https://example-news.test/story');

        $this->assertNotNull($page);
        $this->assertStringContainsString('Only 36 percent of women with disabilities', $page['text']);
        $this->assertStringContainsString('Girls with disabilities cannot attend school', $page['text']);
        $this->assertStringContainsString('Disability report summary.', $page['text']);
        $this->assertStringNotContainsString('Dutch parliament', $page['text']);
        $this->assertStringNotContainsString('Related card', $page['text']);
    }

    public function test_google_news_links_and_failed_pages_are_unreadable(): void
    {
        Http::fake(['*' => Http::response('', 404)]);

        $reader = app(SourceArticleReader::class);

        $this->assertNull($reader->read('https://news.google.com/rss/articles/abc'));
        $this->assertNull($reader->read('https://example-news.test/missing'));
    }
}
