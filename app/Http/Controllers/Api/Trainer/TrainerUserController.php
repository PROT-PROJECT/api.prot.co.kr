<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\TrainerUserRequest;
use App\Http\Resources\TrainerUserResource;
use App\Models\CenterUser;
use App\Models\TrainerUser;

class TrainerUserController extends ApiController
{
    public function index(TrainerUserRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        return $this->getTrainerUserList($request, auth()->id(), $center->id);
    }

    public function show(CenterUser $centerUser)
    {
        $trainerUser = $this->getManagedTrainerUserOrFail($centerUser);
        $trainerUser->setRelation('todayLesson', $trainerUser->getTodayLesson());

        return $this->success(TrainerUserResource::make($trainerUser));
    }

    public function updateCoachingMemo(TrainerUserRequest $request, CenterUser $centerUser)
    {
        $trainerUser = $this->getManagedTrainerUserOrFail($centerUser);

        $trainerUser->update([
            'coaching_memo' => $request->coaching_memo,
            'memo_updated_at' => now()->format('Y-m-d H:i:s'),
        ]);

        return $this->success(TrainerUserResource::make($this->findTrainerUser($trainerUser->center_user_id)));
    }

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
