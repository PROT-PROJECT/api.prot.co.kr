<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\ConversationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\ConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Conversation;
use App\Models\Trainer;

class ConversationController extends ApiController
{
    public function store(ConversationRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($request->filled('center_user_id')) {
            $centerUser = CenterUser::query()->where('center_id', $center->id)->find($request->center_user_id);

            if (!$centerUser) {
                return $this->failed(Conversation::NOT_CENTER_USER_MESSAGE);
            }

            if ($centerUser->user_id === null) {
                return $this->failed(Conversation::UNLINKED_USER_MESSAGE);
            }

            $conversation = Conversation::open($center, ConversationType::OWNER_USER, $centerUser, null);

            return $this->success(ConversationResource::make($conversation->load([
                'centerUser.currentPtTicket' => fn ($ptTicketQuery) => $ptTicketQuery->withUsedCount(),
                'centerUser.currentPtTicket.trainer',
                'centerUser.user',
            ])));
        }

        $trainer = Trainer::withTrashed()->find($request->trainer_id);
        $isCenterTrainer = $trainer && CenterTrainer::query()
            ->where('center_id', $center->id)
            ->where('trainer_id', $trainer->id)
            ->exists();

        if (!$isCenterTrainer) {
            return $this->failed(Conversation::NOT_CENTER_TRAINER_MESSAGE);
        }

        $conversation = Conversation::open($center, ConversationType::OWNER_TRAINER, null, $trainer);

        return $this->success(ConversationResource::make($conversation->load('trainer')));
    }
}
