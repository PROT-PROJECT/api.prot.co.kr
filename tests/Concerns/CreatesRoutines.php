<?php

namespace Tests\Concerns;

use App\Enums\RoutineSetType;
use App\Models\CenterUser;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\RoutineSet;
use App\Models\Trainer;

/*
 * 09 루틴 테스트가 같이 쓰는 루틴, 구성 운동, 세트 만들기와 회원 일지 수정 요청 값 (RoutinesTest, WorkoutsTest)
 */
trait CreatesRoutines
{
    // 세트 설정, 루틴 진행 화면의 세트 [분류, 무게 kg, 횟수]
    protected function screenSets(): array
    {
        return [[RoutineSetType::WARMUP, 60, 12], [RoutineSetType::MAIN, 70, 10], [RoutineSetType::MAIN, 80, 8], [RoutineSetType::MAIN, 80, 6]];
    }

    // 임시저장 (이름만 있다)
    protected function draftAttributes(): array
    {
        return ['body_part' => null, 'difficulty' => null, 'target_minutes' => null, 'is_draft' => 1];
    }

    /*
     * 루틴과 구성 운동, 세트. $routineExercises 는 [Exercise, 세트 [분류, 무게, 횟수] 목록] 의 목록이고 순서는 배열 순서다.
     * 세트가 null 이면 세트 설정 화면 4세트다
     */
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

    // 고칠 루틴의 지금 값을 수정 요청 모양으로 (회원 일지 수정 화면이 상세로 채운 값)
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
