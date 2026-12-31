<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\RoutineSetType;
use App\Enums\WorkoutType;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Exercise;
use App\Models\PtTicket;
use App\Models\Routine;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\Workout;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesRoutines;

/*
 * 04 체크인과 09 운동 기록: 회원이 운동을 끝내면 끝낸 시각이 그 운동을 시작한 날 출석의 퇴장으로 남는다 (사용자 결정 12-15).
 * 운동 기록 저장, 루틴의 마지막 세트, 운동 종료로 끝낸 운동만 남기고, 다른 루틴을 시작하거나 트레이너가 세트를 빼서 끝난 운동은 남기지 않는다.
 * 퇴장 뒤 30분 안에 운동을 다시 시작하면 퇴장을 지워 그 방문을 이어간다. 체크인 요청은 이어가지 않는다 (CheckInsTest).
 * Figma 의 오늘을 2026년 5월 12일 19:30 으로 둔다
 */
class WorkoutCheckOutsTest extends BaseTestCase
{
    use CreatesRoutines;

    private Center $gangnam;

    private Trainer $trainer;

    // 회원 이지훈($this->user)의 강남점 명부 행
    private CenterUser $leeJihoon;

    private Exercise $squat;

    private Exercise $legCurl;

    // 화요일 하체 데이: 바벨 백 스쿼트 4세트, 레그 컬 2세트
    private Routine $routine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-12 19:30:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->trainer = Trainer::factory()->create(['name' => '김민수', 'center_id' => $this->gangnam->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        $this->squat = Exercise::factory()->create(['name' => '바벨 백 스쿼트', 'equipment' => '스쿼트 랙 1·2', 'part' => BodyPart::LOWER]);
        $this->legCurl = Exercise::factory()->create(['name' => '레그 컬', 'equipment' => '시티드 레그컬', 'part' => BodyPart::LOWER]);

        $this->routine = $this->createRoutineWithSets($this->trainer, $this->leeJihoon, ['title' => '화요일 하체 데이'], [
            [$this->squat, null],
            [$this->legCurl, [[RoutineSetType::MAIN, 40, 15], [RoutineSetType::MAIN, 40, 15]]],
        ]);
    }

    // 오늘 출석. 퇴장 시각이 없으면 퇴장 전이다
    private function createCheckIn(string $checkedInAt, ?string $checkedOutAt = null): CheckIn
    {
        return CheckIn::factory()
            ->for($this->leeJihoon)
            ->at(Carbon::parse($checkedInAt), $checkedOutAt === null ? null : Carbon::parse($checkedOutAt))
            ->create();
    }

    // 입장 6시간 뒤 명령이 채운 자동 퇴장 출석
    private function createAutoCheckedOutCheckIn(string $checkedInAt): CheckIn
    {
        return CheckIn::factory()
            ->for($this->leeJihoon)
            ->at(Carbon::parse($checkedInAt), Carbon::parse($checkedInAt)->addHours(CheckIn::AUTO_CHECK_OUT_HOURS))
            ->autoCheckedOut()
            ->create();
    }

    // 홈 [운동 시작] 으로 시작한 운동 id
    private function startWorkout(): int
    {
        return $this->json('post', '/api/workouts')->assertStatus(200)->json('data.id');
    }

    // 나의 운동에서 루틴을 시작한 운동 id
    private function startRoutine(Routine $routine): int
    {
        return $this->json('post', '/api/workouts', ['routine_id' => $routine->id])->assertStatus(200)->json('data.id');
    }

    // 운동 기록 [운동 기록 저장]
    private function recordWorkout(int $workoutId, array $types = [WorkoutType::LOWER])
    {
        return $this->json('post', "/api/workouts/{$workoutId}/record", ['types' => $types])->assertStatus(200);
    }

    private function completeSets(int $workoutId, $routineSets): void
    {
        foreach ($routineSets as $routineSet) {
            $this->json('post', "/api/workouts/{$workoutId}/sets", [
                'routine_set_id' => $routineSet->id,
                'weight' => (float) $routineSet->weight,
                'reps' => $routineSet->reps,
            ])->assertStatus(200);
        }
    }

    private function assertCheckOut(CheckIn $checkIn, ?string $checkedOutAt, int $isAutoCheckedOut = 0): void
    {
        $checkIn->refresh();

        $this->assertEquals([$checkedOutAt, $isAutoCheckedOut], [$checkIn->checked_out_at, (int) $checkIn->is_auto_checked_out]);
    }

    // ─────────────────────────────────────────────────────────────
    // 운동을 끝내면 퇴장
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_기록을_저장해_운동을_끝내면_오늘_출석에_퇴장이_남는다()
    {
        $checkIn = $this->createCheckIn('2026-05-12 19:00:00');
        $workoutId = $this->startWorkout();

        // 운동하는 동안은 퇴장 전이다
        $this->travelTo(Carbon::parse('2026-05-12 20:00:00'));
        $this->assertCheckOut($checkIn, null);

        $this->travelTo(Carbon::parse('2026-05-12 20:10:00'));
        $this->recordWorkout($workoutId)->assertJsonPath('data.ended_at', '2026-05-12 20:10:00');

        $this->assertCheckOut($checkIn, '2026-05-12 20:10:00');
        $this->json('get', '/api/check-ins')
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $checkIn->id)
            ->assertJsonPath('data.0.checked_out_at', '2026-05-12 20:10:00')
            ->assertJsonPath('data.0.is_auto_checked_out', 0)
            ->assertJsonPath('data.0.duration_minutes', 70);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_루틴의_마지막_세트를_마치면_오늘_출석에_퇴장이_남는다()
    {
        $checkIn = $this->createCheckIn('2026-05-12 19:00:00');
        $workoutId = $this->startRoutine($this->routine);
        $routineSets = $this->routine->fresh()->getOrderedRoutineSets();

        $this->travelTo(Carbon::parse('2026-05-12 20:00:00'));
        $this->completeSets($workoutId, $routineSets->take(5));
        $this->assertCheckOut($checkIn, null);

        $this->travelTo(Carbon::parse('2026-05-12 20:20:00'));
        $this->completeSets($workoutId, $routineSets->slice(5));

        $this->assertEquals('2026-05-12 20:20:00', Workout::query()->find($workoutId)->ended_at);
        $this->assertCheckOut($checkIn, '2026-05-12 20:20:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_운동_종료로_운동을_끝내도_오늘_출석에_퇴장이_남는다()
    {
        $checkIn = $this->createCheckIn('2026-05-12 19:00:00');
        $workoutId = $this->startRoutine($this->routine);

        $this->travelTo(Carbon::parse('2026-05-12 19:50:00'));
        $this->json('post', "/api/workouts/{$workoutId}/end")->assertStatus(200)->assertJsonPath('data.ended_at', '2026-05-12 19:50:00');

        $this->assertCheckOut($checkIn, '2026-05-12 19:50:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_끝난_운동의_기록을_다시_저장해도_퇴장은_그대로다()
    {
        $checkIn = $this->createCheckIn('2026-05-12 19:00:00');
        $workoutId = $this->startWorkout();

        $this->travelTo(Carbon::parse('2026-05-12 20:10:00'));
        $this->recordWorkout($workoutId);

        // 운동 부위를 바꿔 다시 저장한다
        $this->travelTo(Carbon::parse('2026-05-12 20:40:00'));
        $this->recordWorkout($workoutId, [WorkoutType::CORE])->assertJsonPath('data.types', [WorkoutType::CORE]);

        $this->assertCheckOut($checkIn, '2026-05-12 20:10:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_루틴을_시작해_끝난_운동과_트레이너가_세트를_빼서_끝난_운동은_퇴장을_남기지_않는다()
    {
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->trainer->id]);
        TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $this->leeJihoon->id]);
        PtTicket::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->trainer->id]);
        // 목요일 상체 데이: 바벨 백 스쿼트 1세트, 레그 컬 2세트
        $otherRoutine = $this->createRoutineWithSets($this->trainer, $this->leeJihoon, ['title' => '목요일 상체 데이'], [
            [$this->squat, [[RoutineSetType::MAIN, 60, 10]]],
            [$this->legCurl, [[RoutineSetType::MAIN, 40, 15], [RoutineSetType::MAIN, 40, 15]]],
        ]);
        $checkIn = $this->createCheckIn('2026-05-12 19:00:00');
        $workoutId = $this->startRoutine($this->routine);

        // 다른 루틴을 시작하면 진행 중인 운동이 끝나도 운동은 이어서 하는 중이다
        $this->travelTo(Carbon::parse('2026-05-12 19:40:00'));
        $otherWorkoutId = $this->startRoutine($otherRoutine);
        $this->assertEquals('2026-05-12 19:40:00', Workout::query()->find($workoutId)->ended_at);
        $this->assertCheckOut($checkIn, null);

        // 트레이너가 기록이 없는 레그 컬을 빼서 남은 세트가 없어진 운동도 회원이 끝낸 운동이 아니다
        $this->travelTo(Carbon::parse('2026-05-12 19:50:00'));
        $this->completeSets($otherWorkoutId, $otherRoutine->fresh()->getOrderedRoutineSets()->take(1));
        $form = $this->updateFormOf($otherRoutine);
        array_pop($form['routine_exercises']);
        $this->actingAs($this->trainer)->json('patch', "/api/trainer/routines/{$otherRoutine->id}", $form)->assertStatus(200);

        $this->assertEquals('2026-05-12 19:50:00', Workout::query()->find($otherWorkoutId)->ended_at);
        $this->assertCheckOut($checkIn, null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 오늘_출석이_없으면_운동을_끝내도_퇴장이_남지_않는다()
    {
        // 어제 출석은 입장 6시간 뒤 자동 퇴장했다
        $yesterdayCheckIn = $this->createAutoCheckedOutCheckIn('2026-05-11 19:00:00');
        $workoutId = $this->startWorkout();

        $this->travelTo(Carbon::parse('2026-05-12 20:00:00'));
        $this->recordWorkout($workoutId);

        $this->assertEquals(1, CheckIn::query()->count());
        $this->assertCheckOut($yesterdayCheckIn, '2026-05-12 01:00:00', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자정을_넘겨_끝낸_운동은_시작한_날의_출석에_퇴장이_남는다()
    {
        $this->travelTo(Carbon::parse('2026-05-12 23:00:00'));
        $checkIn = $this->createCheckIn('2026-05-12 23:00:00');

        $this->travelTo(Carbon::parse('2026-05-12 23:10:00'));
        $workoutId = $this->startWorkout();

        $this->travelTo(Carbon::parse('2026-05-13 00:20:00'));
        $this->recordWorkout($workoutId);

        $this->assertCheckOut($checkIn, '2026-05-13 00:20:00');
    }

    // ─────────────────────────────────────────────────────────────
    // 이미 퇴장한 출석
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 실제_퇴장은_30분이_지나_시작한_운동이_끝나도_바뀌지_않는다()
    {
        // 관리자가 넣은 퇴장
        $checkIn = $this->createCheckIn('2026-05-12 18:00:00', '2026-05-12 19:00:00');

        $this->travelTo(Carbon::parse('2026-05-12 20:00:00'));
        $workoutId = $this->startWorkout();
        $this->assertCheckOut($checkIn, '2026-05-12 19:00:00');

        $this->travelTo(Carbon::parse('2026-05-12 20:30:00'));
        $this->recordWorkout($workoutId);

        $this->assertCheckOut($checkIn, '2026-05-12 19:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동_퇴장_전에_시작한_운동을_끝내면_실제_퇴장으로_바뀐다()
    {
        $this->travelTo(Carbon::parse('2026-05-12 10:00:00'));
        $checkIn = $this->createCheckIn('2026-05-12 10:00:00');

        $this->travelTo(Carbon::parse('2026-05-12 15:30:00'));
        $workoutId = $this->startWorkout();

        // 운동하는 중에 입장 6시간이 지나 자동 퇴장이 남는다
        $this->travelTo(Carbon::parse('2026-05-12 16:10:00'));
        $this->artisan('check-ins:close-open')->assertSuccessful();
        $this->assertCheckOut($checkIn, '2026-05-12 16:00:00', 1);

        $this->travelTo(Carbon::parse('2026-05-12 16:20:00'));
        $this->recordWorkout($workoutId);

        $this->assertCheckOut($checkIn, '2026-05-12 16:20:00');
        $this->json('get', '/api/check-ins')->assertJsonPath('data.0.duration_minutes', 380);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동_퇴장_뒤에_시작한_운동은_퇴장을_바꾸지_않는다()
    {
        $checkIn = $this->createAutoCheckedOutCheckIn('2026-05-12 10:00:00');

        $this->travelTo(Carbon::parse('2026-05-12 18:00:00'));
        $workoutId = $this->startWorkout();

        $this->travelTo(Carbon::parse('2026-05-12 18:40:00'));
        $this->recordWorkout($workoutId);

        $this->assertCheckOut($checkIn, '2026-05-12 16:00:00', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 입장_12시간이_지나_끝낸_운동은_퇴장을_남기지_않는다()
    {
        // 08:00 에 입장해 09:00 에 시작한 운동을 끝내지 않고 두었다
        $checkIn = $this->createAutoCheckedOutCheckIn('2026-05-12 08:00:00');
        $workout = Workout::factory()->create(['routine_id' => $this->routine->id, 'started_at' => '2026-05-12 09:00:00']);

        $this->travelTo(Carbon::parse('2026-05-12 20:30:00'));
        $this->recordWorkout($workout->id);

        $this->assertCheckOut($checkIn, '2026-05-12 14:00:00', 1);
    }

    // ─────────────────────────────────────────────────────────────
    // 퇴장 뒤 다시 시작한 운동
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 퇴장_뒤_30분_안에_운동을_다시_시작하면_그_방문을_이어간다()
    {
        $checkIn = $this->createCheckIn('2026-05-12 19:00:00');
        $workoutId = $this->startWorkout();

        $this->travelTo(Carbon::parse('2026-05-12 19:40:00'));
        $this->recordWorkout($workoutId);
        $this->assertCheckOut($checkIn, '2026-05-12 19:40:00');

        $this->travelTo(Carbon::parse('2026-05-12 20:00:00'));
        $nextWorkoutId = $this->startWorkout();
        $this->assertNotEquals($workoutId, $nextWorkoutId);
        $this->assertCheckOut($checkIn, null);

        $this->travelTo(Carbon::parse('2026-05-12 20:30:00'));
        $this->recordWorkout($nextWorkoutId);

        $this->assertCheckOut($checkIn, '2026-05-12 20:30:00');
        $this->json('get', '/api/check-ins')->assertJsonPath('data.0.duration_minutes', 90);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 퇴장_뒤_30분이_지나_운동을_시작하면_이어가지_않는다()
    {
        $checkIn = $this->createCheckIn('2026-05-12 19:00:00');
        $workoutId = $this->startWorkout();

        $this->travelTo(Carbon::parse('2026-05-12 19:40:00'));
        $this->recordWorkout($workoutId);

        $this->travelTo(Carbon::parse('2026-05-12 20:10:01'));
        $nextWorkoutId = $this->startWorkout();
        $this->assertCheckOut($checkIn, '2026-05-12 19:40:00');

        $this->travelTo(Carbon::parse('2026-05-12 20:40:00'));
        $this->recordWorkout($nextWorkoutId);

        $this->assertCheckOut($checkIn, '2026-05-12 19:40:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동_퇴장은_운동을_시작해도_지우지_않는다()
    {
        $checkIn = $this->createAutoCheckedOutCheckIn('2026-05-12 10:00:00');

        $this->travelTo(Carbon::parse('2026-05-12 16:10:00'));
        $this->startWorkout();

        $this->assertCheckOut($checkIn, '2026-05-12 16:00:00', 1);
    }

    /*
     * 입장 6시간이 지나면 다시 시작한 운동을 끝내기 전에 자동 퇴장(입장 시각 + 6시간)이 그 운동보다 앞선 시각으로 남는다.
     * 그러면 운동을 끝내도 퇴장이 바뀌지 않으므로, 이어가지 않고 앞서 남은 실제 퇴장을 둔다
     */
    #[\PHPUnit\Framework\Attributes\Test]
    public function 입장_6시간이_지나면_퇴장_뒤_30분_안에_운동을_시작해도_이어가지_않는다()
    {
        $checkIn = $this->createCheckIn('2026-05-12 10:00:00', '2026-05-12 15:50:00');

        $this->travelTo(Carbon::parse('2026-05-12 16:05:00'));
        $this->startWorkout();
        $this->artisan('check-ins:close-open')->assertSuccessful();

        $this->assertCheckOut($checkIn, '2026-05-12 15:50:00');
    }
}
