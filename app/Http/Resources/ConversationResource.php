<?php

namespace App\Http\Resources;

use App\Enums\ConversationType;
use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Conversation */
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
            // 관리자 목록, 상세
            'center' => CenterResource::make($this->whenLoaded('center')),
            // 회원 이름 (트레이너 대화 머리줄 "이지훈"). 트레이너 경로에서는 id, name 만 간다. 대표 열기에서는 지금 PT 이용권과 그 트레이너를 같이 싣는다
            'center_user' => CenterUserResource::make($this->whenLoaded('centerUser')),
            // 회원 대화 목록 "김민수 트레이너", 대표 패널 제목
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            // 대표와의 대화에서만 넣는다 (회원, 트레이너 목록의 대표 이름)
            'owner' => $this->when($hasOwner && $this->relationLoaded('owner'), fn () => OwnerResource::make($this->owner)),
            'latest_message' => MessageResource::make($this->whenLoaded('latestMessage')),
            // 로그인한 사람 기준 읽지 않은 수. 0 이면 프론트가 뱃지를 그리지 않는다
            'unread_count' => $this->whenHas('unread_count'),
            // 회원과 트레이너 대화에만 넣는다. 로그인한 쪽이 한 차단 행 id 로 대화 머리줄의 차단과 차단 해제를 고른다
            // 회원 API 는 회원이 트레이너를 차단한 Block, 트레이너 대화 상세는 트레이너가 회원을 차단한 TrainerBlock 이다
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
