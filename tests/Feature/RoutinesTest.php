<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\CenterTrainerStatus;
use App\Enums\NotificationSettingType;
use App\Enums\NotificationType;
use App\Enums\RoutineDifficulty;
use App\Enums\RoutineSetType;
use App\Enums\Weekday;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Exercise;
use App\Models\NotificationSetting;
use App\Models\Owner;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\RoutineSet;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Models\Workout;
use App\Models\WorkoutSet;
use App\Utils\Constants;
use Carbon\Carbon;
use App\Models\PtTicket;
use App\Models\Lesson;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesRoutines;

/*
 * 09 루틴과 운동 기록: 루틴(회원 일지), 구성 운동, 세트. 회원 루틴확인, 트레이너 회원 루틴과 회원 일지 작성, 관리자 루틴 API.
 * 트레이너는 담당 회원 루틴 가운데 자기가 쓴 것만 보고 고친다 (정해야할것 09-F). 회원은 모든 트레이너의 저장한 루틴을 본다
 */
class RoutinesTest extends BaseTestCase
{
    use CreatesRoutines;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    private Trainer $parkJungho;

    // 회원 이지훈($this->user)의 강남점 명부 행과 역삼점 명부 행
    private CenterUser $leeJihoon;

    private CenterUser $leeJihoonYeoksam;

    // 같은 센터 다른 회원 (김민수 담당)
    private CenterUser $parkJiyoung;

    // 같은 센터 회원이지만 김민수 담당이 아니다
    private CenterUser $kimMinji;

    // 짐무드 선릉점 회원 (김민수 담당이지만 김민수의 지금 센터가 아니다)
    private CenterUser $seolleungCenterUser;

    private array $exercises = [];

