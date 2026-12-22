<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\WorkoutSetRequest;
use App\Http\Resources\WorkoutResource;
use App\Models\RoutineSet;
use App\Models\Workout;
use App\Models\WorkoutSet;
use Illuminate\Support\Facades\DB;

// 회원 루틴 진행의 세트 완료. 세트마다 실제 무게와 횟수를 남기고, 루틴의 마지막 세트를 마치면 서버가 운동을 끝낸다 (정해야할것 09-G)
// 마지막 세트로 운동이 끝나면 끝낸 시각을 출석의 퇴장으로 남긴다 (CenterUser::checkOutAfterWorkout, 사용자 결정 12-15)
// 멈춘 운동에 세트를 남기면 운동 시간을 다시 센다 (멈춘 동안 [세트 완료] 를 막지 않는다)
class WorkoutSetController extends ApiController
{
    public function store(WorkoutSetRequest $request, Workout $workout)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ($workout->center_user_id !== $centerUser->id) {
            return $this->failed('본인 운동 기록만 남길 수 있습니다.');
        }

        $hasEnded = false;
        $rejectedMessage = DB::transaction(function () use ($request, $workout, &$hasEnded) {
            // 같은 세트 완료가 동시에 들어오면 운동 행 잠금으로 줄을 세운다. unique (workout_id, routine_set_id) 가 마지막으로 막는다
            $workout = Workout::query()->lockForUpdate()->findOrFail($workout->id);

            if ($workout->ended_at !== null) {
                return '이미 끝난 운동입니다.';
            }

            $routineSet = RoutineSet::query()->ofRoutine($workout->routine_id)->with('routineExercise')->find($request->routine_set_id);

            if (!$routineSet) {
                return '이 루틴의 세트가 아닙니다.';
            }

            $isCompleted = WorkoutSet::query()
                ->where('workout_id', $workout->id)
                ->where('routine_set_id', $routineSet->id)
                ->exists();

            if ($isCompleted) {
                return '이미 완료한 세트입니다.';
            }

            $workout->resume();

            WorkoutSet::query()->create([
                'workout_id' => $workout->id,
                'routine_set_id' => $routineSet->id,
                'exercise_id' => $routineSet->routineExercise->exercise_id,
                'weight' => $request->weight,
                'reps' => $request->reps,
            ]);

            // 트레이너가 운동 중에 루틴을 고쳐 세트를 더하거나 지워도 지금 루틴의 세트로 센다
            $hasEnded = $workout->endIfNoRemainingSet();

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        $workout->refresh();

        // 운동 행 잠금을 푼 뒤 명부 행을 잡는다 (CenterUser::checkOutAfterWorkout)
        if ($hasEnded) {
            $centerUser->checkOutAfterWorkout($workout);
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }
}
