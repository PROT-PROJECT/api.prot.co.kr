<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\PauseRuleRequest;
use App\Http\Requests\Owner\PtProductRequest;
use App\Http\Resources\PtProductResource;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\PtProduct;
use App\Models\Trainer;

/*
 * 대표 설정 헬스장 상품의 등록된 PT 상품 카드와 PT 상품 추가, 수정 모달.
 * 모달에 보조문구, 1회당 시간, 노출, 삭제가 없어 대표는 그 값을 바꾸지 않고 지우지 않는다 (트레이너가 한다)
 */
class PtProductController extends ApiController
{
    const NOT_CENTER_TRAINER_MESSAGE = '이 헬스장 트레이너만 고를 수 있습니다.';

    /** 지금 센터 상품 전체 (트레이너 구분 없이, 숨긴 상품 포함). 카드에 페이지가 없어 모두 내려준다
     */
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

    /** 담당 트레이너를 골라 상품 추가. 1회당 시간은 컬럼 기본값(60분), 보조문구는 비운다
     */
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

    // 트레이너가 만든 상품의 보조문구, 1회당 시간, 노출은 그대로 둔다
    public function update(PtProductRequest $request, PtProduct $ptProduct)
    {
        $center = $this->getCurrentCenterOrFail();

        if ($ptProduct->center_id !== $center->id) {
            return $this->failed('자기 헬스장 상품만 고칠 수 있습니다.');
        }

        // 담당 트레이너를 바꿀 때만 확인한다. 지금 담당이 퇴사했어도 다른 칸은 고칠 수 있다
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

    // 담당 트레이너로 고를 수 없는 이유. 이 센터에서 퇴사하지 않았고 탈퇴하거나 이용이 정지되지 않은 트레이너여야 한다. 휴직 중인 트레이너도 고를 수 있다 (트레이너 API 도 휴직이면 쓸 수 있다)
    public function pauseRule(PauseRuleRequest $request, PtProduct $ptProduct)
    {
        if ($ptProduct->center_id !== $this->getCurrentCenterOrFail()->id) {
            return $this->failed('자기 헬스장 상품만 고칠 수 있습니다.');
        }

        $ptProduct->update(['pause_rule' => $request->toPauseRule()]);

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
