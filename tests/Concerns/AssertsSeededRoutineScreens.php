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

/*
 * TestSeeder 가 만든 09 루틴과 운동 기록 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 첫 날, 끝 날, 새벽, 밤)가 같이 쓴다.
 * 오늘 운동, 어제 운동은 시더를 돌린 시각 기준이라 날짜, 시각에 따라 깨지는 것을 같은 단언으로 확인한다
 */
trait AssertsSeededRoutineScreens
{
    // 시더 강남점(KS482) 명부 행. 테스트가 같은 이름을 따로 만들어도 시더 행을 고른다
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

    // 루틴확인 첫 카드 4장 (하체 집중 루틴, 하체, 6개, 45분, 칩 스쿼트 ~ 익스텐션). 임시저장은 빠지고 다른 트레이너 루틴은 나온다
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

    // 김민수 회원 루틴 (이지훈): 임시저장을 포함한 자기 루틴 6개. 박정호가 쓴 루틴은 없다
    protected function assertKimMinsuLeeJihoonRoutines(): void
    {
        $kimMinsu = Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();
        $leeJihoon = $this->getSeededLeeJihoonCenterUser();

        $routines = collect($this->actingAs($kimMinsu)->json('get', '/api/trainer/routines', ['center_user_id' => $leeJihoon->id])->assertStatus(200)->json('data'));

        $this->assertCount(6, $routines);
        $this->assertEquals([$kimMinsu->id], $routines->pluck('trainer_id')->unique()->values()->all());

        // 일지 작성 구성 운동 행 예시 (바벨 백 스쿼트 4세트 10회 60kg, 레그 컬 3세트 15회 40kg)
        $draft = $routines->firstWhere('is_draft', 1);
        $this->assertEquals([null, null, null], [$draft['body_part'], $draft['difficulty'], $draft['target_minutes']]);
        $draftDetail = $this->json('get', "/api/trainer/routines/{$draft['id']}")->assertStatus(200)->json('data.routine_exercises');
        $this->assertEquals(
            [['바벨 백 스쿼트', 4, 10, 60], ['레그 컬', 3, 15, 40]],
            collect($draftDetail)->map(fn (array $routineExercise) => [$routineExercise['exercise']['name'], count($routineExercise['routine_sets']), $routineExercise['routine_sets'][0]['reps'], $routineExercise['routine_sets'][0]['weight']])->all()
        );

        // 수업 루틴 선택(is_draft=0)은 저장한 일지 5개다. 운동이 없는 루틴이 하나 있다
        $savedRoutines = collect($this->json('get', '/api/trainer/routines', ['center_user_id' => $leeJihoon->id, 'is_draft' => 0])->assertStatus(200)->json('data'));
        $this->assertCount(5, $savedRoutines);
        $this->assertEquals(1, $savedRoutines->where('routine_exercises_count', 0)->count());
    }

    /*
     * 루틴 진행 화면 (이지훈 화요일 하체 데이): 오늘 시작해 진행 중이다. 앞 운동 3개와 바벨 백 스쿼트 SET 1, 2 를 마쳐 지금 세트는 바벨 백 스쿼트 SET 3 (80kg 8회).
     * 바벨 백 스쿼트 SET 2 만 실제 값(70kg 8회)이 목표(70kg 10회)와 다르다
     */
    protected function assertLeeJihoonWorkoutScreen(): void
    {
        $workout = $this->getSeededWorkout('화요일 하체 데이');
        $data = $this->actingAs($this->getSeededLeeJihoon())->json('get', "/api/workouts/{$workout->id}")->assertStatus(200)->json('data');

        $this->assertTrue(Carbon::parse($data['started_at'])->isToday());
        $this->assertNull($data['ended_at']);
        $this->assertEquals('화요일 하체 데이', $data['routine']['title']);

        $routineExercises = collect($data['routine']['routine_exercises']);
        $this->assertEquals(TestSeeder::TUESDAY_LOWER_EXERCISES, $routineExercises->pluck('exercise.name')->all());

        // 바벨 백 스쿼트: 휴식 90초, 템포, 목표 RPE 8, 포커스 포인트 3줄. 나머지 운동은 세트 간 설정이 비어 있다
        $squat = $routineExercises[3];
        $this->assertEquals([90, '2-0-1-0 (천천히 내림)', 8], [$squat['rest_seconds'], $squat['tempo'], $squat['target_rpe']]);
        $this->assertEquals(['무릎이 발끝을 넘지 않도록 주의', '평행까지만 천천히 내려가기', '코어에 힘 주고 허리 중립 유지'], explode("\n", $squat['comment']));
        $this->assertEquals([null, null, null, null], [$routineExercises[0]['rest_seconds'], $routineExercises[0]['tempo'], $routineExercises[0]['target_rpe'], $routineExercises[0]['comment']]);
        $this->assertEquals(
            [[RoutineSetType::WARMUP, 60, 12], [RoutineSetType::MAIN, 70, 10], [RoutineSetType::MAIN, 80, 8], [RoutineSetType::MAIN, 80, 6]],
            collect($squat['routine_sets'])->map(fn (array $routineSet) => [$routineSet['type'], $routineSet['weight'], $routineSet['reps']])->all()
        );

        // 덤벨 런지 1세트는 맨몸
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

    // 어제 모든 세트를 마친 하체 집중 루틴(초급)과 어제 끝내지 않은 하체 집중 루틴(중급)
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

    // 루틴, 운동 기록의 시각은 모두 시더를 돌린 시각보다 앞이다. 세트 완료는 그 운동의 시작과 끝 사이다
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

    // 루틴 시작: 오늘 시작한 화요일 하체 데이는 이어서 하고, 어제 끝내지 않은 하체 집중 루틴(중급)은 새 운동이 생긴다. 운동이 없는 루틴은 시작할 수 없다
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
