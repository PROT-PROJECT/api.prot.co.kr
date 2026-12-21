<?php

namespace App\Models;

use App\Enums\CenterHourType;
use App\Enums\ConsultationStatus;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Consultation extends BaseModel
{
    use FiltersByDays, HasFactory;

    const APPLY_DAYS = Availability::BOOKING_DAYS;

    const DESCRIPTION_MAX_LENGTH = 200;
    const REJECT_REASON_MAX_LENGTH = 200;

    const OCCUPYING_STATUSES = [ConsultationStatus::PENDING, ConsultationStatus::ACCEPTED];

    const NOT_MY_CENTER_MESSAGE = '자기 센터 상담 신청만 처리할 수 있습니다.';

    const ALREADY_ANSWERED_MESSAGE = '이미 처리한 상담 신청입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function getAvailableHours(Center $center, Carbon $date): array
    {
        $now = now();
        $occupiedHours = self::getOccupiedHours($center, $date);

        return collect(self::getOpenHours($center, $date))
            ->reject(fn (string $time) => $date->copy()->setTimeFromTimeString($time)->lt($now))
            ->reject(fn (string $time) => in_array($time, $occupiedHours, true))
            ->values()
            ->all();
    }

    public static function getOpenHours(Center $center, Carbon $date): array
    {
        $hour = CenterHour::query()
            ->where('center_id', $center->id)
            ->where('type', CenterHourType::CONSULTATION)
            ->where('day', Holiday::getWeekdayOf($date))
            ->firstOrFail();

        if ($hour->is_closed) {
            return [];
        }

        return collect(range(0, 23))
            ->filter(fn (int $startHour) => self::formatHour($startHour) >= $hour->start_time && self::formatHour($startHour + 1) <= $hour->end_time)
            ->map(fn (int $startHour) => self::formatHour($startHour))
            ->values()
            ->all();
    }

    public static function getOccupiedHours(Center $center, Carbon $date): array
    {
        return static::query()
            ->where('center_id', $center->id)
            ->occupyingSlot()
            ->whereWithinDays('visited_at', $date->toDateString(), $date->toDateString())
            ->pluck('visited_at')
            ->map(fn (string $visitedAt) => Carbon::parse($visitedAt)->format('H:00'))
            ->unique()
            ->values()
            ->all();
    }

    public function isPast(): bool
    {
        return Carbon::parse($this->visited_at)->lt(now());
    }

    public function scopeOccupyingSlot(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), self::OCCUPYING_STATUSES);
    }

    public function scopeUpcoming(Builder $query): void
    {
        $query->where($query->qualifyColumn('visited_at'), '>=', now()->format('Y-m-d H:i:s'));
    }

    public function scopeFilterBy(Builder $query, array $filters): void
    {
        $query
            ->when(filled($filters['status'] ?? null), function (Builder $statusQuery) use ($filters) {
                $statusQuery->where($statusQuery->qualifyColumn('status'), $filters['status']);
            })
            ->when(filled($filters['purpose'] ?? null), function (Builder $purposeQuery) use ($filters) {
                $purposeQuery->where($purposeQuery->qualifyColumn('purpose'), $filters['purpose']);
            })
            ->when(filled($filters['word'] ?? null), function (Builder $wordQuery) use ($filters) {
                $wordQuery->whereHas('centerUser', fn (Builder $centerUserQuery) => $centerUserQuery->where('name', 'like', '%' . $filters['word'] . '%'));
            })
            ->whereWithinDays('created_at', $filters['started_at'] ?? null, $filters['ended_at'] ?? null);
    }

    private static function formatHour(int $hour): string
    {
        return sprintf('%02d:00', $hour);
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }
}
