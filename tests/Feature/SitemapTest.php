<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\News;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SitemapTest extends TestCase
{
    use RefreshDatabase;

    public function test_sitemap_lists_public_pages_activities_and_news_in_both_languages(): void
    {
        $activity = Activity::create(['name' => 'Refugee Day', 'title' => 'Refugee Day statement', 'body' => 'Text', 'published_at' => '2026-06-21']);
        $news = News::create(['title' => 'Latest news', 'body' => 'Latest text', 'published_at' => '2026-11-20']);

        $response = $this->get('/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8');

        $xml = simplexml_load_string($response->getContent());
        $this->assertNotFalse($xml);

        $locs = collect($xml->url)->map(fn ($url) => (string) $url->loc);

        foreach ([route('home'), route('fa.home'), route('about'), route('fa.media'), route('activities.show', $activity), route('fa.activities.show', $activity), route('media.show', $news), route('fa.media.show', $news)] as $url) {
            $this->assertContains($url, $locs);
        }

        $this->assertNotContains(route('login'), $locs);
        $response->assertSee('hreflang="fa-AF" href="'.route('fa.media.show', $news).'"', false);
    }
}
