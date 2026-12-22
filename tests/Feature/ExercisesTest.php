<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\CenterTrainerStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Exercise;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Utils\Constants;
use Tests\BaseTestCase;

/*
 * 09 루틴과 운동 기록: 운동 라이브러리. 트레이너 회원 일지 작성의 운동추가 목록과 관리자 운동 API.
 * 관리자가 관리하는 전체 공용 목록 하나이고, 운동추가는 그 가운데 지금 센터의 보유 기구만 보인다 (정해야할것 09-A).
 * 여기서는 만든 운동을 모두 강남점 보유 기구로 둔다. 보유 기구와 기구 라이브러리는 CenterExercisesTest 가 본다
 */
class ExercisesTest extends BaseTestCase
{
    private Trainer $trainer;

    private Center $center;

    protected function setUp(): void
    {
        parent::setUp();

        $this->center = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->trainer = Trainer::factory()->create(['name' => '김민수', 'center_id' => $this->center->id]);
        CenterTrainer::factory()->create(['center_id' => $this->center->id, 'trainer_id' => $this->trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);
    }

    // 강남점 보유 기구로 둔 운동
    private function createExercise(string $name, ?string $equipment, string $part, array $attributes = []): Exercise
    {
        $exercise = Exercise::factory()->create(['name' => $name, 'equipment' => $equipment, 'part' => $part, ...$attributes]);
        $this->center->exercises()->attach($exercise->id);

        return $exercise;
    }

    // 운동추가 목록 예시 (ExercisePicker) 와 다른 부위 운동
    private function createLibrary(): array
    {
        return [
            'squat' => $this->createExercise('바벨 백 스쿼트', '스쿼트 랙 1·2', BodyPart::LOWER, ['order' => 1]),
            'legPress' => $this->createExercise('레그 프레스 45°', '레그프레스 머신', BodyPart::LOWER, ['order' => 2]),
            'legCurl' => $this->createExercise('레그 컬', '시티드 레그컬', BodyPart::LOWER, ['order' => 3]),
            'hipThrust' => $this->createExercise('힙 쓰러스트', '바벨·스미스', BodyPart::LOWER, ['order' => 4]),
            'pushUp' => $this->createExercise('푸시업', null, BodyPart::UPPER, ['order' => 5]),
            'benchPress' => $this->createExercise('벤치프레스', '벤치프레스 1·2', BodyPart::CHEST, ['order' => 6]),
            'latPullDown' => $this->createExercise('랫풀다운', '랫풀다운 머신', BodyPart::BACK, ['order' => 7]),
        ];
    }

    private function getTrainerExercises(array $query = [])
    {
        return $this->actingAs($this->trainer)->json('get', '/api/trainer/exercises', $query);
    }

    private function getTrainerLibraryExercises(array $query = [])
    {
        return $this->actingAs($this->trainer)->json('get', '/api/trainer/library-exercises', $query);
    }

    // 기구 라이브러리에서 강남점이 보유하지 않은 운동 이름
    private function getNotOwnedLibraryNames(): array
    {
        return collect($this->getTrainerLibraryExercises(['per_page' => 100])->assertStatus(200)->json('data'))->where('is_owned', 0)->pluck('name')->values()->all();
    }

    private function exerciseForm(array $overrides = []): array
    {
        return [
            'name' => '힙 어덕션',
            'equipment' => '어덕션 머신',
            'part' => BodyPart::LOWER,
            ...$overrides,
        ];
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_운동추가_목록을_부위와_검색어로_조회할_수_있다()
    {
        $library = $this->createLibrary();
        $idsOf = fn (array $query) => collect($this->getTrainerExercises($query)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 부위 칩 전체는 part 없이 관리자가 정한 순서대로
        $this->getTrainerExercises()
            ->assertStatus(200)
            ->assertJsonCount(7, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.name', '바벨 백 스쿼트');
        $this->assertEquals(collect($library)->pluck('id')->all(), $idsOf([]));

        // 상체 칩은 part UPPER 인 운동만 고른다. 가슴, 등 운동을 묶지 않는다
        $this->assertEquals([$library['pushUp']->id], $idsOf(['part' => BodyPart::UPPER]));
        $this->assertEquals([$library['squat']->id, $library['legPress']->id, $library['legCurl']->id, $library['hipThrust']->id], $idsOf(['part' => BodyPart::LOWER]));

        // 검색어는 운동 이름과 기구에서 찾는다 (검색창 기구, 운동명 검색)
        $this->assertEquals([$library['legPress']->id, $library['legCurl']->id], $idsOf(['word' => '레그']));
        $this->assertEquals([$library['legPress']->id, $library['latPullDown']->id], $idsOf(['word' => '머신']));
        $this->assertEquals([$library['squat']->id, $library['benchPress']->id], $idsOf(['word' => '1·2']));
        $this->assertEquals([$library['hipThrust']->id], $idsOf(['word' => '스미스', 'part' => BodyPart::LOWER]));
        $this->assertEquals([], $idsOf(['word' => '스미스', 'part' => BodyPart::CHEST]));

        $this->getTrainerExercises(['per_page' => 2])->assertStatus(200)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 7);

        // 부위는 BodyPart 값만 받는다
        $this->getTrainerExercises(['part' => 'lower'])->assertStatus(422)->assertJsonValidationErrors('part');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지워진_운동을_운동추가_목록에서_볼_수_없다()
    {
        $library = $this->createLibrary();
        $library['legCurl']->delete();

        $names = collect($this->getTrainerExercises()->assertStatus(200)->json('data'))->pluck('name');

        $this->assertCount(6, $names);
        $this->assertNotContains('레그 컬', $names);
        $this->getTrainerExercises(['word' => '레그 컬'])->assertStatus(200)->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_운동추가_목록을_쓸_수_없다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $this->createLibrary();

        $this->actingAs($this->user)
            ->json('get', '/api/trainer/exercises')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    // ─────────────────────────────────────────────────────────────
    // 관리자
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_운동_목록을_조회할_수_있다()
    {
        $library = $this->createLibrary();
        $this->actingAs($this->admin, 'admin');

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/exercises', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 정렬을 보내지 않으면 트레이너 운동추가 목록과 같은 순서다
        $this->json('get', '/api/admin/exercises')
            ->assertStatus(200)
            ->assertJsonCount(7, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.id', $library['squat']->id);

        $this->assertEquals([$library['benchPress']->id], $idsOf(['part' => BodyPart::CHEST]));
        $this->assertEquals([$library['legPress']->id, $library['latPullDown']->id], $idsOf(['word' => '머신']));

        $this->assertEquals([$library['latPullDown']->id, $library['benchPress']->id], $idsOf(['order_by' => 'order', 'order_direction' => 'desc', 'per_page' => 2]));
        $this->assertEquals([$library['latPullDown']->id, $library['legCurl']->id], $idsOf(['order_by' => 'name', 'order_direction' => 'asc', 'per_page' => 2]));
        $this->assertEquals([$library['latPullDown']->id], $idsOf(['order_by' => 'id', 'order_direction' => 'desc', 'per_page' => 1]));

        // 정렬은 id, name, order 만, 부위는 BodyPart 값만 받는다
        $this->json('get', '/api/admin/exercises', ['order_by' => 'part'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/exercises', ['part' => 'ARM'])->assertStatus(422)->assertJsonValidationErrors('part');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_운동을_등록할_수_있다()
    {
        $this->createLibrary();
        $this->actingAs($this->admin, 'admin');

        // 순서를 보내지 않으면 최댓값 + 1 이라 목록 맨 뒤에 온다
        $response = $this->json('post', '/api/admin/exercises', $this->exerciseForm())
            ->assertStatus(200)
            ->assertJsonPath('data.name', '힙 어덕션')
            ->assertJsonPath('data.equipment', '어덕션 머신')
            ->assertJsonPath('data.part', BodyPart::LOWER)
            ->assertJsonPath('data.order', 8);

        $this->assertDatabaseHas('exercises', ['id' => $response->json('data.id'), 'name' => '힙 어덕션', 'equipment' => '어덕션 머신', 'part' => BodyPart::LOWER, 'order' => 8]);

        // 새로 등록한 운동은 어느 센터의 보유 기구도 아니라서 운동추가에는 없고, 기구 라이브러리에 보유하지 않은 운동으로 보인다
        $this->assertNotContains('힙 어덕션', collect($this->getTrainerExercises()->json('data'))->pluck('name'));
        $this->assertEquals(['힙 어덕션'], $this->getNotOwnedLibraryNames());

        // 기구 없는 운동, 순서를 정한 운동
        $this->actingAs($this->admin, 'admin')
            ->json('post', '/api/admin/exercises', $this->exerciseForm(['name' => '루마니안 데드리프트', 'equipment' => null, 'order' => 0]))
            ->assertStatus(200)
            ->assertJsonPath('data.equipment', null)
            ->assertJsonPath('data.order', 0);
        $this->assertEquals(['루마니안 데드리프트', '힙 어덕션'], $this->getNotOwnedLibraryNames());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_범위를_넘는_값으로_운동을_등록할_수_없다()
    {
        $this->actingAs($this->admin, 'admin');

        $invalidForms = [
            'name' => [['name' => ''], ['name' => str_repeat('가', 51)]],
            'equipment' => [['equipment' => str_repeat('가', 51)]],
            'part' => [['part' => null], ['part' => 'lower']],
            'order' => [['order' => -1], ['order' => '첫째']],
        ];

        foreach ($invalidForms as $field => $forms) {
            foreach ($forms as $overrides) {
                $this->json('post', '/api/admin/exercises', $this->exerciseForm($overrides))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, Exercise::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_운동을_수정할_수_있다()
    {
        $library = $this->createLibrary();
        $this->actingAs($this->admin, 'admin');

        $this->json('patch', "/api/admin/exercises/{$library['legCurl']->id}", ['name' => '라잉 레그 컬', 'equipment' => null, 'part' => BodyPart::LOWER, 'order' => 1])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '라잉 레그 컬')
            ->assertJsonPath('data.equipment', null)
            ->assertJsonPath('data.order', 1);

        $this->assertDatabaseHas('exercises', ['id' => $library['legCurl']->id, 'name' => '라잉 레그 컬', 'equipment' => null, 'part' => BodyPart::LOWER, 'order' => 1]);

        // 순서를 비우면 맨 뒤로 간다
        $this->json('patch', "/api/admin/exercises/{$library['squat']->id}", ['name' => '바벨 백 스쿼트', 'equipment' => '스쿼트 랙 1·2', 'part' => BodyPart::LOWER, 'order' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.order', 8);

        $this->json('patch', "/api/admin/exercises/{$library['squat']->id}", ['name' => '', 'part' => 'LEG'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'part']);

        // 거부한 수정은 저장하지 않는다
        $this->assertDatabaseHas('exercises', ['id' => $library['squat']->id, 'name' => '바벨 백 스쿼트', 'equipment' => '스쿼트 랙 1·2', 'part' => BodyPart::LOWER, 'order' => 8]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_운동_상세를_조회할_수_있다()
    {
        $library = $this->createLibrary();

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/exercises/{$library['hipThrust']->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $library['hipThrust']->id)
            ->assertJsonPath('data.name', '힙 쓰러스트')
            ->assertJsonPath('data.equipment', '바벨·스미스');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_운동을_여러_개_지울_수_있다()
    {
        $library = $this->createLibrary();

        // 그 운동을 쓰던 루틴 (김민수가 담당 회원에게 쓴 일지)
        $centerUser = CenterUser::factory()->create(['center_id' => $this->trainer->center_id]);
        TrainerUser::factory()->create(['trainer_id' => $this->trainer->id, 'center_user_id' => $centerUser->id]);
        $routine = Routine::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $this->trainer->id]);
        RoutineExercise::factory()->create(['routine_id' => $routine->id, 'exercise_id' => $library['squat']->id, 'order' => 1]);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/exercises', ['ids' => [$library['squat']->id, $library['legCurl']->id]])
            ->assertStatus(200);

        $this->assertSoftDeleted('exercises', ['id' => $library['squat']->id]);
        $this->assertSoftDeleted('exercises', ['id' => $library['legCurl']->id]);
        $this->assertNotSoftDeleted('exercises', ['id' => $library['legPress']->id]);

        // 운동추가 목록에서만 빠지고, 그 운동을 쓰던 루틴 상세에서는 이름이 그대로 보인다
        $this->assertNotContains('바벨 백 스쿼트', collect($this->getTrainerExercises()->json('data'))->pluck('name'));
        $this->actingAs($this->trainer)
            ->json('get', "/api/trainer/routines/{$routine->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.routine_exercises.0.exercise.name', '바벨 백 스쿼트');

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/exercises')->assertStatus(422)->assertJsonValidationErrors('ids');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_운동_순서를_바꾸면_운동추가_목록_순서가_바뀐다()
    {
        $library = $this->createLibrary();

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/sequence', ['model_url' => "/api/admin/exercises/{$library['legPress']->id}", 'direction' => 'up'])
            ->assertStatus(200);

        // 순서는 센터마다 두지 않은 라이브러리 순서라 부위와 상관없이 바로 위 운동과 자리를 바꾼다
        $this->assertEquals([1, 2], [$library['legPress']->fresh()->order, $library['squat']->fresh()->order]);
        $this->assertEquals(['레그 프레스 45°', '바벨 백 스쿼트'], collect($this->getTrainerExercises(['per_page' => 2])->json('data'))->pluck('name')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_관리자_운동_API를_쓸_수_없다()
    {
        $library = $this->createLibrary();

        $this->actingAs($this->trainer);

        $this->json('get', '/api/admin/exercises')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('post', '/api/admin/exercises', $this->exerciseForm())->assertStatus(401);
        $this->json('delete', '/api/admin/exercises', ['ids' => [$library['squat']->id]])->assertStatus(401);
        $this->json('get', '/api/admin/routines')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertEquals(7, Exercise::query()->count());
    }

    // ─────────────────────────────────────────────────────────────
    // 데이터
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_운동의_이름과_기구와_부위를_조회할_수_있다()
    {
        $squat = $this->createExercise('바벨 백 스쿼트', '스쿼트 랙 1·2', BodyPart::LOWER, ['order' => 1]);
        $deadlift = $this->createExercise('루마니안 데드리프트', null, BodyPart::LOWER, ['order' => 2]);

        $this->getTrainerExercises()
            ->assertStatus(200)
            ->assertJsonPath('data.0', [
                'id' => $squat->id,
                'name' => '바벨 백 스쿼트',
                'equipment' => '스쿼트 랙 1·2',
                'part' => BodyPart::LOWER,
                'order' => 1,
            ])
            ->assertJsonPath('data.1', [
                'id' => $deadlift->id,
                'name' => '루마니안 데드리프트',
                'equipment' => null,
                'part' => BodyPart::LOWER,
                'order' => 2,
            ]);
    }
}
