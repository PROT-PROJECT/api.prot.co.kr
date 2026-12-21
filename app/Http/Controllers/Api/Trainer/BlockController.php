<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\ConversationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\BlockRequest;
use App\Http\Resources\TrainerBlockResource;
use App\Models\Conversation;
use App\Models\TrainerBlock;
use Illuminate\Database\UniqueConstraintViolationException;

class BlockController extends ApiController
{
    const NOT_CONVERSATION_USER_MESSAGE = '대화한 회원만 차단할 수 있습니다.';

    public function store(BlockRequest $request)
    {
        $conversation = Conversation::query()
            ->with('centerUser')
            ->where('type', ConversationType::USER_TRAINER)
            ->where('trainer_id', auth()->id())
            ->where('center_user_id', $request->center_user_id)
            ->first();

        if (!$conversation) {
            return $this->failed(self::NOT_CONVERSATION_USER_MESSAGE);
        }

        $userId = $conversation->centerUser->user_id;

        if ($userId === null) {
            return $this->failed(Conversation::UNLINKED_USER_MESSAGE);
        }

        if (TrainerBlock::query()->where('trainer_id', auth()->id())->where('user_id', $userId)->exists()) {
            return $this->failed(TrainerBlock::ALREADY_BLOCKED_MESSAGE);
        }

        try {
            $block = TrainerBlock::query()->create(['trainer_id' => auth()->id(), 'user_id' => $userId]);
        } catch (UniqueConstraintViolationException) {
            return $this->failed(TrainerBlock::ALREADY_BLOCKED_MESSAGE);
        }

        return $this->success(TrainerBlockResource::make($block));
    }

    public function destroy(TrainerBlock $trainerBlock)
    {
        if ($trainerBlock->trainer_id !== auth()->id()) {
            return $this->failed('내 차단 목록이 아닙니다.');
        }

        $trainerBlock->delete();

        return $this->success();
    }
}
