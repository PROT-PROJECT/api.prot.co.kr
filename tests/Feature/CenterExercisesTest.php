<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\CenterTrainerStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\Exercise;
use App\Models\Owner;
use App\Models\Trainer;
use App\Utils\Constants;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\BaseTestCase;

class CenterExercisesTest extends BaseTestCase
{
    private Owner $owner;

    private Trainer $trainer;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private array $library;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $otherOwner = Owner::factory()->create();
        $this->seolleung = Center::factory()->create(['owner_id' => $otherOwner->id, 'name' => '짐무드 선릉점']);
        $otherOwner->update(['center_id' => $this->seolleung->id]);

        $this->trainer = Trainer::factory()->create(['name' => '김민수', 'center_id' => $this->gangnam->id]);
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);
        CenterTrainer::factory()->create(['center_id' => $this->seolleung->id, 'trainer_id' => $this->trainer->id, 'status' => CenterTrainerStatus::ACTIVE]);

        $this->library = [
            'squat' => $this->createExercise('바벨 백 스쿼트', '스쿼트 랙 1·2', BodyPart::LOWER, 1),
            'legPress' => $this->createExercise('레그 프레스 45°', '레그프레스 머신', BodyPart::LOWER, 2),
            'legCurl' => $this->createExercise('레그 컬', '시티드 레그컬', BodyPart::LOWER, 3),
            'hipThrust' => $this->createExercise('힙 쓰러스트', '바벨·스미스', BodyPart::LOWER, 4),
            'pushUp' => $this->createExercise('푸시업', null, BodyPart::UPPER, 5),
            'benchPress' => $this->createExercise('벤치프레스', '벤치프레스 1·2', BodyPart::CHEST, 6),
            'latPullDown' => $this->createExercise('랫풀다운', '랫풀다운 머신', BodyPart::BACK, 7),
        ];

        $this->gangnam->exercises()->attach($this->idsOf(['squat', 'legPress', 'legCurl', 'benchPress']));
        $this->yeoksam->exercises()->attach($this->idsOf(['latPullDown']));
        $this->seolleung->exercises()->attach($this->idsOf(['pushUp']));
    }

    private function createExercise(string $name, ?string $equipment, string $part, int $order): Exercise
    {
        return Exercise::factory()->create(['name' => $name, 'equipment' => $equipment, 'part' => $part, 'order' => $order]);
    }

    private function idsOf(array $keys): array
    {
        return collect($keys)->map(fn (string $key) => $this->library[$key]->id)->all();
    }

    private function centerExerciseIds(Center $center): array
    {
        return DB::table('center_exercises')->where('center_id', $center->id)->orderBy('exercise_id')->pluck('exercise_id')->all();
    }

    private function sortedIdsOf(array $keys): array
    {
        return collect($this->idsOf($keys))->sort()->values()->all();
    }

    private function responseIds($response): array
    {
        return collect($response->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    private function notOwnedIds($response): array
    {
        return collect($response->assertStatus(200)->json('data'))->where('is_owned', 0)->pluck('id')->values()->all();
    }

    private function centerHeader(Center $center): array
    {
        return [Center::REQUEST_HEADER => $center->id];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_운동추가_목록은_지금_센터의_보유_기구만_보인다()
    {
        $this->actingAs($this->trainer);

        $this->assertEquals($this->idsOf(['squat', 'legPress', 'legCurl', 'benchPress']), $this->responseIds($this->json('get', '/api/trainer/exercises')));

        $this->assertEquals($this->idsOf(['squat', 'legPress', 'legCurl']), $this->responseIds($this->json('get', '/api/trainer/exercises', ['part' => BodyPart::LOWER])));
        $this->assertEquals($this->idsOf(['legPress']), $this->responseIds($this->json('get', '/api/trainer/exercises', ['word' => '머신'])));
        $this->assertEquals([], $this->responseIds($this->json('get', '/api/trainer/exercises', ['word' => '힙 쓰러스트'])));

        $this->assertEquals($this->idsOf(['pushUp']), $this->responseIds($this->json('get', '/api/trainer/exercises', [], $this->centerHeader($this->seolleung))));

        $this->library['legCurl']->delete();
        $this->assertEquals($this->idsOf(['squat', 'legPress', 'benchPress']), $this->responseIds($this->json('get', '/api/trainer/exercises')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_기구_라이브러리는_보유하지_않은_운동을_먼저_보이고_보유한_운동은_보유_표시와_같이_보인다()
    {
        $this->actingAs($this->trainer);

        $this->json('get', '/api/trainer/library-exercises')
            ->assertStatus(200)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 7)
            ->assertJsonPath('data.0', [
                'id' => $this->library['hipThrust']->id,
                'name' => '힙 쓰러스트',
                'equipment' => '바벨·스미스',
                'part' => BodyPart::LOWER,
                'order' => 4,
                'is_owned' => 0,
            ])
            ->assertJsonPath('data.3.id', $this->library['squat']->id)
            ->assertJsonPath('data.3.is_owned', 1);

        $libraryResponse = $this->json('get', '/api/trainer/library-exercises');
        $this->assertEquals($this->idsOf(['hipThrust', 'pushUp', 'latPullDown', 'squat', 'legPress', 'legCurl', 'benchPress']), $this->responseIds($libraryResponse));
        $this->assertEquals([0, 0, 0, 1, 1, 1, 1], collect($libraryResponse->json('data'))->pluck('is_owned')->all());

        $this->assertEquals($this->idsOf(['latPullDown']), $this->responseIds($this->json('get', '/api/trainer/library-exercises', ['part' => BodyPart::BACK])));
        $this->assertEquals($this->idsOf(['hipThrust', 'squat', 'legPress', 'legCurl']), $this->responseIds($this->json('get', '/api/trainer/library-exercises', ['part' => BodyPart::LOWER])));
        $this->assertEquals($this->idsOf(['latPullDown', 'legPress']), $this->responseIds($this->json('get', '/api/trainer/library-exercises', ['word' => '머신'])));
        $this->json('get', '/api/trainer/library-exercises', ['per_page' => 2])->assertStatus(200)->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 7);

        $seolleungResponse = $this->json('get', '/api/trainer/library-exercises', [], $this->centerHeader($this->seolleung));
        $this->assertEquals($this->idsOf(['squat', 'legPress', 'legCurl', 'hipThrust', 'benchPress', 'latPullDown', 'pushUp']), $this->responseIds($seolleungResponse));
        $this->assertEquals($this->idsOf(['squat', 'legPress', 'legCurl', 'hipThrust', 'benchPress', 'latPullDown']), $this->notOwnedIds($seolleungResponse));

        $this->library['pushUp']->delete();
        $this->library['legCurl']->delete();
        $this->assertEquals($this->idsOf(['hipThrust', 'latPullDown', 'squat', 'legPress', 'benchPress']), $this->responseIds($this->json('get', '/api/trainer/library-exercises')));

        $this->json('get', '/api/trainer/library-exercises', ['part' => 'back'])->assertStatus(422)->assertJsonValidationErrors('part');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_라이브러리_운동을_지금_센터_보유_기구로_가져올_수_있다()
    {
        $this->actingAs($this->trainer)
            ->json('post', '/api/trainer/center-exercises', ['exercise_ids' => $this->idsOf(['hipThrust', 'latPullDown'])])
            ->assertStatus(200);

        $this->assertEquals($this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'hipThrust', 'benchPress', 'latPullDown']), $this->centerExerciseIds($this->gangnam));
        $this->assertEquals($this->sortedIdsOf(['latPullDown']), $this->centerExerciseIds($this->yeoksam));
        $this->assertEquals($this->sortedIdsOf(['pushUp']), $this->centerExerciseIds($this->seolleung));

        $this->assertEquals($this->idsOf(['squat', 'legPress', 'legCurl', 'hipThrust', 'benchPress', 'latPullDown']), $this->responseIds($this->json('get', '/api/trainer/exercises')));
        $this->assertEquals($this->idsOf(['pushUp']), $this->notOwnedIds($this->json('get', '/api/trainer/library-exercises')));

        $this->json('post', '/api/trainer/center-exercises', ['exercise_ids' => $this->idsOf(['squat', 'pushUp', 'pushUp'])])->assertStatus(200);
        $this->assertEquals(7, DB::table('center_exercises')->where('center_id', $this->gangnam->id)->count());

        $this->json('post', '/api/trainer/center-exercises', ['exercise_ids' => $this->idsOf(['legCurl'])], $this->centerHeader($this->seolleung))->assertStatus(200);
        $this->assertEquals($this->sortedIdsOf(['legCurl', 'pushUp']), $this->centerExerciseIds($this->seolleung));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_없는_운동을_가져올_수_없다()
    {
        $this->actingAs($this->trainer);
        $this->library['hipThrust']->delete();

        foreach ([$this->idsOf(['latPullDown', 'hipThrust']), [...$this->idsOf(['latPullDown']), 999999]] as $exerciseIds) {
            $this->json('post', '/api/trainer/center-exercises', ['exercise_ids' => $exerciseIds])
                ->assertStatus(403)
                ->assertJsonPath('message', Exercise::MISSING_MESSAGE);
        }

        $this->json('post', '/api/trainer/center-exercises')->assertStatus(422)->assertJsonValidationErrors('exercise_ids');
        $this->json('post', '/api/trainer/center-exercises', ['exercise_ids' => []])->assertStatus(422)->assertJsonValidationErrors('exercise_ids');
        $this->json('post', '/api/trainer/center-exercises', ['exercise_ids' => ['랫풀다운']])->assertStatus(422)->assertJsonValidationErrors('exercise_ids.0');

        $this->assertEquals($this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'benchPress']), $this->centerExerciseIds($this->gangnam));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 일하는_센터가_아니면_보유_기구를_보거나_더할_수_없다()
    {
        $resigned = Trainer::factory()->create(['center_id' => $this->gangnam->id]);
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $resigned->id, 'status' => CenterTrainerStatus::RESIGNED]);
        $noCenter = Trainer::factory()->create(['center_id' => null]);

        foreach ([$resigned, $noCenter] as $trainer) {
            $this->actingAs($trainer);

            $this->json('get', '/api/trainer/exercises')->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
            $this->json('get', '/api/trainer/library-exercises')->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
            $this->json('post', '/api/trainer/center-exercises', ['exercise_ids' => $this->idsOf(['hipThrust'])])->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        }

        $this->actingAs($this->trainer)
            ->json('post', '/api/trainer/center-exercises', ['exercise_ids' => $this->idsOf(['hipThrust'])], $this->centerHeader($this->yeoksam))
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        $this->assertEquals($this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'benchPress']), $this->centerExerciseIds($this->gangnam));
        $this->assertEquals($this->sortedIdsOf(['latPullDown']), $this->centerExerciseIds($this->yeoksam));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_대표는_트레이너_보유_기구_API를_쓸_수_없다()
    {
        foreach ([$this->user, $this->owner] as $account) {
            $this->actingAs($account);

            $this->json('get', '/api/trainer/library-exercises')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
            $this->json('post', '/api/trainer/center-exercises', ['exercise_ids' => $this->idsOf(['hipThrust'])])->assertStatus(401);
        }

        $this->assertEquals($this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'benchPress']), $this->centerExerciseIds($this->gangnam));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_운동_라이브러리를_보유_여부와_같이_조회할_수_있다()
    {
        $this->actingAs($this->owner);

        $response = $this->json('get', '/api/owner/exercises')
            ->assertStatus(200)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('counts', ['total' => 7, 'owned' => 4])
            ->assertJsonPath('data.0', [
                'id' => $this->library['squat']->id,
                'name' => '바벨 백 스쿼트',
                'equipment' => '스쿼트 랙 1·2',
                'part' => BodyPart::LOWER,
                'order' => 1,
                'is_owned' => 1,
            ]);
        $this->assertEquals(
            [1, 1, 1, 0, 0, 1, 0],
            collect($response->json('data'))->pluck('is_owned')->all()
        );
        $this->assertEquals($this->idsOf(['squat', 'legPress', 'legCurl', 'hipThrust', 'pushUp', 'benchPress', 'latPullDown']), $this->responseIds($response));

        $this->assertEquals($this->idsOf(['squat', 'legPress', 'legCurl', 'benchPress']), $this->responseIds($this->json('get', '/api/owner/exercises', ['ownership' => 'owned'])));
        $this->assertEquals($this->idsOf(['hipThrust', 'pushUp', 'latPullDown']), $this->responseIds($this->json('get', '/api/owner/exercises', ['ownership' => 'not_owned'])));

        $this->json('get', '/api/owner/exercises', ['ownership' => 'owned', 'part' => BodyPart::LOWER])
            ->assertStatus(200)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('counts', ['total' => 4, 'owned' => 3]);
        $this->json('get', '/api/owner/exercises', ['word' => '머신'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $this->library['legPress']->id)
            ->assertJsonPath('data.1.id', $this->library['latPullDown']->id)
            ->assertJsonPath('counts', ['total' => 2, 'owned' => 1]);
        $this->json('get', '/api/owner/exercises', ['per_page' => 3, 'page' => 3])->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 7);

        $this->json('get', '/api/owner/exercises', ['ownership' => 'owned'], $this->centerHeader($this->yeoksam))
            ->assertStatus(200)
            ->assertJsonPath('counts', ['total' => 7, 'owned' => 1])
            ->assertJsonPath('data.0.id', $this->library['latPullDown']->id);

        $this->library['squat']->delete();
        $this->json('get', '/api/owner/exercises')->assertStatus(200)->assertJsonCount(6, 'data')->assertJsonPath('counts', ['total' => 6, 'owned' => 3]);

        $this->json('get', '/api/owner/exercises', ['ownership' => 'OWNED'])->assertStatus(422)->assertJsonValidationErrors('ownership');
        $this->json('get', '/api/owner/exercises', ['part' => 'lower'])->assertStatus(422)->assertJsonValidationErrors('part');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_운동을_보유_기구에_넣고_뺄_수_있다()
    {
        $this->actingAs($this->owner);

        $this->json('post', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['hipThrust', 'pushUp', 'squat'])])->assertStatus(200);
        $this->assertEquals($this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'hipThrust', 'pushUp', 'benchPress']), $this->centerExerciseIds($this->gangnam));

        $this->json('delete', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['squat', 'hipThrust', 'latPullDown'])])->assertStatus(200);
        $this->assertEquals($this->sortedIdsOf(['legPress', 'legCurl', 'pushUp', 'benchPress']), $this->centerExerciseIds($this->gangnam));

        $this->actingAs($this->trainer);
        $this->assertEquals($this->idsOf(['legPress', 'legCurl', 'pushUp', 'benchPress']), $this->responseIds($this->json('get', '/api/trainer/exercises')));
        $this->assertEquals($this->idsOf(['squat', 'hipThrust', 'latPullDown']), $this->notOwnedIds($this->json('get', '/api/trainer/library-exercises')));
        $this->assertEquals($this->sortedIdsOf(['latPullDown']), $this->centerExerciseIds($this->yeoksam));
        $this->assertEquals($this->sortedIdsOf(['pushUp']), $this->centerExerciseIds($this->seolleung));

        $this->actingAs($this->owner)
            ->json('post', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['benchPress'])], $this->centerHeader($this->yeoksam))
            ->assertStatus(200);
        $this->json('delete', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['latPullDown'])], $this->centerHeader($this->yeoksam))->assertStatus(200);
        $this->assertEquals($this->sortedIdsOf(['benchPress']), $this->centerExerciseIds($this->yeoksam));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_없는_운동을_보유_기구에_넣을_수_없다()
    {
        $this->actingAs($this->owner);
        $this->library['latPullDown']->delete();

        $this->json('post', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['hipThrust', 'latPullDown'])])
            ->assertStatus(403)
            ->assertJsonPath('message', Exercise::MISSING_MESSAGE);

        $this->json('post', '/api/owner/center-exercises', ['exercise_ids' => []])->assertStatus(422)->assertJsonValidationErrors('exercise_ids');
        $this->json('delete', '/api/owner/center-exercises')->assertStatus(422)->assertJsonValidationErrors('exercise_ids');
        $this->json('delete', '/api/owner/center-exercises', ['exercise_ids' => ['스쿼트']])->assertStatus(422)->assertJsonValidationErrors('exercise_ids.0');

        $this->assertEquals($this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'benchPress']), $this->centerExerciseIds($this->gangnam));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_대표의_센터_보유_기구를_보거나_바꿀_수_없다()
    {
        $this->actingAs($this->owner);
        $header = $this->centerHeader($this->seolleung);

        $this->json('get', '/api/owner/exercises', [], $header)->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        $this->json('post', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['squat'])], $header)->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        $this->json('delete', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['pushUp'])], $header)->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        $this->assertEquals($this->sortedIdsOf(['pushUp']), $this->centerExerciseIds($this->seolleung));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_트레이너는_대표_보유_기구_API를_쓸_수_없다()
    {
        foreach ([$this->user, $this->trainer] as $account) {
            $this->actingAs($account);

            $this->json('get', '/api/owner/exercises')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
            $this->json('post', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['hipThrust'])])->assertStatus(401);
            $this->json('delete', '/api/owner/center-exercises', ['exercise_ids' => $this->idsOf(['squat'])])->assertStatus(401);
        }

        $this->assertEquals($this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'benchPress']), $this->centerExerciseIds($this->gangnam));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 보유_기구를_만들_때_지금_있는_센터에는_지우지_않은_운동을_모두_넣는다()
    {
        $this->library['benchPress']->delete();
        $this->yeoksam->delete();

        Schema::drop('center_exercises');
        $migration = require database_path('migrations/2026_12_11_200001_create_center_exercises_table.php');
        $migration->up();

        $allIds = $this->sortedIdsOf(['squat', 'legPress', 'legCurl', 'hipThrust', 'pushUp', 'latPullDown']);
        $this->assertEquals($allIds, $this->centerExerciseIds($this->gangnam));
        $this->assertEquals($allIds, $this->centerExerciseIds($this->yeoksam));
        $this->assertEquals($allIds, $this->centerExerciseIds($this->seolleung));

        $newCenter = Center::factory()->create(['owner_id' => $this->owner->id]);
        $this->assertEquals([], $this->centerExerciseIds($newCenter));
    }
}
