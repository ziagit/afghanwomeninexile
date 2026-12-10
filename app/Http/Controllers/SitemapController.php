<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\News;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    // Public pages listed for search engines. Each is listed in English and Dari, linked to each other with hreflang.
    private const PAGES = [
        'home' => 1.0,
        'activities' => 0.8,
        'media' => 0.8,
        'about' => 0.7,
        'gallery' => 0.6,
        'support' => 0.6,
        'contact' => 0.5,
        'verify-member' => 0.3,
        'privacy' => 0.2,
    ];

    public function index(): Response
    {
        $entries = [];

        foreach (self::PAGES as $name => $priority) {
            $entries[] = ['route' => $name, 'parameters' => [], 'lastmod' => null, 'priority' => $priority];
        }

        Activity::query()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get(['id', 'updated_at'])
            ->each(function (Activity $activity) use (&$entries) {
                $entries[] = ['route' => 'activities.show', 'parameters' => $activity->id, 'lastmod' => $activity->updated_at, 'priority' => 0.7];
            });

        News::query()
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get(['id', 'updated_at'])
            ->each(function (News $news) use (&$entries) {
                $entries[] = ['route' => 'media.show', 'parameters' => $news->id, 'lastmod' => $news->updated_at, 'priority' => 0.6];
            });

        $urls = collect($entries)->flatMap(function (array $entry) {
            $alternates = [
                'en' => localized_route($entry['route'], $entry['parameters'], 'en'),
                'fa-AF' => localized_route($entry['route'], $entry['parameters'], 'fa'),
            ];

            return collect($alternates)->map(fn (string $loc) => [
                'loc' => $loc,
                'alternates' => $alternates,
                'lastmod' => $entry['lastmod']?->toAtomString(),
                'priority' => $entry['priority'],
            ])->values();
        });

        return response()
            ->view('sitemap', ['urls' => $urls])
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
