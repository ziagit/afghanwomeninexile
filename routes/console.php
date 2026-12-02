<?php

use App\Services\GeminiNewsEditor;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('news:publish-automated')
    ->dailyAt((string) config('services.gemini.schedule_time', '09:00'))
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/news-automation.log'))
    ->when(static fn (): bool => GeminiNewsEditor::isConfigured());

