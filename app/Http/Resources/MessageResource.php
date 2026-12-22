<?php

namespace App\Http\Resources;

use App\Enums\MessageType;
use App\Models\Message;
use App\Utils\AuthUtils;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Message */
class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // 보낸 사람의 종류와 id 가 로그인한 계정과 같아야 내 메시지다. 회원, 트레이너, 대표, 관리자는 id 가 겹칠 수 있다
        $isMine = $this->resource->sender()->is(auth()->user());
        // 트레이너 경로에서는 받은 메시지의 보낸 사람 계정을 내려주지 않는다. 트레이너에게는 회원 이름만 준다 (정해야할것 00-19, 11-O)
        $showsSender = $isMine || !$request->is('api/trainer/*');

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            // 보낸 사람 종류 (회원 user, 트레이너 trainer, 대표 owner)와 그 표의 id
            'sender_type' => $this->when($showsSender, $this->sender_type),
            'sender_id' => $this->when($showsSender, $this->sender_id),
            'type' => $this->type,
            'body' => $this->body,
            'lesson_id' => $this->lesson_id,
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
            // 보낸 말풍선과 받은 말풍선을 고른다
            'is_mine' => (int) $isMine,
            // 보낸 사람 (대표 패널 "박지훈 대표"). 메시지 목록에서 load 한다. 회원은 UserResource, 트레이너는 TrainerResource, 대표는 OwnerResource 모양이다 (AuthUtils)
            'sender' => $this->when($showsSender && $this->relationLoaded('sender'), fn () => AuthUtils::makeResource($this->sender)),
            // 사진은 경량본 주소, 첨부 파일은 원본 주소와 파일 이름
            'photo_img' => $this->photoImg()->useMedia(),
            'attachment_file' => $this->attachmentFile()->useMedia(),
            // 수업 안내 카드(수업 종료, 수업일지 도착)의 수업 회차 ("김민수 트레이너 · PT 11회차")
            'lesson_round' => $this->when(
                in_array($this->type, MessageType::getLessonNoticeTypes(), true) && $this->relationLoaded('lesson'),
                fn () => $this->lesson->round,
            ),
        ];
    }
}
