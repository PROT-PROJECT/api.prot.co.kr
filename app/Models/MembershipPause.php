<?php

namespace App\Models;

use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Services\Notifier;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/*
 * 휴회. 회원권을 휴회하면 같은 헬스장의 기간형 PT 도 함께 멈추고, 승인하면 각 만료일을 일수만큼 늘린다.
 * PT 만 따로 휴회할 수 없고 조건(횟수, 일수)은 회원권 것만 본다. 기간 없는 PT 는 바꾸지 않는다.
 * 같은 종류를 여러 장 가진 경우의 조합 기준은 정해지지 않아 휴회를 받지 않는다
 */
class MembershipPause extends BaseModel
{
    const PENDING = 'PENDING';

    const APPROVED = 'APPROVED';

    const REJECTED = 'REJECTED';

    const PAUSED_MESSAGE = '휴회 중인 날짜입니다.';

    protected $guarded = ['id'];

    protected $casts = [
        'items' => 'array',
        'cancellations' => 'array',
    ];

    public static function getDays(string $startedOn, string $endedOn): int
    {
        return (int) Carbon::parse($startedOn)->diffInDays(Carbon::parse($endedOn)) + 1;
    }

    public static function isPausedToday(int $centerUserId): bool
    {
        return static::isPausedOn($centerUserId, today()->toDateString());
    }

    public static function isPausedOn(int $centerUserId, string $date): bool
    {
        return static::query()
            ->where('center_user_id', $centerUserId)
            ->where('status', self::APPROVED)
            ->where('started_on', '<=', $date)
            ->where('ended_on', '>=', $date)
            ->exists();
    }

    // 이 기간에 함께 멈추는 이용권 (회원권과 PT 이용권)
    public static function getTickets(CenterUser $centerUser, string $startedOn): Collection
    {
        $dayBefore = Carbon::parse($startedOn)->subDay()->toDateString();

        return collect()
            ->concat(Membership::query()->where('center_user_id', $centerUser->id)->endsAfter($dayBefore)->get())
            // 남은 회차를 모두 예약해 둔 이용권(남은 횟수 0, 예정 수업 있음)도 쓰는 중이다
            ->concat(PtTicket::query()
                ->where('center_user_id', $centerUser->id)
                ->whereNull('refunded_at')
                ->where('expired_on', '>', $dayBefore)
                ->where('expired_on', '<', PtTicket::NO_END)
                ->where(fn ($query) => $query
                    ->where(fn ($remainingQuery) => $remainingQuery->hasRemaining())
                    ->orWhereHas('lessons', fn ($lessonQuery) => $lessonQuery->whereIn('status', [LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS])))
                ->get());
    }

    public static function getRejectedMessage(CenterUser $centerUser, string $startedOn, string $endedOn, ?int $exceptId = null): ?string
    {
        $tickets = self::getTickets($centerUser, $startedOn);

        if ($tickets->isEmpty()) {
            return '휴회할 이용권이 없어요.';
        }

        if ($tickets->whereInstanceOf(Membership::class)->isEmpty()) {
            return 'PT만 따로 휴회할 수 없어요. 이용 중인 회원권과 함께 휴회돼요.';
        }

        if ($tickets->whereInstanceOf(Membership::class)->count() > 1) {
            return '같은 종류의 이용권이 여러 장이면 아직 휴회할 수 없어요.';
        }

        $isOverlapping = static::query()
            ->where('center_user_id', $centerUser->id)
            ->whereIn('status', [self::PENDING, self::APPROVED])
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->where('started_on', '<=', $endedOn)
            ->where('ended_on', '>=', $startedOn)
            ->exists();

        if ($isOverlapping) {
            return '기간이 겹치는 휴회가 있어요.';
        }

        $days = self::getDays($startedOn, $endedOn);
        $approved = static::query()->where('center_user_id', $centerUser->id)->where('status', self::APPROVED)->get();

        foreach ($tickets as $ticket) {
            if ($ticket->started_on > $startedOn) {
                return "{$ticket->name} 이용 시작 전 날짜는 휴회할 수 없어요.";
            }

            // PT 는 회원권 휴회를 따라 멈춘다. 휴회 조건은 회원권 것만 본다
            if ($ticket instanceof PtTicket) {
                continue;
            }

            $rule = $ticket->getPauseRule();

            if (($rule['is_allowed'] ?? 0) !== 1) {
                return "{$ticket->name} 상품은 휴회할 수 없어요.";
            }

            $used = $approved->filter(fn (self $pause) => collect($pause->items)->contains(
                fn (array $item) => $item['kind'] === self::getKind($ticket) && $item['id'] === $ticket->id
            ));

            if ($rule['count'] !== null && $used->count() >= $rule['count']) {
                return "{$ticket->name}의 휴회 횟수를 모두 썼어요.";
            }

            if ($rule['max_days'] !== null && $days > $rule['max_days']) {
                return "{$ticket->name} 상품은 한 번에 {$rule['max_days']}일까지 휴회할 수 있어요.";
            }

            $usedDays = $used->sum(fn (self $pause) => self::getDays($pause->started_on, $pause->ended_on));

            if ($rule['total_days'] !== null && $usedDays + $days > $rule['total_days']) {
                return "{$ticket->name}의 남은 휴회 일수는 " . max(0, $rule['total_days'] - $usedDays) . '일이에요.';
            }
        }

        // 지난 날짜부터면 그동안 이용한 기록이 없어야 한다 (소급 등록, 며칠 뒤에 하는 승인)
        $usedDates = $startedOn < today()->toDateString() ? self::getUsedDates($centerUser, $startedOn, $endedOn) : [];

        return $usedDates ? '이용 기록이 있어 보류했어요: ' . implode(', ', $usedDates) : null;
    }

