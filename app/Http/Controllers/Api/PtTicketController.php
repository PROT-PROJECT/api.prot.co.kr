<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonStatus;
use App\Http\Resources\PtTicketResource;
use App\Models\PtTicket;

// 회원권 정보 (잔여 PT 카드)
class PtTicketController extends ApiController
{
    /** 지금 센터 명부 행의 지금 PT 이용권 하나 (먼저 끝나는 것). 없으면 null
     */
    public function current()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $today = today()->toDateString();
        // 남은 횟수를 모두 예약해 둔 이용권도 '예약 가능 0회'로 보여야 해서 예정 수업이 있으면 남긴다
        $ptTicket = PtTicket::query()
            ->where('center_user_id', $centerUser->id)
            ->whereNull('refunded_at')
            ->where('started_on', '<=', $today)
            ->where('expired_on', '>=', $today)
            ->where(fn ($query) => $query
                ->where(fn ($remainingQuery) => $remainingQuery->hasRemaining())
                ->orWhereHas('lessons', fn ($lessonQuery) => $lessonQuery->whereIn('status', [LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS])))
            ->withUsedCount()
            ->orderBy('expired_on')
            ->orderBy('id')
            ->first();

        return $this->success($ptTicket === null ? null : [
            ...PtTicketResource::make($ptTicket)->resolve(),
            'bookable_count' => max(0, $ptTicket->getBookableCount()),
        ]);
    }
}
