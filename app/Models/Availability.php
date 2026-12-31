<?php

namespace App\Models;

use App\Enums\AvailabilityRepeat;
use App\Enums\LessonStatus;
use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Enums\Weekday;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;

class Availability extends BaseModel
{
    use HasFactory;

    const BOOKING_DAYS = 14;

    const OVERLAPPED_MESSAGE = '이미 등록한 가능시간과 겹칩니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function getFirstDate(string $day, string $repeatType): Carbon
    {
        if ($repeatType === AvailabilityRepeat::THIS_WEEK) {
            return Weekday::getDateInWeek($day, today());
        }

        return self::nextDateOf($day, today());
    }

    private static function nextDateOf(string $day, Carbon $date): Carbon
    {
        $date = $date->copy()->startOfDay();

        while (Weekday::of($date) !== $day) {
            $date->addDay();
        }

        return $date;
    }

    // $date 부터 잘라 낸다. $keepsAfter 면 그다음 회차부터는 원래대로 남긴다 (격주의 주기가 유지된다)
    public function cutAt(Carbon $date, bool $keepsAfter): void
    {
        $next = $date->copy()->addWeeks($this->repeat_type === AvailabilityRepeat::BIWEEKLY ? 2 : 1)->toDateString();

        if ($keepsAfter && $next <= $this->ended_on) {
            $this->replicate()->fill(['started_on' => $next])->save();
        }

        if ($this->started_on >= $date->toDateString()) {
            $this->delete();

            return;
        }

        $this->update(['ended_on' => $date->copy()->subDay()->toDateString()]);
    }

    public function occursOn(Carbon $date): bool
    {
        $dateString = $date->toDateString();

        if ($dateString < $this->started_on || $dateString > $this->ended_on || Weekday::of($date) !== $this->day) {
            return false;
        }

        if ($this->repeat_type !== AvailabilityRepeat::BIWEEKLY) {
            return true;
        }

        return intdiv(Carbon::parse($this->started_on)->diffInDays($date->copy()->startOfDay()), 7) % 2 === 0;
    }

    public function overlaps(Availability $other): bool
    {
        $isTimeOverlapped = $this->start_time < $other->end_time && $other->start_time < $this->end_time;

        if ($this->day !== $other->day || !$isTimeOverlapped) {
            return false;
        }

        $sharedStartedOn = max($this->started_on, $other->started_on);
        $sharedEndedOn = min($this->ended_on, $other->ended_on);
        $date = self::nextDateOf($this->day, Carbon::parse($sharedStartedOn));

        for ($week = 0; $week < 2 && $date->toDateString() <= $sharedEndedOn; $week++, $date->addWeek()) {
            if ($this->occursOn($date) && $other->occursOn($date)) {
                return true;
            }
        }

        return false;
    }

    public function getStartMinutes(int $lessonMinutes): array
    {
        $endMinute = self::toMinutes($this->end_time);

        return collect(range(self::toMinutes($this->start_time), $endMinute, $this->slot_minutes))
            ->filter(fn (int $startMinute) => $startMinute + $lessonMinutes <= $endMinute)
            ->values()
            ->all();
    }

    public function getLengthMinutes(): int
    {
        return self::toMinutes($this->end_time) - self::toMinutes($this->start_time);
    }

    public static function getCenterAvailabilities(Trainer $trainer, Center $center, Carbon $from, Carbon $to): Collection
    {
        return static::query()
            ->where('trainer_id', $trainer->id)
            ->where('center_id', $center->id)
            ->openWithin($from, $to)
            ->get();
    }

