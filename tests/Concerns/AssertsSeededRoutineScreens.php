<?php

namespace Tests\Concerns;

use App\Enums\RoutineDifficulty;
use App\Enums\RoutineSetType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Routine;
use App\Models\Trainer;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutSet;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;

trait AssertsSeededRoutineScreens
{
    private function getSeededLeeJihoonCenterUser(): CenterUser
    {
        return CenterUser::query()->where('center_id', Center::query()->where('code', 'KS482')->firstOrFail()->id)->where('name', '이지훈')->sole();
    }

    private function getSeededLeeJihoon(): User
    {
        return User::query()->findOrFail($this->getSeededLeeJihoonCenterUser()->user_id);
    }

    private function getSeededWorkout(string $title, ?string $difficulty = null): Workout
    {
        return Workout::query()
            ->where('center_user_id', $this->getSeededLeeJihoonCenterUser()->id)
            ->whereHas('routine', fn ($query) => $query->where('title', $title)->when($difficulty, fn ($difficultyQuery) => $difficultyQuery->where('difficulty', $difficulty)))
            ->sole();
    }

    protected function assertLeeJihoonRoutineCards(): void
    {
        $response = $this->actingAs($this->getSeededLeeJihoon())->json('get', '/api/routines', ['per_page' => 4])->assertStatus(200)->assertJsonPath('meta.total', 6);
        $cards = collect($response->json('data'));

        $this->assertEquals(array_fill(0, 4, '하체 집중 루틴'), $cards->pluck('title')->all());
        $this->assertEquals([6, 6, 6, 6], $cards->pluck('routine_exercises_count')->all());
        $this->assertEquals([45, 45, 45, 45], $cards->pluck('target_minutes')->all());
        $this->assertEquals(['박정호', '김민수', '김민수', '김민수'], $cards->map(fn (array $card) => Trainer::query()->findOrFail($card['trainer_id'])->name)->all());

        foreach ($cards as $card) {
            $this->assertEquals(['바벨 백 스쿼트', '레그 프레스 45°', '레그 컬', '덤벨 런지', '레그 익스텐션'], collect($card['routine_exercises'])->take(5)->pluck('exercise.name')->all());
        }
    }

    protected function assertKimMinsuLeeJihoonRoutines(): void
    {
        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();
        $leeJihoon = $this->getSeededLeeJihoonCenterUser();

        $routines = collect($this->actingAs($kimMinsu)->json('get', '/api/trainer/routines', ['center_user_id' => $leeJihoon->id])->assertStatus(200)->json('data'));

        $this->assertCount(6, $routines);
        $this->assertEquals([$kimMinsu->id], $routines->pluck('trainer_id')->unique()->values()->all());

        $draft = $routines->firstWhere('is_draft', 1);
        $this->assertEquals([null, null, null], [$draft['body_part'], $draft['difficulty'], $draft['target_minutes']]);
        $draftDetail = $this->json('get', "/api/trainer/routines/{$draft['id']}")->assertStatus(200)->json('data.routine_exercises');
        $this->assertEquals(
            [['바벨 백 스쿼트', 4, 10, 60], ['레그 컬', 3, 15, 40]],
            collect($draftDetail)->map(fn (array $routineExercise) => [$routineExercise['exercise']['name'], count($routineExercise['routine_sets']), $routineExercise['routine_sets'][0]['reps'], $routineExercise['routine_sets'][0]['weight']])->all()
        );

        $savedRoutines = collect($this->json('get', '/api/trainer/routines', ['center_user_id' => $leeJihoon->id, 'is_draft' => 0])->assertStatus(200)->json('data'));
        $this->assertCount(5, $savedRoutines);
        $this->assertEquals(1, $savedRoutines->where('routine_exercises_count', 0)->count());
    }

