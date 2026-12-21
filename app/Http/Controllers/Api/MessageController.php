<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\MessageRequest;
use App\Http\Resources\MessageResource;
use App\Models\Conversation;

class MessageController extends ApiController
{
    public function index(MessageRequest $request, Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        return MessageResource::collection($conversation->paginateMessages($request->per_page));
    }

    public function store(MessageRequest $request, Conversation $conversation)
    {
        $result = $conversation->sendMessageFrom(auth()->user(), $request->validated());

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(MessageResource::make($result->load('sender')));
    }
}
