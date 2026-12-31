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

// 회원 트레이너 등록 (가입 흐름의 트레이너 등록_회원). 등록을 푸는 화면이 없어 연결을 지우는 API 는 두지 않는다
class TrainerUserController extends ApiController
{
    /** 트레이너 코드로 지금 센터 트레이너를 등록한다 (TrainerUser source CODE). 등록한 트레이너(마이 트레이너) 목록에 나온다
     */
    public function store(TrainerUserRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        // 코드는 대문자로 바꾸고 영문, 숫자 밖의 글자를 뺀 뒤 비교한다 (00 공통 규칙). 탈퇴한 트레이너는 찾지 않는다
        $trainer = Trainer::query()
            ->where('trainer_code', StringUtils::normalizeCode($request->trainer_code))
            ->first();

        // 다른 센터 트레이너의 코드는 없는 코드와 같게 거절한다
        if (!$trainer || !CenterTrainer::query()->where('center_id', $centerUser->center_id)->where('trainer_id', $trainer->id)->exists()) {
            return $this->failed('트레이너 코드를 다시 확인해주세요.');
        }

        // 휴직, 퇴사, 정지한 트레이너는 등록하지 않는다 (11 다른 묶음에 더할 것 8)
        if (!CenterTrainer::isBookable($centerUser->center_id, $trainer)) {
            return $this->failed('이 헬스장에서 활동 중인 트레이너가 아닙니다.');
        }

        $trainerUser = DB::transaction(function () use ($centerUser, $trainer) {
            /*
             * 잠그는 순서는 트레이너, 명부 행이다 (00 공통 규칙, 07 예약 수락과 같다). 명부 행만 잡고 연결을 넣으면 외래 키 검사가 트레이너 행을 명부 행 뒤에 잡아
             * 같은 트레이너의 예약 수락과 반대 순서가 된다. 트레이너는 공유 잠금이라 다른 회원의 같은 코드 등록을 막지 않는다.
             * 명부 행은 두 번 눌러 동시에 온 요청을 줄 세운다. 뒤 요청은 앞 요청이 만든 연결을 보고 막힌다 (unique (trainer_id, center_user_id) 도 있다)
             */
            Trainer::query()->whereKey($trainer->id)->sharedLock()->first();
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

            // 이용권으로 이어진 담당 트레이너(TICKET)도 이미 등록한 트레이너다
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