    protected function assertLeeJihoonWorkoutScreen(): void
    {
        $workout = $this->getSeededWorkout('화요일 하체 데이');
        $data = $this->actingAs($this->getSeededLeeJihoon())->json('get', "/api/workouts/{$workout->id}")->assertStatus(200)->json('data');

        $this->assertTrue(Carbon::parse($data['started_at'])->isToday());
        $this->assertNull($data['ended_at']);
        $this->assertEquals('화요일 하체 데이', $data['routine']['title']);

        $routineExercises = collect($data['routine']['routine_exercises']);
        $this->assertEquals(TestSeeder::TUESDAY_LOWER_EXERCISES, $routineExercises->pluck('exercise.name')->all());

        $squat = $routineExercises[3];
        $this->assertEquals([90, '2-0-1-0 (천천히 내림)', 8], [$squat['rest_seconds'], $squat['tempo'], $squat['target_rpe']]);
        $this->assertEquals(['무릎이 발끝을 넘지 않도록 주의', '평행까지만 천천히 내려가기', '코어에 힘 주고 허리 중립 유지'], explode("\n", $squat['comment']));
        $this->assertEquals([null, null, null, null], [$routineExercises[0]['rest_seconds'], $routineExercises[0]['tempo'], $routineExercises[0]['target_rpe'], $routineExercises[0]['comment']]);
        $this->assertEquals(
            [[RoutineSetType::WARMUP, 60, 12], [RoutineSetType::MAIN, 70, 10], [RoutineSetType::MAIN, 80, 8], [RoutineSetType::MAIN, 80, 6]],
            collect($squat['routine_sets'])->map(fn (array $routineSet) => [$routineSet['type'], $routineSet['weight'], $routineSet['reps']])->all()
        );

        $this->assertSame(0, $routineExercises[4]['routine_sets'][0]['weight']);

        $this->assertEquals($squat['routine_sets'][2]['id'], $data['current_routine_set_id']);

        $workoutSets = collect($data['workout_sets']);
        $this->assertCount(TestSeeder::TUESDAY_COMPLETED_SET_COUNT, $workoutSets);
        $this->assertEquals(
            $routineExercises->take(3)->flatMap(fn (array $routineExercise) => collect($routineExercise['routine_sets'])->pluck('id'))->merge([$squat['routine_sets'][0]['id'], $squat['routine_sets'][1]['id']])->all(),
            $workoutSets->pluck('routine_set_id')->all()
        );
        $squatSecondSet = $workoutSets->firstWhere('routine_set_id', $squat['routine_sets'][1]['id']);
        $this->assertEquals([70, 8], [$squatSecondSet['weight'], $squatSecondSet['reps']]);
        $this->assertEquals([60, 12], [$workoutSets[12]['weight'], $workoutSets[12]['reps']]);
    }

    protected function assertLeeJihoonYesterdayWorkouts(): void
    {
        $completed = $this->getSeededWorkout('하체 집중 루틴', RoutineDifficulty::NOVICE);
        $this->assertTrue(Carbon::parse($completed->started_at)->isYesterday());
        $this->assertNotNull($completed->ended_at);
        $this->assertEquals(24, $completed->workoutSets()->count());
        $this->assertNull($completed->getCurrentRoutineSetId());

        $unfinished = $this->getSeededWorkout('하체 집중 루틴', RoutineDifficulty::INTERMEDIATE);
        $this->assertTrue(Carbon::parse($unfinished->started_at)->isYesterday());
        $this->assertNull($unfinished->ended_at);
        $this->assertNotNull($unfinished->getCurrentRoutineSetId());
    }

    protected function assertNoWorkoutFromNow(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $this->assertEquals(0, Routine::withTrashed()->where('created_at', '>=', $now)->count());
        $this->assertEquals(0, Workout::query()->where(fn ($query) => $query->where('started_at', '>=', $now)->orWhere('ended_at', '>=', $now))->count());
        $this->assertEquals(0, WorkoutSet::query()->where('created_at', '>=', $now)->count());

        WorkoutSet::query()->with('workout')->get()->each(function (WorkoutSet $workoutSet) {
            $completedAt = Carbon::parse($workoutSet->created_at);

            $this->assertTrue($completedAt->gte(Carbon::parse($workoutSet->workout->started_at)));
            $this->assertTrue($workoutSet->workout->ended_at === null || $completedAt->lte(Carbon::parse($workoutSet->workout->ended_at)));
        });
    }

    protected function assertLeeJihoonStartsOnlyTodayWorkout(): void
    {
        $this->actingAs($this->getSeededLeeJihoon());

        $tuesday = $this->getSeededWorkout('화요일 하체 데이');
        $this->json('post', '/api/workouts', ['routine_id' => $tuesday->routine_id])->assertStatus(200)->assertJsonPath('data.id', $tuesday->id);

        $unfinished = $this->getSeededWorkout('하체 집중 루틴', RoutineDifficulty::INTERMEDIATE);
        $newWorkoutId = $this->json('post', '/api/workouts', ['routine_id' => $unfinished->routine_id])->assertStatus(200)->assertJsonCount(0, 'data.workout_sets')->json('data.id');
        $this->assertNotEquals($unfinished->id, $newWorkoutId);

        $emptyRoutine = Routine::query()->where('center_user_id', $this->getSeededLeeJihoonCenterUser()->id)->where('title', '상체 집중 루틴')->sole();
        $this->json('post', '/api/workouts', ['routine_id' => $emptyRoutine->id])->assertStatus(403)->assertJsonPath('message', '운동이 없는 루틴입니다.');
    }
}
