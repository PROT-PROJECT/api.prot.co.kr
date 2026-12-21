<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\ConversationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\CenterUser;
use App\Models\Conversation;

class ConversationController extends ApiController
{
    public function index(ConversationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $conversations = Conversation::query()
            ->with(['centerUser', 'owner', 'latestMessage'])
            ->whereListedForTrainer(auth()->user(), $center->id)
            ->withUnreadCount(auth()->user())
            ->havingMessagesLatestFirst()
            ->paginate($request->per_page ?? 10);

        return ConversationResource::collection($conversations);
    }

    public function store(ConversationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();
        $centerUser = CenterUser::query()->where('center_id', $center->id)->find($request->center_user_id);

        if (!$centerUser) {
            return $this->failed(Conversation::NOT_CENTER_USER_MESSAGE);
        }

        if ($centerUser->user_id === null) {
            return $this->failed(Conversation::UNLINKED_USER_MESSAGE);
        }

        $conversation = Conversation::open($center, ConversationType::USER_TRAINER, $centerUser, auth()->user());

        return $this->success(ConversationResource::make($conversation->load('centerUser')));
    }

    public function show(Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        $conversation = Conversation::query()
            ->with(['centerUser', 'owner'])
            ->withTrainerBlockId(auth()->id())
            ->findOrFail($conversation->id);

        return $this->success(ConversationResource::make($conversation));
    }

    public function read(Conversation $conversation)
    {
        $failedMessage = $conversation->readBy(auth()->user());

        return $failedMessage === null ? $this->success() : $this->failed($failedMessage);
    }

    public function report(ConversationRequest $request, Conversation $conversation)
    {
        $failedMessage = $conversation->reportBy(auth()->user(), $request->reason);

        return $failedMessage === null ? $this->success() : $this->failed($failedMessage);
    }
}
