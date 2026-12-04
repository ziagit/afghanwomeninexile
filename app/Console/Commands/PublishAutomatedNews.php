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
        {--force : Publish now even if no post time is due (the fact-check still applies)}';

    protected $description = 'When a post time is due, research the top verified Afghan women\'s rights news from the past 24 hours, fact-check it, publish it on the website, and share it to the Facebook Page';

    public function handle(AutomatedNewsPublisher $publisher): int
    {
        if (! GeminiNewsEditor::isConfigured()) {
            $this->error('AI news editor is not configured. Set GOOGLE_GEMINI_API_KEY or AI_GATEWAY_KEY in .env first.');

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            return $this->runDryRun($publisher);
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

        if ($result['status'] === 'not_due') {
            $this->line('Not publishing now. ' . $result['reason'] . ' Pass --force to publish anyway.');

            return self::SUCCESS;
        }

        if ($result['status'] === 'rejected') {
            $this->reportRejection($result);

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
        $this->line('Fact-check: approved with ' . ($news->fact_check['confidence'] ?? '?') . '% confidence');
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

    private function runDryRun(AutomatedNewsPublisher $publisher): int
    {
        try {
            $result = $publisher->prepare();
        } catch (Throwable $exception) {
            $this->error('AI draft failed: ' . $exception->getMessage());

            return self::FAILURE;
        }

        if ($result['status'] === 'not_found') {
            $this->warn('No verified news story from the past 24 hours was found.');

            return self::SUCCESS;
        }

        if ($result['status'] === 'rejected') {
            $this->reportRejection($result);

            return self::SUCCESS;
        }

        $draft = $result['draft'];
        $this->info('[DRY RUN] Drafted top story (not saved or posted):');
        $this->line('AI provider: ' . $draft['provider']);
        $this->line('Fact-check: approved with ' . $result['fact_check']['confidence'] . '% confidence by ' . $result['fact_check']['provider']);
        $this->newLine();
        $this->line('Headline: ' . $draft['title']);
        if ($draft['title_fa']) {
            $this->line('Dari headline: ' . $draft['title_fa']);
        }
        if ($draft['summary']) {
            $this->line('Summary: ' . $draft['summary']);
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

    /** @param array<string, mixed> $result */
    private function reportRejection(array $result): void
    {
        $this->warn('Draft rejected, nothing was published: ' . $result['title']);
        if (! empty($result['provider'])) {
            $this->line('AI provider: ' . $result['provider']);
        }
        foreach ($result['issues'] as $issue) {
            $this->line(' - ' . $issue);
        }
        $this->line('Its sources are skipped for the next day; the next hourly run will look for another story.');
    }
}
