<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\BlockRequest;
use App\Http\Resources\BlockResource;
use App\Models\Block;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\Lesson;
use App\Models\PtBooking;
use App\Models\Trainer;
use Illuminate\Database\UniqueConstraintViolationException;

/*
 * 회원 채팅 설정의 차단 목록, 대화 머리줄의 차단과 차단 해제 (12). 차단은 회원이 트레이너에게만 한다.
 * 차단한 동안 그 트레이너와의 대화에는 두 쪽 모두 보낼 수 없고, 대화는 목록에 남는다 (정해야할것 12-D)
 */
class BlockController extends ApiController
{
    /** 차단한 트레이너 목록. "트레이너 2명" 은 meta.total 이다. 더보기가 없어 프론트는 무한스크롤로 받는다
     */
    public function index(BlockRequest $request)
    {
        $blocks = Block::query()
            ->with('trainer')
            ->where('user_id', auth()->id())
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return BlockResource::collection($blocks);
    }

    public function store(BlockRequest $request)
    {
        $trainer = Trainer::query()->find($request->trainer_id);

        // 지금 볼 수 있다는 것은 지금 센터 명부에 있는 동안이다
        $isViewable = $trainer && $this->findCurrentCenterUser() !== null && $this->canViewTrainer($trainer);

        // 볼 수 없고 이력도 없는 트레이너는 없는 트레이너와 같이 답한다
        if (!$trainer || (!$isViewable && !$this->hasHistoryWith($trainer))) {
            return $this->failed('트레이너만 차단할 수 있습니다.');
        }

        if (Block::query()->where('user_id', auth()->id())->where('trainer_id', $trainer->id)->exists()) {
            return $this->failed(Block::ALREADY_BLOCKED_MESSAGE);
        }

        // 위 확인 뒤 같은 차단이 동시에 들어오면 unique (user_id, trainer_id) 가 하나만 남긴다
        try {
            $block = Block::query()->create(['user_id' => auth()->id(), 'trainer_id' => $trainer->id]);
        } catch (UniqueConstraintViolationException) {
            return $this->failed(Block::ALREADY_BLOCKED_MESSAGE);
        }

        return $this->success(BlockResource::make($block->load('trainer')));
    }

    // 지난 센터와 지운 명부 행까지 대화, 수업, 예약 신청이 있었는지 본다
    private function hasHistoryWith(Trainer $trainer): bool
    {
        $centerUserIds = CenterUser::withTrashed()
            ->where(fn ($query) => $query->where('user_id', auth()->id())->orWhere('withdrawn_user_id', auth()->id()))
            ->select('id');

        return collect([Conversation::class, Lesson::class, PtBooking::class])
            ->contains(fn (string $model) => $model::query()->where('trainer_id', $trainer->id)->whereIn('center_user_id', $centerUserIds)->exists());
    }

    // 차단 해제. 켜고 끄는 사용자별 상태라 행을 지운다
    public function destroy(Block $block)
    {
        if ($block->user_id !== auth()->id()) {
            return $this->failed('내 차단 목록이 아닙니다.');
        }

        $block->delete();

        return $this->success();
    }
}
