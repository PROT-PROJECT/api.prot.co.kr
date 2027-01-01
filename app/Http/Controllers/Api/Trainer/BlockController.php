<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\CenterTrainerStatus;
use App\Enums\ConversationType;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\BlockRequest;
use App\Http\Resources\TrainerBlockResource;
use App\Models\CenterTrainer;
use App\Models\Conversation;
use App\Models\TrainerBlock;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * 트레이너앱 대화 머리줄의 회원 차단과 차단 해제 (사용자 지시 12-02 Apple 1.2 심사 대응). 회원이 트레이너를 차단하는 BlockController 와 같은 흐름이다.
 * 차단한 동안 그 회원과의 대화에는 두 쪽 모두 보낼 수 없고, 대화는 목록에 남고 후기 요청은 들어간다 (정해야할것 12-D).
 * 해제는 대화 머리줄의 [해제] 와 계정 관리의 차단 목록에서 한다
 */
class BlockController extends ApiController
{
    const NOT_CONVERSATION_USER_MESSAGE = '대화한 회원만 차단할 수 있습니다.';

    // 차단 목록. 이름은 근무하는 지점 대화의 명부 이름이고, 그런 대화가 없으면 회원 계정 이름이다
    public function index()
    {
        $conversations = Conversation::query()
            ->with('centerUser')
            ->where('type', ConversationType::USER_TRAINER)
            ->where('trainer_id', auth()->id())
            ->whereIn('center_id', CenterTrainer::query()->where('trainer_id', auth()->id())->where('status', '!=', CenterTrainerStatus::RESIGNED)->select('center_id'))
            ->orderBy('id')
            ->get()
            ->keyBy(fn (Conversation $conversation) => $conversation->centerUser->user_id);

        return $this->success(TrainerBlock::query()
            ->with('user')
            ->where('trainer_id', auth()->id())
            ->orderByDesc('id')
            ->get()
            ->map(fn (TrainerBlock $block) => [
                'id' => $block->id,
                'name' => $conversations->get($block->user_id)?->centerUser->name ?? $block->user->name,
                'created_at' => $block->created_at,
            ]));
    }

    /** 회원 차단. 나와 대화가 있는 명부 행만 받는다 (대화가 없는 명부 행은 있는지도 알려주지 않는다).
     * 예전 센터 대화의 회원도 그 대화에 보낼 수 있어서 지운 명부 행의 회원도 차단한다. 차단은 그 명부 행의 회원 계정으로 남긴다
     */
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

        // 위 확인 뒤 같은 차단이 동시에 들어오면 unique (trainer_id, user_id) 가 하나만 남긴다
        try {
            $block = TrainerBlock::query()->create(['trainer_id' => auth()->id(), 'user_id' => $userId]);
        } catch (UniqueConstraintViolationException) {
            return $this->failed(TrainerBlock::ALREADY_BLOCKED_MESSAGE);
        }

        return $this->success(TrainerBlockResource::make($block));
    }

    // 차단 해제. 켜고 끄는 사용자별 상태라 행을 지운다
    public function destroy(TrainerBlock $trainerBlock)
    {
        if ($trainerBlock->trainer_id !== auth()->id()) {
            return $this->failed('내 차단 목록이 아닙니다.');
        }

        $trainerBlock->delete();

        return $this->success();
    }
}
