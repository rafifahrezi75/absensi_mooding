<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use App\Models\AttendanceEvent;
use App\Services\MoodingIntegrationService;
use Symfony\Component\Console\Command\Command;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('mooding:sync-master', function (MoodingIntegrationService $integration) {
    $summary = $integration->syncMaster();
    $this->line(json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return $summary['failed'] === 0 ? Command::SUCCESS : Command::FAILURE;
})->purpose('Synchronize Mooding master data to the VPS cache');

Artisan::command('mooding:retry-events {--limit=20}', function (MoodingIntegrationService $integration) {
    $limit = max(1, min(20, (int) $this->option('limit')));
    $events = AttendanceEvent::whereIn('sync_status', ['pending', 'failed'])->oldest()->take($limit)->get();
    $results = $integration->pushEvents($events);
    $success = collect($results)->filter()->count();
    $this->line(json_encode(['total' => $events->count(), 'success' => $success, 'failed' => $events->count() - $success]));

    return $success === $events->count() ? Command::SUCCESS : Command::FAILURE;
})->purpose('Retry pending attendance events to Mooding');
