<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        $schedule->command('privacy:prune-pending-voice')
            ->everyTenMinutes()
            ->withoutOverlapping(10);

        $schedule->command('feedback:requeue-stale')
            ->everyMinute()
            ->withoutOverlapping(10)
            ->onOneServer();

        // Check frequently so a new installation gets its first measurement promptly;
        // the command runs provider benchmarks only when the last result is stale.
        $schedule->command('ai:benchmark-feedback')
            ->everyFiveMinutes()
            ->withoutOverlapping(120)
            ->runInBackground()
            ->onOneServer();

        $schedule->command('privacy:prune --force')
            ->dailyAt((string) env('PRIVACY_PRUNE_TIME', '03:15'))
            ->withoutOverlapping(120)
            ->onOneServer();

        $schedule->command('privacy:retry-recording-cleanup')
            ->everyTenMinutes()
            ->withoutOverlapping(10)
            ->onOneServer();

        if (filter_var(config('services.local_feedback_model.auto_train_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            $schedule->command('ai:auto-train-feedback-model')
                ->dailyAt((string) config('services.local_feedback_model.auto_train_time', '02:30'))
                ->withoutOverlapping(120);
        }
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