    // 이용권별 남은 휴회 한도. null 은 제한 없음
    public static function getLimits(CenterUser $centerUser, string $startedOn, ?int $exceptId = null): array
    {
        $approved = static::query()
            ->where('center_user_id', $centerUser->id)
            ->where('status', self::APPROVED)
            ->when($exceptId, fn ($query) => $query->whereKeyNot($exceptId))
            ->get();

        return self::getTickets($centerUser, $startedOn)
            ->whereInstanceOf(Membership::class)
            ->map(function ($ticket) use ($approved) {
                $rule = $ticket->getPauseRule();
                $used = $approved->filter(fn (self $pause) => collect($pause->items)->contains(
                    fn (array $item) => $item['kind'] === self::getKind($ticket) && $item['id'] === $ticket->id
                ));
                $usedDays = $used->sum(fn (self $pause) => max(0, self::getDays($pause->started_on, $pause->ended_on)));

                return [
                    'kind' => self::getKind($ticket),
                    'id' => $ticket->id,
                    'name' => $ticket->name,
                    'ended_on' => $ticket->{self::getEndColumn($ticket)},
                    'is_allowed' => (int) (($rule['is_allowed'] ?? 0) === 1),
                    'used_count' => $used->count(),
                    'remaining_count' => isset($rule['count']) ? max(0, $rule['count'] - $used->count()) : null,
                    'max_days' => $rule['max_days'] ?? null,
                    'remaining_days' => isset($rule['total_days']) ? max(0, $rule['total_days'] - $usedDays) : null,
                ];
            })
            ->values()
            ->all();
    }

    // 승인하면 늘어나는 만료일
    public static function getExtensions(CenterUser $centerUser, string $startedOn, string $endedOn): array
    {
        $days = self::getDays($startedOn, $endedOn);

        return self::getTickets($centerUser, $startedOn)
            ->map(function ($ticket) use ($days) {
                $endColumn = self::getEndColumn($ticket);

                return [
                    'kind' => self::getKind($ticket),
                    'id' => $ticket->id,
                    'name' => $ticket->name,
                    'ended_on' => $ticket->{$endColumn},
                    'new_ended_on' => Carbon::parse($ticket->{$endColumn})->addDays($days)->toDateString(),
                ];
            })
            ->values()
            ->all();
    }

    // 승인하면 취소되는 수업 (아직 시작 시각 전인 예정 수업)
    public static function getCancelingLessons(CenterUser $centerUser, string $startedOn, string $endedOn): Collection
    {
        return Lesson::query()
            ->with('trainer', 'ptBooking')
            ->whereIn('pt_ticket_id', PtTicket::query()->where('center_user_id', $centerUser->id)->select('id'))
            ->where('status', LessonStatus::SCHEDULED)
            ->whereBetween('scheduled_started_at', ["{$startedOn} 00:00:00", "{$endedOn} 23:59:59"])
            ->where('scheduled_started_at', '>=', now()->format('Y-m-d H:i:s'))
            ->orderBy('scheduled_started_at')
            ->get();
    }

    private static function getPendingBookings(CenterUser $centerUser, string $startedOn, string $endedOn): Collection
    {
        return PtBooking::query()
            ->with('trainer')
            ->where('center_user_id', $centerUser->id)
            ->whereNotNull('pt_ticket_id')
            ->where('status', PtBookingStatus::PENDING)
            ->whereBetween('scheduled_started_at', ["{$startedOn} 00:00:00", "{$endedOn} 23:59:59"])
            ->get();
    }

