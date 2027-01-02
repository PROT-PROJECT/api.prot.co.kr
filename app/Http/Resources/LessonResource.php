<?php

namespace App\Http\Resources;

use App\Models\Lesson;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Lesson */
class LessonResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_user_id' => $this->center_user_id,
            'trainer_id' => $this->trainer_id,
            'pt_ticket_id' => $this->pt_ticket_id,
            'round' => $this->round,
            'is_direct' => (int) ($this->pt_booking_id === null),
            'scheduled_started_at' => $this->scheduled_started_at,
            'scheduled_ended_at' => $this->scheduled_ended_at,
            'started_at' => $this->started_at,
            'ended_at' => $this->ended_at,
            // 일시정지한 시각. 멈춘 동안만 채운다 (끝난 수업은 늘 비어 있다, 정해야할것 확정된 것 08-D)
            'paused_at' => $this->paused_at,
            // 응답을 만든 때의 수업 시간(초). 멈춘 시간을 빼고, 시작하지 않았으면 null 이다. 트레이너앱 수업 진행 중은 받은 때부터 1초씩 더한다
            'elapsed_seconds' => $this->getElapsedSeconds(),
            // 지난 수업 기록에서 진행했다고 확인한 시각 (앱에서 시작하지 않은 수업). 비어 있으면 앱에서 시작하고 끝낸 수업이다
            'confirmed_at' => $this->confirmed_at,
            'status' => $this->status,
            // 예약 시간이 끝나도록 시작하지 않은 예정 수업 (0, 1). 트레이너앱 홈 오늘의 일정이 '일지 작성' 으로 표시한다 (03, 08)
            'is_start_missed' => (int) $this->isStartMissed(),
            'is_late_canceled' => $this->is_late_canceled,
            'is_no_show' => (int) $this->is_no_show,
            'member_confirm_status' => $this->member_confirm_status,
            'member_confirm_due_at' => $this->when($this->member_confirm_due_at !== null, $this->member_confirm_due_at),
            'restored_at' => $this->restored_at,
            'restore_reason' => $this->restore_reason,
            'is_restorable' => $this->when($this->relationLoaded('ptTicket'), fn () => (int) ((int) $this->is_late_canceled === 1 && $this->restored_at === null && $this->ptTicket?->isRestorableNow() && !$this->isSettled())),
            'memo' => $this->when($request->is('api/trainer/*'), $this->memo),
            'duration_minutes' => $this->getDurationMinutes(),
            // 회원의 수업 만족도 응답 (LessonSatisfaction). 응답 전이면 null 이다. 회원이 고른 값이라 회원, 관리자 경로 응답에만 넣는다. 트레이너에게는 만족한 회원 수만 보인다
            'satisfaction' => $this->when(!$request->is('api/trainer/*') && !$request->is('api/owner/*'), $this->satisfaction),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'pt_ticket' => PtTicketResource::make($this->whenLoaded('ptTicket')),
            'center' => CenterResource::make($this->whenLoaded('center')),
            // 시작하지 않은 수업은 null 이다 (08)
            'journal' => LessonJournalResource::make($this->whenLoaded('journal')),
        ];
    }
}
