<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\BlockRequest;
use App\Http\Resources\BlockResource;
use App\Models\Block;
use App\Models\Trainer;
use Illuminate\Database\UniqueConstraintViolationException;

class BlockController extends ApiController
{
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

        if (!$trainer) {
            return $this->failed('트레이너만 차단할 수 있습니다.');
        }

        if (Block::query()->where('user_id', auth()->id())->where('trainer_id', $trainer->id)->exists()) {
            return $this->failed(Block::ALREADY_BLOCKED_MESSAGE);
        }

        try {
            $block = Block::query()->create(['user_id' => auth()->id(), 'trainer_id' => $trainer->id]);
        } catch (UniqueConstraintViolationException) {
            return $this->failed(Block::ALREADY_BLOCKED_MESSAGE);
        }

        return $this->success(BlockResource::make($block->load('trainer')));
    }

    public function destroy(Block $block)
    {
        if ($block->user_id !== auth()->id()) {
            return $this->failed('내 차단 목록이 아닙니다.');
        }

        $block->delete();

        return $this->success();
    }
}
