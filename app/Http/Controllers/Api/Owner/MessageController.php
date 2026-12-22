<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\MessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;

// 대표 웹 메시지 패널의 메시지 목록과 보내기 (12). 글(빠른 답장 포함)과 첨부 파일을 보낸다
class MessageController extends ApiController
{
    /** 회원앱 메시지 목록과 같다. 보낸 사람("박지훈 대표")을 같이 내려준다. 메시지가 없으면 빈 목록이다
     */
    public function index(MessageRequest $request, Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        return MessageResource::collection($conversation->paginateMessages($request->per_page));
    }

    // 대표와의 대화에는 차단이 없다 (Conversation::sendMessageFrom)
    public function store(MessageRequest $request, Conversation $conversation)
    {
        $result = $conversation->sendMessageFrom(auth()->user(), $request->validated());

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(MessageResource::make($result->load('sender')));
    }
}
