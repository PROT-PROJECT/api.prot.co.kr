<?php

namespace App\Http\Controllers\Api;

use App\Enums\TrainerUserSource;
use App\Http\Requests\TrainerUserRequest;
use App\Http\Resources\TrainerUserResource;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\DB;

class TrainerUserController extends ApiController
{
    public function store(TrainerUserRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $trainer = Trainer::query()
            ->where('trainer_code', StringUtils::normalizeCode($request->trainer_code))
            ->first();

        if (!$trainer) {
            return $this->failed('트레이너 코드를 다시 확인해주세요.');
        }

        if (!CenterTrainer::isBookable($centerUser->center_id, $trainer)) {
            return $this->failed('이 헬스장에서 활동 중인 트레이너가 아닙니다.');
        }

        $trainerUser = DB::transaction(function () use ($centerUser, $trainer) {
            Trainer::query()->whereKey($trainer->id)->sharedLock()->first();
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

            $isLinked = TrainerUser::query()
                ->where('trainer_id', $trainer->id)
                ->where('center_user_id', $centerUser->id)
                ->exists();

            if ($isLinked) {
                return null;
            }

            return TrainerUser::query()->create([
                'trainer_id' => $trainer->id,
                'center_user_id' => $centerUser->id,
                'source' => TrainerUserSource::CODE,
            ]);
        });

        if (!$trainerUser) {
            return $this->failed('이미 등록한 트레이너입니다.');
        }

        return $this->success(TrainerUserResource::make($trainerUser->load('trainer')));
    }
}
