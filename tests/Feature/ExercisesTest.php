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

    private function createExercise(string $name, ?string $equipment, string $part, array $attributes = []): Exercise
    {
        $exercise = Exercise::factory()->create(['name' => $name, 'equipment' => $equipment, 'part' => $part, ...$attributes]);
        $this->center->exercises()->attach($exercise->id);

        return $exercise;
    }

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

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_운동추가_목록을_부위와_검색어로_조회할_수_있다()
    {
        $library = $this->createLibrary();
        $idsOf = fn (array $query) => collect($this->getTrainerExercises($query)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->getTrainerExercises()
            ->assertStatus(200)
            ->assertJsonCount(7, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.name', '바벨 백 스쿼트');
        $this->assertEquals(collect($library)->pluck('id')->all(), $idsOf([]));

        $this->assertEquals([$library['pushUp']->id], $idsOf(['part' => BodyPart::UPPER]));
        $this->assertEquals([$library['squat']->id, $library['legPress']->id, $library['legCurl']->id, $library['hipThrust']->id], $idsOf(['part' => BodyPart::LOWER]));

        $this->assertEquals([$library['legPress']->id, $library['legCurl']->id], $idsOf(['word' => '레그']));
        $this->assertEquals([$library['legPress']->id, $library['latPullDown']->id], $idsOf(['word' => '머신']));
        $this->assertEquals([$library['squat']->id, $library['benchPress']->id], $idsOf(['word' => '1·2']));
        $this->assertEquals([$library['hipThrust']->id], $idsOf(['word' => '스미스', 'part' => BodyPart::LOWER]));
        $this->assertEquals([], $idsOf(['word' => '스미스', 'part' => BodyPart::CHEST]));

        $this->getTrainerExercises(['per_page' => 2])->assertStatus(200)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 7);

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
        $this->createLibrary();

        $this->actingAs($this->user)
            ->json('get', '/api/trainer/exercises')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_운동_목록을_조회할_수_있다()
    {
        $library = $this->createLibrary();
        $this->actingAs($this->admin, 'admin');

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/exercises', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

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

        $this->json('get', '/api/admin/exercises', ['order_by' => 'part'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/exercises', ['part' => 'ARM'])->assertStatus(422)->assertJsonValidationErrors('part');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_운동을_등록할_수_있다()
    {
        $this->createLibrary();
        $this->actingAs($this->admin, 'admin');

        $response = $this->json('post', '/api/admin/exercises', $this->exerciseForm())
            ->assertStatus(200)
            ->assertJsonPath('data.name', '힙 어덕션')
            ->assertJsonPath('data.equipment', '어덕션 머신')
            ->assertJsonPath('data.part', BodyPart::LOWER)
            ->assertJsonPath('data.order', 8);

        $this->assertDatabaseHas('exercises', ['id' => $response->json('data.id'), 'name' => '힙 어덕션', 'equipment' => '어덕션 머신', 'part' => BodyPart::LOWER, 'order' => 8]);

        $this->assertNotContains('힙 어덕션', collect($this->getTrainerExercises()->json('data'))->pluck('name'));
        $this->assertEquals(['힙 어덕션'], $this->getNotOwnedLibraryNames());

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

        $this->json('patch', "/api/admin/exercises/{$library['squat']->id}", ['name' => '바벨 백 스쿼트', 'equipment' => '스쿼트 랙 1·2', 'part' => BodyPart::LOWER, 'order' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.order', 8);

        $this->json('patch', "/api/admin/exercises/{$library['squat']->id}", ['name' => '', 'part' => 'LEG'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['name', 'part']);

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
