<?php

namespace App\Console;

use App\Models\AppInstall;
use App\Models\AppInstallClick;
use App\Models\CenterAppUsage;
use App\Models\ClientError;
use App\Models\ContactVerification;
use App\Models\LocationUsage;
use App\Models\Notification;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected $commands = [
    ];

    const LESSON_REMINDERS_LOCK_MINUTES = 5;

    const ROUTINE_REMINDERS_LOCK_MINUTES = 5;

    const NOTICES_PUSH_LOCK_MINUTES = 5;

    const CLOSE_UNCONFIRMED_ORDERS_LOCK_MINUTES = 30;

    const CLOSE_OPEN_CHECK_INS_LOCK_MINUTES = 30;

    const CONFIRM_SUBSCRIPTION_PAYMENTS_LOCK_MINUTES = 5;

    const FAILED_JOB_KEEP_DAYS = 30;

    protected function schedule(Schedule $schedule)
    {
        $schedule->command('model:prune', ['--model' => [Notification::class]])->dailyAt('04:00');

        $schedule->command('model:prune', ['--model' => [LocationUsage::class, ContactVerification::class, ClientError::class, CenterAppUsage::class, AppInstallClick::class, AppInstall::class]])->dailyAt('04:10');

        $schedule->call(fn () => \App\Services\JwtBlacklistStorage::prune())->name('jwt-blacklist-prune')->dailyAt('04:20');

        $schedule->command('notifications:lesson-reminders')->everyMinute()->withoutOverlapping(self::LESSON_REMINDERS_LOCK_MINUTES);

        $schedule->command('notifications:routine-reminders')->everyMinute()->withoutOverlapping(self::ROUTINE_REMINDERS_LOCK_MINUTES);

        $schedule->command('hq-notices:publish')->dailyAt('09:00');
        $schedule->command('pt-health:purge')->dailyAt('04:20');
        $schedule->command('notices:push')->everyMinute()->withoutOverlapping(self::NOTICES_PUSH_LOCK_MINUTES);

        $schedule->command('payments:close-unconfirmed-orders')->everyTenMinutes()->withoutOverlapping(self::CLOSE_UNCONFIRMED_ORDERS_LOCK_MINUTES);

        $schedule->command('check-ins:close-open')->everyTenMinutes()->withoutOverlapping(self::CLOSE_OPEN_CHECK_INS_LOCK_MINUTES);

        $schedule->command('queue:prune-failed', ['--hours' => self::FAILED_JOB_KEEP_DAYS * 24])->daily();

        $schedule->command('pt-bookings:close-unapproved')->everyMinute()->withoutOverlapping(5);
        $schedule->command('pt-bookings:expire-change-requests')->everyMinute()->withoutOverlapping(5);
        $schedule->command('lessons:auto-confirm')->everyTenMinutes()->withoutOverlapping();

        $schedule->command('holidays:sync')->dailyAt('04:30');

        $schedule->command('accounts:erase-withdrawn')->dailyAt('05:00');

        $schedule->command('check-ins:purge-retained')->dailyAt('05:30');

        $schedule->command('subscriptions:end-canceled')->dailyAt('00:05');

        $schedule->command('points:expire')->dailyAt('00:10');

        $schedule->command('membership-pauses:notify-ended')->dailyAt('09:00');
        $schedule->command('points:notify-expiring')->dailyAt('10:00');
        $schedule->command('coupons:notify-expiring')->dailyAt('10:00');

        $schedule->command('subscriptions:confirm-payments')->everyMinute()->withoutOverlapping(self::CONFIRM_SUBSCRIPTION_PAYMENTS_LOCK_MINUTES);

        $schedule->command('subscriptions:charge')->dailyAt('10:00');
    }

    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
