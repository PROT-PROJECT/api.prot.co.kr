<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\WorkoutSetRequest;
use App\Http\Resources\WorkoutResource;
use App\Models\RoutineSet;
use App\Models\Workout;
use App\Models\WorkoutSet;
use Illuminate\Support\Facades\DB;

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

            $hasEnded = $workout->endIfNoRemainingSet();

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        $workout->refresh();

        if ($hasEnded) {
            $centerUser->checkOutAfterWorkout($workout);
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }
}
