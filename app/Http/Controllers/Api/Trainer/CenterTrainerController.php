<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\CenterTrainerStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\CenterTrainerRequest;
use App\Http\Resources\CenterTrainerResource;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\DB;

class CenterTrainerController extends ApiController
{
    const NOT_MY_CENTER_MESSAGE = '내 근무 센터만 삭제할 수 있습니다.';

    public function index()
    {
        $centerTrainers = CenterTrainer::query()
            ->with('center.subscription')
            ->where('trainer_id', auth()->id())
            ->where('status', '!=', CenterTrainerStatus::RESIGNED)
            ->whereCenterNotDeleted()
            ->latest()
            ->latest('id')
            ->get();

        return CenterTrainerResource::collection($centerTrainers);
    }

    public function store(CenterTrainerRequest $request)
    {
        $center = Center::query()->where('code', StringUtils::normalizeCode($request->code))->first();

        if (!$center) {
            return $this->failed('헬스장 코드를 다시 확인해주세요.');
        }

        if ($request->filled('center_id') && $center->id !== (int) $request->center_id) {
            return $this->failed('선택하신 헬스장의 가입 코드가 아닙니다.');
        }

        if (!$center->isUsable()) {
            return $this->failed(Center::UNUSABLE_MESSAGE);
        }

        $result = DB::transaction(function () use ($center) {
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());

            if (!Center::query()->whereKey($center->id)->lockForUpdate()->exists()) {
                return '헬스장을 찾을 수 없습니다.';
            }

            $existingCenterTrainer = CenterTrainer::query()
                ->where('center_id', $center->id)
                ->where('trainer_id', $trainer->id)
                ->first();

            if ($existingCenterTrainer?->status === CenterTrainerStatus::RESIGNED) {
                return '퇴사 처리된 헬스장입니다. 대표님께 문의해주세요.';
            }

            if ($existingCenterTrainer) {
                return '이미 근무 중인 헬스장입니다.';
            }

            $centerTrainer = CenterTrainer::query()->create([
                'center_id' => $center->id,
                'trainer_id' => $trainer->id,
                'status' => CenterTrainerStatus::ACTIVE,
                'joined_on' => today()->toDateString(),
            ]);

            CenterTrainer::reassignCurrentCenter($trainer);

            return $centerTrainer;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(CenterTrainerResource::make($result->load('center.subscription')));
    }

    public function destroy(CenterTrainer $centerTrainer)
    {
        if ($centerTrainer->trainer_id !== auth()->id()) {
            return $this->failed(self::NOT_MY_CENTER_MESSAGE);
        }

        $rejectedMessage = DB::transaction(function () use ($centerTrainer) {
            $trainer = Trainer::query()->lockForUpdate()->findOrFail(auth()->id());
            $centerTrainer = CenterTrainer::query()->findOrFail($centerTrainer->id);

            if ($centerTrainer->status === CenterTrainerStatus::RESIGNED) {
                return self::NOT_MY_CENTER_MESSAGE;
            }

            $isCenterUsable = $centerTrainer->center->isUsable();

            if ($isCenterUsable && $centerTrainer->hasUnfinishedLesson()) {
                return '예정된 수업이 있는 헬스장은 삭제할 수 없습니다.';
            }

            if ($isCenterUsable && $centerTrainer->hasAwaitingBooking()) {
                return '대기 중인 예약 신청이 있는 헬스장은 삭제할 수 없습니다.';
            }

            $centerTrainer->delete();
            CenterTrainer::reassignCurrentCenter($trainer);

            return null;
        });

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }
}
