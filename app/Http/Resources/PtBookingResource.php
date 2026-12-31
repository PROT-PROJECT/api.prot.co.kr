<?php

namespace App\Http\Resources;

use Carbon\Carbon;
use App\Models\PtBooking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PtBooking */
class PtBookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 회원 경로(신청내역, 신청 한 건, 신청, 예약 변경, 취소)
        $isUserPath = $request->is('api/pt-bookings*');

        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'center_user_id' => $this->center_user_id,
            'trainer_id' => $this->trainer_id,
            'pt_product_id' => $this->pt_product_id,
            'pt_ticket_id' => $this->pt_ticket_id,
            'product_name' => $this->product_name,
            'lesson_minutes' => $this->lesson_minutes,
            'scheduled_started_at' => $this->scheduled_started_at,
            'scheduled_ended_at' => $this->scheduled_ended_at,
            'purposes' => $this->purposes,
            'description' => $this->description,
            'status' => $this->status,
            'responded_at' => $this->responded_at,
            'canceled_at' => $this->canceled_at,
            // 승인 마감까지 답이 없어 자동으로 끝난 신청. 상태는 반려와 같다
            'is_expired' => (int) ($this->expired_at !== null),
            // 회원이 예약 시간을 바꾼 시각. 값이 있으면 더 바꿀 수 없다 (한 번만)
            'rescheduled_at' => $this->rescheduled_at,
            // 승인으로 생긴 수업의 상태 (LessonStatus). 수업을 읽어 둔 응답에만 넣고, 승인 전이나 반려된 신청은 수업이 없어 null 이다.
            // 승인된 신청도 대표 환불, 관리자 처리로 수업이 취소되거나 수업이 끝날 수 있어 예약 상세, 수업 예약 승인 화면이 이 값으로 상태를 그린다
            'lesson_status' => $this->when($this->relationLoaded('lesson'), fn () => $this->lesson?->status),
            'created_at' => $this->created_at,
            /*
             * 회원 신청내역 카드 버튼 (07 예약 변경, 취소). 가부는 서버가 정하고 프론트는 0, 1 로 그린다. 회원 경로 응답에만 넣는다.
             *   is_reschedulable: 지금 시간을 바꿀 수 있다 (예약 변경 API 와 같은 판정. 신청 24시간 안, 한 번, 시작 전 대기 또는 예정 수업, 승인된 신청은 수업 시작 24시간 전까지,
             *     지우지 않은 명부 행, 환불하거나 지우지 않은 이용권, 그 센터에 활동중인 트레이너. 고른 새 시각의 빈 시간은 변경 API 가 본다)
             *   is_cancelable: 지금 취소할 수 있다 (대기 신청, 또는 승인됐고 수업이 시작 전)
             *   is_cancel_penalized: 지금 취소하면 불이익(늦은 취소)이다. 승인된 신청을 수업 시작 24시간 안에 취소하면 그 수업을 쓴 것으로 센다 (정해야할것 07-17)
             *   trainer_allows_reschedule, trainer_allows_cancel: 트레이너의 예약 변경·취소 설정이 이 신청의 시간 변경, 취소를 막지 않는다 (예약 관리 화면의 예약 변경·취소 안내).
             *     대기 신청과 휴직, 퇴사, 탈퇴한 트레이너의 취소는 설정이 막지 않아 1 이다 (PtBooking::isRescheduleBlockedByTrainer, isCancelBlockedByTrainer)
             *   is_start_passed: 예약 시각 정각부터 지난 신청이다. 트레이너가 응답하지 않은 채 지난 대기 신청은 수락할 수 없어 예약 상세, 신청내역이 '예약 시간이 지났어요', '미승인' 으로 그린다
             *     (트레이너 신청 한 건의 같은 값과 같은 기준이다. 회원은 그 신청을 취소할 수 있다)
             * 승인된 신청의 수업과 명부 행, 이용권, 트레이너 소속을 읽는다 (신청내역은 같이 읽어 둔다)
             */
            $this->mergeWhen($isUserPath, fn () => [
                'is_reschedulable' => (int) ($this->getRescheduleRejectedMessage() === null),
                'is_cancelable' => (int) ($this->getCancelRejectedMessage() === null),
                'is_cancel_penalized' => (int) $this->isCancelPenalized(),
                'cancel_policy' => $this->cancel_policy,
                'cancel_hours' => $this->cancel_hours,
                'cancel_deadline_at' => $this->getCancelDeadline()?->format('Y-m-d H:i:s'),
                'is_cancel_deadline_passed' => (int) $this->isCancelDeadlinePassed(),
                'trainer_allows_reschedule' => (int) !$this->isRescheduleBlockedByTrainer(),
                'is_start_passed' => (int) $this->hasScheduledStartPassed(),
                'approval_deadline_at' => Carbon::parse($this->scheduled_started_at)->subMinutes(PtBooking::APPROVAL_DEADLINE_MINUTES)->format('Y-m-d H:i:s'),
                // 신청 때 앱에서 한 결제의 상태 (환불 안내). 결제 없는 신청은 null
                'payment' => $this->payment === null ? null : [
                    'status' => $this->payment->status,
                    'amount' => (int) $this->payment->amount,
                    'refund_amount' => $this->payment->refund_amount === null ? null : (int) $this->payment->refund_amount,
                ],
            ]),
            /*
             * 아래 회차, 회원은 트레이너 목록과 관리자 응답에 넣는다. 회원 경로는 카드와 예약 변경 화면이 트레이너만 써서, 위 판정이 이용권, 명부 행을 읽어도 넣지 않는다.
             * 장소(center)는 읽어 둔 응답에 넣는다. 회원 경로는 신청 한 건(예약 상세, 예약 관리, 예약 취소 화면의 장소)이 늘 읽는다.
             * 회차(요청 상세 "11번째")는 이용권(used_count)을 실은 트레이너 목록에서만 넣는다
             */
            'round' => $this->when(!$isUserPath && $this->relationLoaded('ptTicket'), fn () => $this->getRound()),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center' => CenterResource::make($this->whenLoaded('center')),
            'center_user' => $this->when(!$isUserPath && $this->relationLoaded('centerUser'), fn () => CenterUserResource::make($this->centerUser)),
        ];
    }
}
