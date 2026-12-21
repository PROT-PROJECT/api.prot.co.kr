<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\TrainerUserRequest;
use App\Http\Resources\LessonResource;
use App\Http\Resources\RoutineResource;
use App\Http\Resources\TrainerUserResource;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Routine;
use App\Models\TrainerUser;
use Illuminate\Http\Exceptions\HttpResponseException;

class TrainerUserController extends ApiController
{
    const NOT_TRAINER_USER_MESSAGE = '이 트레이너의 담당 회원이 아닙니다.';

    public function index(TrainerUserRequest $request, CenterTrainer $centerTrainer)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);

        return $this->getTrainerUserList($request, $centerTrainer->trainer_id, $centerTrainer->center_id);
    }

    public function show(CenterTrainer $centerTrainer, CenterUser $centerUser)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);

        return $this->success(TrainerUserResource::make($this->getTrainerUserOrFail($centerTrainer, $centerUser)));
    }

    public function lessons(TrainerUserRequest $request, CenterTrainer $centerTrainer, CenterUser $centerUser)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);
        $this->getTrainerUserOrFail($centerTrainer, $centerUser);

        $lessons = Lesson::query()
            ->with(['centerUser', 'journal.sets'])
            ->where('trainer_id', $centerTrainer->trainer_id)
            ->where('center_user_id', $centerUser->id)
            ->where('status', LessonStatus::COMPLETED)
            ->orderByDesc('scheduled_started_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return LessonResource::collection($lessons);
    }

    public function routines(TrainerUserRequest $request, CenterTrainer $centerTrainer, CenterUser $centerUser)
    {
        $this->checkCenterTrainerOrFail($centerTrainer);
        $this->getTrainerUserOrFail($centerTrainer, $centerUser);

        $routines = Routine::query()
            ->where('trainer_id', $centerTrainer->trainer_id)
            ->where('center_user_id', $centerUser->id)
            ->saved()
            ->withCardValues()
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return RoutineResource::collection($routines);
    }

    private function checkCenterTrainerOrFail(CenterTrainer $centerTrainer): void
    {
        if ($centerTrainer->center_id !== $this->getCurrentCenterOrFail()->id) {
            throw new HttpResponseException($this->failed(CenterTrainerController::NOT_MY_CENTER_TRAINER_MESSAGE));
        }
    }

    private function getTrainerUserOrFail(CenterTrainer $centerTrainer, CenterUser $centerUser): TrainerUser
    {
        $trainerUser = TrainerUser::query()
            ->withUserStatusValues()
            ->withActivityValues()
            ->whereManagedBy($centerTrainer->trainer_id, $centerTrainer->center_id)
            ->where('center_user_id', $centerUser->id)
            ->first();

        if (!$trainerUser) {
            throw new HttpResponseException($this->failed(self::NOT_TRAINER_USER_MESSAGE));
        }

        return $trainerUser;
    }
}
