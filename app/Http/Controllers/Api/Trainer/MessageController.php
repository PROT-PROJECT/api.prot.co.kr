<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\MessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;

// 트레이너앱 대화 상세의 메시지 목록과 보내기 (12). 글, 카메라 사진, 첨부 파일을 보낸다
class MessageController extends ApiController
{
    /** 회원앱 메시지 목록과 같다. 수업 안내 카드(LESSON_ENDED, JOURNAL_ARRIVED)는 트레이너앱이 안내 문구로 그린다
     */
    public function index(MessageRequest $request, Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        return MessageResource::collection($conversation->paginateMessages($request->per_page));
    }

    // 나를 차단한 회원에게는 보낼 수 없다 (Conversation::sendMessageFrom)
    public function store(MessageRequest $request, Conversation $conversation)
    {
        $result = $conversation->sendMessageFrom(auth()->user(), $request->validated());

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(MessageResource::make($result->load('sender')));
    }
}
