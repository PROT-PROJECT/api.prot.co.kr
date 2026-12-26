<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\NotificationType;
use App\Enums\PtCancelPolicy;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\BookingCancelPolicyRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\CenterUser;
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

        if ($isChanged) {
            $this->notifyTicketHolders($center, $effectiveOn);
        }

        // 수업 확인 기한은 이용권에 담지 않아 다음에 요청하는 수업부터 적용하고 알리지 않는다
        if ($request->filled('lesson_confirm_hours')) {
            $center->update(['lesson_confirm_hours' => $request->integer('lesson_confirm_hours')]);
        }

        return $this->success(CenterResource::make($center));
    }

    private function notifyTicketHolders(Center $center, string $effectiveOn): void
    {
        $accounts = CenterUser::query()
            ->with('user')
            ->where('center_id', $center->id)
            ->whereHas('ptTickets', fn ($query) => $query->alive())
            ->get()
            ->pluck('user');
        $startLabel = $effectiveOn > today()->toDateString() ? Carbon::parse($effectiveOn)->format('Y.m.d') . '부터' : '지금부터';

        Notifier::send($accounts, NotificationType::PT_CANCEL_RULE_CHANGED, "{$center->name} PT 예약 취소 규정 변경", "{$startLabel} 결제하는 PT 이용권에 적용돼요. 가지고 있는 이용권은 그대로예요.", $center);
    }
}
