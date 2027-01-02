<?php

namespace App\Http\Resources;

use App\Enums\ConversationType;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $hasOwner = in_array($this->type, ConversationType::forOwner(), true);

        return [
            'id' => $this->id,
            'type' => $this->type,
            'center_id' => $this->center_id,
            'center_user_id' => $this->center_user_id,
            'trainer_id' => $this->trainer_id,
            'created_at' => $this->created_at,
            'center' => CenterResource::make($this->whenLoaded('center')),
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'owner' => $this->when($hasOwner && $this->relationLoaded('owner'), fn () => OwnerResource::make($this->owner)),
            'latest_message' => MessageResource::make($this->whenLoaded('latestMessage')),
            'unread_count' => $this->whenHas('unread_count'),
            'block_id' => $this->when(
                $this->type === ConversationType::USER_TRAINER && array_key_exists('block_id', $this->resource->getAttributes()),
                fn () => $this->block_id,
            ),
            'is_trainer_resigned' => $this->whenHas('is_trainer_resigned'),
            'is_unassigned' => $this->whenHas('is_unassigned'),
            'report_count' => $this->whenCounted('reports'),
            'pending_report_count' => $this->whenHas('pending_reports_count'),
            'is_urgent' => $this->whenHas('is_urgent', fn ($value) => (bool) $value),
            'reports' => ConversationReportResource::collection($this->whenLoaded('reports')),
            'message_count' => $this->whenCounted('messages'),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
            'assigned_admin' => AdminResource::make($this->whenLoaded('assignedAdmin')),
            'can_view_original' => $this->when($request->is('api/admin/*'), fn () => (int) $this->resource->canViewOriginalBy(auth()->user())),
        ];
    }
}
