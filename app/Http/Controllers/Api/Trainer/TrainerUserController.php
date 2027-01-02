<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\TrainerUserRequest;
use App\Http\Resources\TrainerUserResource;
use App\Models\CenterUser;
use App\Models\Conversation;
use App\Models\TrainerUser;

/*
 * 트레이너 회원 목록(회원_트레이너)과 회원 상세(회원정보_트레이너)의 요약, 오늘의 PT, 코칭 메모.
 * 지금 센터의 담당 회원(TrainerUser)만 다룬다 (00 공통 규칙 담당 회원 확인). 회원별 PT 내역은 08 수업 목록(center_user_id, status COMPLETED)을 쓴다
 */
class TrainerUserController extends ApiController
{
    /** 지금 센터의 내 회원. 이름 검색, 상태 칩, 최근활동순. 칩 인원과 총 인원을 같이 준다
     */
    public function index(TrainerUserRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        return $this->getTrainerUserList($request, auth()->id(), $center->id);
    }

    /** 회원 상세: 이름, 요약("11번째", "이용중"), 오늘의 PT, 코칭 메모
     */
    public function show(CenterUser $centerUser)
    {
        $trainerUser = $this->getManagedTrainerUserOrFail($centerUser);
        $trainerUser->setRelation('todayLesson', $trainerUser->getTodayLesson());
        $trainerUser->setAttribute('can_message', (int) Conversation::canEnter(auth()->id(), $centerUser->id));

        return $this->success(TrainerUserResource::make($trainerUser));
    }

    /** 코칭 메모 수정하기. 비워서 보내면 지우고, 마지막 수정 시각을 남긴다 (정해야할것 11-G)
     */
    public function updateCoachingMemo(TrainerUserRequest $request, CenterUser $centerUser)
    {
        $trainerUser = $this->getManagedTrainerUserOrFail($centerUser);

        if (!TrainerUser::query()->whereKey($trainerUser->id)->whereOngoing()->exists()) {
            return $this->failed('담당이 끝난 회원의 메모는 고칠 수 없습니다.');
        }

        $trainerUser->update([
            'coaching_memo' => $request->coaching_memo,
            'memo_updated_at' => now()->format('Y-m-d H:i:s'),
        ]);

        return $this->success(TrainerUserResource::make($this->findTrainerUser($trainerUser->center_user_id)));
    }

    // 로그인한 트레이너와 지금 센터 명부 행의 연결. 담당 회원이 아니면 failed('담당 회원이 아닙니다.') 로 끝낸다 (09 와 같은 확인)
    private function getManagedTrainerUserOrFail(CenterUser $centerUser): TrainerUser
    {
        $this->getManagedCenterUserOrFail($centerUser->id);

        return $this->findTrainerUser($centerUser->id);
    }

    private function findTrainerUser(int $centerUserId): TrainerUser
    {
        return TrainerUser::query()
            ->withUserStatusValues()
            ->withActivityValues()
            ->where('trainer_id', auth()->id())
            ->where('center_user_id', $centerUserId)
            ->firstOrFail();
    }
}
