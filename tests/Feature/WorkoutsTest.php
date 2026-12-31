<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\RoutineDifficulty;
use App\Enums\RoutineSetType;
use App\Enums\WorkoutStatus;
use App\Enums\WorkoutType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\CheckIn;
use App\Models\Exercise;
use App\Models\PtTicket;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\RoutineSet;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\Workout;
use App\Models\WorkoutSet;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\QueryException;
use Tests\BaseTestCase;
use Tests\Concerns\AssertsSeededRoutineScreens;
use Tests\Concerns\CreatesRoutines;

/*
 * 09 루틴과 운동 기록: 회원 운동 기록(루틴 시작, 운동 진행 상황, 세트 완료, 일시정지, 운동 종료).
 * 세트를 마칠 때마다 실제 무게와 횟수를 남기고, 루틴의 마지막 세트를 마치면 서버가 운동을 끝낸다 (정해야할것 09-G).
 * 운동 시간은 일시정지한 시간을 뺀다.
 * Figma 의 오늘을 2026년 5월 12일 19:30 으로 둔다
 */
class WorkoutsTest extends BaseTestCase
{
    use AssertsSeededRoutineScreens, CreatesRoutines;

    private Center $gangnam;

    private Center $yeoksam;

    private Trainer $trainer;

    // 회원 이지훈($this->user)의 강남점 명부 행과 역삼점 명부 행
    private CenterUser $leeJihoon;

    private CenterUser $leeJihoonYeoksam;

    // 같은 센터 다른 회원 ($this->other)
    private CenterUser $parkJiyoung;

    private Exercise $squat;

    private Exercise $legCurl;

    // 화요일 하체 데이: 바벨 백 스쿼트 4세트, 레그 컬 2세트
    private Routine $routine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-12 19:30:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점']);
        $this->trainer = Trainer::factory()->create(['name' => '김민수', 'center_id' => $this->gangnam->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
        $this->leeJihoonYeoksam = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);
        $this->other->update(['name' => '박지영', 'center_id' => $this->gangnam->id]);
        $this->parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);

        $this->squat = Exercise::factory()->create(['name' => '바벨 백 스쿼트', 'equipment' => '스쿼트 랙 1·2', 'part' => BodyPart::LOWER]);
        $this->legCurl = Exercise::factory()->create(['name' => '레그 컬', 'equipment' => '시티드 레그컬', 'part' => BodyPart::LOWER]);

