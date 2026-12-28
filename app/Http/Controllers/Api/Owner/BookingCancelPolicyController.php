<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NotificationType;
use App\Enums\PtCancelPolicy;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\BookingCancelPolicyRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\PtTicket;
use App\Services\Notifier;
use Carbon\Carbon;

class BookingCancelPolicyController extends ApiController
{
    /** 시행일(effective_on, 없으면 오늘)부터 새로 결제하는 이용권에 적용한다. 바뀌면 PT 이용권을 가진 회원에게 알린다
     */
    public function update(BookingCancelPolicyRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $isHoursBefore = $request->booking_cancel_policy === PtCancelPolicy::HOURS_BEFORE;
        $current = $center->getCancelRule();
        $rule = [
            'booking_cancel_policy' => $request->booking_cancel_policy,
            'booking_cancel_hours' => $isHoursBefore ? $request->integer('booking_cancel_hours') : null,
            'is_booking_restorable' => (int) $request->boolean('is_booking_restorable', (bool) $current['is_booking_restorable']),
        ];
        $effectiveOn = $request->effective_on ?? today()->toDateString();
        $previous = $center->getPendingCancelRule() ?? $current + ['effective_on' => today()->toDateString()];
        $isChanged = $previous != $rule + ['effective_on' => $effectiveOn];

        // 시행일이 지난 예정 규정은 $current 에 들어 있어 칸에 옮기고 지운다
        $center->update($effectiveOn > today()->toDateString()
            ? [...$current, 'scheduled_cancel_rule' => $rule + ['effective_on' => $effectiveOn]]
            : [...$rule, 'scheduled_cancel_rule' => null]);

        // 동의를 묻지 않는 저장도 규정을 되돌렸으면 앞 요청은 지운다
        $askedUserIds = $this->applyToTicketHolders($center, $rule, $effectiveOn, $request->boolean('asks_existing') ? $request->change_reason : null);

        // 동의를 요청받은 회원에게는 '그대로예요' 알림을 보내지 않는다
        if ($isChanged) {
            $this->notifyTicketHolders($center, $effectiveOn, $askedUserIds);
        }

        // 수업 확인 기한은 이용권에 담지 않아 다음에 요청하는 수업부터 적용하고 알리지 않는다
        if ($request->filled('lesson_confirm_hours')) {
            $center->update(['lesson_confirm_hours' => $request->integer('lesson_confirm_hours')]);
        }

        return $this->success(CenterResource::make($center));
    }

    /* 살아 있는 이용권의 동의 요청을 새 규정에 맞춘다. 이미 동의해 적용 중인 규정은 이용권 칸으로 옮긴다.
     * 새 규정이 이용권 규정과 같으면 앞 요청을 지우고, 다르고 $reason 이 있으면 요청한다 (같은 조건의 요청은 답을 남겨 둔다). 요청한 회원 id 를 돌려준다
     */
    private function applyToTicketHolders(Center $center, array $rule, string $effectiveOn, ?string $reason): array
    {
        $tickets = PtTicket::query()->with('centerUser.user')->where('center_id', $center->id)->whereNotNull('cancel_policy')->alive()->get();
        $accounts = collect();

        foreach ($tickets as $ticket) {
            $applied = $ticket->getAppliedCancelChange();
            if ($applied !== null) {
                $ticket->fill(['cancel_policy' => $applied['cancel_policy'], 'cancel_hours' => $applied['cancel_hours'], 'is_restorable' => $applied['is_restorable'], 'cancel_change' => null]);
            }

            $isSame = $ticket->cancel_policy === $rule['booking_cancel_policy'] && $ticket->cancel_hours === $rule['booking_cancel_hours']
                && (int) $ticket->is_restorable === $rule['is_booking_restorable'];
            $terms = [
                'cancel_policy' => $rule['booking_cancel_policy'],
                'cancel_hours' => $rule['booking_cancel_hours'],
                'is_restorable' => $rule['is_booking_restorable'],
            ];
            $isAsked = $ticket->cancel_change !== null && array_intersect_key($ticket->cancel_change, $terms) == $terms;

            if ($isSame) {
                $ticket->cancel_change = null;
            } elseif ($reason !== null && !$isAsked && $ticket->centerUser->user) {
                $ticket->cancel_change = [
                    ...$terms,
                    'effective_on' => $effectiveOn,
                    'reason' => $reason,
                    'requested_at' => now()->format('Y-m-d H:i:s'),
                ];
                $accounts->push($ticket->centerUser->user);
            }
            $ticket->save();
        }

        Notifier::send($accounts->unique('id'), NotificationType::PT_CANCEL_RULE_CHANGED, "{$center->name} 취소 규정 변경 동의 요청", '가지고 있는 이용권에 새 규정을 적용할지 선택해 주세요. 선택하지 않으면 기존 규정이 유지돼요.', $center);

        return $accounts->pluck('id')->all();
    }

    private function notifyTicketHolders(Center $center, string $effectiveOn, array $exceptUserIds): void
    {
        $accounts = CenterUser::query()
            ->with('user')
            ->where('center_id', $center->id)
            ->whereHas('ptTickets', fn ($query) => $query->alive())
            ->get()
            ->pluck('user')
            ->reject(fn ($user) => in_array($user?->id, $exceptUserIds));
        $startLabel = $effectiveOn > today()->toDateString() ? Carbon::parse($effectiveOn)->format('Y.m.d') . '부터' : '지금부터';

        Notifier::send($accounts, NotificationType::PT_CANCEL_RULE_CHANGED, "{$center->name} PT 예약 취소 규정 변경", "{$startLabel} 결제하는 PT 이용권에 적용돼요. 가지고 있는 이용권은 그대로예요.", $center);
    }
}
