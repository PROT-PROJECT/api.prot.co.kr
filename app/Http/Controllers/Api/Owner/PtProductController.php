<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\PtProductRequest;
use App\Http\Resources\PtProductResource;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\PtProduct;
use App\Models\Trainer;

class PtProductController extends ApiController
{
    const NOT_CENTER_TRAINER_MESSAGE = '이 헬스장 트레이너만 고를 수 있습니다.';

    public function index()
    {
        $center = $this->getCurrentCenterOrFail();

        $products = PtProduct::query()
            ->with('trainer')
            ->where('center_id', $center->id)
            ->ordered()
            ->get();

        return PtProductResource::collection($products);
    }

    public function store(PtProductRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $rejectedMessage = $this->getTrainerRejectedMessage($center, (int) $request->trainer_id);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        $product = PtProduct::query()->create([
            'center_id' => $center->id,
            'trainer_id' => $request->trainer_id,
            'type' => PtProduct::getTypeByPrice((int) $request->price),
            'name' => $request->name,
            'lesson_count' => $request->lesson_count,
            'price' => $request->price,
            'valid_months' => $request->valid_months,
        ]);

        return $this->success(PtProductResource::make($product->refresh()->load('trainer')));
    }

    public function update(PtProductRequest $request, PtProduct $ptProduct)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($ptProduct->center_id !== $center->id) {
            return $this->failed('자기 헬스장 상품만 고칠 수 있습니다.');
        }

        $trainerId = (int) $request->trainer_id;
        $rejectedMessage = $trainerId !== $ptProduct->trainer_id ? $this->getTrainerRejectedMessage($center, $trainerId) : null;

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        $ptProduct->update([
            'trainer_id' => $trainerId,
            'type' => PtProduct::getTypeByPrice((int) $request->price),
            'name' => $request->name,
            'lesson_count' => $request->lesson_count,
            'price' => $request->price,
            'valid_months' => $request->valid_months,
        ]);

        return $this->success(PtProductResource::make($ptProduct->refresh()->load('trainer')));
    }

    private function getTrainerRejectedMessage(Center $center, int $trainerId): ?string
    {
        $trainer = Trainer::query()->find($trainerId);

        if (!$trainer || !CenterTrainer::query()->whereWorking($center->id, $trainerId)->exists()) {
            return self::NOT_CENTER_TRAINER_MESSAGE;
        }

        return $trainer->isSuspended() ? Trainer::SUSPENDED_TRAINER_MESSAGE : null;
    }
}
