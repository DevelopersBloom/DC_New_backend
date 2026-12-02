<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\JobFailedNotification;
use App\Notifications\JobSucceededNotification;
use Carbon\Carbon;
use Illuminate\Support\Facades\Notification;
use Spatie\Backup\Events\BackupHasFailed;
use Spatie\Backup\Events\BackupWasSuccessful;
use Spatie\Backup\Events\CleanupHasFailed;
use Spatie\Backup\Events\UnhealthyBackupWasFound;

/**
 * Routes spatie/laravel-backup events to the same Telegram chat the jobs use
 * (see App\Traits\NotifiesOnFailure). Failures also go to admins' database notifications.
 */
class SendBackupTelegramNotification
{
    public function handle(object $event): void
    {
        rescue(fn () => match (true) {
            $event instanceof BackupWasSuccessful => $this->success('Backup', $this->backupSummary($event)),
            $event instanceof BackupHasFailed => $this->failure('Backup', $event->exception->getMessage()),
            $event instanceof CleanupHasFailed => $this->failure('Backup cleanup', $event->exception->getMessage()),
            $event instanceof UnhealthyBackupWasFound => $this->failure('Backup health check', $this->unhealthyReason($event)),
            default => null,
        }, report: true);
    }

    private function backupSummary(BackupWasSuccessful $event): string
    {
        $destination = $event->backupDestination;
        $newest = $destination->newestBackup();

        $size = $newest ? $this->formatBytes($newest->sizeInBytes()) : '—';
        $total = $this->formatBytes($destination->usedStorage());

        return "Size: {$size}\nBackups kept: {$destination->backups()->count()} ({$total})";
    }

    private function unhealthyReason(UnhealthyBackupWasFound $event): string
    {
        $failure = $event->backupDestinationStatus->getHealthCheckFailure();

        return $failure?->exception()->getMessage() ?? 'Unknown health check failure';
    }

    private function success(string $name, string $summary): void
    {
        $chatId = config('services.telegram.chat_id');

        if (! $chatId) {
            return;
        }

        Notification::route('telegram', $chatId)->notify(new JobSucceededNotification(
            jobClass: $name,
            summary: e($summary),
            finishedAt: Carbon::now()->toDateTimeString(),
        ));
    }

    private function failure(string $name, string $error): void
    {
        $notification = new JobFailedNotification(
            jobClass: $name,
            errorMessage: e($error),
            failedAt: Carbon::now()->toDateTimeString(),
        );

        User::role('admin')->get()->each->notify($notification);

        if ($chatId = config('services.telegram.chat_id')) {
            Notification::route('telegram', $chatId)->notify($notification);
        }
    }

    private function formatBytes(float|int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return round($bytes, 1).' '.$units[$i];
    }
}