    // 승인 전에 보여 주는 내용
    private static function getCancellationRows(Collection $lessons, Collection $bookings): array
    {
        return collect($lessons->all())
            ->concat($bookings->all())
            ->map(fn ($row) => ['scheduled_started_at' => $row->scheduled_started_at, 'trainer_name' => $row->trainer->name])
            ->sortBy('scheduled_started_at')
            ->values()
            ->all();
    }

    public static function preview(CenterUser $centerUser, string $startedOn, string $endedOn, ?int $exceptId = null): array
    {
        $rows = self::getCancellationRows(self::getCancelingLessons($centerUser, $startedOn, $endedOn), self::getPendingBookings($centerUser, $startedOn, $endedOn));

        return [
            'days' => self::getDays($startedOn, $endedOn),
            'rejected_message' => self::getRejectedMessage($centerUser, $startedOn, $endedOn, $exceptId),
            'tickets' => self::getExtensions($centerUser, $startedOn, $endedOn),
            'limits' => self::getLimits($centerUser, $startedOn, $exceptId),
            'cancellations' => $rows,
            'used_records' => $startedOn < today()->toDateString() ? self::getUsedRecords($centerUser, $startedOn, $endedOn) : [],
        ];
    }

    /*
     * 승인. 만료일을 늘리고 기간 안의 수업과 예약을 취소한다. 회차 차감, 노쇼, 수업료 지급은 없다. 트랜잭션 안에서 부른다
     */
    public function approve(): ?string
    {
        $centerUser = CenterUser::query()->lockForUpdate()->findOrFail($this->center_user_id);
        $rejectedMessage = self::getRejectedMessage($centerUser, $this->started_on, $this->ended_on, $this->id);

        if ($rejectedMessage) {
            return $rejectedMessage;
        }

        $items = self::getExtensions($centerUser, $this->started_on, $this->ended_on);
        $lessons = self::getCancelingLessons($centerUser, $this->started_on, $this->ended_on);
        $bookings = self::getPendingBookings($centerUser, $this->started_on, $this->ended_on);
        $cancellations = self::getCancellationRows($lessons, $bookings);

        foreach ($items as $item) {
            $isMembership = $item['kind'] === 'membership';
            ($isMembership ? Membership::class : PtTicket::class)::query()
                ->whereKey($item['id'])
                ->update([$isMembership ? 'ended_on' : 'expired_on' => $item['new_ended_on']]);
        }

        // 뒤 회차부터 취소해야 남은 회차를 당길 때 겹치지 않는다
        foreach ($lessons->sortByDesc('round') as $lesson) {
            $lesson->refresh();
            $lesson->update(['status' => LessonStatus::CANCELED, 'is_late_canceled' => 0]);
            $lesson->ptTicket->decrementRoundsAfter($lesson->round);
        }

        $canceledBookings = $bookings->concat($lessons->pluck('ptBooking')->filter());

        foreach ($canceledBookings as $booking) {
            $booking->update(['status' => PtBookingStatus::CANCELED, 'canceled_at' => now()->format('Y-m-d H:i:s')]);
            Notifier::send([$booking->trainer], NotificationType::PT_BOOKING_CANCELED, $centerUser->name, '휴회로 PT 예약이 취소됐어요', $booking);
        }

        $this->update(['status' => self::APPROVED, 'items' => $items, 'cancellations' => $cancellations, 'decided_at' => now()]);

        // 신청 없이 직접 등록한 수업도 센다
        Notifier::send([$centerUser->user], NotificationType::PAUSE_DECIDED, '휴회가 승인됐어요', "{$this->started_on} ~ {$this->ended_on}" . ($cancellations ? ', PT 예약 ' . count($cancellations) . '건 취소' : ''));
        // 담당 트레이너에게도 알린다. 신청 없이 직접 등록한 수업은 여기서 처음 알게 된다
        // 기간 없는 PT 는 items 에 없어 취소한 수업의 트레이너를 더한다
        Notifier::send(
            $this->getTrainers($items)->concat($lessons->pluck('trainer'))->filter()->unique('id'),
            NotificationType::MEMBER_PAUSED,
            '회원 휴회',
            "{$centerUser->name} 회원 휴회 {$this->started_on} ~ {$this->ended_on}" . ($lessons->count() > 0 ? ", 수업 {$lessons->count()}건 취소" : ''),
        );

        return null;
    }