        $this->routine = $this->createRoutine($this->leeJihoon, ['title' => '화요일 하체 데이']);
    }

    // 김민수가 쓴 루틴. 기본은 바벨 백 스쿼트(세트 설정 화면 4세트)와 레그 컬(본세트 2세트)이다 (CreatesRoutines)
    private function createRoutine(CenterUser $centerUser, array $attributes = [], ?array $routineExercises = null): Routine
    {
        return $this->createRoutineWithSets($this->trainer, $centerUser, $attributes, $routineExercises ?? [
            [$this->squat, null],
            [$this->legCurl, [[RoutineSetType::MAIN, 40, 15], [RoutineSetType::MAIN, 40, 15]]],
        ]);
    }

    // 운동 order, 세트 order 순으로 놓은 루틴 세트
    private function getRoutineSets(Routine $routine)
    {
        return $routine->fresh()->getOrderedRoutineSets();
    }

    private function createWorkout(Routine $routine, string $startedAt, ?string $endedAt = null, array $attributes = []): Workout
    {
        return Workout::factory()->create(['routine_id' => $routine->id, 'started_at' => $startedAt, 'ended_at' => $endedAt, ...$attributes]);
    }

    private function startRoutine(Routine $routine)
    {
        return $this->json('post', '/api/workouts', ['routine_id' => $routine->id]);
    }

    private function completeSet(Workout $workout, RoutineSet $routineSet, array $overrides = [])
    {
        return $this->json('post', "/api/workouts/{$workout->id}/sets", [
            'routine_set_id' => $routineSet->id,
            'weight' => (float) $routineSet->weight,
            'reps' => $routineSet->reps,
            ...$overrides,
        ]);
    }

    // ─────────────────────────────────────────────────────────────
    // 루틴 시작
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_루틴을_시작할_수_있다()
    {
        $response = $this->startRoutine($this->routine)
            ->assertStatus(200)
            ->assertJsonPath('data.routine_id', $this->routine->id)
            ->assertJsonPath('data.started_at', '2026-05-12 19:30:00')
            ->assertJsonPath('data.ended_at', null)
            ->assertJsonPath('data.routine.title', '화요일 하체 데이')
            ->assertJsonPath('data.routine.routine_exercises.0.exercise.name', '바벨 백 스쿼트')
            ->assertJsonCount(4, 'data.routine.routine_exercises.0.routine_sets')
            ->assertJsonCount(0, 'data.workout_sets')
            // 첫 운동의 첫 세트부터 한다
            ->assertJsonPath('data.current_routine_set_id', $this->getRoutineSets($this->routine)->first()->id);

        $this->assertDatabaseHas('workouts', [
            'id' => $response->json('data.id'),
            'center_id' => $this->gangnam->id,
            'center_user_id' => $this->leeJihoon->id,
            'routine_id' => $this->routine->id,
            'started_at' => '2026-05-12 19:30:00',
            'ended_at' => null,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_루틴_없이_운동을_시작할_수_있다()
    {
        // Figma 수정본 홈 [운동 시작] -> 운동 시작! 모달 -> 나의 운동 (860:17069)
        $response = $this->json('post', '/api/workouts')
            ->assertStatus(200)
            ->assertJsonPath('data.routine_id', null)
            ->assertJsonPath('data.routine', null)
            ->assertJsonPath('data.current_routine_set_id', null)
            ->assertJsonPath('data.types', null)
            ->assertJsonPath('data.started_at', '2026-05-12 19:30:00');
        $workoutId = $response->json('data.id');
        $this->assertDatabaseHas('workouts', ['id' => $workoutId, 'center_user_id' => $this->leeJihoon->id, 'routine_id' => null, 'ended_at' => null]);

        // 다시 눌러도 진행 중인 운동을 돌려준다
        $this->travel(5)->minutes();
        $this->json('post', '/api/workouts')->assertStatus(200)->assertJsonPath('data.id', $workoutId);
        $this->assertEquals(1, Workout::query()->count());

        // 홈 운동 카드는 운동 중이고 루틴이 없다
        $this->json('get', '/api/workouts/today')
            ->assertStatus(200)
            ->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS)
            ->assertJsonPath('data.workout.id', $workoutId)
            ->assertJsonPath('data.workout.routine_id', null)
            ->assertJsonPath('data.workout.elapsed_seconds', 300);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_루틴_없이_시작한_운동에서_루틴을_시작하면_그_운동에_루틴이_붙는다()
    {
        $workoutId = $this->json('post', '/api/workouts')->assertStatus(200)->json('data.id');
        $this->travel(10)->minutes();

        $this->startRoutine($this->routine)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $workoutId)
            ->assertJsonPath('data.routine_id', $this->routine->id)
            ->assertJsonPath('data.started_at', '2026-05-12 19:30:00')
            ->assertJsonPath('data.current_routine_set_id', $this->getRoutineSets($this->routine)->first()->id);

        $this->assertEquals(1, Workout::query()->count());

        // 루틴이 붙은 뒤 다른 루틴을 시작하면 전처럼 하던 운동을 끝내고 새 운동을 만든다 (사용자 지시 11-24)
        $otherRoutine = $this->createRoutine($this->leeJihoon, ['title' => '목요일 상체 데이']);
        $newWorkoutId = $this->startRoutine($otherRoutine)->assertStatus(200)->json('data.id');
        $this->assertNotEquals($workoutId, $newWorkoutId);
        $this->assertNotNull(Workout::query()->find($workoutId)->ended_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_기록을_저장하면_운동이_끝나고_운동_부위와_유형이_남는다()
    {
        $workoutId = $this->json('post', '/api/workouts')->assertStatus(200)->json('data.id');
        $this->travel(24)->minutes();
        $this->travel(12)->seconds();

        // 고른 순서와 상관없이 Figma 목록 순서로 남는다
        $this->json('post', "/api/workouts/{$workoutId}/record", ['types' => [WorkoutType::CARDIO, WorkoutType::LOWER]])
            ->assertStatus(200)
            ->assertJsonPath('data.ended_at', '2026-05-12 19:54:12')
            ->assertJsonPath('data.elapsed_seconds', 1452)
            ->assertJsonPath('data.types', [WorkoutType::LOWER, WorkoutType::CARDIO]);

        // 홈 운동 카드는 운동 완료이고, [기록 보기] 가 갈 운동은 루틴 없이 한 이 운동이다
        $this->json('get', '/api/workouts/today')
            ->assertJsonPath('data.status', WorkoutStatus::ENDED)
            ->assertJsonPath('data.ended_workout_id', $workoutId)
            ->assertJsonPath('data.ended_workout_routine_id', null);

        // 루틴 없이 한 운동도 운동 기록 화면이 진행 상황을 받는다 (루틴은 null)
        $this->json('get', "/api/workouts/{$workoutId}")
            ->assertStatus(200)
            ->assertJsonPath('data.routine', null)
            ->assertJsonPath('data.current_routine_set_id', null)
            ->assertJsonPath('data.types', [WorkoutType::LOWER, WorkoutType::CARDIO]);

        // 끝난 운동은 다시 저장하면 부위, 유형만 바뀌고 끝난 시각은 그대로다
        $this->travel(5)->minutes();
        $this->json('post', "/api/workouts/{$workoutId}/record", ['types' => [WorkoutType::CORE]])
            ->assertStatus(200)
            ->assertJsonPath('data.ended_at', '2026-05-12 19:54:12')
            ->assertJsonPath('data.types', [WorkoutType::CORE]);

        // 루틴의 마지막 세트로 끝난 운동도 부위, 유형을 남긴다
        $routineWorkout = $this->createWorkout($this->routine, '2026-05-12 18:00:00', '2026-05-12 18:40:00');
        $this->json('post', "/api/workouts/{$routineWorkout->id}/record", ['types' => [WorkoutType::LOWER]])
            ->assertStatus(200)
            ->assertJsonPath('data.ended_at', '2026-05-12 18:40:00')
            ->assertJsonPath('data.types', [WorkoutType::LOWER]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_부위나_유형을_고르지_않으면_운동_기록을_저장할_수_없다()
    {
        $workoutId = $this->json('post', '/api/workouts')->assertStatus(200)->json('data.id');

        $this->json('post', "/api/workouts/{$workoutId}/record", [])->assertStatus(422)->assertJsonValidationErrors('types');
        $this->json('post', "/api/workouts/{$workoutId}/record", ['types' => []])->assertStatus(422)->assertJsonValidationErrors('types');
        $this->json('post', "/api/workouts/{$workoutId}/record", ['types' => ['YOGA']])->assertStatus(422)->assertJsonValidationErrors('types.0');
        $this->json('post', "/api/workouts/{$workoutId}/record", ['types' => [WorkoutType::CORE, WorkoutType::CORE]])->assertStatus(422)->assertJsonValidationErrors('types.0');

        $this->assertEquals([null, null], [Workout::query()->find($workoutId)->ended_at, Workout::query()->find($workoutId)->types]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_운동_기록을_저장할_수_없다()
    {
        $otherRoutine = $this->createRoutine($this->parkJiyoung);
        $otherWorkout = $this->createWorkout($otherRoutine, '2026-05-12 19:00:00');

        $this->json('post', "/api/workouts/{$otherWorkout->id}/record", ['types' => [WorkoutType::LOWER]])
            ->assertStatus(403)
            ->assertJsonPath('message', '본인 운동만 바꿀 수 있습니다.');

        $this->assertEquals([null, null], [$otherWorkout->fresh()->ended_at, $otherWorkout->fresh()->types]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘_시작한_같은_루틴을_이어서_할_수_있다()
    {
        $todayWorkout = $this->createWorkout($this->routine, '2026-05-12 09:00:00');
        WorkoutSet::factory()->create(['workout_id' => $todayWorkout->id, 'routine_set_id' => $this->getRoutineSets($this->routine)->first()->id]);

        // 새로 만들지 않고 오늘 시작한 운동을 돌려준다. 마친 세트와 지금 세트가 그대로다
        $this->startRoutine($this->routine)
            ->assertStatus(200)
            ->assertJsonPath('data.id', $todayWorkout->id)
            ->assertJsonPath('data.started_at', '2026-05-12 09:00:00')
            ->assertJsonCount(1, 'data.workout_sets')
            ->assertJsonPath('data.current_routine_set_id', $this->getRoutineSets($this->routine)[1]->id);
        $this->assertEquals(1, Workout::query()->count());

        // 어제 시작해 끝내지 않은 운동은 이어지지 않고 새 운동이 생긴다
        $yesterdayRoutine = $this->createRoutine($this->leeJihoon);
        $yesterdayWorkout = $this->createWorkout($yesterdayRoutine, '2026-05-11 23:50:00');
        $newWorkoutId = $this->startRoutine($yesterdayRoutine)->assertStatus(200)->assertJsonCount(0, 'data.workout_sets')->json('data.id');
        $this->assertNotEquals($yesterdayWorkout->id, $newWorkoutId);

        // 오늘 끝낸 운동도 이어지지 않는다
        $endedRoutine = $this->createRoutine($this->leeJihoon);
        $endedWorkout = $this->createWorkout($endedRoutine, '2026-05-12 07:00:00', '2026-05-12 07:50:00');
        $this->assertNotEquals($endedWorkout->id, $this->startRoutine($endedRoutine)->assertStatus(200)->json('data.id'));

        // 이어서 한 화요일 하체 데이만 운동이 하나다
        $this->assertEquals(5, Workout::query()->count());
        $this->assertEquals(1, Workout::query()->where('routine_id', $this->routine->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_루틴을_시작하면_오늘_진행_중인_운동이_끝난다()
    {
        // 오늘 시작해 바벨 백 스쿼트 SET 1 을 마치고 19:20 에 멈춘 운동. 지금은 19:30 이다
        $otherRoutine = $this->createRoutine($this->leeJihoon, ['title' => '상체 데이']);
        $todayWorkout = $this->createWorkout($otherRoutine, '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:20:00']);
        WorkoutSet::factory()->create(['workout_id' => $todayWorkout->id, 'routine_set_id' => $this->getRoutineSets($otherRoutine)->first()->id]);
        // 끝내지 않을 운동: 어제 시작해 끝내지 않은 운동, 같은 센터 다른 회원의 오늘 운동, 지금 센터가 아닌 명부 행(역삼점)의 오늘 운동
        $yesterdayWorkout = $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-11 23:50:00');
        $otherUserWorkout = $this->createWorkout($this->createRoutine($this->parkJiyoung), '2026-05-12 19:00:00');
        $yeoksamWorkout = $this->createWorkout($this->createRoutine($this->leeJihoonYeoksam), '2026-05-12 08:00:00');

        $newWorkoutId = $this->startRoutine($this->routine)->assertStatus(200)->assertJsonPath('data.ended_at', null)->json('data.id');

        // 하던 운동은 [운동 종료] 처럼 멈춘 시간을 더하고 끝난다. 남은 세트는 기록하지 않는다
        $this->assertNotEquals($todayWorkout->id, $newWorkoutId);
        $this->assertDatabaseHas('workouts', ['id' => $todayWorkout->id, 'ended_at' => '2026-05-12 19:30:00', 'paused_at' => null, 'paused_seconds' => 600]);
        $this->assertEquals(1, WorkoutSet::query()->where('workout_id', $todayWorkout->id)->count());

        foreach ([$yesterdayWorkout, $otherUserWorkout, $yeoksamWorkout] as $workout) {
            $this->assertNull($workout->fresh()->ended_at);
        }

        // 홈 운동 카드는 새 운동을 그린다
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS)->assertJsonPath('data.workout.id', $newWorkoutId);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_같은_루틴을_다시_시작하면_하던_운동을_끝내지_않고_이어서_한다()
    {
        $todayWorkout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        $this->startRoutine($this->routine)->assertStatus(200)->assertJsonPath('data.id', $todayWorkout->id)->assertJsonPath('data.ended_at', null);

        $this->assertNull($todayWorkout->fresh()->ended_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_루틴을_시작할_수_없다()
    {
        // 같은 센터 다른 회원의 루틴, 같은 회원의 다른 센터 명부 행 루틴, 없는 루틴
        $otherRoutineIds = [$this->createRoutine($this->parkJiyoung)->id, $this->createRoutine($this->leeJihoonYeoksam)->id, 999999];

        foreach ($otherRoutineIds as $routineId) {
            $this->json('post', '/api/workouts', ['routine_id' => $routineId])
                ->assertStatus(403)
                ->assertJsonPath('message', '본인 루틴만 시작할 수 있습니다.');
        }

        $this->assertEquals(0, Workout::query()->count());
        // 루틴을 비우면 루틴 없이 시작하는 운동이라(홈 [운동 시작]) 숫자가 아닌 값만 막는다
        $this->json('post', '/api/workouts', ['routine_id' => 'abc'])->assertStatus(422)->assertJsonValidationErrors('routine_id');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_임시저장된_루틴을_시작할_수_없다()
    {
        $draft = $this->createRoutine($this->leeJihoon, ['body_part' => null, 'difficulty' => null, 'target_minutes' => null, 'is_draft' => 1]);

        $this->startRoutine($draft)->assertStatus(403)->assertJsonPath('message', '본인 루틴만 시작할 수 있습니다.');

        $this->assertEquals(0, Workout::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자가_지운_루틴을_시작할_수_없다()
    {
        $this->routine->delete();

        $this->startRoutine($this->routine)->assertStatus(403)->assertJsonPath('message', '본인 루틴만 시작할 수 있습니다.');

        $this->assertEquals(0, Workout::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동이_없는_루틴을_시작할_수_없다()
    {
        $emptyRoutine = $this->createRoutine($this->leeJihoon, ['title' => '상체 집중 루틴'], []);

        $this->startRoutine($emptyRoutine)->assertStatus(403)->assertJsonPath('message', '운동이 없는 루틴입니다.');

        $this->assertEquals(0, Workout::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_루틴을_시작할_수_없다()
    {
        // 지금 센터가 없다, 지금 센터에 이어진 명부 행이 없다
        $otherCenter = Center::factory()->create();

        foreach ([null, $otherCenter->id] as $centerId) {
            $this->user->update(['center_id' => $centerId]);

            $this->startRoutine($this->routine)->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }

        $this->assertEquals(0, Workout::query()->count());
    }

    // ─────────────────────────────────────────────────────────────
    // 운동 진행 상황
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_진행_중인_운동을_조회할_수_있다()
    {
        $routineSets = $this->getRoutineSets($this->routine);
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        foreach ($routineSets->take(2) as $routineSet) {
            WorkoutSet::factory()->create(['workout_id' => $workout->id, 'routine_set_id' => $routineSet->id]);
        }

        $response = $this->json('get', "/api/workouts/{$workout->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $workout->id)
            ->assertJsonPath('data.routine.title', '화요일 하체 데이')
            ->assertJsonPath('data.routine.routine_exercises.1.exercise.name', '레그 컬')
            ->assertJsonCount(2, 'data.routine.routine_exercises.1.routine_sets')
            ->assertJsonCount(2, 'data.workout_sets')
            ->assertJsonPath('data.current_routine_set_id', $routineSets[2]->id);

        $this->assertEquals([$routineSets[0]->id, $routineSets[1]->id], collect($response->json('data.workout_sets'))->pluck('routine_set_id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_운동_기록을_조회할_수_없다()
    {
        $otherWorkout = $this->createWorkout($this->createRoutine($this->parkJiyoung), '2026-05-12 19:00:00');
        // 지금 센터가 아닌 명부 행의 운동 기록
        $yeoksamWorkout = $this->createWorkout($this->createRoutine($this->leeJihoonYeoksam), '2026-05-10 19:00:00');

        foreach ([$otherWorkout, $yeoksamWorkout] as $workout) {
            $this->json('get', "/api/workouts/{$workout->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '본인 운동 기록만 볼 수 있습니다.');
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 오늘 운동 상태 (홈 운동 카드 뱃지)
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘_시작한_운동이_없으면_운동_전이다()
    {
        $this->json('get', '/api/workouts/today')->assertStatus(200)->assertJsonPath('data.status', WorkoutStatus::BEFORE);

        // 어제 시작해 끝내지 않은 운동은 루틴 시작이 이어 주지 않는다. 어제 끝낸 운동
        $this->createWorkout($this->routine, '2026-05-11 23:50:00');
        $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-11 07:00:00', '2026-05-11 07:50:00');
        // 같은 센터 다른 회원의 오늘 운동, 지금 센터가 아닌 명부 행(역삼점)의 오늘 운동
        $this->createWorkout($this->createRoutine($this->parkJiyoung), '2026-05-12 19:00:00');
        $this->createWorkout($this->createRoutine($this->leeJihoonYeoksam), '2026-05-12 08:00:00');

        $this->json('get', '/api/workouts/today')->assertStatus(200)->assertJsonPath('data.status', WorkoutStatus::BEFORE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘_시작해_끝내지_않은_운동이_있으면_운동_중이다()
    {
        // 끝내지 않은 운동이 있으면 그 뒤에 시작해 끝낸 운동이 있어도 운동 중이다. 자정에 시작한 운동도 오늘 운동이다
        $this->createWorkout($this->routine, '2026-05-12 00:00:00');
        $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-12 18:00:00', '2026-05-12 18:50:00');

        $this->json('get', '/api/workouts/today')->assertStatus(200)->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘_시작한_운동을_모두_끝냈으면_운동_완료다()
    {
        $this->createWorkout($this->routine, '2026-05-12 07:00:00', '2026-05-12 07:50:00');

        $this->json('get', '/api/workouts/today')->assertStatus(200)->assertJsonPath('data.status', WorkoutStatus::ENDED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_루틴을_시작하고_마지막_세트를_마치면_오늘_운동_상태가_바뀐다()
    {
        $workoutId = $this->startRoutine($this->routine)->assertStatus(200)->json('data.id');
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS);

        $workout = Workout::query()->find($workoutId);
        foreach ($this->getRoutineSets($this->routine) as $routineSet) {
            $this->completeSet($workout, $routineSet)->assertStatus(200);
        }

        $this->assertNotNull($workout->fresh()->ended_at);
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::ENDED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_오늘_운동_상태가_운동_전이다()
    {
        // 홈에 들어올 때마다 부르는 뱃지라 실패 알림을 띄우지 않는다. 지금 센터가 없다, 지금 센터에 이어진 명부 행이 없다
        $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        CheckIn::factory()->create(['center_user_id' => $this->leeJihoon->id]);
        $otherCenter = Center::factory()->create();

        foreach ([null, $otherCenter->id] as $centerId) {
            $this->user->update(['center_id' => $centerId]);

            $this->json('get', '/api/workouts/today')->assertStatus(200)->assertJsonPath('data.status', WorkoutStatus::BEFORE)->assertJsonPath('data.is_checked_in', 0);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘_운동과_같이_지금_센터에_오늘_출석했는지_받는다()
    {
        // 회원앱 비콘 체크인은 운동 중이고 오늘 출석이 없을 때만 비콘을 찾는다 (AppBeaconCheckIn, 사용자 지시 12-15)
        // 어제 출석, 지금 센터가 아닌 명부 행(역삼점)의 오늘 출석, 같은 센터 다른 회원의 오늘 출석은 오늘 출석이 아니다
        $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        CheckIn::factory()->daysAgo(1)->create(['center_user_id' => $this->leeJihoon->id]);
        CheckIn::factory()->create(['center_user_id' => $this->leeJihoonYeoksam->id]);
        CheckIn::factory()->create(['center_user_id' => $this->parkJiyoung->id]);

        $this->json('get', '/api/workouts/today')->assertStatus(200)->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS)->assertJsonPath('data.is_checked_in', 0);

        // 운동을 시작하고 걸어 들어와 비콘으로 입장했다
        CheckIn::factory()->at(Carbon::parse('2026-05-12 19:05:00'))->create(['center_user_id' => $this->leeJihoon->id]);

        $this->json('get', '/api/workouts/today')->assertStatus(200)->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS)->assertJsonPath('data.is_checked_in', 1);
    }

    // ─────────────────────────────────────────────────────────────
    // 세트 완료
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_세트를_완료하고_실제_무게와_횟수를_남길_수_있다()
    {
        $routineSets = $this->getRoutineSets($this->routine);
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        // 목표(60kg 12회)와 다른 실제 수행한 값
        $response = $this->completeSet($workout, $routineSets[0], ['weight' => 62.5, 'reps' => 10])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $workout->id)
            ->assertJsonCount(1, 'data.workout_sets')
            ->assertJsonPath('data.workout_sets.0.routine_set_id', $routineSets[0]->id)
            ->assertJsonPath('data.workout_sets.0.exercise_id', $this->squat->id)
            ->assertJsonPath('data.workout_sets.0.weight', 62.5)
            ->assertJsonPath('data.workout_sets.0.reps', 10)
            ->assertJsonPath('data.ended_at', null)
            // 다음 세트로 넘어간다
            ->assertJsonPath('data.current_routine_set_id', $routineSets[1]->id);

        $this->assertDatabaseHas('workout_sets', ['id' => $response->json('data.workout_sets.0.id'), 'workout_id' => $workout->id, 'routine_set_id' => $routineSets[0]->id, 'exercise_id' => $this->squat->id, 'weight' => 62.5, 'reps' => 10]);

        // 목표값은 그대로다
        $this->assertEquals([60.0, 12], [(float) $routineSets[0]->fresh()->weight, $routineSets[0]->fresh()->reps]);

        // 운동이 바뀌는 세트 (바벨 백 스쿼트 SET 4 다음은 레그 컬 SET 1)
        foreach ($routineSets->slice(1, 3) as $routineSet) {
            $this->completeSet($workout, $routineSet)->assertStatus(200);
        }
        $this->completeSet($workout, $routineSets[4])
            ->assertStatus(200)
            ->assertJsonPath('data.workout_sets.4.exercise_id', $this->legCurl->id)
            ->assertJsonPath('data.current_routine_set_id', $routineSets[5]->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_마지막_세트를_완료하면_운동이_끝난다()
    {
        $routineSets = $this->getRoutineSets($this->routine);
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        // 순서와 상관없이 루틴의 모든 세트에 기록이 생기면 끝난다 (레그 컬 SET 2 를 먼저 했다)
        $this->completeSet($workout, $routineSets[5])->assertStatus(200)->assertJsonPath('data.current_routine_set_id', $routineSets[0]->id);

        foreach ($routineSets->slice(0, 4) as $routineSet) {
            $this->completeSet($workout, $routineSet)->assertStatus(200)->assertJsonPath('data.ended_at', null);
        }

        $this->travelTo(Carbon::parse('2026-05-12 19:48:00'));

        $this->completeSet($workout, $routineSets[4])
            ->assertStatus(200)
            ->assertJsonPath('data.ended_at', '2026-05-12 19:48:00')
            ->assertJsonPath('data.current_routine_set_id', null)
            ->assertJsonCount(6, 'data.workout_sets');

        $this->assertEquals('2026-05-12 19:48:00', $workout->fresh()->ended_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_중에_트레이너가_더한_세트까지_마쳐야_운동이_끝난다()
    {
        $routineSets = $this->getRoutineSets($this->routine);
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        foreach ($routineSets->slice(0, 5) as $routineSet) {
            $this->completeSet($workout, $routineSet)->assertStatus(200);
        }

        // 트레이너가 레그 컬 SET 3 을 더했다. 지금 루틴의 세트로 센다
        $addedSet = RoutineSet::factory()->create(['routine_exercise_id' => $routineSets[5]->routine_exercise_id, 'order' => 3, 'type' => RoutineSetType::MAIN, 'weight' => 40, 'reps' => 15]);

        $this->completeSet($workout, $routineSets[5])->assertStatus(200)->assertJsonPath('data.ended_at', null)->assertJsonPath('data.current_routine_set_id', $addedSet->id);
        $this->completeSet($workout, $addedSet)->assertStatus(200)->assertJsonPath('data.current_routine_set_id', null);

        $this->assertNotNull($workout->fresh()->ended_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너가_남은_세트를_모두_빼면_운동이_끝나고_새로_시작할_수_있다()
    {
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->trainer->id]);
        TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $this->leeJihoon->id]);
        PtTicket::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->trainer->id]);

        $routineSets = $this->getRoutineSets($this->routine);
        // 오늘 운동은 바벨 백 스쿼트 4세트를 마쳤고, 어제 끝내지 않은 운동은 바벨 백 스쿼트 SET 1 만 마쳤다
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        foreach ($routineSets->take(4) as $routineSet) {
            WorkoutSet::factory()->create(['workout_id' => $workout->id, 'routine_set_id' => $routineSet->id]);
        }
        $yesterdayWorkout = $this->createWorkout($this->routine, '2026-05-11 19:00:00');
        WorkoutSet::factory()->create(['workout_id' => $yesterdayWorkout->id, 'routine_set_id' => $routineSets[0]->id]);

        // 트레이너가 운동 중에 기록이 없는 레그 컬을 뺐다
        $form = $this->updateFormOf($this->routine);
        array_pop($form['routine_exercises']);
        $this->actingAs($this->trainer)->json('patch', "/api/trainer/routines/{$this->routine->id}", $form)->assertStatus(200);

        // 남은 세트가 없는 오늘 운동은 끝나고, 세트가 남은 어제 운동은 그대로다
        $this->actingAs($this->user)
            ->json('get', "/api/workouts/{$workout->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.ended_at', '2026-05-12 19:30:00')
            ->assertJsonPath('data.current_routine_set_id', null);
        $this->assertNull($yesterdayWorkout->fresh()->ended_at);

        // 같은 날 같은 루틴을 다시 시작하면 새 운동이 생긴다
        $newWorkoutId = $this->startRoutine($this->routine)->assertStatus(200)->assertJsonPath('data.current_routine_set_id', $routineSets[0]->id)->json('data.id');
        $this->assertNotEquals($workout->id, $newWorkoutId);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_운동에_세트를_남길_수_없다()
    {
        $otherRoutine = $this->createRoutine($this->parkJiyoung);
        $otherWorkout = $this->createWorkout($otherRoutine, '2026-05-12 19:00:00');

        $this->completeSet($otherWorkout, $this->getRoutineSets($otherRoutine)->first())
            ->assertStatus(403)
            ->assertJsonPath('message', '본인 운동 기록만 남길 수 있습니다.');

        $this->assertEquals(0, WorkoutSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_헬스장이_아닌_명부_행의_운동에_세트를_남길_수_없다()
    {
        // 역삼점에서 시작한 운동. 지금 센터는 강남점이다 (정해야할것 09-K)
        $yeoksamRoutine = $this->createRoutine($this->leeJihoonYeoksam);
        $yeoksamWorkout = $this->createWorkout($yeoksamRoutine, '2026-05-12 18:00:00');

        $this->completeSet($yeoksamWorkout, $this->getRoutineSets($yeoksamRoutine)->first())
            ->assertStatus(403)
            ->assertJsonPath('message', '본인 운동 기록만 남길 수 있습니다.');

        $this->assertEquals(0, WorkoutSet::query()->count());
        $this->assertNull($yeoksamWorkout->fresh()->ended_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자가_루틴을_지워도_진행_중인_운동의_세트를_마칠_수_있다()
    {
        // 루틴은 soft delete 라 구성 운동과 세트가 남아 진행 중 운동을 끝낼 수 있다 (새로 시작만 막힌다)
        $routineSets = $this->getRoutineSets($this->routine);
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        $this->routine->delete();

        foreach ($routineSets->take(5) as $routineSet) {
            $this->completeSet($workout, $routineSet)->assertStatus(200)->assertJsonPath('data.ended_at', null);
        }

        $this->completeSet($workout, $routineSets->last())->assertStatus(200)->assertJsonPath('data.ended_at', '2026-05-12 19:30:00');
        $this->startRoutine($this->routine)->assertStatus(403)->assertJsonPath('message', '본인 루틴만 시작할 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_끝난_운동에_세트를_남길_수_없다()
    {
        $routineSets = $this->getRoutineSets($this->routine);
        // 트레이너가 세트를 더하기 전에 끝난 운동
        $workout = $this->createWorkout($this->routine, '2026-05-12 18:00:00', '2026-05-12 18:50:00');

        $this->completeSet($workout, $routineSets->first())
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 끝난 운동입니다.');

        $this->assertEquals(0, WorkoutSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_루틴의_세트를_남길_수_없다()
    {
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        // 같은 회원의 다른 루틴 세트
        $otherRoutineSet = $this->getRoutineSets($this->createRoutine($this->leeJihoon))->first();

        $this->completeSet($workout, $otherRoutineSet)->assertStatus(403)->assertJsonPath('message', '이 루틴의 세트가 아닙니다.');
        $this->json('post', "/api/workouts/{$workout->id}/sets", ['routine_set_id' => 999999, 'weight' => 60, 'reps' => 12])
            ->assertStatus(403)
            ->assertJsonPath('message', '이 루틴의 세트가 아닙니다.');

        $this->assertEquals(0, WorkoutSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_같은_세트를_두_번_완료할_수_없다()
    {
        $routineSet = $this->getRoutineSets($this->routine)->first();
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        $this->completeSet($workout, $routineSet)->assertStatus(200);
        $this->completeSet($workout, $routineSet, ['weight' => 65, 'reps' => 8])
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 완료한 세트입니다.');

        // 처음 남긴 값만 있다
        $this->assertEquals([[60.0, 12]], WorkoutSet::query()->get()->map(fn (WorkoutSet $workoutSet) => [(float) $workoutSet->weight, $workoutSet->reps])->all());

        /*
         * 두 요청이 동시에 오면 운동 행 lockForUpdate 로 줄을 세우고 unique (workout_id, routine_set_id) 가 마지막으로 막는다.
         * 테스트 DB 가 SQLite 라 동시 요청은 재현되지 않아 여기서는 DB 제약만 본다. MySQL 에서 같은 세트 완료를 두 번 동시에 보내 한 줄만 남는지 확인한다
         */
        $this->expectException(QueryException::class);
        WorkoutSet::query()->create(['workout_id' => $workout->id, 'routine_set_id' => $routineSet->id, 'exercise_id' => $this->squat->id, 'weight' => 60, 'reps' => 12]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_범위를_넘는_값으로_세트를_남길_수_없다()
    {
        $routineSet = $this->getRoutineSets($this->routine)->first();
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        $invalidValues = [
            'routine_set_id' => [null, '첫 세트'],
            // 무게는 0 ~ 999.9kg 를 소수 첫째 자리까지 받는다 (정해야할것 09-D)
            'weight' => [null, -0.5, 1000, 62.55, '60kg'],
            'reps' => [null, -1, 1000, 8.5],
        ];

        foreach ($invalidValues as $field => $values) {
            foreach ($values as $value) {
                $this->completeSet($workout, $routineSet, [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, WorkoutSet::query()->count());

        // 맨몸(0kg), 끝 값은 받는다
        $this->completeSet($workout, $routineSet, ['weight' => 0, 'reps' => 999])->assertStatus(200)->assertJsonPath('data.workout_sets.0.weight', 0);
        $this->completeSet($workout, $this->getRoutineSets($this->routine)[1], ['weight' => 999.9, 'reps' => 0])->assertStatus(200)->assertJsonPath('data.workout_sets.1.weight', 999.9);
    }

    // ─────────────────────────────────────────────────────────────
    // 일시정지, 다시 시작, 운동 종료
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동을_멈추면_멈춘_동안_운동_시간이_늘지_않는다()
    {
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        // 19:30 에 멈춘다. 30분 운동했다
        $this->json('post', "/api/workouts/{$workout->id}/pause")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $workout->id)
            ->assertJsonPath('data.paused_at', '2026-05-12 19:30:00')
            ->assertJsonPath('data.elapsed_seconds', 1800);

        // 10분 멈춰 둔 동안 운동 시간은 그대로다
        $this->travelTo(Carbon::parse('2026-05-12 19:40:00'));
        $this->json('get', "/api/workouts/{$workout->id}")->assertJsonPath('data.elapsed_seconds', 1800);

        // 다시 시작하면 멈춘 10분을 빼고 이어 센다
        $this->json('post', "/api/workouts/{$workout->id}/resume")
            ->assertStatus(200)
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.elapsed_seconds', 1800);
        $this->assertDatabaseHas('workouts', ['id' => $workout->id, 'paused_at' => null, 'paused_seconds' => 600]);

        $this->travelTo(Carbon::parse('2026-05-12 19:45:00'));
        $this->json('get', "/api/workouts/{$workout->id}")->assertJsonPath('data.elapsed_seconds', 2100);

        // 두 번째로 5분 멈추면 멈춘 시간이 더해진다
        $this->json('post', "/api/workouts/{$workout->id}/pause")->assertStatus(200);
        $this->travelTo(Carbon::parse('2026-05-12 19:50:00'));
        $this->json('post', "/api/workouts/{$workout->id}/resume")->assertStatus(200);
        $this->assertEquals(900, $workout->fresh()->paused_seconds);

        $this->travelTo(Carbon::parse('2026-05-12 20:00:00'));
        $this->json('get', "/api/workouts/{$workout->id}")->assertJsonPath('data.elapsed_seconds', 3600 - 900);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이미_멈춘_운동을_다시_멈추거나_멈추지_않은_운동을_다시_시작할_수_없다()
    {
        $pausedWorkout = $this->createWorkout($this->routine, '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:20:00', 'paused_seconds' => 120]);
        $runningWorkout = $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-12 19:10:00', null, ['paused_seconds' => 120]);

        $this->json('post', "/api/workouts/{$pausedWorkout->id}/pause")->assertStatus(403)->assertJsonPath('message', '이미 멈춘 운동입니다.');
        $this->json('post', "/api/workouts/{$runningWorkout->id}/resume")->assertStatus(403)->assertJsonPath('message', '멈추지 않은 운동입니다.');

        // 멈춘 시각과 멈춘 시간이 바뀌지 않는다
        $this->assertDatabaseHas('workouts', ['id' => $pausedWorkout->id, 'paused_at' => '2026-05-12 19:20:00', 'paused_seconds' => 120]);
        $this->assertDatabaseHas('workouts', ['id' => $runningWorkout->id, 'paused_at' => null, 'paused_seconds' => 120]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_멈춘_운동에_세트를_남기면_운동_시간을_다시_센다()
    {
        // 19:20 에 멈췄고 지금은 19:30 이다
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:20:00']);

        $this->completeSet($workout, $this->getRoutineSets($this->routine)->first())
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.workout_sets')
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.elapsed_seconds', 1200);

        $this->assertDatabaseHas('workouts', ['id' => $workout->id, 'paused_at' => null, 'paused_seconds' => 600]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_멈춘_운동에_남길_수_없는_세트를_보내면_멈춘_채로_둔다()
    {
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:20:00']);
        $otherRoutineSet = $this->getRoutineSets($this->createRoutine($this->leeJihoon))->first();

        $this->completeSet($workout, $otherRoutineSet)->assertStatus(403)->assertJsonPath('message', '이 루틴의 세트가 아닙니다.');

        $this->assertDatabaseHas('workouts', ['id' => $workout->id, 'paused_at' => '2026-05-12 19:20:00', 'paused_seconds' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동을_종료하면_남은_세트를_두고_운동이_끝난다()
    {
        $routineSets = $this->getRoutineSets($this->routine);
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        foreach ($routineSets->take(2) as $routineSet) {
            $this->completeSet($workout, $routineSet)->assertStatus(200);
        }

        $this->travelTo(Carbon::parse('2026-05-12 19:50:00'));

        $this->json('post', "/api/workouts/{$workout->id}/end")
            ->assertStatus(200)
            ->assertJsonPath('data.ended_at', '2026-05-12 19:50:00')
            ->assertJsonPath('data.elapsed_seconds', 3000)
            ->assertJsonCount(2, 'data.workout_sets');

        // 남은 4세트는 기록이 생기지 않는다
        $this->assertEquals(2, WorkoutSet::query()->where('workout_id', $workout->id)->count());
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::ENDED)->assertJsonPath('data.workout', null);

        // 시간이 지나도 끝난 운동의 운동 시간은 늘지 않는다
        $this->travelTo(Carbon::parse('2026-05-12 21:00:00'));
        $this->json('get', "/api/workouts/{$workout->id}")->assertJsonPath('data.elapsed_seconds', 3000);

        // 같은 날 같은 루틴을 다시 시작하면 새 운동이 생긴다
        $this->assertNotEquals($workout->id, $this->startRoutine($this->routine)->assertStatus(200)->json('data.id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_멈춘_운동을_종료하면_멈춘_시간을_빼고_끝난다()
    {
        // 19:20 에 멈췄고 지금은 19:30 이다
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:20:00']);

        $this->json('post', "/api/workouts/{$workout->id}/end")
            ->assertStatus(200)
            ->assertJsonPath('data.ended_at', '2026-05-12 19:30:00')
            ->assertJsonPath('data.paused_at', null)
            ->assertJsonPath('data.elapsed_seconds', 1200);

        $this->assertDatabaseHas('workouts', ['id' => $workout->id, 'ended_at' => '2026-05-12 19:30:00', 'paused_at' => null, 'paused_seconds' => 600]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_멈춘_운동이_트레이너가_남은_세트를_모두_빼서_끝나면_멈춘_시간을_빼고_끝난다()
    {
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->trainer->id]);
        TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $this->leeJihoon->id]);
        PtTicket::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->trainer->id]);

        // 바벨 백 스쿼트 4세트를 마치고 19:20 에 멈췄다
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:20:00']);
        foreach ($this->getRoutineSets($this->routine)->take(4) as $routineSet) {
            WorkoutSet::factory()->create(['workout_id' => $workout->id, 'routine_set_id' => $routineSet->id]);
        }

        // 트레이너가 19:30 에 기록이 없는 레그 컬을 뺐다
        $form = $this->updateFormOf($this->routine);
        array_pop($form['routine_exercises']);
        $this->actingAs($this->trainer)->json('patch', "/api/trainer/routines/{$this->routine->id}", $form)->assertStatus(200);

        $this->assertDatabaseHas('workouts', ['id' => $workout->id, 'ended_at' => '2026-05-12 19:30:00', 'paused_at' => null, 'paused_seconds' => 600]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_운동이나_지금_헬스장이_아닌_명부_행의_운동을_멈추거나_끝낼_수_없다()
    {
        $otherWorkout = $this->createWorkout($this->createRoutine($this->parkJiyoung), '2026-05-12 19:00:00');
        // 역삼점에서 시작한 운동. 지금 센터는 강남점이다 (정해야할것 09-K)
        $yeoksamWorkout = $this->createWorkout($this->createRoutine($this->leeJihoonYeoksam), '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:10:00']);

        foreach ([$otherWorkout, $yeoksamWorkout] as $workout) {
            foreach (['pause', 'resume', 'end'] as $action) {
                $this->json('post', "/api/workouts/{$workout->id}/{$action}")->assertStatus(403)->assertJsonPath('message', '본인 운동만 바꿀 수 있습니다.');
            }
        }

        $this->assertDatabaseHas('workouts', ['id' => $otherWorkout->id, 'ended_at' => null, 'paused_at' => null, 'paused_seconds' => 0]);
        $this->assertDatabaseHas('workouts', ['id' => $yeoksamWorkout->id, 'ended_at' => null, 'paused_at' => '2026-05-12 19:10:00', 'paused_seconds' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_끝난_운동을_멈추거나_다시_시작하거나_끝낼_수_없다()
    {
        $workout = $this->createWorkout($this->routine, '2026-05-12 18:00:00', '2026-05-12 18:50:00', ['paused_seconds' => 300]);

        foreach (['pause', 'resume', 'end'] as $action) {
            $this->json('post', "/api/workouts/{$workout->id}/{$action}")->assertStatus(403)->assertJsonPath('message', '이미 끝난 운동입니다.');
        }

        $this->assertDatabaseHas('workouts', ['id' => $workout->id, 'ended_at' => '2026-05-12 18:50:00', 'paused_at' => null, 'paused_seconds' => 300]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_중이면_오늘_운동에서_운동_타이머_카드_값을_받는다()
    {
        // 오늘 먼저 시작한 운동과 나중에 시작해 바벨 백 스쿼트 SET 1 을 마치고 19:20 에 멈춘 운동. 홈 카드는 나중에 시작한 운동을 그린다
        $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-12 08:00:00');
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00', null, ['paused_at' => '2026-05-12 19:20:00', 'paused_seconds' => 60]);
        WorkoutSet::factory()->create(['workout_id' => $workout->id, 'routine_set_id' => $this->getRoutineSets($this->routine)->first()->id]);

        $this->json('get', '/api/workouts/today')
            ->assertStatus(200)
            ->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS)
            ->assertJsonPath('data.workout.id', $workout->id)
            ->assertJsonPath('data.workout.started_at', '2026-05-12 19:00:00')
            ->assertJsonPath('data.workout.paused_at', '2026-05-12 19:20:00')
            ->assertJsonPath('data.workout.elapsed_seconds', 1200 - 60)
            ->assertJsonMissingPath('data.workout.set_count');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_완료면_오늘_운동에서_마지막에_끝낸_운동을_받는다()
    {
        // 오늘 끝낸 운동 둘 (나중에 시작했지만 먼저 끝낸 운동, 먼저 시작했지만 나중에 끝낸 운동). 어제 끝낸 운동, 다른 회원이 오늘 끝낸 운동은 보지 않는다
        $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-12 09:00:00', '2026-05-12 09:30:00');
        $lastEndedWorkout = $this->createWorkout($this->routine, '2026-05-12 08:00:00', '2026-05-12 10:00:00');
        $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-11 20:00:00', '2026-05-11 20:50:00');
        $this->createWorkout($this->createRoutine($this->parkJiyoung), '2026-05-12 18:00:00', '2026-05-12 19:00:00');

        $this->json('get', '/api/workouts/today')
            ->assertStatus(200)
            ->assertJsonPath('data.status', WorkoutStatus::ENDED)
            ->assertJsonPath('data.workout', null)
            ->assertJsonPath('data.ended_workout_id', $lastEndedWorkout->id)
            ->assertJsonPath('data.ended_workout_routine_id', $lastEndedWorkout->routine_id)
            ->assertJsonPath('data.ended_workout_has_types', 0)
            // 오늘 끝낸 운동 전부를 시작한 순서로 (어제, 다른 회원 것은 없다)
            ->assertJsonCount(2, 'data.ended_workouts')
            ->assertJsonPath('data.ended_workouts.0.id', $lastEndedWorkout->id);

        // 운동 기록에서 운동 부위, 유형을 저장한 운동이면 1 이다 ([기록 보기] 가 루틴 기록으로 간다. 0 이면 운동 기록으로 가서 다시 남긴다)
        $lastEndedWorkout->update(['types' => [WorkoutType::LOWER]]);
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.ended_workout_has_types', 1);

        // 다시 운동을 시작하면 운동 중이라 끝낸 운동 id 는 없다
        $this->createWorkout($this->createRoutine($this->leeJihoon), '2026-05-12 19:10:00');
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS)->assertJsonPath('data.ended_workout_id', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_중이_아니면_오늘_운동에서_운동_타이머_카드_값이_없다()
    {
        // 운동 전 (선택한 헬스장이 없을 때 포함). 끝낸 운동 id 도 없다
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::BEFORE)->assertJsonPath('data.workout', null)->assertJsonPath('data.ended_workout_id', null);
        $this->user->update(['center_id' => null]);
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::BEFORE)->assertJsonPath('data.workout', null)->assertJsonPath('data.ended_workout_id', null);
        $this->user->update(['center_id' => $this->gangnam->id]);

        // 운동 완료
        $this->createWorkout($this->routine, '2026-05-12 07:00:00', '2026-05-12 07:50:00');
        $this->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::ENDED)->assertJsonPath('data.workout', null);
    }

    // ─────────────────────────────────────────────────────────────
    // 데이터
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_운동_기록의_완료한_세트를_조회할_수_있다()
    {
        $routineSet = $this->getRoutineSets($this->routine)->first();
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');
        $this->completeSet($workout, $routineSet, ['weight' => 62.5, 'reps' => 10])->assertStatus(200);

        $data = $this->json('get', "/api/workouts/{$workout->id}")->assertStatus(200)->json('data');

        $this->assertEquals(['id', 'routine_id', 'started_at', 'ended_at', 'paused_at', 'elapsed_seconds', 'types', 'routine', 'workout_sets', 'current_routine_set_id'], array_keys($data));
        $this->assertEquals([$workout->id, $this->routine->id, '2026-05-12 19:00:00', null, null, 1800], [$data['id'], $data['routine_id'], $data['started_at'], $data['ended_at'], $data['paused_at'], $data['elapsed_seconds']]);

        $workoutSet = $data['workout_sets'][0];
        $this->assertEquals([$routineSet->id, $this->squat->id, 62.5, 10], [$workoutSet['routine_set_id'], $workoutSet['exercise_id'], $workoutSet['weight'], $workoutSet['reps']]);
        // 세트 완료 시각은 created_at 이다
        $this->assertTrue(Carbon::parse($workoutSet['created_at'])->equalTo(Carbon::parse('2026-05-12 19:30:00')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_운동_기록의_지금_세트를_조회할_수_있다()
    {
        // TestSeeder 상태: 이지훈 화요일 하체 데이의 지금 세트는 바벨 백 스쿼트 SET 3 이고, 모든 세트를 마친 운동은 null 이다
        config(['app.client_url' => 'http://localhost:3000']);
        $this->seed(DatabaseSeeder::class);

        $this->assertLeeJihoonWorkoutScreen();

        $completed = $this->getSeededWorkout('하체 집중 루틴', RoutineDifficulty::NOVICE);
        $this->actingAs($this->getSeededLeeJihoon())
            ->json('get', "/api/workouts/{$completed->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.current_routine_set_id', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_지금_세트는_운동_순서와_세트_순서를_따른다()
    {
        // 만든 순서와 화면 순서가 다르다: 운동은 레그 컬(2번째)을 먼저, 세트는 SET 2 를 먼저 만들었다
        $routine = Routine::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->trainer->id]);
        $legCurl = RoutineExercise::factory()->create(['routine_id' => $routine->id, 'exercise_id' => $this->legCurl->id, 'order' => 2]);
        $squat = RoutineExercise::factory()->create(['routine_id' => $routine->id, 'exercise_id' => $this->squat->id, 'order' => 1]);
        RoutineSet::factory()->create(['routine_exercise_id' => $legCurl->id, 'order' => 1]);
        $squatSecondSet = RoutineSet::factory()->create(['routine_exercise_id' => $squat->id, 'order' => 2]);
        $squatFirstSet = RoutineSet::factory()->create(['routine_exercise_id' => $squat->id, 'order' => 1]);

        $workoutId = $this->startRoutine($routine)->assertStatus(200)->assertJsonPath('data.current_routine_set_id', $squatFirstSet->id)->json('data.id');
        $workout = Workout::query()->findOrFail($workoutId);

        $this->completeSet($workout, $squatFirstSet)->assertStatus(200)->assertJsonPath('data.current_routine_set_id', $squatSecondSet->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_운동_기록의_루틴_제목을_조회할_수_있다()
    {
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        $this->json('get', "/api/workouts/{$workout->id}")->assertStatus(200)->assertJsonPath('data.routine.title', '화요일 하체 데이');

        // 관리자가 루틴을 지워도 운동 기록에서 제목이 보인다
        $this->routine->delete();
        $this->json('get', "/api/workouts/{$workout->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.routine.title', '화요일 하체 데이')
            ->assertJsonPath('data.routine.routine_exercises.0.exercise.name', '바벨 백 스쿼트');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_완료한_세트의_실제_무게와_횟수를_조회할_수_있다()
    {
        $routineSet = $this->getRoutineSets($this->routine)->first();
        $workout = $this->createWorkout($this->routine, '2026-05-12 19:00:00');

        $workoutSet = $this->completeSet($workout, $routineSet, ['weight' => '82.5', 'reps' => '7'])->assertStatus(200)->json('data.workout_sets.0');

        $this->assertEquals(['id', 'workout_id', 'routine_set_id', 'exercise_id', 'weight', 'reps', 'created_at'], array_keys($workoutSet));
        // 글자로 보내도 숫자로 내려간다
        $this->assertSame([$workout->id, $routineSet->id, $this->squat->id, 82.5, 7], [$workoutSet['workout_id'], $workoutSet['routine_set_id'], $workoutSet['exercise_id'], $workoutSet['weight'], $workoutSet['reps']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자정을_넘긴_운동은_6시간까지_홈에_남아_끝낼_수_있다()
    {
        $workout = $this->createWorkout($this->routine, '2026-05-12 23:00:00');
        $this->travelTo(Carbon::parse('2026-05-13 01:00:00'));
        $this->leeJihoon->checkIns()->create(['center_id' => $this->gangnam->id, 'checked_in_at' => '2026-05-12 22:50:00', 'checked_in_on' => '2026-05-12']);

        $this->actingAs($this->user)->json('get', '/api/workouts/today')
            ->assertJsonPath('data.status', WorkoutStatus::IN_PROGRESS)
            ->assertJsonPath('data.workout.id', $workout->id)
            ->assertJsonPath('data.is_checked_in', 1);
        $this->json('post', "/api/workouts/{$workout->id}/end")->assertStatus(200);
        $this->assertNotNull($workout->fresh()->ended_at);
        $this->assertSame('2026-05-13 01:00:00', (string) $this->leeJihoon->checkIns()->first()->checked_out_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 시작한_지_6시간이_지난_어제_운동은_진행_중으로_보지_않는다()
    {
        $this->createWorkout($this->routine, '2026-05-12 10:00:00');
        $this->travelTo(Carbon::parse('2026-05-13 01:00:00'));

        $this->actingAs($this->user)->json('get', '/api/workouts/today')->assertJsonPath('data.status', WorkoutStatus::BEFORE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자정을_넘겨_이어서_끝낸_운동은_오늘_끝낸_운동에_든다()
    {
        $this->travelTo(Carbon::parse('2026-05-13 01:00:00'));
        $workout = Workout::factory()->create(['center_user_id' => $this->leeJihoon->id, 'started_at' => '2026-05-12 23:00:00', 'ended_at' => '2026-05-13 01:00:00']);

        $this->assertSame($workout->id, Workout::findTodayLastEnded($this->leeJihoon)?->id);
        $this->assertSame([$workout->id], Workout::getTodayEnded($this->leeJihoon)->modelKeys());
    }
}
