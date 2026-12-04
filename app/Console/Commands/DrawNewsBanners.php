<?php

namespace App\Console\Commands;

use App\Models\News;
use App\Support\NewsBanner;
use Illuminate\Console\Command;
use Throwable;

class DrawNewsBanners extends Command
{
    protected $signature = 'news:banners
        {--redraw : Redraw banners that already exist (for example after a design change)}';

    protected $description = 'Draw the headline banner on the photos of automated news stories that do not have one yet';

    public function handle(): int
    {
        if (! NewsBanner::isSupported()) {
            $this->error('PHP GD with FreeType is needed to draw banners.');

            return self::FAILURE;
        }

        $stories = News::query()
            ->where('is_automated', true)
            ->whereNotNull('image')
            ->when(! $this->option('redraw'), fn ($query) => $query->whereNull('banner_image'))
            ->orderBy('id')
            ->get();

        $failed = 0;
        foreach ($stories as $news) {
            try {
                (new NewsBanner($news))->save();
                $this->line("Drew the banner for #{$news->id}: {$news->title}");
            } catch (Throwable $exception) {
                $failed++;
                $this->warn("Could not draw the banner for #{$news->id}: {$exception->getMessage()}");
            }
        }

        $this->info('Drew '.($stories->count() - $failed).' of '.$stories->count().' banners.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
