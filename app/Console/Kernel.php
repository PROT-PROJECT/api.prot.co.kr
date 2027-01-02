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
    /**
     * The Artisan commands provided by your application.
     *
     * @var array
     */
    protected $commands = [
    ];

    // 매분 도는 수업 알림 명령의 겹침 방지 잠금 시간(분)
    const LESSON_REMINDERS_LOCK_MINUTES = 5;

    // 매분 도는 루틴 시작 알림 명령의 겹침 방지 잠금 시간(분)
    const ROUTINE_REMINDERS_LOCK_MINUTES = 5;

    // 매분 도는 예약 공지 알림 명령의 겹침 방지 잠금 시간(분)
    const NOTICES_PUSH_LOCK_MINUTES = 5;

    // 10분마다 도는 결과를 모르는 결제 끝내기 명령의 겹침 방지 잠금 시간(분)
    const CLOSE_UNCONFIRMED_ORDERS_LOCK_MINUTES = 30;

    // 10분마다 도는 출석 자동 퇴장 명령의 겹침 방지 잠금 시간(분)
    const CLOSE_OPEN_CHECK_INS_LOCK_MINUTES = 30;

    // 매분 도는 이용요금 결제 확인 명령의 겹침 방지 잠금 시간(분)
    const CONFIRM_SUBSCRIPTION_PAYMENTS_LOCK_MINUTES = 5;

    // 실패한 큐 잡(failed_jobs)을 남겨 두는 날 수
    const FAILED_JOB_KEEP_DAYS = 30;

    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        $schedule->command('model:prune', ['--model' => [Notification::class]])->dailyAt('04:00');

        $schedule->command('model:prune', ['--model' => [LocationUsage::class, ContactVerification::class, ClientError::class, CenterAppUsage::class, AppInstallClick::class, AppInstall::class]])->dailyAt('04:10');

        $schedule->call(fn () => \App\Services\JwtBlacklistStorage::prune())->name('jwt-blacklist-prune')->dailyAt('04:20');

        // 수업 30분 전, 수업일지 미작성 알림. 돌던 프로세스가 죽어 잠금이 남아도 5분 뒤 풀린다 (기본값 1440분이면 하루 동안 멈춘다)
        $schedule->command('notifications:lesson-reminders')->everyMinute()->withoutOverlapping(self::LESSON_REMINDERS_LOCK_MINUTES);

        // 회원 일지 시작 알림 (09 반복 / 알림). 수업 알림과 같이 잠금이 남아도 5분 뒤 풀린다
        $schedule->command('notifications:routine-reminders')->everyMinute()->withoutOverlapping(self::ROUTINE_REMINDERS_LOCK_MINUTES);

        $schedule->command('hq-notices:publish')->dailyAt('09:00');
        $schedule->command('pt-health:purge')->dailyAt('04:20');
        $schedule->command('notices:push')->everyMinute()->withoutOverlapping(self::NOTICES_PUSH_LOCK_MINUTES);

        // 결과를 모르는 PT 예약 결제(토스 승인, 취소가 연결 오류로 끝난 주문)를 토스에 물어 승인된 결제를 취소한다. 잠금이 남아도 30분 뒤 풀린다
        $schedule->command('payments:close-unconfirmed-orders')->everyTenMinutes()->withoutOverlapping(self::CLOSE_UNCONFIRMED_ORDERS_LOCK_MINUTES);

        // 입장 후 6시간이 지나도록 퇴장이 없는 출석(운동을 끝내지 않은 출석)을 퇴장 처리한다 (사용자 지시 12-09, 12-15). 잠금이 남아도 30분 뒤 풀린다
        $schedule->command('check-ins:close-open')->everyTenMinutes()->withoutOverlapping(self::CLOSE_OPEN_CHECK_INS_LOCK_MINUTES);

        // 실패한 큐 잡 지우기. 푸시 잡에 알림 제목과 메시지 글이 담겨 있어 기간 없이 남기지 않는다
        $schedule->command('queue:prune-failed', ['--hours' => self::FAILED_JOB_KEEP_DAYS * 24])->daily();

        $schedule->command('pt-bookings:close-unapproved')->everyMinute()->withoutOverlapping(5);
        $schedule->command('pt-bookings:expire-change-requests')->everyMinute()->withoutOverlapping(5);
        $schedule->command('lessons:auto-confirm')->everyTenMinutes()->withoutOverlapping();

        $schedule->command('holidays:sync')->dailyAt('04:30');

        // 탈퇴하고 7일이 지난 회원, 트레이너 계정의 개인정보 지우기 (사용자 지시 12-14). 저장소의 파일까지 지워 오래 걸릴 수 있어 다른 명령과 다른 시각에 맨 뒤에서 돈다
        $schedule->command('accounts:erase-withdrawn')->dailyAt('05:00');

        $schedule->command('check-ins:purge-retained')->dailyAt('05:30');

        $schedule->command('subscriptions:end-canceled')->dailyAt('00:05');

        $schedule->command('points:expire')->dailyAt('00:10');

        $schedule->command('membership-pauses:notify-ended')->dailyAt('09:00');
        $schedule->command('points:notify-expiring')->dailyAt('10:00');
        $schedule->command('coupons:notify-expiring')->dailyAt('10:00');

        $schedule->command('subscriptions:confirm-payments')->everyMinute()->withoutOverlapping(self::CONFIRM_SUBSCRIPTION_PAYMENTS_LOCK_MINUTES);

        // 센터 이용요금 정기결제와 재시도 (고객 답 12-14). 실패 문자가 밤에 가지 않게 낮에 돌고, 센터마다 토스의 답을 기다려 맨 뒤에 둔다
        $schedule->command('subscriptions:charge')->dailyAt('10:00');
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
