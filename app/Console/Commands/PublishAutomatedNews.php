<?php

namespace App\Console\Commands;

use App\Models\News;
use App\Services\AutomatedNewsPublisher;
use App\Services\GeminiNewsEditor;
use App\Services\SourceImageDownloader;
use Illuminate\Console\Command;
use Throwable;

class PublishAutomatedNews extends Command
{
    protected $signature = 'news:publish-automated
        {--dry-run : Research and draft the post with Gemini without saving or sharing}
        {--no-facebook : Publish on the website without sharing to the Facebook Page}
        {--queue : Queue the Facebook post instead of publishing it immediately}
        {--force : Publish even if an automated news post was already published today}';

    protected $description = 'Research the top verified Afghan women\'s rights news from the past 24 hours using Gemini API, publish it on the website, and share it to the Facebook Page';

    public function handle(GeminiNewsEditor $editor, AutomatedNewsPublisher $publisher): int
    {
        if (! GeminiNewsEditor::isConfigured()) {
            $this->error('AI news editor is not configured. Set GOOGLE_GEMINI_API_KEY or AI_GATEWAY_KEY in .env first.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            return $this->runDryRun($editor);
        }

        try {
            $result = $publisher->publish(
                shareToFacebook: ! $this->option('no-facebook'),
                syncFacebook: ! $this->option('queue'),
                force: (bool) $this->option('force'),
            );
        } catch (Throwable $exception) {
            $this->error('Automated news publishing failed: ' . $exception->getMessage());

            return self::FAILURE;
        }

        if ($result['status'] === 'skipped_today') {
            $this->warn('An automated news post was already published today. Pass --force to publish another.');

            return self::SUCCESS;
        }

        if ($result['status'] === 'not_found' || ! $result['news'] instanceof News) {
            $this->warn('No verified news story from the past 24 hours was found from credible sources.');

            return self::SUCCESS;
        }

        $news = $result['news'];
        $this->info('Published news #' . $news->id . ': ' . $news->title);
        if (! empty($result['provider'])) {
            $this->line('AI provider: ' . $result['provider']);
        }
        $this->line('Website URL: ' . route('media.show', $news));
        if ($news->image) {
            $this->line('Image: ' . asset('storage/' . $news->image));
        }
        if ($news->hashtags) {
            $this->line('Hashtags: ' . $news->hashtags);
        }

        match ($result['facebook']) {
            'shared' => $this->info('Shared to Facebook: https://www.facebook.com/' . $news->facebook_post_id),
            'queued' => $this->info('Facebook share job queued.'),
            'not_configured' => $this->warn('Facebook is not configured (set META_PAGE_ID and META_PAGE_ACCESS_TOKEN), so it was not shared.'),
            'failed' => $this->error('Facebook sharing failed: ' . ($news->facebook_error ?? 'unknown error')),
            default => $this->line('Facebook sharing skipped.'),
        };

        return $result['facebook'] === 'failed' ? self::FAILURE : self::SUCCESS;
    }

    private function runDryRun(GeminiNewsEditor $editor): int
    {
        $recentTitles = News::query()
            ->where('published_at', '>=', now()->subDays(7)->toDateString())
            ->orderByDesc('published_at')
            ->limit(10)
            ->pluck('title')
            ->all();

        try {
            $draft = $editor->draftTopStory($recentTitles);
        } catch (Throwable $exception) {
            $this->error('Gemini draft failed: ' . $exception->getMessage());

            return self::FAILURE;
        }

        if ($draft === null) {
            $this->warn('No verified news story from the past 24 hours was found.');

            return self::SUCCESS;
        }

        $this->info('[DRY RUN] Drafted top story (not saved or posted):');
        $this->line('AI provider: ' . $draft['provider']);
        $this->newLine();
        $this->line('Headline: ' . $draft['title']);
        if ($draft['title_fa']) {
            $this->line('Dari headline: ' . $draft['title_fa']);
        }
        $this->newLine();
        $this->line($draft['body']);
        $this->newLine();
        $this->line('Hashtags: ' . $draft['hashtags']);

        if ($draft['sources'] !== []) {
            $this->newLine();
            $this->line('Credible sources:');
            foreach ($draft['sources'] as $source) {
                $this->line(' - ' . $source['title'] . ' (' . $source['url'] . ')');
            }
        }

        $imageUrls = app(SourceImageDownloader::class)->discoverImageUrls(
            $draft['sources'],
            $draft['image_candidates'] ?? [],
        );
        if ($imageUrls !== []) {
            $this->newLine();
            $this->line('Source image: ' . $imageUrls[0]);
        }

        return self::SUCCESS;
    }
}
