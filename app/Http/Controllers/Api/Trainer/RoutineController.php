<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\LessonStatus;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\RoutineRequest;
use App\Http\Resources\RoutineResource;
use App\Models\CenterUser;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\Trainer;
use App\Models\Workout;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class RoutineController extends ApiController
{
    public function index(RoutineRequest $request)
    {
        $centerUser = $this->getManagedCenterUserOrFail((int) $request->center_user_id);

        $routines = Routine::query()
            ->where('center_user_id', $centerUser->id)
            ->where('trainer_id', auth()->id())
            ->when($request->filled('is_draft'), function ($query) use ($request) {
                $query->where('is_draft', $request->boolean('is_draft') ? 1 : 0);
            })
            ->withCardValues()
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return RoutineResource::collection($routines);
    }

    public function show(Routine $routine)
    {
        if ($routine->trainer_id !== auth()->id()) {
            return $this->failed('본인이 작성한 일지만 볼 수 있습니다.');
        }

        $this->getManagedCenterUserOrFail($routine->center_user_id);

        return $this->success(RoutineResource::make($routine->loadDetail()));
    }

    public function store(RoutineRequest $request)
    {
        $centerUser = $this->getManagedCenterUserOrFail((int) $request->center_user_id);
        $routineExercises = $this->getRequestedRoutineExercises($request);

        if (!Exercise::existsAll($routineExercises->pluck('exercise_id'))) {
            return $this->failed(Exercise::MISSING_MESSAGE);
        }

        $routine = DB::transaction(function () use ($request, $centerUser, $routineExercises) {
            Trainer::query()->whereKey(auth()->id())->sharedLock()->first();
            CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

            $routine = Routine::query()->create([
                'center_id' => $centerUser->center_id,
                'center_user_id' => $centerUser->id,
                'trainer_id' => auth()->id(),
                ...$this->getRoutineValues($request),
            ]);

            $this->syncRoutineExercises($routine, $routineExercises);

            return $routine;
        });

        return $this->success(RoutineResource::make($routine->refresh()->loadDetail()));
    }

    public function update(RoutineRequest $request, Routine $routine)
    {
        if ($routine->trainer_id !== auth()->id()) {
            return $this->failed('본인이 작성한 일지만 수정할 수 있습니다.');
        }

        $this->getManagedCenterUserOrFail($routine->center_user_id);
        $routineExercises = $this->getRequestedRoutineExercises($request);

        $rejectedMessage = DB::transaction(function () use ($request, $routine, $routineExercises) {
            $routine = Routine::query()->lockForUpdate()->findOrFail($routine->id);

            if (!$routine->is_draft && $request->boolean('is_draft')) {
                return '이미 저장한 일지는 임시저장할 수 없습니다.';
            }

            $savedRoutineExercises = $routine->routineExercises()->with('routineSets')->get()->keyBy('id');
            $rejectedMessage = $this->getRejectedIdMessage($routineExercises, $savedRoutineExercises);

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            $changedExerciseIds = $routineExercises
                ->reject(fn (array $values) => isset($values['id']) && $savedRoutineExercises[(int) $values['id']]->exercise_id === (int) $values['exercise_id'])
                ->pluck('exercise_id');

            if (!Exercise::existsAll($changedExerciseIds)) {
                return Exercise::MISSING_MESSAGE;
            }

            $inProgressWorkouts = Workout::query()
                ->where('routine_id', $routine->id)
                ->whereNull('ended_at')
                ->lockForUpdate()
                ->get();

            $inProgressLessonIds = LessonJournal::query()
                ->where('routine_id', $routine->id)
                ->whereHas('lesson', fn ($lessonQuery) => $lessonQuery->where('status', LessonStatus::IN_PROGRESS))
                ->pluck('lesson_id');
            Lesson::query()->whereKey($inProgressLessonIds)->lockForUpdate()->get();

            $routine->update($this->getRoutineValues($request));
            $this->syncRoutineExercises($routine, $routineExercises);

            $inProgressWorkouts->each(fn (Workout $workout) => $workout->endIfNoRemainingSet());

            return null;
        });

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(RoutineResource::make($routine->refresh()->loadDetail()));
    }

    private function getRoutineValues(RoutineRequest $request): array
    {
        return [
            'title' => $request->title,
            'body_part' => $request->body_part,
            'difficulty' => $request->difficulty,
            'target_minutes' => $request->target_minutes,
            'memo' => $request->memo,
            'repeat_weekdays' => empty($request->repeat_weekdays) ? null : array_values($request->repeat_weekdays),
            'is_start_alarm_on' => $request->boolean('is_start_alarm_on') ? 1 : 0,
            'start_alarm_time' => $request->start_alarm_time,
            'is_draft' => $request->boolean('is_draft') ? 1 : 0,
        ];
    }

    private function getRequestedRoutineExercises(RoutineRequest $request): Collection
    {
        return collect($request->validated()['routine_exercises'] ?? [])->values();
    }

    private function getRejectedIdMessage(Collection $routineExercises, Collection $savedRoutineExercises): ?string
    {
        foreach ($routineExercises as $values) {
            $savedRoutineExercise = isset($values['id']) ? $savedRoutineExercises->get((int) $values['id']) : null;

            if (isset($values['id']) && $savedRoutineExercise === null) {
                return '이 일지의 운동이 아닙니다.';
            }

            $savedRoutineSetIds = $savedRoutineExercise?->routineSets->pluck('id') ?? collect();

            foreach ($values['routine_sets'] as $setValues) {
                if (isset($setValues['id']) && !$savedRoutineSetIds->contains((int) $setValues['id'])) {
                    return '이 일지의 세트가 아닙니다.';
                }
            }
        }

        return null;
    }

    private function syncRoutineExercises(Routine $routine, Collection $routineExercises): void
    {
        $routine->routineExercises()->whereNotIn('id', $routineExercises->pluck('id')->filter()->map(fn ($id) => (int) $id))->delete();

        foreach ($routineExercises as $index => $values) {
            $attributes = [
                'exercise_id' => $values['exercise_id'],
                'order' => $index + 1,
                'rest_seconds' => $values['rest_seconds'] ?? null,
                'tempo' => $values['tempo'] ?? null,
                'target_rpe' => $values['target_rpe'] ?? null,
                'comment' => $values['comment'] ?? null,
            ];

            $routineExercise = isset($values['id'])
                ? tap($routine->routineExercises()->findOrFail($values['id']))->update($attributes)
                : $routine->routineExercises()->create($attributes);

            $this->syncRoutineSets($routineExercise, collect($values['routine_sets'])->values());
        }
    }

    private function syncRoutineSets(RoutineExercise $routineExercise, Collection $routineSets): void
    {
        $routineExercise->routineSets()->whereNotIn('id', $routineSets->pluck('id')->filter()->map(fn ($id) => (int) $id))->delete();

        foreach ($routineSets as $index => $values) {
            $attributes = [
                'order' => $index + 1,
                'type' => $values['type'],
                'weight' => $values['weight'],
                'reps' => $values['reps'],
            ];

            isset($values['id'])
                ? $routineExercise->routineSets()->findOrFail($values['id'])->update($attributes)
                : $routineExercise->routineSets()->create($attributes);
        }
    }
}
