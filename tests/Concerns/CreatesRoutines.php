<?php

namespace Tests\Concerns;

use App\Enums\RoutineSetType;
use App\Models\CenterUser;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\RoutineSet;
use App\Models\Trainer;

trait CreatesRoutines
{
    protected function screenSets(): array
    {
        return [[RoutineSetType::WARMUP, 60, 12], [RoutineSetType::MAIN, 70, 10], [RoutineSetType::MAIN, 80, 8], [RoutineSetType::MAIN, 80, 6]];
    }

    protected function draftAttributes(): array
    {
        return ['body_part' => null, 'difficulty' => null, 'target_minutes' => null, 'is_draft' => 1];
    }

    protected function createRoutineWithSets(Trainer $trainer, CenterUser $centerUser, array $attributes, array $routineExercises): Routine
    {
        $routine = Routine::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id, ...$attributes]);

        foreach (array_values($routineExercises) as $index => [$exercise, $sets]) {
            $routineExercise = RoutineExercise::factory()->create(['routine_id' => $routine->id, 'exercise_id' => $exercise->id, 'order' => $index + 1]);

            foreach ($sets ?? $this->screenSets() as $setIndex => [$type, $weight, $reps]) {
                RoutineSet::factory()->create(['routine_exercise_id' => $routineExercise->id, 'order' => $setIndex + 1, 'type' => $type, 'weight' => $weight, 'reps' => $reps]);
            }
        }

        return $routine;
    }

    protected function updateFormOf(Routine $routine, array $overrides = []): array
    {
        $routine = $routine->fresh()->load(['routineExercises' => fn ($query) => $query->ordered(), 'routineExercises.routineSets' => fn ($query) => $query->ordered()]);

        return [
            'is_draft' => $routine->is_draft,
            'title' => $routine->title,
            'body_part' => $routine->body_part,
            'difficulty' => $routine->difficulty,
            'target_minutes' => $routine->target_minutes,
            'memo' => $routine->memo,
            'repeat_weekdays' => $routine->repeat_weekdays,
            'is_start_alarm_on' => $routine->is_start_alarm_on,
            'start_alarm_time' => $routine->start_alarm_time,
            'routine_exercises' => $routine->routineExercises->map(fn (RoutineExercise $routineExercise) => [
                'id' => $routineExercise->id,
                'exercise_id' => $routineExercise->exercise_id,
                'routine_sets' => $routineExercise->routineSets->map(fn (RoutineSet $routineSet) => [
                    'id' => $routineSet->id,
                    'type' => $routineSet->type,
                    'weight' => (float) $routineSet->weight,
                    'reps' => $routineSet->reps,
                ])->all(),
            ])->all(),
            ...$overrides,
        ];
    }
}
