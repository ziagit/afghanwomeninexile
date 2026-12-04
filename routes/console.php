<?php

use App\Services\GeminiNewsEditor;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Runs hourly; the command itself only publishes when a configured post time is due.
Schedule::command('news:publish-automated')
    ->hourly()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/news-automation.log'))
    ->when(static fn (): bool => GeminiNewsEditor::isConfigured());

