<?php

namespace App\Http\Resources;

use App\Models\PtBooking;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PtBookingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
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
            'rescheduled_at' => $this->rescheduled_at,
            'lesson_status' => $this->when($this->relationLoaded('lesson'), fn () => $this->lesson?->status),
            'created_at' => $this->created_at,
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
            ]),
            'round' => $this->when(!$isUserPath && $this->relationLoaded('ptTicket'), fn () => $this->getRound()),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center' => CenterResource::make($this->whenLoaded('center')),
            'center_user' => $this->when(!$isUserPath && $this->relationLoaded('centerUser'), fn () => CenterUserResource::make($this->centerUser)),
        ];
    }
}
