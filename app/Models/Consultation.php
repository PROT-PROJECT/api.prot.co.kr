<?php

namespace App\Models;

use App\Enums\CenterHourType;
use App\Enums\ConsultationStatus;
use App\Traits\FiltersByDays;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 상담 신청. 회원이 지금 센터에 방문 상담을 신청하면 미응답, 대표가 수락하거나 반려한다.
 * 행은 지우지 않고 상태로 남긴다. 회원이 취소하는 화면이 없어 취소 상태가 없다 (정해야할것 05-4)
 */
class Consultation extends BaseModel
{
    use FiltersByDays, HasFactory;

    // 상담신청 날짜 칸 수. 오늘부터 BOOKING_DAYS 일이고 PT 예약 일정과 같은 날짜 칸이다 (00 공통 규칙 날짜 칸)
    const APPLY_DAYS = Availability::BOOKING_DAYS;

    // 요청 사항(ScheduleRequestInput REQUEST_MAX_LENGTH), 반려 사유(ConsultationRejectModal reasonMaxLength) 최대 길이
    const DESCRIPTION_MAX_LENGTH = 200;
    const REJECT_REASON_MAX_LENGTH = 200;

    // 시간 칸을 차지하는 상태. 반려되면 그 시는 다시 신청할 수 있다 (정해야할것 05-1)
    const OCCUPYING_STATUSES = [ConsultationStatus::PENDING, ConsultationStatus::ACCEPTED];

    const NOT_MY_CENTER_MESSAGE = '자기 센터 상담 신청만 처리할 수 있습니다.';

    const ALREADY_ANSWERED_MESSAGE = '이미 처리한 상담 신청입니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    /*
     * 그날 회원이 신청할 수 있는 시 'HH:00' 오름차순 (05 상담 가능 시간 계산). 회원 available-times 와 신청이 같이 쓴다.
     * 상담 시간 안에 한 시간이 다 들어가는 시 가운데 지금 이전에 시작하는 시와 대기, 수락 상담이 차지한 시를 뺀다
     */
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

    /*
     * 그날 상담 시간(CenterHour CONSULTATION, 공휴일이면 HOLIDAY 줄) 안에 한 시간이 다 들어가는 시 'HH:00'. 휴무면 빈 배열이다.
     * 시간은 HH:MM 글자끼리 견준다 (start_time 06:30 이면 첫 시는 7, end_time 24:00 이면 마지막 시는 23)
     */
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

    // 그날 그 센터의 대기, 수락 상담이 차지한 시 'HH:00'. 관리자가 방문 일시를 정각이 아닌 시각으로 고쳤으면 그 시각이 든 시를 차지한다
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

    // 방문 시각이 지났는지. 지난 미응답 상담은 수락을 막고 반려만 받는다 (정해야할것 05-5)
    public function isPast(): bool
    {
        return Carbon::parse($this->visited_at)->lt(now());
    }

    // 시간 칸을 차지하는 대기, 수락 상담
    public function scopeOccupyingSlot(Builder $query): void
    {
        $query->whereIn($query->qualifyColumn('status'), self::OCCUPYING_STATUSES);
    }

    // 방문 시각이 지나지 않은 상담
    public function scopeUpcoming(Builder $query): void
    {
        $query->where($query->qualifyColumn('visited_at'), '>=', now()->format('Y-m-d H:i:s'));
    }

    /*
     * 목록 거르기 (대표 목록, 분류 탭 건수, 캘린더, 관리자 목록). 상태(status), 방문 목적(purpose), 신청한 회원 이름(word), 신청일 기간(started_at, ended_at)이다.
     * 회원 이름은 명부에서 지운 회원도 찾는다 (centerUser 관계가 withTrashed 다). 신청일 끝 날짜는 그날 23:59:59 까지다 (정해야할것 05-6).
     * 값이 없는 조건은 걸지 않는다. 부르는 쪽은 걸 조건만 넘긴다 (건수는 분류 탭 조건을 받지 않고, 캘린더는 기간이 방문 일시라 기간을 넘기지 않는다)
     */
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

    // 탈퇴하거나 명부에서 지운 회원의 신청도 대표 목록에 이름이 보여야 한다
    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }
}
