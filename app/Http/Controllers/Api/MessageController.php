<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;

// 회원앱 대화의 메시지 목록과 보내기 (12). 글과 사진을 보낸다
class MessageController extends ApiController
{
    /** 최신순 페이지. 위로 올리면 다음 페이지(이전 메시지)를 받고, 프론트는 채팅이라 페이지를 펼친 뒤 순서를 뒤집어 그린다
     */
    public function index(MessageRequest $request, Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        return MessageResource::collection($conversation->paginateMessages($request->per_page));
    }

    // 차단한 트레이너에게는 보낼 수 없다 (Conversation::sendMessageFrom)
    public function store(MessageRequest $request, Conversation $conversation)
    {
        $result = $conversation->sendMessageFrom(auth()->user(), $request->validated());

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(MessageResource::make($result->load('sender')));
    }
}
