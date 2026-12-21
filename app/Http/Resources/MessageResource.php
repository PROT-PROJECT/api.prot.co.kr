<?php

namespace App\Http\Resources;

use App\Enums\MessageType;
use App\Models\Message;
use App\Utils\AuthUtils;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isMine = $this->resource->sender()->is(auth()->user());
        $showsSender = $isMine || !$request->is('api/trainer/*');

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender_type' => $this->when($showsSender, $this->sender_type),
            'sender_id' => $this->when($showsSender, $this->sender_id),
            'type' => $this->type,
            'body' => $this->body,
            'lesson_id' => $this->lesson_id,
            'read_at' => $this->read_at,
            'created_at' => $this->created_at,
            'is_mine' => (int) $isMine,
            'sender' => $this->when($showsSender && $this->relationLoaded('sender'), fn () => AuthUtils::makeResource($this->sender)),
            'photo_img' => $this->photoImg()->useMedia(),
            'attachment_file' => $this->attachmentFile()->useMedia(),
            'lesson_round' => $this->when(
                in_array($this->type, MessageType::getLessonNoticeTypes(), true) && $this->relationLoaded('lesson'),
                fn () => $this->lesson->round,
            ),
        ];
    }
}
