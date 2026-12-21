<?php

namespace App\Console\Commands;

use App\Enums\NotificationType;
use App\Models\PointHistory;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class NotifyExpiringPoints extends Command
{
    protected $signature = 'points:notify-expiring';

    protected $description = '30일 안에 소멸하는 포인트가 있는 회원에게 소멸하는 달마다 소멸 예정 알림을 보낸다';

    public function handle(): int
    {
        $today = today();

        $this->unnotifiedLots($today)
            ->where('expires_on', '<=', $today->copy()->addDays(PointHistory::EXPIRE_NOTICE_DAYS)->toDateString())
            ->get(['user_id', 'center_id', 'expires_on'])
            ->map(fn (PointHistory $lot) => ['user_id' => (int) $lot->user_id, 'center_id' => (int) $lot->center_id, 'month' => Carbon::parse($lot->expires_on)->startOfMonth()])
            ->unique(fn (array $target) => "{$target['user_id']}-{$target['center_id']}-{$target['month']->toDateString()}")
            ->each(fn (array $target) => $this->notify($this->unnotifiedLots($today)
                ->with(['user', 'center'])
                ->where('user_id', $target['user_id'])
                ->where('center_id', $target['center_id'])
                ->whereBetween('expires_on', [$target['month']->toDateString(), $target['month']->copy()->endOfMonth()->toDateString()])
                ->get()));

        return self::SUCCESS;
    }

    private function unnotifiedLots(Carbon $today): Builder
    {
        return PointHistory::query()
            ->whereHas('user', fn (Builder $userQuery) => $userQuery->withoutTrashed())
            ->whereHas('center', fn (Builder $centerQuery) => $centerQuery->withoutTrashed()->whereUsable())
            ->whereCenterMember()
            ->whereUsable($today)
            ->whereNull('expire_notified_at');
    }

    private function notify(Collection $monthLots): void
    {
        $firstLot = $monthLots->first();
        $point = number_format($monthLots->sum('remaining_point'));
        $firstExpiresOn = Carbon::parse($monthLots->min('expires_on'))->format('n월 j일');
        $lastExpiresOn = Carbon::parse($monthLots->max('expires_on'))->format('n월 j일');
        $expiresLabel = $firstExpiresOn === $lastExpiresOn ? "{$firstExpiresOn}에" : "{$firstExpiresOn}부터 {$lastExpiresOn}까지 차례로";
        $exchangeGuide = $firstLot->center->isPointEnabled() ? ' 소멸 전에 쿠폰으로 교환해보세요.' : '';

        DB::transaction(function () use ($monthLots, $firstLot, $point, $expiresLabel, $exchangeGuide) {
            PointHistory::query()->whereKey($monthLots->modelKeys())->update(['expire_notified_at' => now()->format('Y-m-d H:i:s')]);

            Notifier::send(
                [$firstLot->user],
                NotificationType::POINT_EXPIRING,
                '곧 소멸되는 포인트가 있어요',
                "{$firstLot->center->name}에서 적립한 {$point} P가 {$expiresLabel} 소멸돼요.{$exchangeGuide}",
                $firstLot->center,
            );
        });
    }
}
