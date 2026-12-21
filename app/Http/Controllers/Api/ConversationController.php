<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConversationType;
use App\Http\Requests\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\CenterTrainer;
use App\Models\Conversation;
use App\Models\Trainer;

class ConversationController extends ApiController
{
    public function index(ConversationRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $conversations = Conversation::query()
            ->with(['centerUser', 'trainer', 'owner', 'latestMessage'])
            ->whereListedForUser($centerUser)
            ->withUnreadCount(auth()->user())
            ->withBlockId(auth()->id())
            ->havingMessagesLatestFirst()
            ->paginate($request->per_page ?? 10);

        return ConversationResource::collection($conversations);
    }

    public function unreadCount()
    {
        $centerUser = $this->findCurrentCenterUser();

        if ($centerUser === null) {
            return $this->success(['unread_conversation_count' => 0]);
        }

        return $this->success([
            'unread_conversation_count' => Conversation::query()
                ->whereListedForUser($centerUser)
                ->whereHasUnreadFor(auth()->user())
                ->count(),
        ]);
    }

    public function store(ConversationRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $trainer = Trainer::query()->find($request->trainer_id);

        if (!$trainer || !CenterTrainer::isBookable($centerUser->center_id, $trainer)) {
            return $this->failed(Conversation::NOT_CENTER_TRAINER_MESSAGE);
        }

        $conversation = Conversation::open($centerUser->center, ConversationType::USER_TRAINER, $centerUser, $trainer);

        return $this->success(ConversationResource::make($this->findWithHeader($conversation->id)));
    }

    public function show(Conversation $conversation)
    {
        $this->checkParticipantOrFail($conversation);

        return $this->success(ConversationResource::make($this->findWithHeader($conversation->id)));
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

    private function findWithHeader(int $conversationId): Conversation
    {
        return Conversation::query()
            ->with(['centerUser', 'trainer', 'owner'])
            ->withBlockId(auth()->id())
            ->findOrFail($conversationId);
    }
}