    // $availabilities, $busyRanges: 여러 날짜를 이어 계산할 때 기간 전체를 한 번 읽어 넘긴다. 없으면 그 날짜 것을 읽는다
    public static function getFreeSlots(Trainer $trainer, Center $center, Carbon $date, ?int $lessonMinutes = null, ?PtBooking $movingBooking = null, ?Collection $availabilities = null, ?Collection $busyRanges = null): array
    {
        $dayStart = $date->copy()->startOfDay();
        $busyRanges ??= self::getBusyRanges($trainer->id, $dayStart, $dayStart->copy()->addDay(), $movingBooking);
        $availabilities ??= self::getCenterAvailabilities($trainer, $center, $dayStart, $dayStart);

        return $availabilities
            ->filter(fn (Availability $availability) => $availability->occursOn($dayStart))
            ->flatMap(function (Availability $availability) use ($dayStart, $lessonMinutes) {
                $minutes = $lessonMinutes ?? $availability->slot_minutes;

                return collect($availability->getStartMinutes($minutes))->map(fn (int $startMinute) => [
                    'time' => self::formatMinutes($startMinute),
                    'started_at' => $dayStart->copy()->addMinutes($startMinute)->format('Y-m-d H:i:s'),
                    'ended_at' => $dayStart->copy()->addMinutes($startMinute + $minutes)->format('Y-m-d H:i:s'),
                ]);
            })
            ->reject(fn (array $slot) => PtBooking::isApprovalDeadlinePassed($slot['started_at']))
            ->reject(fn (array $slot) => $busyRanges->contains(fn (array $busy) => $slot['started_at'] < $busy['ended_at'] && $busy['started_at'] < $slot['ended_at']))
            ->pluck('time')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    public static function getBookingDays(Trainer $trainer, Center $center, int $lessonMinutes, ?PtBooking $movingBooking = null, ?PtTicket $ptTicket = null, ?int $centerUserId = null, ?string $lastDay = null): array
    {
        return collect(range(0, self::BOOKING_DAYS - 1))
            ->map(function (int $offset) use ($trainer, $center, $lessonMinutes, $movingBooking, $ptTicket, $centerUserId, $lastDay) {
                $date = today()->addDays($offset);
                // 이용권이나 상품의 기간 밖, 휴회 중인 날은 칸이 없다
                $isClosed = ($ptTicket && !$ptTicket->coversDate($date->toDateString()))
                    || ($lastDay !== null && $date->toDateString() > $lastDay)
                    || ($centerUserId !== null && MembershipPause::isPausedOn($centerUserId, $date->toDateString()));

                return [
                    'date' => $date->toDateString(),
                    'slots' => $isClosed ? [] : self::getFreeSlots($trainer, $center, $date, $lessonMinutes, $movingBooking),
                ];
            })
            ->all();
    }

    public static function withCancelDeadlines(array $days, ?string $cancelPolicy, ?int $cancelHours): array
    {
        return collect($days)
            ->map(fn (array $day) => [
                ...$day,
                'cancel_policy' => $cancelPolicy,
                'cancel_hours' => $cancelHours,
                'cancel_deadlines' => $cancelPolicy === null ? [] : collect($day['slots'])
                    ->map(function (string $time) use ($day, $cancelPolicy, $cancelHours) {
                        $scheduledStartedAt = Carbon::parse("{$day['date']} {$time}");

                        return [
                            'start_time' => $time,
                            'cancel_deadline_at' => PtCancelPolicy::getDeadline($cancelPolicy, $cancelHours, $scheduledStartedAt)->format('Y-m-d H:i:s'),
                            'is_cancel_deadline_passed' => (int) now()->gte(PtCancelPolicy::getCutoff($cancelPolicy, $cancelHours, $scheduledStartedAt)),
                        ];
                    })
                    ->values()
                    ->all(),
            ])
            ->all();
    }

    public static function isWithinBookingDays(Carbon $date): bool
    {
        return $date->gte(today()) && $date->lt(today()->addDays(self::BOOKING_DAYS));
    }

    public static function getBusyRanges(int $trainerId, Carbon $from, Carbon $to, ?PtBooking $movingBooking = null): Collection
    {
        $from = $from->format('Y-m-d H:i:s');
        $to = $to->format('Y-m-d H:i:s');
        $columns = ['scheduled_started_at', 'scheduled_ended_at'];

        $lessons = Lesson::query()
            ->where('trainer_id', $trainerId)
            ->where('status', '!=', LessonStatus::CANCELED)
            ->overlapping($from, $to)
            ->exceptMoving($movingBooking)
            ->get($columns);

        $ptBookings = PtBooking::query()
            ->where('trainer_id', $trainerId)
            ->where('status', PtBookingStatus::PENDING)
            ->overlapping($from, $to)
            ->exceptMoving($movingBooking)
            ->get($columns);

        return $lessons->toBase()
            ->merge($ptBookings->toBase())
            ->map(fn (BaseModel $row) => ['started_at' => $row->scheduled_started_at, 'ended_at' => $row->scheduled_ended_at])
            ->values();
    }

    // $isEditable: 트레이너 일정은 칸을 눌러 고치므로 행의 값도 함께 내려준다
    public static function getWeekCells(Builder $query, Carbon $monday, bool $isEditable = false): array
    {
        $sunday = $monday->copy()->addDays(6);
        $availabilities = $query->openWithin($monday, $sunday)->orderBy('start_time')->get();

        return collect(range(0, 6))
            ->flatMap(function (int $offset) use ($monday, $availabilities, $isEditable) {
                $date = $monday->copy()->addDays($offset);

                return $availabilities
                    ->filter(fn (Availability $availability) => $availability->occursOn($date))
                    ->map(fn (Availability $availability) => [
                        'date' => $date->toDateString(),
                        'start_time' => $availability->start_time,
                        'end_time' => $availability->end_time,
                        ...($isEditable ? $availability->only(['id', 'day', 'repeat_type', 'slot_minutes', 'ended_on']) : []),
                    ]);
            })
            ->values()
            ->all();
    }

    public function scopeOpenWithin(Builder $query, Carbon $startedOn, Carbon $endedOn): void
    {
        $query->where($query->qualifyColumn('started_on'), '<=', $endedOn->toDateString())
            ->where($query->qualifyColumn('ended_on'), '>=', $startedOn->toDateString());
    }

    public static function toMinutes(string $time): int
    {
        [$hour, $minute] = explode(':', $time);

        return (int) $hour * 60 + (int) $minute;
    }

    public static function formatMinutes(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
    }

    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }
}
