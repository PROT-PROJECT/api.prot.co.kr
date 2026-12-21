<?php

namespace App\Http\Controllers\Api;

use App\Enums\WorkoutStatus;
use App\Http\Requests\WorkoutRequest;
use App\Http\Resources\TodayWorkoutResource;
use App\Http\Resources\WorkoutResource;
use App\Models\CenterUser;
use App\Models\Routine;
use App\Models\RoutineSet;
use App\Models\Workout;
use Illuminate\Support\Facades\DB;

class WorkoutController extends ApiController
{
    public function store(WorkoutRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();
        $routine = null;

        if ($request->filled('routine_id')) {
            $routine = Routine::query()
                ->where('center_user_id', $centerUser->id)
                ->saved()
                ->find($request->routine_id);

            if (!$routine) {
                return $this->failed('본인 루틴만 시작할 수 있습니다.');
            }

            if (!RoutineSet::query()->ofRoutine($routine->id)->exists()) {
                return $this->failed('운동이 없는 루틴입니다.');
            }
        }

        $workout = DB::transaction(function () use ($centerUser, $routine) {
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

            $centerUser->resumeTodayCheckIn();

            $inProgressWorkout = Workout::query()
                ->latestInProgressToday($centerUser)
                ->lockForUpdate()
                ->first();

            if ($inProgressWorkout && ($routine === null || (int) $inProgressWorkout->routine_id === $routine->id)) {
                return $inProgressWorkout;
            }

            if ($inProgressWorkout && $inProgressWorkout->routine_id === null) {
                $inProgressWorkout->update(['routine_id' => $routine->id]);

                return $inProgressWorkout;
            }

            Workout::query()
                ->latestInProgressToday($centerUser)
                ->lockForUpdate()
                ->get()
                ->each(fn (Workout $otherWorkout) => $otherWorkout->end());

            return Workout::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'routine_id' => $routine?->id,
                'started_at' => now()->format('Y-m-d H:i:s'),
                'ended_at' => null,
            ]);
        });

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }

    public function today()
    {
        $centerUser = $this->findCurrentCenterUser();

        if ($centerUser === null) {
            return $this->success(['status' => WorkoutStatus::BEFORE, 'workout' => null, 'ended_workout_id' => null, 'ended_workout_routine_id' => null, 'ended_workout_has_types' => null, 'is_checked_in' => 0]);
        }

        $todayInProgressWorkout = Workout::findTodayInProgress($centerUser);
        $todayEndedWorkout = $todayInProgressWorkout === null ? Workout::findTodayLastEnded($centerUser) : null;

        return $this->success([
            'status' => Workout::getTodayStatus($todayInProgressWorkout, $todayEndedWorkout),
            'workout' => $todayInProgressWorkout === null ? null : TodayWorkoutResource::make($todayInProgressWorkout),
            'ended_workout_id' => $todayEndedWorkout?->id,
            'ended_workout_routine_id' => $todayEndedWorkout?->routine_id,
            'ended_workout_has_types' => $todayEndedWorkout === null ? null : (int) ($todayEndedWorkout->types !== null),
            'is_checked_in' => (int) $centerUser->hasCheckedInToday(),
        ]);
    }

    public function show(Workout $workout)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ($workout->center_user_id !== $centerUser->id) {
            return $this->failed('본인 운동 기록만 볼 수 있습니다.');
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }

    public function pause(Workout $workout)
    {
        return $this->updateInProgressWorkout($workout, function (Workout $lockedWorkout) {
            if ($lockedWorkout->paused_at !== null) {
                return '이미 멈춘 운동입니다.';
            }

            $lockedWorkout->pause();

            return null;
        });
    }

    public function resume(Workout $workout)
    {
        return $this->updateInProgressWorkout($workout, function (Workout $lockedWorkout) {
            if ($lockedWorkout->paused_at === null) {
                return '멈추지 않은 운동입니다.';
            }

            $lockedWorkout->resume();

            return null;
        });
    }

    public function end(Workout $workout)
    {
        return $this->updateInProgressWorkout(
            $workout,
            function (Workout $lockedWorkout) {
                $lockedWorkout->end();

                return null;
            },
            fn (CenterUser $centerUser, Workout $endedWorkout) => $centerUser->checkOutAfterWorkout($endedWorkout),
        );
    }

    public function record(WorkoutRequest $request, Workout $workout)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ($workout->center_user_id !== $centerUser->id) {
            return $this->failed('본인 운동만 바꿀 수 있습니다.');
        }

        $hasEnded = DB::transaction(fn () => Workout::query()->lockForUpdate()->findOrFail($workout->id)->record($request->validated()['types']));

        $workout->refresh();

        if ($hasEnded) {
            $centerUser->checkOutAfterWorkout($workout);
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }

    private function updateInProgressWorkout(Workout $workout, callable $update, ?callable $afterUpdate = null)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        if ($workout->center_user_id !== $centerUser->id) {
            return $this->failed('본인 운동만 바꿀 수 있습니다.');
        }

        $rejectedMessage = DB::transaction(function () use ($workout, $update) {
            $lockedWorkout = Workout::query()->lockForUpdate()->findOrFail($workout->id);

            if ($lockedWorkout->ended_at !== null) {
                return '이미 끝난 운동입니다.';
            }

            return $update($lockedWorkout);
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        $workout->refresh();

        if ($afterUpdate !== null) {
            $afterUpdate($centerUser, $workout);
        }

        return $this->success(WorkoutResource::make($workout->loadProgress()));
    }
}
