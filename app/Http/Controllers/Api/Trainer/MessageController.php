<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\MessageRequest;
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
