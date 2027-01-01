<?php

namespace App\Http\Resources;

use App\Models\ConversationReport;
use Carbon\Carbon;
use App\Models\User;
use App\Traits\MasksMemberInfo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

// 대화 신고 한 건 (관리자 대화 상세)
/** @mixin ConversationReport */
class ConversationReportResource extends JsonResource
{
    use MasksMemberInfo;

    public function toArray(Request $request): array
    {
        $reporter = $this->resource->getReporter();

        return [
            'id' => $this->id,
            'reason' => $this->reason,
            // 신고한 사람의 종류 (회원 user, 트레이너 trainer)와 이름
            'reporter_type' => $reporter->getMorphClass(),
            'reporter_name' => $reporter instanceof User ? self::toMemberName($reporter->name, $request) : $reporter->name,
            'handled_at' => $this->handled_at,
            'created_at' => $this->created_at,
            'first_checked_at' => $this->when($request->is('api/admin/*'), $this->first_checked_at),
            // 직접 적은 사유 본문은 중요 원문이라 여기서는 있는지만 알린다. 본문은 승인받은 원문 열람(Spring)에서만 보인다
            'has_detail' => $this->when($request->is('api/admin/*'), $this->detail !== null),
            'range_started_at' => $this->when($request->is('api/admin/*'), $this->range_started_at),
            'range_ended_at' => $this->when($request->is('api/admin/*'), $this->range_ended_at),
            'range_message_count' => $this->when($request->is('api/admin/*'), $this->range_message_count),
            'result_message' => $this->when($request->is('api/admin/*'), $this->result_message),
            'result_notified_at' => $this->when($request->is('api/admin/*'), $this->result_notified_at),
            'appeal_reason' => $this->when($request->is('api/admin/*'), $this->appeal_reason),
            'appealed_at' => $this->when($request->is('api/admin/*'), $this->appealed_at),
            'appeal_result_message' => $this->when($request->is('api/admin/*'), $this->appeal_result_message),
            'first_check_due_at' => $this->when($request->is('api/admin/*'), fn () => ConversationReport::getFirstCheckDueAt(Carbon::parse($this->created_at), $this->reason)->format('Y-m-d H:i:s')),
            'is_urgent' => $this->when($request->is('api/admin/*'), fn () => ConversationReport::isUrgent($this->reason)),
        ];
    }
}