    protected function setUp(): void
    {
        parent::setUp();

        $owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점']);
        $owner->update(['center_id' => $this->gangnam->id]);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id, $this->seolleung->id]);
        $this->parkJungho = $this->createTrainer('박정호', [$this->gangnam->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
        $this->leeJihoonYeoksam = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);
        $this->other->update(['name' => '박지영', 'center_id' => $this->gangnam->id]);
        $this->parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $this->kimMinji = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'name' => '김민지']);
        $this->seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id]);

        foreach ([$this->leeJihoon, $this->parkJiyoung, $this->seolleungCenterUser, $this->leeJihoonYeoksam] as $centerUser) {
            TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id]);
        }
        TrainerUser::factory()->byCode()->create(['trainer_id' => $this->parkJungho->id, 'center_user_id' => $this->leeJihoon->id]);

        $exercises = [
            'squat' => ['바벨 백 스쿼트', '스쿼트 랙 1·2'],
            'legPress' => ['레그 프레스 45°', '레그프레스 머신'],
            'legCurl' => ['레그 컬', '시티드 레그컬'],
            'lunge' => ['덤벨 런지', '덤벨 5~30kg'],
            'extension' => ['레그 익스텐션', '머신'],
            'calfRaise' => ['카프 레이즈', '스미스 머신'],
        ];

        foreach ($exercises as $key => [$name, $equipment]) {
            $this->exercises[$key] = Exercise::factory()->create(['name' => $name, 'equipment' => $equipment, 'part' => BodyPart::LOWER]);
        }
    }

    // 소속 센터를 같이 만든다. 지금 센터는 첫 소속 센터다
    private function createTrainer(string $name, array $centerIds): Trainer
    {
        $trainer = Trainer::factory()->create(['name' => $name, 'center_id' => $centerIds[0]]);

        foreach ($centerIds as $centerId) {
            CenterTrainer::factory()->create(['center_id' => $centerId, 'trainer_id' => $trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);
        }

        return $trainer;
    }

    // $routineExercises 는 [운동 키 => 세트 [분류, 무게, 횟수] 목록] 이고 세트가 null 이면 세트 설정 화면 4세트다 (CreatesRoutines)
    private function createRoutine(Trainer $trainer, CenterUser $centerUser, array $attributes = [], array $routineExercises = ['squat' => null]): Routine
    {
        return $this->createRoutineWithSets($trainer, $centerUser, $attributes, collect($routineExercises)->map(fn (?array $sets, string $exerciseKey) => [$this->exercises[$exerciseKey], $sets])->all());
    }

    private function setsForm(array $sets): array
    {
        return collect($sets)->map(fn (array $set) => ['type' => $set[0], 'weight' => $set[1], 'reps' => $set[2]])->all();
    }

    // 회원 일지 작성 저장하기 값 (바벨 백 스쿼트 세트 간 설정과 4세트, 레그 컬 3세트)
    private function routineForm(array $overrides = []): array
    {
        return [
            'center_user_id' => $this->leeJihoon->id,
            'is_draft' => 0,
            'title' => '화요일 하체 데이',
            'body_part' => BodyPart::LOWER,
            'difficulty' => RoutineDifficulty::BEGINNER,
            'target_minutes' => 45,
            'routine_exercises' => [
                [
                    'exercise_id' => $this->exercises['squat']->id,
                    'rest_seconds' => 90,
                    'tempo' => '2-0-1-0 (천천히 내림)',
                    'target_rpe' => 8,
                    'comment' => "무릎이 발끝을 넘지 않도록 주의\n평행까지만 천천히 내려가기",
                    'routine_sets' => $this->setsForm($this->screenSets()),
                ],
                [
                    'exercise_id' => $this->exercises['legCurl']->id,
                    'routine_sets' => $this->setsForm([[RoutineSetType::MAIN, 40, 15], [RoutineSetType::MAIN, 40, 15], [RoutineSetType::MAIN, 40, 15]]),
                ],
            ],
            ...$overrides,
        ];
    }

    private function getUserRoutines(array $query = [])
    {
        return $this->actingAs($this->user)->json('get', '/api/routines', $query);
    }

    private function getTrainerRoutines(?CenterUser $centerUser = null, array $query = [], ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('get', '/api/trainer/routines', ['center_user_id' => ($centerUser ?? $this->leeJihoon)->id, ...$query]);
    }

    private function storeRoutine(array $form)
    {
        return $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/routines', $form);
    }

    private function updateRoutine(Routine $routine, array $form, ?Trainer $trainer = null)
    {
        return $this->actingAs($trainer ?? $this->kimMinsu)->json('patch', "/api/trainer/routines/{$routine->id}", $form);
    }

    private function idsOf($response): array
    {
        return collect($response->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // ─────────────────────────────────────────────────────────────
    // 회원
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너가_작성한_자기_루틴_목록을_조회할_수_있다()
    {
        $older = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['title' => '화요일 하체 데이', 'created_at' => now()->subDays(3)], ['legPress' => null, 'legCurl' => null]);
        $latest = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['created_at' => now()->subDay()], ['squat' => null, 'legPress' => null, 'legCurl' => null, 'lunge' => null, 'extension' => null, 'calfRaise' => null]);
        // 다른 트레이너가 쓴 루틴도 보인다
        $parkJunghoRoutine = $this->createRoutine($this->parkJungho, $this->leeJihoon, ['created_at' => now()->subDays(2)]);

        $response = $this->getUserRoutines()->assertStatus(200)->assertJsonPath('meta.per_page', 10);

        // 최근에 쓴 것부터
        $this->assertEquals([$latest->id, $parkJunghoRoutine->id, $older->id], $this->idsOf($response));

        // 카드: 운동 수 "6개", 목표 시간 "45분", 부위, 운동 칩 (이름이 순서대로). 세트는 싣지 않는다
        $response->assertJsonPath('data.0.routine_exercises_count', 6)
            ->assertJsonPath('data.0.target_minutes', 45)
            ->assertJsonPath('data.0.body_part', BodyPart::LOWER)
            ->assertJsonPath('data.2.title', '화요일 하체 데이')
            ->assertJsonPath('data.2.routine_exercises_count', 2)
            ->assertJsonMissingPath('data.0.routine_exercises.0.routine_sets');
        $this->assertEquals(
            ['바벨 백 스쿼트', '레그 프레스 45°', '레그 컬', '덤벨 런지', '레그 익스텐션'],
            collect($response->json('data.0.routine_exercises'))->take(5)->pluck('exercise.name')->all()
        );

        $this->getUserRoutines(['per_page' => 2])->assertStatus(200)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_임시저장된_루틴을_목록에서_볼_수_없다()
    {
        $saved = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->draftAttributes());

        $this->assertEquals([$saved->id], $this->idsOf($this->getUserRoutines()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_루틴을_목록에서_볼_수_없다()
    {
        $mine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        // 같은 센터 다른 명부 행, 같은 회원의 다른 센터 명부 행
        $this->createRoutine($this->kimMinsu, $this->parkJiyoung);
        $yeoksamRoutine = $this->createRoutine($this->kimMinsu, $this->leeJihoonYeoksam);

        $this->assertEquals([$mine->id], $this->idsOf($this->getUserRoutines()));

        // 지금 센터를 역삼점으로 바꾸면 역삼점 명부 행의 루틴이 보인다
        $this->user->update(['center_id' => $this->yeoksam->id]);
        $this->assertEquals([$yeoksamRoutine->id], $this->idsOf($this->getUserRoutines()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_루틴_목록을_조회할_수_없다()
    {
        $this->createRoutine($this->kimMinsu, $this->leeJihoon);

        // 지금 센터가 없다, 지금 센터에 이어진 명부 행이 없다
        foreach ([null, $this->seolleung->id] as $centerId) {
            $this->user->update(['center_id' => $centerId]);

            $this->getUserRoutines()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_루틴_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드, 대표 경로의 owner 가드에서 통하지 않아 401 이다
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);

        $this->actingAs($this->kimMinsu);

        $this->json('get', '/api/routines')->assertStatus(401);
        $this->json('post', '/api/workouts', ['routine_id' => $routine->id])->assertStatus(401);

        $this->assertEquals(0, Workout::query()->count());
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 회원 루틴
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당_회원의_내가_쓴_루틴_목록을_조회할_수_있다()
    {
        $older = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['created_at' => now()->subDays(2)], ['squat' => null, 'legCurl' => null]);
        // 임시저장도 나온다
        $draft = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [...$this->draftAttributes(), 'created_at' => now()->subDay()]);
        // 다른 회원 루틴
        $this->createRoutine($this->kimMinsu, $this->parkJiyoung);

        $response = $this->getTrainerRoutines()->assertStatus(200)->assertJsonPath('meta.per_page', 10);

        $this->assertEquals([$draft->id, $older->id], $this->idsOf($response));
        $response->assertJsonPath('data.0.is_draft', 1)
            ->assertJsonPath('data.0.body_part', null)
            ->assertJsonPath('data.1.routine_exercises_count', 2)
            ->assertJsonPath('data.1.routine_exercises.1.exercise.name', '레그 컬')
            ->assertJsonMissingPath('data.1.routine_exercises.0.routine_sets');

        $this->getTrainerRoutines(null, ['is_draft' => 1])->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $draft->id);
        $this->getTrainerRoutines(null, ['per_page' => 1])->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2);

        // 명부 행은 꼭 보낸다
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/routines')->assertStatus(422)->assertJsonValidationErrors('center_user_id');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너가_쓴_같은_회원_루틴을_목록에서_볼_수_없다()
    {
        $mine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        $parkJunghoRoutine = $this->createRoutine($this->parkJungho, $this->leeJihoon);

        $this->assertEquals([$mine->id], $this->idsOf($this->getTrainerRoutines()));
        $this->assertEquals([$parkJunghoRoutine->id], $this->idsOf($this->getTrainerRoutines(null, [], $this->parkJungho)));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_수업에_쓸_저장된_루틴만_고를_수_있다()
    {
        $saved = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->draftAttributes());

        $this->assertEquals([$saved->id], $this->idsOf($this->getTrainerRoutines(null, ['is_draft' => 0])));
        $this->getTrainerRoutines(null, ['is_draft' => '아니오'])->assertStatus(422)->assertJsonValidationErrors('is_draft');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원의_루틴_목록을_조회할_수_없다()
    {
        $this->createRoutine($this->kimMinsu, $this->seolleungCenterUser);

        // 지금 센터 회원이지만 담당이 아니다, 담당이지만 지금 센터 회원이 아니다
        foreach ([$this->kimMinji, $this->seolleungCenterUser] as $centerUser) {
            $this->getTrainerRoutines($centerUser)->assertStatus(403)->assertJsonPath('message', '담당 회원이 아닙니다.');
        }

        // 지운 명부 행, 없는 명부 행
        $this->leeJihoon->delete();
        $this->getTrainerRoutines($this->leeJihoon)->assertStatus(403)->assertJsonPath('message', '담당 회원이 아닙니다.');
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/routines', ['center_user_id' => 999999])->assertStatus(403)->assertJsonPath('message', '담당 회원이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_근무하는_센터가_없으면_회원_루틴을_다룰_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        CenterTrainer::query()->where('trainer_id', $this->kimMinsu->id)->where('center_id', $this->gangnam->id)->update(['status' => CenterTrainerStatus::RESIGNED]);

        $this->getTrainerRoutines()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->storeRoutine($this->routineForm())->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->updateRoutine($routine, $this->updateFormOf($routine, ['title' => '고친 일지']))->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->assertEquals(1, Routine::query()->count());
        $this->assertEquals('하체 집중 루틴', $routine->fresh()->title);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_루틴_상세를_조회할_수_있다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => [[RoutineSetType::MAIN, 40, 15], [RoutineSetType::MAIN, 45, 12]]]);

        $response = $this->actingAs($this->kimMinsu)
            ->json('get', "/api/trainer/routines/{$routine->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $routine->id)
            ->assertJsonPath('data.routine_exercises_count', 2)
            ->assertJsonPath('data.routine_exercises.0.exercise.name', '바벨 백 스쿼트')
            ->assertJsonPath('data.routine_exercises.1.exercise.equipment', '시티드 레그컬');

        $this->assertEquals([60.0, 70.0, 80.0, 80.0], collect($response->json('data.routine_exercises.0.routine_sets'))->pluck('weight')->all());
        $this->assertEquals([15, 12], collect($response->json('data.routine_exercises.1.routine_sets'))->pluck('reps')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너가_쓴_루틴_상세를_볼_수_없다()
    {
        $routine = $this->createRoutine($this->parkJungho, $this->leeJihoon);

        $this->actingAs($this->kimMinsu)
            ->json('get', "/api/trainer/routines/{$routine->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '본인이 작성한 일지만 볼 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원의_루틴_상세를_볼_수_없다()
    {
        // 김민수가 쓴 루틴이어도 지금 센터가 아닌 센터 회원이거나 담당이 끝난 회원이면 보지 않는다 (00 공통 규칙 담당 회원 확인)
        $seolleungRoutine = $this->createRoutine($this->kimMinsu, $this->seolleungCenterUser);
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $this->leeJihoon->id)->delete();

        foreach ([$seolleungRoutine, $routine] as $notManagedRoutine) {
            $this->actingAs($this->kimMinsu)
                ->json('get', "/api/trainer/routines/{$notManagedRoutine->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '담당 회원이 아닙니다.');
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 회원 일지 저장
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_일지를_저장할_때_트레이너와_명부_행을_먼저_잡는다()
    {
        // 잠그는 순서는 트레이너, 명부 행, 센터다. 루틴을 넣을 때 외래 키 검사가 센터, 명부, 트레이너 행을 잡기 전에 트레이너와 명부 행을 잡는다.
        // 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $lockOrder = $this->recordLockOrder([$this->kimMinsu, $this->leeJihoon], [Routine::class]);

        $this->storeRoutine($this->routineForm())->assertStatus(200);

        $this->assertEquals(['Trainer', 'CenterUser', 'new Routine'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_일지를_운동과_세트까지_저장할_수_있다()
    {
        $response = $this->storeRoutine($this->routineForm())
            ->assertStatus(200)
            ->assertJsonPath('data.title', '화요일 하체 데이')
            ->assertJsonPath('data.is_draft', 0)
            ->assertJsonPath('data.target_minutes', 45)
            ->assertJsonPath('data.routine_exercises_count', 2)
            ->assertJsonPath('data.routine_exercises.0.routine_sets.2.weight', 80);

        $routine = Routine::query()->findOrFail($response->json('data.id'));
        $this->assertEquals(
            [$this->gangnam->id, $this->leeJihoon->id, $this->kimMinsu->id, BodyPart::LOWER, RoutineDifficulty::BEGINNER, 45, 0],
            [$routine->center_id, $routine->center_user_id, $routine->trainer_id, $routine->body_part, $routine->difficulty, $routine->target_minutes, $routine->is_draft]
        );

        // 배열 순서대로 순서를 1 부터 매긴다 (화면 위가 작은 번호)
        $routineExercises = $routine->routineExercises()->ordered()->with(['routineSets' => fn ($query) => $query->ordered()])->get();
        $this->assertCount(2, $routineExercises);
        $this->assertEquals([[1, $this->exercises['squat']->id], [2, $this->exercises['legCurl']->id]], $routineExercises->map(fn ($routineExercise) => [$routineExercise->order, $routineExercise->exercise_id])->all());

        $squat = $routineExercises[0];
        $this->assertEquals([90, '2-0-1-0 (천천히 내림)', 8, "무릎이 발끝을 넘지 않도록 주의\n평행까지만 천천히 내려가기"], [$squat->rest_seconds, $squat->tempo, $squat->target_rpe, $squat->comment]);
        $this->assertEquals(
            [[1, RoutineSetType::WARMUP, 60.0, 12], [2, RoutineSetType::MAIN, 70.0, 10], [3, RoutineSetType::MAIN, 80.0, 8], [4, RoutineSetType::MAIN, 80.0, 6]],
            $squat->routineSets->map(fn ($routineSet) => [$routineSet->order, $routineSet->type, (float) $routineSet->weight, $routineSet->reps])->all()
        );

        // 세트 간 설정을 비운 운동
        $legCurl = $routineExercises[1];
        $this->assertEquals([null, null, null, null], [$legCurl->rest_seconds, $legCurl->tempo, $legCurl->target_rpe, $legCurl->comment]);
        $this->assertEquals([1, 2, 3], $legCurl->routineSets->pluck('order')->all());
        $this->assertEquals(7, RoutineSet::query()->count());

        // 회원 루틴확인에 바로 나온다
        $this->assertEquals([$routine->id], $this->idsOf($this->getUserRoutines()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_일지를_임시저장할_수_있다()
    {
        $response = $this->storeRoutine($this->routineForm(['is_draft' => 1, 'body_part' => null, 'difficulty' => null, 'target_minutes' => null]))
            ->assertStatus(200)
            ->assertJsonPath('data.is_draft', 1)
            ->assertJsonPath('data.body_part', null)
            ->assertJsonPath('data.target_minutes', null);

        $this->assertDatabaseHas('routines', ['id' => $response->json('data.id'), 'is_draft' => 1, 'body_part' => null, 'difficulty' => null, 'target_minutes' => null]);
        $this->assertEquals(2, RoutineExercise::query()->count());

        // 회원 목록에는 나오지 않고 트레이너 목록에는 나온다
        $this->getUserRoutines()->assertStatus(200)->assertJsonCount(0, 'data');
        $this->getTrainerRoutines()->assertStatus(200)->assertJsonPath('data.0.id', $response->json('data.id'));

        // 운동 없이 이름만 있어도 되지만 이름은 있어야 한다
        $this->storeRoutine(['center_user_id' => $this->leeJihoon->id, 'is_draft' => 1, 'title' => '하체 집중 루틴'])->assertStatus(200)->assertJsonPath('data.routine_exercises_count', 0);
        $this->storeRoutine(['center_user_id' => $this->leeJihoon->id, 'is_draft' => 1, 'title' => ''])->assertStatus(422)->assertJsonValidationErrors('title');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_임시저장이_아니면_부위_난이도_목표_시간_없이_저장할_수_없다()
    {
        foreach (['body_part', 'difficulty', 'target_minutes'] as $field) {
            $this->storeRoutine($this->routineForm([$field => null]))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        // 임시저장 여부도 꼭 보낸다
        $form = $this->routineForm();
        unset($form['is_draft']);
        $this->storeRoutine($form)->assertStatus(422)->assertJsonValidationErrors('is_draft');

        $this->assertEquals(0, Routine::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_세트가_없는_운동을_저장할_수_없다()
    {
        $form = $this->routineForm();
        $form['routine_exercises'][1]['routine_sets'] = [];

        $this->storeRoutine($form)->assertStatus(422)->assertJsonValidationErrors('routine_exercises.1.routine_sets');

        unset($form['routine_exercises'][1]['routine_sets']);
        $this->storeRoutine($form)->assertStatus(422)->assertJsonValidationErrors('routine_exercises.1.routine_sets');

        // 임시저장도 같다
        $this->storeRoutine([...$form, 'is_draft' => 1])->assertStatus(422)->assertJsonValidationErrors('routine_exercises.1.routine_sets');

        $this->assertEquals(0, Routine::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_범위를_넘는_값으로_일지를_저장할_수_없다()
    {
        $invalidValues = [
            'title' => [str_repeat('가', 51)],
            'body_part' => ['lower'],
            'difficulty' => ['beginner'],
            'target_minutes' => [0, 1000, '45분'],
            'routine_exercises.0.rest_seconds' => [-1, 3601],
            'routine_exercises.0.tempo' => [str_repeat('1', 31)],
            'routine_exercises.0.target_rpe' => [0, 11],
            'routine_exercises.0.comment' => [str_repeat('가', 301)],
            'routine_exercises.0.routine_sets.0.type' => ['warmup'],
            // 무게는 0 ~ 999.9kg 를 소수 첫째 자리까지 받는다 (0.5kg 단위, 정해야할것 09-D)
            'routine_exercises.0.routine_sets.0.weight' => [-0.5, 1000, 82.55],
            'routine_exercises.0.routine_sets.0.reps' => [-1, 1000, 8.5],
        ];

        foreach ($invalidValues as $field => $values) {
            foreach ($values as $value) {
                $form = $this->routineForm();
                data_set($form, $field, $value);

                $this->storeRoutine($form)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, Routine::query()->count());

        // 끝 값은 받는다
        $form = $this->routineForm(['title' => str_repeat('가', 50), 'target_minutes' => 999]);
        data_set($form, 'routine_exercises.0.routine_sets.0.weight', 999.9);
        data_set($form, 'routine_exercises.0.routine_sets.0.reps', 999);
        data_set($form, 'routine_exercises.0.target_rpe', 10);
        data_set($form, 'routine_exercises.0.rest_seconds', 3600);
        data_set($form, 'routine_exercises.0.comment', str_repeat('가', 300));

        $this->storeRoutine($form)
            ->assertStatus(200)
            ->assertJsonPath('data.routine_exercises.0.routine_sets.0.weight', 999.9)
            ->assertJsonPath('data.routine_exercises.0.routine_sets.0.reps', 999);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원의_일지를_저장할_수_없다()
    {
        foreach ([$this->kimMinji, $this->seolleungCenterUser] as $centerUser) {
            $this->storeRoutine($this->routineForm(['center_user_id' => $centerUser->id]))
                ->assertStatus(403)
                ->assertJsonPath('message', '담당 회원이 아닙니다.');
        }

        $this->assertEquals(0, Routine::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_없는_운동으로_일지를_저장할_수_없다()
    {
        $this->exercises['legCurl']->delete();

        // 지운 운동, 없는 운동
        foreach ([$this->exercises['legCurl']->id, 999999] as $exerciseId) {
            $form = $this->routineForm();
            $form['routine_exercises'][1]['exercise_id'] = $exerciseId;

            $this->storeRoutine($form)->assertStatus(403)->assertJsonPath('message', '없는 운동입니다.');
        }

        $this->assertEquals(0, Routine::query()->count());
        $this->assertEquals(0, RoutineExercise::query()->count());

        // 같은 운동을 두 번 넣는 것은 된다
        $form = $this->routineForm();
        $form['routine_exercises'][1]['exercise_id'] = $this->exercises['squat']->id;
        $this->storeRoutine($form)->assertStatus(200)->assertJsonPath('data.routine_exercises_count', 2);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 회원 일지 수정
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_일지를_수정할_수_있다()
    {
        // 임시저장한 일지: 바벨 백 스쿼트(세트 2개), 레그 컬(세트 1개), 레그 프레스(세트 1개)
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->draftAttributes(), [
            'squat' => [[RoutineSetType::MAIN, 60, 10], [RoutineSetType::MAIN, 60, 10]],
            'legCurl' => [[RoutineSetType::MAIN, 40, 15]],
            'legPress' => [[RoutineSetType::MAIN, 100, 12]],
        ]);
        [$squat, $legCurl, $legPress] = $routine->routineExercises()->ordered()->get()->all();
        [$squatFirstSet, $squatSecondSet] = $squat->routineSets()->ordered()->get()->all();
        $legPressSet = $legPress->routineSets()->sole();

        // 레그 프레스를 맨 위로 끌어 옮기고 세트 값을 고치고 세트를 더한다, 새 운동 덤벨 런지, 바벨 백 스쿼트는 두 번째 세트만 남긴다. 레그 컬은 뺀다
        $response = $this->updateRoutine($routine, [
            'is_draft' => 0,
            'title' => '화요일 하체 데이',
            'body_part' => BodyPart::LOWER,
            'difficulty' => RoutineDifficulty::NOVICE,
            'target_minutes' => 50,
            'routine_exercises' => [
                [
                    'id' => $legPress->id,
                    'exercise_id' => $this->exercises['legPress']->id,
                    'rest_seconds' => 120,
                    'routine_sets' => [
                        ['id' => $legPressSet->id, 'type' => RoutineSetType::WARMUP, 'weight' => 80, 'reps' => 15],
                        ['type' => RoutineSetType::MAIN, 'weight' => 120, 'reps' => 10],
                    ],
                ],
                [
                    'exercise_id' => $this->exercises['lunge']->id,
                    'comment' => '상체를 세우고 내려가기',
                    'routine_sets' => [['type' => RoutineSetType::MAIN, 'weight' => 0, 'reps' => 12]],
                ],
                [
                    'id' => $squat->id,
                    'exercise_id' => $this->exercises['squat']->id,
                    'routine_sets' => [['id' => $squatSecondSet->id, 'type' => RoutineSetType::MAIN, 'weight' => 70, 'reps' => 8]],
                ],
            ],
        ])->assertStatus(200)
            ->assertJsonPath('data.is_draft', 0)
            ->assertJsonPath('data.difficulty', RoutineDifficulty::NOVICE)
            ->assertJsonPath('data.routine_exercises_count', 3);

        // 임시저장한 일지가 저장한 일지가 된다
        $this->assertDatabaseHas('routines', ['id' => $routine->id, 'is_draft' => 0, 'title' => '화요일 하체 데이', 'body_part' => BodyPart::LOWER, 'difficulty' => RoutineDifficulty::NOVICE, 'target_minutes' => 50]);

        // 고친 값과 순서 (배열 순서대로 1 부터 다시)
        $this->assertDatabaseHas('routine_exercises', ['id' => $legPress->id, 'order' => 1, 'rest_seconds' => 120]);
        $this->assertDatabaseHas('routine_exercises', ['id' => $squat->id, 'order' => 3]);
        $this->assertDatabaseHas('routine_sets', ['id' => $legPressSet->id, 'order' => 1, 'type' => RoutineSetType::WARMUP, 'weight' => 80, 'reps' => 15]);
        $this->assertDatabaseHas('routine_sets', ['id' => $squatSecondSet->id, 'order' => 1, 'weight' => 70, 'reps' => 8]);

        // 새 행
        $lunge = RoutineExercise::query()->where('routine_id', $routine->id)->where('exercise_id', $this->exercises['lunge']->id)->sole();
        $this->assertEquals([2, '상체를 세우고 내려가기'], [$lunge->order, $lunge->comment]);
        $this->assertEquals([[1, 0.0, 12]], $lunge->routineSets->map(fn ($routineSet) => [$routineSet->order, (float) $routineSet->weight, $routineSet->reps])->all());
        $this->assertEquals([[2, RoutineSetType::MAIN, 120.0, 10]], $legPress->routineSets()->where('id', '!=', $legPressSet->id)->get()->map(fn ($routineSet) => [$routineSet->order, $routineSet->type, (float) $routineSet->weight, $routineSet->reps])->all());

        // 보내지 않은 운동과 세트는 지운다 (운동을 지우면 그 세트도 지워진다)
        $this->assertDatabaseMissing('routine_exercises', ['id' => $legCurl->id]);
        $this->assertDatabaseMissing('routine_sets', ['routine_exercise_id' => $legCurl->id]);
        $this->assertDatabaseMissing('routine_sets', ['id' => $squatFirstSet->id]);
        $this->assertEquals(4, RoutineSet::query()->count());

        // 응답은 고친 순서다
        $this->assertEquals(['레그 프레스 45°', '덤벨 런지', '바벨 백 스쿼트'], collect($response->json('data.routine_exercises'))->pluck('exercise.name')->all());

        // 받는 회원은 바꾸지 않는다
        $this->updateRoutine($routine, $this->updateFormOf($routine, ['center_user_id' => $this->parkJiyoung->id]))->assertStatus(200);
        $this->assertEquals($this->leeJihoon->id, $routine->fresh()->center_user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_구성_운동을_보내지_않고_일지를_수정할_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => null]);

        // 실수로 빠진 요청 하나로 일지가 비지 않게 구성 운동 키는 꼭 보낸다 (정해야할것 09-J)
        $form = $this->updateFormOf($routine, ['title' => '고친 일지']);
        unset($form['routine_exercises']);

        $this->updateRoutine($routine, $form)->assertStatus(422)->assertJsonValidationErrors('routine_exercises');

        $this->assertEquals('하체 집중 루틴', $routine->fresh()->title);
        $this->assertEquals(2, $routine->routineExercises()->count());
        $this->assertEquals(8, RoutineSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_빈_구성_운동을_보내면_일지의_운동을_모두_지운다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => null]);

        $this->updateRoutine($routine, $this->updateFormOf($routine, ['routine_exercises' => []]))
            ->assertStatus(200)
            ->assertJsonPath('data.routine_exercises_count', 0)
            ->assertJsonCount(0, 'data.routine_exercises');

        $this->assertEquals(0, RoutineExercise::query()->count());
        $this->assertEquals(0, RoutineSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_폼_전송으로_빈_구성_운동을_보내면_일지의_운동을_모두_지운다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['is_draft' => 1], ['squat' => null, 'legCurl' => null]);

        // 앱은 모든 요청을 폼(multipart)으로 보내서 빈 배열을 실을 수 없다. 빈 목록은 빈 값으로 보낸다 (정해야할것 09-J)
        $form = $this->updateFormOf($routine, ['title' => '어깨 재활 루틴', 'routine_exercises' => '']);

        $this->actingAs($this->kimMinsu)
            ->withHeaders(['Accept' => 'application/json'])
            ->post("/api/trainer/routines/{$routine->id}", ['_method' => 'patch', ...$form])
            ->assertStatus(200)
            ->assertJsonPath('data.title', '어깨 재활 루틴')
            ->assertJsonPath('data.routine_exercises_count', 0);

        $this->assertEquals(0, RoutineExercise::query()->count());
        $this->assertEquals(0, RoutineSet::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너가_쓴_일지를_수정할_수_없다()
    {
        $routine = $this->createRoutine($this->parkJungho, $this->leeJihoon);

        $this->updateRoutine($routine, $this->updateFormOf($routine, ['title' => '김민수가 고친 일지']))
            ->assertStatus(403)
            ->assertJsonPath('message', '본인이 작성한 일지만 수정할 수 있습니다.');

        $this->assertEquals('하체 집중 루틴', $routine->fresh()->title);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원의_일지를_수정할_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $this->leeJihoon->id)->delete();

        $this->updateRoutine($routine, $this->updateFormOf($routine, ['title' => '고친 일지']))
            ->assertStatus(403)
            ->assertJsonPath('message', '담당 회원이 아닙니다.');

        $this->assertEquals('하체 집중 루틴', $routine->fresh()->title);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_일지의_운동_id로_수정할_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null]);
        $otherRoutine = $this->createRoutine($this->kimMinsu, $this->parkJiyoung, [], ['legCurl' => null]);
        $otherRoutineExercise = $otherRoutine->routineExercises()->sole();

        $form = $this->updateFormOf($routine, ['title' => '고친 일지']);
        $form['routine_exercises'][] = ['id' => $otherRoutineExercise->id, 'exercise_id' => $this->exercises['legCurl']->id, 'routine_sets' => $this->setsForm([[RoutineSetType::MAIN, 40, 15]])];

        $this->updateRoutine($routine, $form)->assertStatus(403)->assertJsonPath('message', '이 일지의 운동이 아닙니다.');

        // 아무것도 바뀌지 않는다
        $this->assertEquals('하체 집중 루틴', $routine->fresh()->title);
        $this->assertEquals($otherRoutine->id, $otherRoutineExercise->fresh()->routine_id);
        $this->assertEquals(1, $routine->routineExercises()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_운동의_세트_id로_수정할_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => [[RoutineSetType::MAIN, 40, 15]]]);
        $otherRoutine = $this->createRoutine($this->kimMinsu, $this->parkJiyoung);
        $legCurlSet = RoutineSet::query()->whereHas('routineExercise', fn ($query) => $query->where('routine_id', $routine->id)->where('exercise_id', $this->exercises['legCurl']->id))->sole();
        $otherRoutineSet = RoutineSet::query()->whereHas('routineExercise', fn ($query) => $query->where('routine_id', $otherRoutine->id))->firstOrFail();

        // 레그 컬 세트를 바벨 백 스쿼트로 옮긴다 (레그 컬은 뺀다)
        $movedForm = $this->updateFormOf($routine, ['title' => '고친 일지']);
        array_pop($movedForm['routine_exercises']);
        $movedForm['routine_exercises'][0]['routine_sets'][] = ['id' => $legCurlSet->id, 'type' => RoutineSetType::MAIN, 'weight' => 40, 'reps' => 15];

        // 다른 일지의 세트를 바벨 백 스쿼트 세트로 보낸다
        $otherRoutineForm = $this->updateFormOf($routine, ['title' => '고친 일지']);
        $otherRoutineForm['routine_exercises'][0]['routine_sets'][] = ['id' => $otherRoutineSet->id, 'type' => RoutineSetType::MAIN, 'weight' => 40, 'reps' => 15];

        // 새 운동(id 없음)에 레그 컬 세트 id 를 붙인다 (레그 컬은 뺀다)
        $newExerciseForm = $this->updateFormOf($routine, ['title' => '고친 일지']);
        array_pop($newExerciseForm['routine_exercises']);
        $newExerciseForm['routine_exercises'][] = ['exercise_id' => $this->exercises['lunge']->id, 'routine_sets' => [['id' => $legCurlSet->id, 'type' => RoutineSetType::MAIN, 'weight' => 20, 'reps' => 12]]];

        $forms = [$movedForm, $otherRoutineForm, $newExerciseForm];

        foreach ($forms as $form) {
            $this->updateRoutine($routine, $form)->assertStatus(403)->assertJsonPath('message', '이 일지의 세트가 아닙니다.');
        }

        $this->assertEquals('하체 집중 루틴', $routine->fresh()->title);
        $this->assertEquals([$legCurlSet->routine_exercise_id, 40.0], [$legCurlSet->fresh()->routine_exercise_id, (float) $legCurlSet->fresh()->weight]);
        $this->assertEquals(2, $routine->routineExercises()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_같은_운동이나_세트_id를_두_번_보내_수정할_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null]);

        $form = $this->updateFormOf($routine, ['title' => '고친 일지']);
        $form['routine_exercises'][] = $form['routine_exercises'][0];
        $this->updateRoutine($routine, $form)->assertStatus(422)->assertJsonValidationErrors('routine_exercises.1.id');

        $form = $this->updateFormOf($routine, ['title' => '고친 일지']);
        $form['routine_exercises'][0]['routine_sets'][1]['id'] = $form['routine_exercises'][0]['routine_sets'][0]['id'];
        $form['routine_exercises'][0]['routine_sets'][1]['weight'] = 100;
        $this->updateRoutine($routine, $form)->assertStatus(422)->assertJsonValidationErrors('routine_exercises.0.routine_sets.1.id');

        // 일지, 운동, 세트가 그대로다
        $this->assertEquals('하체 집중 루틴', $routine->fresh()->title);
        $this->assertEquals(1, RoutineExercise::query()->count());
        $this->assertEquals([[1, 60.0], [2, 70.0], [3, 80.0], [4, 80.0]], RoutineSet::query()->ordered()->get()->map(fn (RoutineSet $routineSet) => [$routineSet->order, (float) $routineSet->weight])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_저장한_일지를_임시저장으로_되돌릴_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);

        $this->updateRoutine($routine, $this->updateFormOf($routine, ['is_draft' => 1, 'title' => '고친 일지']))
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 저장한 일지는 임시저장할 수 없습니다.');

        $this->assertEquals([0, '하체 집중 루틴'], [$routine->fresh()->is_draft, $routine->fresh()->title]);

        // 임시저장한 일지는 다시 임시저장할 수 있다
        $draft = $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->draftAttributes());
        $this->updateRoutine($draft, $this->updateFormOf($draft, ['title' => '고친 임시저장']))->assertStatus(200)->assertJsonPath('data.is_draft', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_일지를_고쳐_세트가_지워져도_회원의_운동_기록은_남는다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => [[RoutineSetType::MAIN, 40, 15]]]);
        [$squat, $legCurl] = $routine->routineExercises()->ordered()->get()->all();
        $squatSets = $squat->routineSets()->ordered()->get();
        $legCurlSet = $legCurl->routineSets()->sole();

        // 회원이 바벨 백 스쿼트 SET 1, 레그 컬 SET 1 을 마쳤다
        $workout = Workout::factory()->create(['routine_id' => $routine->id]);
        $squatRecord = WorkoutSet::factory()->create(['workout_id' => $workout->id, 'routine_set_id' => $squatSets[0]->id, 'weight' => 60, 'reps' => 12]);
        $legCurlRecord = WorkoutSet::factory()->create(['workout_id' => $workout->id, 'routine_set_id' => $legCurlSet->id, 'weight' => 40, 'reps' => 13]);

        // 바벨 백 스쿼트 SET 1 을 빼고, 레그 컬은 운동째 뺀다
        $form = $this->updateFormOf($routine);
        array_shift($form['routine_exercises'][0]['routine_sets']);
        array_pop($form['routine_exercises']);

        $this->updateRoutine($routine, $form)->assertStatus(200)->assertJsonPath('data.routine_exercises_count', 1);

        $this->assertDatabaseMissing('routine_sets', ['id' => $squatSets[0]->id]);
        $this->assertDatabaseMissing('routine_sets', ['id' => $legCurlSet->id]);

        // 기록은 남고 routine_set_id 만 비어 있다. 운동과 실제 값은 그대로다
        $this->assertDatabaseHas('workout_sets', ['id' => $squatRecord->id, 'routine_set_id' => null, 'exercise_id' => $this->exercises['squat']->id, 'weight' => 60, 'reps' => 12]);
        $this->assertDatabaseHas('workout_sets', ['id' => $legCurlRecord->id, 'routine_set_id' => null, 'exercise_id' => $this->exercises['legCurl']->id, 'weight' => 40, 'reps' => 13]);

        // 남은 세트 가운데 기록이 없는 첫 세트가 지금 세트다
        $this->actingAs($this->user)
            ->json('get', "/api/workouts/{$workout->id}")
            ->assertStatus(200)
            ->assertJsonCount(2, 'data.workout_sets')
            ->assertJsonPath('data.current_routine_set_id', $squatSets[1]->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지워진_운동이_든_일지를_그대로_두고_고칠_수_있다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => null]);
        $this->exercises['squat']->delete();

        // 관리자가 지운 운동은 운동추가 목록에서만 빠지고, 그 운동 행을 그대로 두면 일지를 고칠 수 있다
        $this->updateRoutine($routine, $this->updateFormOf($routine, ['title' => '고친 일지']))
            ->assertStatus(200)
            ->assertJsonPath('data.routine_exercises.0.exercise.name', '바벨 백 스쿼트');
        $this->assertEquals('고친 일지', $routine->fresh()->title);

        // 지운 운동으로 새 행을 더하거나 다른 행의 운동을 바꿀 수는 없다
        $addedForm = $this->updateFormOf($routine);
        $addedForm['routine_exercises'][] = ['exercise_id' => $this->exercises['squat']->id, 'routine_sets' => $this->setsForm($this->screenSets())];
        $changedForm = $this->updateFormOf($routine);
        $changedForm['routine_exercises'][1]['exercise_id'] = $this->exercises['squat']->id;

        foreach ([$addedForm, $changedForm] as $form) {
            $this->updateRoutine($routine, $form)->assertStatus(403)->assertJsonPath('message', '없는 운동입니다.');
        }

        $this->assertEquals([$this->exercises['squat']->id, $this->exercises['legCurl']->id], $routine->routineExercises()->ordered()->pluck('exercise_id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_루틴_API를_쓸_수_없다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $this->actingAs($this->user);

        $this->json('get', '/api/trainer/routines', ['center_user_id' => $this->leeJihoon->id])->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('post', '/api/trainer/routines', $this->routineForm())->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertEquals(0, Routine::query()->count());
    }

    // ─────────────────────────────────────────────────────────────
    // 관리자
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_루틴_목록을_조회할_수_있다()
    {
        $tuesday = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['title' => '화요일 하체 데이', 'difficulty' => RoutineDifficulty::BEGINNER, 'created_at' => '2026-05-01 10:00:00'], ['squat' => null, 'legCurl' => null]);
        $draft = $this->createRoutine($this->kimMinsu, $this->parkJiyoung, [...$this->draftAttributes(), 'created_at' => '2026-05-10 10:00:00']);
        $parkJungho = $this->createRoutine($this->parkJungho, $this->leeJihoon, ['difficulty' => RoutineDifficulty::ADVANCED, 'created_at' => '2026-05-12 10:00:00']);
        $seolleung = $this->createRoutine($this->kimMinsu, $this->seolleungCenterUser, ['body_part' => BodyPart::UPPER, 'difficulty' => RoutineDifficulty::NOVICE, 'created_at' => '2026-05-14 23:59:59']);

        $this->actingAs($this->admin, 'admin');

        // 정렬을 보내지 않으면 최근에 만든 것부터
        $response = $this->json('get', '/api/admin/routines')
            ->assertStatus(200)
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.id', $seolleung->id);
        $this->assertEquals(2, collect($response->json('data'))->firstWhere('id', $tuesday->id)['routine_exercises_count']);

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/routines', $query)->assertStatus(200)->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertEquals([$seolleung->id], $idsOf(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$parkJungho->id], $idsOf(['trainer_id' => $this->parkJungho->id]));
        $this->assertEquals([$tuesday->id, $parkJungho->id], $idsOf(['center_user_id' => $this->leeJihoon->id]));
        $this->assertEquals([$seolleung->id], $idsOf(['body_part' => BodyPart::UPPER]));
        $this->assertEquals([$parkJungho->id], $idsOf(['difficulty' => RoutineDifficulty::ADVANCED]));
        $this->assertEquals([$draft->id], $idsOf(['is_draft' => 1]));
        $this->assertEquals([$tuesday->id], $idsOf(['word' => '화요일']));
        // 기간은 만든 날짜 (끝 날 포함)
        $this->assertEquals([$draft->id, $parkJungho->id, $seolleung->id], $idsOf(['started_at' => '2026-05-10', 'ended_at' => '2026-05-14']));

        $titleOrder = $this->json('get', '/api/admin/routines', ['order_by' => 'title', 'order_direction' => 'desc', 'per_page' => 1])->assertStatus(200);
        $this->assertEquals([$tuesday->id], collect($titleOrder->json('data'))->pluck('id')->all());
        $titleOrder->assertJsonPath('meta.per_page', 1);

        // 정렬은 id, title, created_at 만, 부위와 난이도는 enum 값만 받는다
        $this->json('get', '/api/admin/routines', ['order_by' => 'target_minutes'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/routines', ['body_part' => 'lower', 'difficulty' => 'easy'])->assertStatus(422)->assertJsonValidationErrors(['body_part', 'difficulty']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_루틴_상세를_조회할_수_있다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => [[RoutineSetType::MAIN, 40, 15]]]);

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/routines/{$routine->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $routine->id)
            ->assertJsonPath('data.routine_exercises_count', 2)
            ->assertJsonPath('data.routine_exercises.1.exercise.name', '레그 컬')
            ->assertJsonCount(4, 'data.routine_exercises.0.routine_sets')
            ->assertJsonPath('data.routine_exercises.1.routine_sets.0.reps', 15);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_루틴의_일지_정보를_수정할_수_있다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null]);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/routines/{$routine->id}", [
                'title' => '목요일 하체 데이',
                'body_part' => BodyPart::FULL_BODY,
                'difficulty' => RoutineDifficulty::ADVANCED,
                'target_minutes' => '60',
                // 운동과 세트, 받는 회원, 임시저장 여부는 받지 않는다
                'is_draft' => 1,
                'center_user_id' => $this->parkJiyoung->id,
                'routine_exercises' => [],
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.title', '목요일 하체 데이')
            ->assertJsonPath('data.target_minutes', 60)
            ->assertJsonPath('data.routine_exercises_count', 1);

        $this->assertDatabaseHas('routines', [
            'id' => $routine->id,
            'title' => '목요일 하체 데이',
            'body_part' => BodyPart::FULL_BODY,
            'difficulty' => RoutineDifficulty::ADVANCED,
            'target_minutes' => 60,
            'is_draft' => 0,
            'center_user_id' => $this->leeJihoon->id,
        ]);

        // 임시저장한 일지는 부위, 난이도, 목표 시간을 비울 수 있다
        $draft = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['is_draft' => 1]);
        $this->json('patch', "/api/admin/routines/{$draft->id}", ['title' => '임시저장 일지', 'body_part' => null, 'difficulty' => null, 'target_minutes' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.body_part', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_저장한_루틴의_부위_난이도_목표_시간을_비울_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon);

        // 부위, 난이도, 목표 시간은 임시저장일 때만 비어 있을 수 있다 (정해야할것 09-E)
        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/routines/{$routine->id}", ['title' => '하체 집중 루틴', 'body_part' => null, 'difficulty' => null, 'target_minutes' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['body_part', 'difficulty', 'target_minutes']);

        $this->assertEquals(BodyPart::LOWER, $routine->fresh()->body_part);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_루틴을_여러_개_지울_수_있다()
    {
        $first = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['title' => '화요일 하체 데이']);
        $second = $this->createRoutine($this->kimMinsu, $this->leeJihoon);
        $kept = $this->createRoutine($this->parkJungho, $this->leeJihoon);
        $workout = Workout::factory()->create(['routine_id' => $first->id]);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/routines', ['ids' => [$first->id, $second->id]])
            ->assertStatus(200);

        $this->assertSoftDeleted('routines', ['id' => $first->id]);
        $this->assertSoftDeleted('routines', ['id' => $second->id]);
        $this->assertNotSoftDeleted('routines', ['id' => $kept->id]);

        // 회원, 트레이너 목록에서 빠지고, 그 루틴으로 남긴 운동 기록에서는 제목이 보인다
        $this->assertEquals([$kept->id], $this->idsOf($this->getUserRoutines()));
        $this->getTrainerRoutines()->assertStatus(200)->assertJsonCount(0, 'data');
        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/routines/{$first->id}")->assertStatus(404);
        $this->actingAs($this->user)->json('get', "/api/workouts/{$workout->id}")->assertStatus(200)->assertJsonPath('data.routine.title', '화요일 하체 데이');

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/routines')->assertStatus(422)->assertJsonValidationErrors('ids');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_루틴과_운동_기록을_바꿀_수_없다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null]);
        $routineExercise = $routine->routineExercises()->sole();
        $routineSet = $routineExercise->routineSets()->ordered()->firstOrFail();
        $workout = Workout::factory()->create(['routine_id' => $routine->id]);
        $workoutSet = WorkoutSet::factory()->create(['workout_id' => $workout->id, 'routine_set_id' => $routineSet->id]);

        $this->actingAs($this->admin, 'admin');

        // 저장한 일지를 임시저장으로 되돌리거나 다른 회원 일지로 옮길 수 없다. 운동과 세트는 트레이너 회원 일지 작성이 정한다
        $rejections = [
            ["/api/admin/routines/{$routine->id}", ['is_draft' => 1], '루틴은 루틴 수정에서 바꿔 주세요.'],
            ["/api/admin/routines/{$routine->id}", ['center_user_id' => $this->parkJiyoung->id, 'trainer_id' => $this->parkJungho->id], '루틴은 루틴 수정에서 바꿔 주세요.'],
            ["/api/admin/routines/{$routine->id}", ['body_part' => null], '루틴은 루틴 수정에서 바꿔 주세요.'],
            ["/api/admin/routine-exercises/{$routineExercise->id}", ['order' => 5, 'exercise_id' => $this->exercises['legCurl']->id], '루틴의 운동과 세트는 트레이너 회원 일지 작성에서 고쳐 주세요.'],
            ["/api/admin/routine-sets/{$routineSet->id}", ['weight' => 200], '루틴의 운동과 세트는 트레이너 회원 일지 작성에서 고쳐 주세요.'],
            // 운동 기록의 끝난 시각과 실제 값은 회원과 서버가 남긴다
            ["/api/admin/workouts/{$workout->id}", ['ended_at' => now()->format('Y-m-d H:i:s')], '운동 기록은 수정할 수 없습니다.'],
            ["/api/admin/workout-sets/{$workoutSet->id}", ['weight' => 200, 'reps' => 1], '운동 기록은 수정할 수 없습니다.'],
        ];

        foreach ($rejections as [$modelUrl, $fields, $message]) {
            $this->json('patch', '/api/admin/update', ['model_url' => $modelUrl, ...$fields])->assertStatus(403)->assertJsonPath('message', $message);
        }

        $this->assertEquals([0, $this->leeJihoon->id, $this->kimMinsu->id, BodyPart::LOWER], [$routine->fresh()->is_draft, $routine->fresh()->center_user_id, $routine->fresh()->trainer_id, $routine->fresh()->body_part]);
        $this->assertEquals([1, $this->exercises['squat']->id], [$routineExercise->fresh()->order, $routineExercise->fresh()->exercise_id]);
        $this->assertEquals(60.0, (float) $routineSet->fresh()->weight);
        $this->assertNull($workout->fresh()->ended_at);
        $this->assertEquals([60.0, 12], [(float) $workoutSet->fresh()->weight, $workoutSet->fresh()->reps]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_순서_바꾸기로_루틴의_운동과_세트_순서를_바꿀_수_없다()
    {
        // 이지훈 일지는 바벨 백 스쿼트(세트 1개), 박지영 일지는 레그 프레스, 레그 컬(본세트 1개씩)이다
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => [[RoutineSetType::WARMUP, 60, 12], [RoutineSetType::MAIN, 70, 10]]]);
        $otherRoutine = $this->createRoutine($this->kimMinsu, $this->parkJiyoung, [], ['legPress' => [[RoutineSetType::MAIN, 100, 12]], 'legCurl' => [[RoutineSetType::MAIN, 40, 15]]]);
        $squat = $routine->routineExercises()->sole();
        $squatMainSet = $squat->routineSets()->where('order', 2)->sole();
        $otherRoutineExercises = $otherRoutine->routineExercises()->ordered()->get();
        $otherMainSet = $otherRoutineExercises[0]->routineSets()->sole();

        $this->actingAs($this->admin, 'admin');

        // 이웃을 루틴으로 묶지 않아 이지훈 일지 1번을 내리면 박지영 일지 2번과, 본세트 SET 2 를 올리면 박지영 일지 본세트 SET 1 과 자리가 바뀐다
        foreach ([["/api/admin/routine-exercises/{$squat->id}", 'down'], ["/api/admin/routine-sets/{$squatMainSet->id}", 'up']] as [$modelUrl, $direction]) {
            $this->json('patch', '/api/admin/sequence', ['model_url' => $modelUrl, 'direction' => $direction])
                ->assertStatus(403)
                ->assertJsonPath('message', '루틴의 운동과 세트는 트레이너 회원 일지 작성에서 고쳐 주세요.');
        }

        $this->assertEquals([1, 1, 2], [$squat->fresh()->order, $otherRoutineExercises[0]->fresh()->order, $otherRoutineExercises[1]->fresh()->order]);
        $this->assertEquals([2, 1], [$squatMainSet->fresh()->order, $otherMainSet->fresh()->order]);

        // 운동 라이브러리 순서 바꾸기는 그대로 쓴다
        $this->json('patch', '/api/admin/sequence', ['model_url' => "/api/admin/exercises/{$this->exercises['legPress']->id}", 'direction' => 'up'])->assertStatus(200);
        $this->assertEquals($this->exercises['squat']->order, $this->exercises['legPress']->fresh()->order);
    }

    // ─────────────────────────────────────────────────────────────
    // 데이터
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_루틴의_일지_정보를_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-05-12 10:00:00'));
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [
            'title' => '화요일 하체 데이',
            'body_part' => BodyPart::LOWER,
            'difficulty' => RoutineDifficulty::BEGINNER,
            'target_minutes' => 45,
            'memo' => '무릎 통증이 있으면 스쿼트 깊이를 평행까지만 내려가세요.',
            'repeat_weekdays' => [Weekday::TUE, Weekday::THU],
            'is_start_alarm_on' => 1,
            'start_alarm_time' => '18:30',
        ]);

        $item = $this->getTrainerRoutines()->assertStatus(200)->json('data.0');

        $this->assertEquals([
            'id' => $routine->id,
            'center_user_id' => $this->leeJihoon->id,
            'trainer_id' => $this->kimMinsu->id,
            'title' => '화요일 하체 데이',
            'body_part' => BodyPart::LOWER,
            'difficulty' => RoutineDifficulty::BEGINNER,
            'target_minutes' => 45,
            'memo' => '무릎 통증이 있으면 스쿼트 깊이를 평행까지만 내려가세요.',
            'repeat_weekdays' => [Weekday::TUE, Weekday::THU],
            'is_start_alarm_on' => 1,
            'start_alarm_time' => '18:30',
            'is_draft' => 0,
            'routine_exercises_count' => 1,
        ], collect($item)->except(['routine_exercises', 'created_at', 'updated_at'])->all());
        $this->assertTrue(Carbon::parse($item['created_at'])->equalTo(Carbon::parse('2026-05-12 10:00:00')));
        $this->assertTrue(Carbon::parse($item['updated_at'])->equalTo(Carbon::parse('2026-05-12 10:00:00')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_루틴의_운동_수를_조회할_수_있다()
    {
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['created_at' => now()->subDays(2)], ['squat' => null, 'legPress' => null, 'legCurl' => null, 'lunge' => null, 'extension' => null, 'calfRaise' => null]);
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['created_at' => now()->subDay()], []);

        // 루틴 카드 "6개". 운동이 없는 루틴은 0 이다
        $this->assertEquals([0, 6], collect($this->getUserRoutines()->assertStatus(200)->json('data'))->pluck('routine_exercises_count')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_루틴의_구성_운동을_순서대로_조회할_수_있다()
    {
        $routine = Routine::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        // 만든 순서와 화면 순서가 다르다
        foreach (['legCurl' => 3, 'squat' => 1, 'legPress' => 2] as $exerciseKey => $order) {
            RoutineExercise::factory()->create(['routine_id' => $routine->id, 'exercise_id' => $this->exercises[$exerciseKey]->id, 'order' => $order]);
        }

        foreach ([$this->getUserRoutines(), $this->getTrainerRoutines()] as $response) {
            $routineExercises = collect($response->assertStatus(200)->json('data.0.routine_exercises'));

            $this->assertEquals([1, 2, 3], $routineExercises->pluck('order')->all());
            $this->assertEquals([
                'id' => $this->exercises['squat']->id,
                'name' => '바벨 백 스쿼트',
                'equipment' => '스쿼트 랙 1·2',
                'part' => BodyPart::LOWER,
                'order' => $this->exercises['squat']->order,
            ], $routineExercises[0]['exercise']);
            $this->assertEquals(['레그 프레스 45°', '레그 컬'], $routineExercises->slice(1)->pluck('exercise.name')->all());
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_구성_운동의_휴식과_템포와_목표_RPE와_코멘트를_조회할_수_있다()
    {
        $this->storeRoutine($this->routineForm())->assertStatus(200);
        $routine = Routine::query()->sole();

        $routineExercises = $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/routines/{$routine->id}")->assertStatus(200)->json('data.routine_exercises');

        $this->assertEquals(
            ['rest_seconds' => 90, 'tempo' => '2-0-1-0 (천천히 내림)', 'target_rpe' => 8, 'comment' => "무릎이 발끝을 넘지 않도록 주의\n평행까지만 천천히 내려가기"],
            collect($routineExercises[0])->only(['rest_seconds', 'tempo', 'target_rpe', 'comment'])->all()
        );
        // 세트 간 설정을 비운 운동은 null 이다
        $this->assertEquals(
            ['rest_seconds' => null, 'tempo' => null, 'target_rpe' => null, 'comment' => null],
            collect($routineExercises[1])->only(['rest_seconds', 'tempo', 'target_rpe', 'comment'])->all()
        );
        $this->assertEquals([$routineExercises[0]['id'], $routine->id, $this->exercises['squat']->id, 1], [$routineExercises[0]['id'], $routineExercises[0]['routine_id'], $routineExercises[0]['exercise_id'], $routineExercises[0]['order']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_지워진_운동도_구성_운동의_이름이_보인다()
    {
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], ['squat' => null, 'legCurl' => null]);
        $this->exercises['squat']->delete();

        $this->getUserRoutines()
            ->assertStatus(200)
            ->assertJsonPath('data.0.routine_exercises.0.exercise.name', '바벨 백 스쿼트')
            ->assertJsonPath('data.0.routine_exercises.0.exercise.equipment', '스쿼트 랙 1·2');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_구성_운동의_세트를_순서대로_조회할_수_있다()
    {
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, [], []);
        $routineExercise = RoutineExercise::factory()->create(['routine_id' => $routine->id, 'exercise_id' => $this->exercises['squat']->id, 'order' => 1]);
        // 만든 순서와 SET 번호가 다르다
        foreach ([[3, RoutineSetType::MAIN, 80, 8], [1, RoutineSetType::WARMUP, 60, 12], [2, RoutineSetType::MAIN, 70, 10]] as [$order, $type, $weight, $reps]) {
            RoutineSet::factory()->create(['routine_exercise_id' => $routineExercise->id, 'order' => $order, 'type' => $type, 'weight' => $weight, 'reps' => $reps]);
        }

        $routineSets = collect($this->actingAs($this->kimMinsu)->json('get', "/api/trainer/routines/{$routine->id}")->assertStatus(200)->json('data.routine_exercises.0.routine_sets'));

        $this->assertEquals(
            [[1, RoutineSetType::WARMUP, 60.0, 12], [2, RoutineSetType::MAIN, 70.0, 10], [3, RoutineSetType::MAIN, 80.0, 8]],
            $routineSets->map(fn (array $routineSet) => [$routineSet['order'], $routineSet['type'], $routineSet['weight'], $routineSet['reps']])->all()
        );
        $this->assertEquals(['id', 'routine_exercise_id', 'order', 'type', 'weight', 'reps'], array_keys($routineSets[0]));
        $this->assertEquals($routineExercise->id, $routineSets[0]['routine_exercise_id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_무게를_소수_첫째_자리까지_조회할_수_있다()
    {
        $form = $this->routineForm();
        $form['routine_exercises'][0]['routine_sets'][0]['weight'] = 82.5;
        $form['routine_exercises'][0]['routine_sets'][1]['weight'] = 0;
        $form['routine_exercises'][0]['routine_sets'][2]['weight'] = '82.5';

        $routineSets = $this->storeRoutine($form)->assertStatus(200)->json('data.routine_exercises.0.routine_sets');

        // 글자가 아니라 숫자로 내려간다 (소수점 아래가 0 이면 정수 모양). 0 은 맨몸이다
        $this->assertSame([82.5, 0, 82.5, 80], collect($routineSets)->pluck('weight')->all());

        $routine = Routine::query()->sole();
        $this->assertSame(82.5, $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/routines/{$routine->id}")->assertStatus(200)->json('data.routine_exercises.0.routine_sets.0.weight'));
        $this->assertDatabaseHas('routine_sets', ['routine_exercise_id' => $routine->routineExercises()->ordered()->firstOrFail()->id, 'order' => 1, 'weight' => 82.5]);
    }

    // ─────────────────────────────────────────────────────────────
    // 루틴 메모, 반복 요일, 시작 알림 (Figma 수정본 회원 일지 작성 1:12321)
    // ─────────────────────────────────────────────────────────────

    // 화요일, 목요일 18:30 시작 알림을 켠 값
    private function alarmForm(array $overrides = []): array
    {
        return [
            'memo' => '무릎 통증이 있으면 스쿼트 깊이를 평행까지만 내려가세요.',
            'repeat_weekdays' => [Weekday::TUE, Weekday::THU],
            'is_start_alarm_on' => 1,
            'start_alarm_time' => '18:30',
            ...$overrides,
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_일지에_루틴_메모와_반복_요일과_시작_알림을_저장할_수_있다()
    {
        $response = $this->storeRoutine($this->routineForm($this->alarmForm()))
            ->assertStatus(200)
            ->assertJsonPath('data.memo', '무릎 통증이 있으면 스쿼트 깊이를 평행까지만 내려가세요.')
            ->assertJsonPath('data.repeat_weekdays', [Weekday::TUE, Weekday::THU])
            ->assertJsonPath('data.is_start_alarm_on', 1)
            ->assertJsonPath('data.start_alarm_time', '18:30');

        $routine = Routine::query()->findOrFail($response->json('data.id'));
        $this->assertEquals(
            ['무릎 통증이 있으면 스쿼트 깊이를 평행까지만 내려가세요.', [Weekday::TUE, Weekday::THU], 1, '18:30'],
            [$routine->memo, $routine->repeat_weekdays, $routine->is_start_alarm_on, $routine->start_alarm_time]
        );

        // 수정하기로 알림을 끄고 메모와 요일을 비우면 비운 값으로 남는다. 시각은 보낸 값 그대로 둔다 (다시 켤 때 보인다)
        $this->updateRoutine($routine, $this->updateFormOf($routine, ['memo' => null, 'repeat_weekdays' => null, 'is_start_alarm_on' => 0]))
            ->assertStatus(200)
            ->assertJsonPath('data.memo', null)
            ->assertJsonPath('data.repeat_weekdays', [])
            ->assertJsonPath('data.is_start_alarm_on', 0)
            ->assertJsonPath('data.start_alarm_time', '18:30');
        $this->assertDatabaseHas('routines', ['id' => $routine->id, 'memo' => null, 'repeat_weekdays' => null, 'is_start_alarm_on' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_시작_알림을_켜지_않으면_반복_요일과_시각_없이_저장할_수_있다()
    {
        $this->storeRoutine($this->routineForm())
            ->assertStatus(200)
            ->assertJsonPath('data.memo', null)
            ->assertJsonPath('data.repeat_weekdays', [])
            ->assertJsonPath('data.is_start_alarm_on', 0)
            ->assertJsonPath('data.start_alarm_time', null);

        // 알림을 켜지 않고 반복 요일만 고를 수도 있다
        $this->storeRoutine($this->routineForm(['repeat_weekdays' => [Weekday::MON], 'is_start_alarm_on' => 0]))
            ->assertStatus(200)
            ->assertJsonPath('data.repeat_weekdays', [Weekday::MON]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_시작_알림을_켜면_반복_요일과_시각_없이_저장할_수_없다()
    {
        foreach ([
            'repeat_weekdays' => $this->alarmForm(['repeat_weekdays' => null]),
            'start_alarm_time' => $this->alarmForm(['start_alarm_time' => null]),
        ] as $field => $alarmForm) {
            $this->storeRoutine($this->routineForm($alarmForm))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        // 임시저장도 같다
        $this->storeRoutine($this->routineForm(['is_draft' => 1, ...$this->alarmForm(['repeat_weekdays' => []])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('repeat_weekdays');

        $this->assertEquals(0, Routine::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_없는_요일이나_잘못된_시각으로_시작_알림을_저장할_수_없다()
    {
        $invalidForms = [
            'repeat_weekdays.0' => $this->alarmForm(['repeat_weekdays' => [Weekday::HOLIDAY]]),
            'repeat_weekdays.1' => $this->alarmForm(['repeat_weekdays' => [Weekday::TUE, Weekday::TUE]]),
            'start_alarm_time' => $this->alarmForm(['start_alarm_time' => '24:00']),
            'memo' => $this->alarmForm(['memo' => str_repeat('가', Routine::MEMO_MAX_LENGTH + 1)]),
        ];

        foreach ($invalidForms as $field => $alarmForm) {
            $this->storeRoutine($this->routineForm($alarmForm))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertEquals(0, Routine::query()->count());
    }

    private function runRoutineReminders(): void
    {
        $this->artisan('notifications:routine-reminders')->assertSuccessful();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_반복_요일의_시작_알림_시각에_루틴_시작_알림을_받는다()
    {
        // 2026-12-08 은 화요일이다
        $this->travelTo(Carbon::parse('2026-12-08 18:30:00'));
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['title' => '화요일 하체 데이', ...$this->alarmForm()]);

        $this->runRoutineReminders();

        $notification = $this->user->notifications()->sole();
        $this->assertEquals(
            [NotificationType::ROUTINE_REMINDER, '김민수 트레이너', "'화요일 하체 데이' 루틴을 시작할 시간이에요.", $routine->getMorphClass(), $routine->id],
            [$notification->type, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );

        // 같은 날 다시 돌아도 한 번만 보낸다 (명령이 밀려 3분 뒤에 돌아도)
        $this->travelTo(Carbon::parse('2026-12-08 18:33:00'));
        $this->runRoutineReminders();
        $this->assertEquals(1, $this->user->notifications()->count());

        // 다음 반복 요일(목요일)에는 또 보낸다
        $this->travelTo(Carbon::parse('2026-12-10 18:30:00'));
        $this->runRoutineReminders();
        $this->assertEquals(2, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_반복_요일이_아니거나_시각이_되지_않으면_루틴_시작_알림을_받지_않는다()
    {
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm());

        // 수요일 같은 시각, 화요일 시각 1분 전, 화요일 시각에서 5분 넘게 지난 때
        foreach (['2026-12-09 18:30:00', '2026-12-08 18:29:00', '2026-12-08 18:36:00'] as $dateTime) {
            $this->travelTo(Carbon::parse($dateTime));
            $this->runRoutineReminders();
        }

        $this->assertEquals(0, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_알림을_끄거나_임시저장한_루틴이나_지금_센터가_아닌_루틴의_시작_알림을_받지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-12-08 18:30:00'));
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm(['is_start_alarm_on' => 0]));
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, [...$this->alarmForm(), 'is_draft' => 1]);
        // 역삼점 명부의 루틴 (이지훈의 지금 센터는 강남점)
        $this->createRoutine($this->kimMinsu, $this->leeJihoonYeoksam, $this->alarmForm());
        // 앱 계정이 이어지지 않은 회원
        $this->createRoutine($this->kimMinsu, $this->kimMinji, $this->alarmForm());
        // 지워진 명부 행의 루틴
        $deletedCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $this->createRoutine($this->kimMinsu, $deletedCenterUser, $this->alarmForm());
        $deletedCenterUser->delete();

        $this->runRoutineReminders();

        $this->assertEquals(0, $this->user->notifications()->count());
        $this->assertEquals(0, $this->other->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자정_직후의_시작_알림도_받고_앞_날_알림은_받지_않는다()
    {
        // 화요일 00:00 알림과 월요일 23:58 알림. 화요일 00:02 에 돈다
        $this->travelTo(Carbon::parse('2026-12-07 12:00:00'));
        $midnightRoutine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm(['start_alarm_time' => '00:00']));
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm(['repeat_weekdays' => [Weekday::MON], 'start_alarm_time' => '23:58']));

        $this->travelTo(Carbon::parse('2026-12-08 00:02:00'));
        $this->runRoutineReminders();

        $this->assertEquals([$midnightRoutine->id], $this->user->notifications()->pluck('notifiable_id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_시작_알림_시각이_지난_뒤_저장한_루틴의_그날_알림을_받지_않는다()
    {
        // 화요일 18:33 에 18:30 알림을 켜서 저장했다. 다음 반복 요일부터 받는다
        $this->travelTo(Carbon::parse('2026-12-08 18:33:00'));
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm());

        $this->runRoutineReminders();
        $this->assertEquals(0, $this->user->notifications()->count());

        $this->travelTo(Carbon::parse('2026-12-10 18:30:00'));
        $this->runRoutineReminders();
        $this->assertEquals(1, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_출석_알림을_끄면_루틴_시작_알림을_받지_않는다()
    {
        NotificationSetting::factory()->for($this->user, 'account')->create(['type' => NotificationSettingType::ATTENDANCE, 'is_enabled' => 0]);
        $this->travelTo(Carbon::parse('2026-12-08 18:30:00'));
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm());

        $this->runRoutineReminders();

        $this->assertEquals(0, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_담당이_끊기거나_퇴사한_트레이너의_루틴_시작_알림을_받지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-12-08 18:30:00'));
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm());
        // 박정호는 강남점에서 퇴사 처리됐다 (담당 연결은 남아 있다)
        $this->createRoutine($this->parkJungho, $this->leeJihoon, $this->alarmForm());
        CenterTrainer::query()->where('trainer_id', $this->parkJungho->id)->where('center_id', $this->gangnam->id)->update(['status' => CenterTrainerStatus::RESIGNED]);
        // 김민수는 이지훈 담당 연결이 끊겼다
        TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $this->leeJihoon->id)->delete();

        $this->runRoutineReminders();

        $this->assertEquals(0, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이용이_정지된_트레이너의_루틴_시작_알림을_받지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-12-08 18:30:00'));
        $this->createRoutine($this->kimMinsu, $this->leeJihoon, $this->alarmForm());
        $this->kimMinsu->changeSuspension(true);

        $this->runRoutineReminders();
        $this->assertEquals(0, $this->user->notifications()->count());

        $this->kimMinsu->changeSuspension(false);

        $this->runRoutineReminders();
        $this->assertEquals(1, $this->user->notifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_루틴_시작_알림을_누르면_루틴_확인으로_간다()
    {
        $this->assertEquals('/routine', NotificationType::getUrl(NotificationType::ROUTINE_REMINDER, '', 'routine', 1, null));
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 담당이_끝난_회원의_일지는_저장하거나_고칠_수_없고_시작_알림도_보내지_않는다()
    {
        $this->travelTo(Carbon::parse('2026-12-08 18:30:00'));
        $routine = $this->createRoutine($this->kimMinsu, $this->leeJihoon, ['title' => '화요일 하체 데이', ...$this->alarmForm()]);
        // 담당이 바뀐 뒤: 연결 행은 남고 이용권은 다른 트레이너에게 있다
        // 코드로 먼저 등록했던 트레이너도 수업한 뒤 담당이 바뀌면 같다
        TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $this->leeJihoon->id)->update(['source' => \App\Enums\TrainerUserSource::CODE]);
        $ticket = PtTicket::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        Lesson::factory()->completed()->create(['pt_ticket_id' => $ticket->id]);
        $ticket->update(['trainer_id' => $this->parkJungho->id]);

        $this->storeRoutine($this->routineForm())->assertStatus(403)->assertJsonPath('message', '담당이 끝난 회원의 일지는 저장할 수 없습니다.');
        $this->updateRoutine($routine, $this->updateFormOf($routine, ['title' => '바꾼 이름']))
            ->assertStatus(403)
            ->assertJsonPath('message', '담당이 끝난 회원의 일지는 저장할 수 없습니다.');
        $this->runRoutineReminders();

        $this->assertEquals(['화요일 하체 데이'], Routine::query()->pluck('title')->all());
        $this->assertEquals(0, $this->user->notifications()->count());
        // 지난 일지는 계속 본다
        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/routines/{$routine->id}")->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 코드로_등록한_담당은_수업_전에_대표가_바꿔도_일지를_저장할_수_없다()
    {
        TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $this->leeJihoon->id)->update(['source' => \App\Enums\TrainerUserSource::CODE]);
        PtTicket::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->storeRoutine($this->routineForm())->assertStatus(200);

        $this->actingAs($this->gangnam->owner)->json('patch', "/api/owner/center-users/{$this->leeJihoon->id}", [
            'name' => $this->leeJihoon->name,
            'contact' => $this->leeJihoon->contact,
            'trainer_id' => $this->parkJungho->id,
        ])->assertStatus(200);

        $this->storeRoutine($this->routineForm())->assertStatus(403)->assertJsonPath('message', '담당이 끝난 회원의 일지는 저장할 수 없습니다.');
        // 새 담당은 저장한다
        $this->actingAs($this->parkJungho)->json('post', '/api/trainer/routines', $this->routineForm())->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 마지막_수업을_마쳤거나_이용권이_만료돼도_다른_담당이_없으면_일지를_저장하고_고치며_시작_알림도_보낸다()
    {
        $this->travelTo(Carbon::parse('2026-12-08 18:30:00'));
        $routine = $this->createRoutine($this->kimMinsu, $this->parkJiyoung, ['title' => '화요일 하체 데이', ...$this->alarmForm()]);
        $ticket = PtTicket::factory()->create(['center_user_id' => $this->parkJiyoung->id, 'trainer_id' => $this->kimMinsu->id, 'lesson_count' => 1]);
        Lesson::factory()->completed()->create(['pt_ticket_id' => $ticket->id]);
        // 다른 트레이너를 코드로 등록만 해 둔 것은 담당을 넘긴 것이 아니다
        TrainerUser::factory()->byCode()->create(['trainer_id' => $this->parkJungho->id, 'center_user_id' => $this->parkJiyoung->id]);

        $this->storeRoutine($this->routineForm(['center_user_id' => $this->parkJiyoung->id, 'title' => '마지막 수업 뒤 일지']))->assertStatus(200);
        $ticket->update(['expired_on' => '2026-12-07']);
        $this->updateRoutine($routine, $this->updateFormOf($routine, ['title' => '만료 뒤 고친 일지']))->assertStatus(200);

        $this->travelTo(Carbon::parse('2026-12-10 18:30:00'));
        $this->runRoutineReminders();

        $this->assertEquals(1, $this->other->notifications()->count());
    }
}