    // 소급 기간에 남은 이용 기록(출석, 회차를 쓴 수업). 있으면 등록을 보류한다
    public static function getUsedRecords(CenterUser $centerUser, string $startedOn, string $endedOn): array
    {
        $range = ["{$startedOn} 00:00:00", "{$endedOn} 23:59:59"];
        $checkIns = CheckIn::query()->where('center_user_id', $centerUser->id)->whereBetween('created_at', $range)->get()
            ->map(fn (CheckIn $checkIn) => ['at' => Carbon::parse($checkIn->created_at)->format('Y-m-d H:i:s'), 'type' => 'CHECK_IN', 'trainer_name' => null]);
        $lessons = Lesson::query()
            ->with('trainer')
            ->whereIn('pt_ticket_id', PtTicket::query()->where('center_user_id', $centerUser->id)->select('id'))
            ->usesTicket()
            ->where('scheduled_started_at', '<', now()->format('Y-m-d H:i:s'))
            ->whereBetween('scheduled_started_at', $range)
            ->get()
            ->map(fn (Lesson $lesson) => ['at' => $lesson->scheduled_started_at, 'type' => 'LESSON', 'trainer_name' => $lesson->trainer->name]);

        return $checkIns->concat($lessons)->sortBy('at')->values()->all();
    }

    public static function getUsedDates(CenterUser $centerUser, string $startedOn, string $endedOn): array
    {
        return collect(self::getUsedRecords($centerUser, $startedOn, $endedOn))
            ->map(fn (array $record) => substr($record['at'], 0, 10))
            ->unique()
            ->values()
            ->all();
    }

    /*
     * 조기 해제. 오늘부터 다시 이용하고 실제 쉰 일수만 만료일에 더한 것으로 되돌린다. 휴회 1회는 쓴 것으로 남고 취소한 예약은 되살리지 않는다.
     * 트랜잭션 안에서 잠근 행에 부른다
     */
    public function release(): ?string
    {
        $today = today()->toDateString();

        if ($this->status !== self::APPROVED || $this->started_on > $today || $this->ended_on < $today) {
            return '지금 휴회 중인 건만 해제할 수 있어요.';
        }

        $centerUser = CenterUser::query()->lockForUpdate()->findOrFail($this->center_user_id);
        $returnedDays = self::getDays($today, $this->ended_on);
        $items = [];

        foreach ($this->items as $item) {
            $isMembership = $item['kind'] === 'membership';
            $endColumn = $isMembership ? 'ended_on' : 'expired_on';
            $ticket = ($isMembership ? Membership::class : PtTicket::class)::query()->lockForUpdate()->find($item['id']);

            if ($ticket) {
                $item['new_ended_on'] = Carbon::parse($ticket->{$endColumn})->subDays($returnedDays)->toDateString();
                $ticket->update([$endColumn => $item['new_ended_on']]);
            }

            $items[] = $item;
        }

        $this->update(['ended_on' => today()->subDay()->toDateString(), 'items' => $items, 'returned_days' => $returnedDays, 'released_at' => now()]);

        $this->notifyMember($centerUser, '휴회를 해제했어요');
        $message = "{$centerUser->name} 회원이 휴회를 해제했어요";
        Notifier::sendToOwner($centerUser->center, NotificationType::OWNER_PAUSE_REQUESTED, '휴회 해제', $message);
        Notifier::send($this->getTrainers($items), NotificationType::PAUSE_RELEASED, '휴회 해제', $message);

        return null;
    }

    // 예정 기간을 다 쓰고 끝난 휴회. 조기 해제는 release 가 알린다
    public function notifyEnded(): void
    {
        $centerUser = CenterUser::query()->find($this->center_user_id);

        if (!$centerUser) {
            return;
        }

        $this->notifyMember($centerUser, '휴회가 끝났어요');
        $message = "{$centerUser->name} 회원의 휴회가 끝났어요";
        Notifier::sendToOwner($centerUser->center, NotificationType::OWNER_PAUSE_REQUESTED, '휴회 종료', $message);
        Notifier::send($this->getTrainers($this->items), NotificationType::PAUSE_RELEASED, '휴회 종료', $message);
    }

    private function notifyMember(CenterUser $centerUser, string $title): void
    {
        if (!$centerUser->user) {
            return;
        }

        $expiries = collect($this->items)->map(fn (array $item) => "{$item['name']} {$item['new_ended_on']}까지")->implode(', ');
        Notifier::send([$centerUser->user], NotificationType::PAUSE_DECIDED, $title, $expiries);
    }

    // PT 이용권 담당 트레이너 (같은 사람은 한 번)
    public function getTrainers(array $items): Collection
    {
        return PtTicket::query()->with('trainer')->whereIn('id', collect($items)->where('kind', 'pt_ticket')->pluck('id'))->get()->pluck('trainer')->filter()->unique('id');
    }

    public function centerUser()
    {
        return $this->belongsTo(CenterUser::class)->withTrashed();
    }

    private static function getKind($ticket): string
    {
        return $ticket instanceof Membership ? 'membership' : 'pt_ticket';
    }

    private static function getEndColumn($ticket): string
    {
        return $ticket instanceof Membership ? 'ended_on' : 'expired_on';
    }
}
