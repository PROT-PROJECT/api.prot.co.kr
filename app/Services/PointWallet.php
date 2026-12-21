<?php

namespace App\Services;

use App\Enums\PointReason;
use App\Models\PointHistory;
use Carbon\Carbon;
use LogicException;

class PointWallet
{
    public function __construct(
        public readonly int $userId,
        public readonly int $centerId,
    ) {
    }

    public function getBalance(?Carbon $today = null): int
    {
        return (int) PointHistory::query()
            ->whereOwnedBy($this->userId, $this->centerId)
            ->whereUsable($today ?? today())
            ->sum('remaining_point');
    }

    public function getExpiring(int $days, ?Carbon $today = null): array
    {
        $today ??= today();
        $lots = PointHistory::query()
            ->whereOwnedBy($this->userId, $this->centerId)
            ->whereUsable($today)
            ->where('expires_on', '<=', $today->copy()->addDays($days)->toDateString())
            ->get(['remaining_point', 'expires_on']);

        return [
            'point' => (int) $lots->sum('remaining_point'),
            'expires_on' => $lots->isEmpty() ? null : Carbon::parse($lots->min('expires_on'))->toDateString(),
        ];
    }

    public function earn(string $reason, int $point, array $attributes = []): PointHistory
    {
        if ($point <= 0) {
            throw new LogicException('적립 포인트는 0보다 커야 합니다.');
        }

        return PointHistory::query()->create([
            'user_id' => $this->userId,
            'center_id' => $this->centerId,
            'reason' => $reason,
            'point' => $point,
            'remaining_point' => $point,
            'expires_on' => today()->addYears(PointHistory::VALID_YEARS)->toDateString(),
            ...$attributes,
        ]);
    }

    public function spend(string $reason, int $point, array $attributes = []): PointHistory
    {
        if ($point <= 0) {
            throw new LogicException('사용 포인트는 0보다 커야 합니다.');
        }

        $lots = PointHistory::query()
            ->whereOwnedBy($this->userId, $this->centerId)
            ->whereUsable(today())
            ->orderBy('expires_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $remainingPoint = $point;

        foreach ($lots as $lot) {
            if ($remainingPoint === 0) {
                break;
            }

            $usedPoint = min($remainingPoint, (int) $lot->remaining_point);
            $lot->update(['remaining_point' => (int) $lot->remaining_point - $usedPoint]);
            $remainingPoint -= $usedPoint;
        }

        if ($remainingPoint > 0) {
            throw new LogicException('포인트 잔액이 모자랍니다.');
        }

        return PointHistory::query()->create([
            'user_id' => $this->userId,
            'center_id' => $this->centerId,
            'reason' => $reason,
            'point' => -$point,
            'remaining_point' => 0,
            'expires_on' => null,
            ...$attributes,
        ]);
    }

    public function expire(Carbon $today): int
    {
        $lots = PointHistory::query()
            ->whereOwnedBy($this->userId, $this->centerId)
            ->whereLot()
            ->where('remaining_point', '>', 0)
            ->where('expires_on', '<=', $today->toDateString())
            ->lockForUpdate()
            ->get();

        $expiredPoint = (int) $lots->sum('remaining_point');

        if ($expiredPoint === 0) {
            return 0;
        }

        PointHistory::query()->whereKey($lots->modelKeys())->update(['remaining_point' => 0]);

        PointHistory::query()->create([
            'user_id' => $this->userId,
            'center_id' => $this->centerId,
            'reason' => PointReason::EXPIRE,
            'point' => -$expiredPoint,
            'remaining_point' => 0,
            'expires_on' => null,
        ]);

        return $expiredPoint;
    }
}
