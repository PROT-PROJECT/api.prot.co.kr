<?php

namespace App\Http\Resources;

use App\Models\Lesson;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'scheduled_started_at' => $this->scheduled_started_at,
            'scheduled_ended_at' => $this->scheduled_ended_at,
            'started_at' => $this->started_at,
            'ended_at' => $this->ended_at,
            'paused_at' => $this->paused_at,
            'elapsed_seconds' => $this->getElapsedSeconds(),
            'confirmed_at' => $this->confirmed_at,
            'status' => $this->status,
            'is_start_missed' => (int) $this->isStartMissed(),
            'is_late_canceled' => $this->is_late_canceled,
            'is_no_show' => (int) $this->is_no_show,
            'member_confirm_status' => $this->member_confirm_status,
            'member_confirm_due_at' => $this->when(
                $this->member_confirm_requested_at !== null && $this->relationLoaded('center'),
                fn () => Carbon::parse($this->member_confirm_requested_at)->addHours($this->center->lesson_confirm_hours)->format('Y-m-d H:i:s'),
            ),
            'restored_at' => $this->restored_at,
            'restore_reason' => $this->restore_reason,
            'is_restorable' => $this->when($this->relationLoaded('ptTicket'), fn () => (int) ((int) $this->is_late_canceled === 1 && $this->restored_at === null && (bool) $this->ptTicket?->is_restorable)),
            'memo' => $this->when($request->is('api/trainer/*'), $this->memo),
            'duration_minutes' => $this->getDurationMinutes(),
            'satisfaction' => $this->when(!$request->is('api/trainer/*') && !$request->is('api/owner/*'), $this->satisfaction),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'pt_ticket' => PtTicketResource::make($this->whenLoaded('ptTicket')),
            'center' => CenterResource::make($this->whenLoaded('center')),
            'journal' => LessonJournalResource::make($this->whenLoaded('journal')),
        ];
    }
}
