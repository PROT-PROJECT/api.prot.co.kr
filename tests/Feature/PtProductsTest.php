<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\PtProductType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Owner;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 10 PT 상품과 결제: 트레이너 PT 상품관리, 대표 설정 헬스장 상품의 PT 상품 카드와 추가, 수정 모달, 관리자 PT 상품 API
 */
class PtProductsTest extends BaseTestCase
{
    use CreatesTrainers;

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    private Trainer $parkJungho;

    protected function setUp(): void
    {
        parent::setUp();

        // 대표 박지훈의 강남점(지금 센터)과 역삼점, 다른 대표의 짐무드 선릉점
        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $otherOwner = Owner::factory()->create();
        $this->seolleung = Center::factory()->create(['owner_id' => $otherOwner->id, 'name' => '짐무드 선릉점']);
        $otherOwner->update(['center_id' => $this->seolleung->id]);

        // 김민수는 강남점과 짐무드 선릉점에서 일하고 지금 센터는 강남점이다
        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $this->parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
    }

    // 소속(센터 id => 상태)을 같이 만든다. 지금 센터는 첫 소속 센터다

    private function createProduct(Trainer $trainer, Center $center, array $attributes = []): PtProduct
    {
        return PtProduct::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, ...$attributes]);
    }

    // 상품 수정 모달 값 (PT 15회 / 여름맞이 몸만들기 / 15회 / 60분 / 800,000 / 6개월)
    private function trainerForm(array $overrides = []): array
    {
        return [
            'name' => 'PT 15회',
            'subtitle' => '여름맞이 몸만들기',
            'lesson_count' => 15,
            'lesson_minutes' => 60,
            'price' => 800000,
            'valid_months' => 6,
            ...$overrides,
        ];
    }

    private function ownerForm(array $overrides = []): array
    {
        return [
            'name' => 'PT 10회',
            'lesson_count' => 10,
            'price' => 600000,
            'valid_months' => 3,
            'trainer_id' => $this->parkJungho->id,
            ...$overrides,
        ];
    }

    private function getTrainerProducts()
    {
        return $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/pt-products');
    }

    private function getOwnerProducts()
    {
        return $this->actingAs($this->owner)->json('get', '/api/owner/pt-products');
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터의_자기_PT_상품_목록을_조회할_수_있다()
    {
        $first = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권']);
        $hidden = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => 'PT 15회', 'is_visible' => 0]);
        $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '지운 상품'])->delete();
        // 다른 트레이너 상품, 같은 트레이너의 다른 센터 상품
        $this->createProduct($this->parkJungho, $this->gangnam, ['name' => '박정호 PT']);
        $this->createProduct($this->kimMinsu, $this->seolleung, ['name' => '선릉점 PT']);

        $response = $this->getTrainerProducts()->assertStatus(200);

        // 추가한 순서이고 숨긴 상품도 온다. 페이지가 없다
        $this->assertEquals([$first->id, $hidden->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals([1, 0], collect($response->json('data'))->pluck('is_visible')->all());
        $response->assertJsonMissingPath('meta');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_PT_상품을_등록할_수_있다()
    {
        $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권']);

        $response = $this->actingAs($this->kimMinsu)
            ->json('post', '/api/trainer/pt-products', $this->trainerForm())
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'PT 15회')
            ->assertJsonPath('data.subtitle', '여름맞이 몸만들기')
            ->assertJsonPath('data.lesson_count', 15)
            ->assertJsonPath('data.lesson_minutes', 60)
            ->assertJsonPath('data.price', 800000)
            ->assertJsonPath('data.valid_months', 6)
            ->assertJsonPath('data.type', PtProductType::NORMAL)
            ->assertJsonPath('data.is_visible', 1)
            ->assertJsonPath('data.trainer_id', $this->kimMinsu->id);

        $product = PtProduct::query()->findOrFail($response->json('data.id'));
        $this->assertEquals($this->gangnam->id, $product->center_id);
        $this->assertEquals($this->kimMinsu->id, $product->trainer_id);
        $this->assertEquals(PtProductType::NORMAL, $product->type);
        $this->assertEquals(1, $product->is_visible);
        $this->assertEquals(PtProduct::query()->where('id', '!=', $product->id)->max('order') + 1, $product->order);
        $this->assertEquals($product->order, $response->json('data.order'));

        // 새 상품이 목록 맨 아래에 온다
        $this->assertEquals('PT 15회', collect($this->getTrainerProducts()->json('data'))->last()['name']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_소속_센터가_없으면_PT_상품을_등록할_수_없다()
    {
        $noCenterTrainer = Trainer::factory()->create(['center_id' => null]);
        // 퇴사 처리된 센터를 지금 센터로 둔 트레이너
        $resignedTrainer = $this->createTrainer('퇴사 트레이너', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);

        foreach ([$noCenterTrainer, $resignedTrainer] as $trainer) {
            $this->actingAs($trainer)
                ->json('post', '/api/trainer/pt-products', $this->trainerForm())
                ->assertStatus(403)
                ->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }

        $this->assertEquals(0, PtProduct::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_판매_가격을_0원으로_등록하면_무료_체험_상품이_된다()
    {
        $response = $this->actingAs($this->kimMinsu)
            ->json('post', '/api/trainer/pt-products', $this->trainerForm(['name' => 'PT 무료 체험', 'lesson_count' => 1, 'price' => 0]))
            ->assertStatus(200)
            ->assertJsonPath('data.type', PtProductType::TRIAL)
            ->assertJsonPath('data.price', 0);

        $productId = $response->json('data.id');
        $this->assertEquals(PtProductType::TRIAL, PtProduct::query()->findOrFail($productId)->type);

        // 같은 상품을 유료로 고치면 일반 상품이 된다
        $this->json('patch', "/api/trainer/pt-products/{$productId}", $this->trainerForm(['name' => '1회 PT권', 'lesson_count' => 1, 'price' => 60000]))
            ->assertStatus(200)
            ->assertJsonPath('data.type', PtProductType::NORMAL);

        $this->assertEquals(PtProductType::NORMAL, PtProduct::query()->findOrFail($productId)->type);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_범위를_넘는_숫자로_PT_상품을_등록할_수_없다()
    {
        $invalidForms = [
            'lesson_count' => [['lesson_count' => 0], ['lesson_count' => 1000]],
            'price' => [['price' => 10000000000], ['price' => -1], ['price' => '800,000']],
            'valid_months' => [['valid_months' => 0]],
            'lesson_minutes' => [['lesson_minutes' => 0]],
            'name' => [['name' => ''], ['name' => str_repeat('가', 51)]],
            'subtitle' => [['subtitle' => str_repeat('가', 51)]],
        ];

        foreach ($invalidForms as $field => $forms) {
            foreach ($forms as $overrides) {
                $this->actingAs($this->kimMinsu)
                    ->json('post', '/api/trainer/pt-products', $this->trainerForm($overrides))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, PtProduct::query()->count());

        // 판매 가격은 숫자 10자리, 횟수와 기간은 3자리까지 받는다
        $this->actingAs($this->kimMinsu)
            ->json('post', '/api/trainer/pt-products', $this->trainerForm(['lesson_count' => 999, 'lesson_minutes' => 999, 'valid_months' => 999, 'price' => 9999999999]))
            ->assertStatus(200)
            ->assertJsonPath('data.price', 9999999999);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기_PT_상품을_수정할_수_있다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, [
            'name' => 'PT 10회',
            'subtitle' => null,
            'lesson_count' => 10,
            'lesson_minutes' => 50,
            'price' => 600000,
            'valid_months' => 3,
            'is_visible' => 0,
            'order' => 5,
        ]);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/pt-products/{$product->id}", $this->trainerForm(['lesson_count' => '15', 'price' => '800000']))
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'PT 15회')
            ->assertJsonPath('data.lesson_count', 15)
            ->assertJsonPath('data.price', 800000);

        $this->assertDatabaseHas('pt_products', [
            'id' => $product->id,
            'name' => 'PT 15회',
            'subtitle' => '여름맞이 몸만들기',
            'lesson_count' => 15,
            'lesson_minutes' => 60,
            'price' => 800000,
            'valid_months' => 6,
            'type' => PtProductType::NORMAL,
            // 노출과 순서는 그대로다
            'is_visible' => 0,
            'order' => 5,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_PT_상품을_수정할_수_없다()
    {
        $product = $this->createProduct($this->parkJungho, $this->gangnam, ['name' => '박정호 PT', 'price' => 500000]);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/pt-products/{$product->id}", $this->trainerForm())
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 상품만 고칠 수 있습니다.');

        $this->assertEquals(['박정호 PT', 500000], [$product->fresh()->name, $product->fresh()->price]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_센터의_자기_PT_상품을_수정할_수_없다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->seolleung, ['name' => '선릉점 PT', 'price' => 500000]);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/pt-products/{$product->id}", $this->trainerForm())
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 상품만 고칠 수 있습니다.');

        $this->assertEquals(['선릉점 PT', 500000], [$product->fresh()->name, $product->fresh()->price]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_상품_가격을_바꿔도_이미_만든_PT_이용권_가격은_그대로다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => 'PT 15회', 'lesson_count' => 15, 'price' => 800000]);
        $ticket = PtTicket::factory()->for(CenterUser::factory()->create(['center_id' => $this->gangnam->id]))->create([
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $product->id,
            'name' => 'PT 15회',
            'lesson_count' => 15,
            'price' => 800000,
        ]);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/pt-products/{$product->id}", $this->trainerForm(['name' => 'PT 15회 특가', 'price' => 900000]))
            ->assertStatus(200);

        $ticket->refresh();
        $this->assertEquals(['PT 15회', 15, 800000], [$ticket->name, $ticket->lesson_count, $ticket->price]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_PT_상품_노출을_켜고_끌_수_있다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/pt-products/{$product->id}/visibility", ['is_visible' => 0])
            ->assertStatus(200)
            ->assertJsonPath('data.is_visible', 0);
        $this->assertEquals(0, $product->fresh()->is_visible);

        // 두 번 보내도 보낸 값 그대로다
        $this->json('patch', "/api/trainer/pt-products/{$product->id}/visibility", ['is_visible' => 0])->assertStatus(200);
        $this->assertEquals(0, $product->fresh()->is_visible);

        $this->json('patch', "/api/trainer/pt-products/{$product->id}/visibility", ['is_visible' => 1])
            ->assertStatus(200)
            ->assertJsonPath('data.is_visible', 1);
        $this->assertEquals(1, $product->fresh()->is_visible);

        $this->json('patch', "/api/trainer/pt-products/{$product->id}/visibility")->assertStatus(422)->assertJsonValidationErrors('is_visible');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_PT_상품_노출을_바꿀_수_없다()
    {
        $product = $this->createProduct($this->parkJungho, $this->gangnam);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/pt-products/{$product->id}/visibility", ['is_visible' => 0])
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 상품만 고칠 수 있습니다.');

        $this->assertEquals(1, $product->fresh()->is_visible);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_자기_PT_상품을_삭제할_수_있다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam);
        $ticket = PtTicket::factory()->for(CenterUser::factory()->create(['center_id' => $this->gangnam->id]))->create([
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $product->id,
        ]);

        $this->actingAs($this->kimMinsu)
            ->json('delete', "/api/trainer/pt-products/{$product->id}")
            ->assertStatus(200);

        $this->assertSoftDeleted('pt_products', ['id' => $product->id]);
        $this->assertNotContains($product->id, collect($this->getTrainerProducts()->json('data'))->pluck('id')->all());

        // 만든 이용권은 남고 지운 상품도 관계로 읽힌다
        $ticket->refresh();
        $this->assertNull($ticket->deleted_at);
        $this->assertEquals($product->id, $ticket->ptProduct->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_트레이너의_PT_상품을_삭제할_수_없다()
    {
        $product = $this->createProduct($this->parkJungho, $this->gangnam);

        $this->actingAs($this->kimMinsu)
            ->json('delete', "/api/trainer/pt-products/{$product->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 상품만 고칠 수 있습니다.');

        $this->assertNotSoftDeleted('pt_products', ['id' => $product->id]);
    }

    // ─────────────────────────────────────────────────────────────
    // 대표
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_센터의_PT_상품_목록을_조회할_수_있다()
    {
        $kimProduct = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권']);
        $parkProduct = $this->createProduct($this->parkJungho, $this->gangnam, ['name' => '박정호 PT', 'is_visible' => 0]);
        $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '지운 상품'])->delete();
        // 대표의 다른 지점, 다른 대표 센터 상품
        $this->createProduct($this->kimMinsu, $this->seolleung, ['name' => '선릉점 PT']);
        PtProduct::factory()->create(['center_id' => $this->yeoksam->id, 'name' => '역삼점 PT']);

        $response = $this->getOwnerProducts()->assertStatus(200);

        // 트레이너 구분 없이 추가한 순서이고 숨긴 상품도 온다. 페이지가 없다
        $this->assertEquals([$kimProduct->id, $parkProduct->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('data.0.trainer.name', '김민수')
            ->assertJsonPath('data.1.trainer.name', '박정호')
            ->assertJsonMissingPath('meta');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_담당_트레이너를_골라_PT_상품을_추가할_수_있다()
    {
        $response = $this->actingAs($this->owner)
            ->json('post', '/api/owner/pt-products', $this->ownerForm())
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'PT 10회')
            ->assertJsonPath('data.lesson_count', 10)
            ->assertJsonPath('data.price', 600000)
            ->assertJsonPath('data.valid_months', 3)
            ->assertJsonPath('data.type', PtProductType::NORMAL)
            ->assertJsonPath('data.lesson_minutes', 60)
            ->assertJsonPath('data.subtitle', null)
            ->assertJsonPath('data.is_visible', 1)
            ->assertJsonPath('data.price_per_lesson', 60000)
            ->assertJsonPath('data.trainer.id', $this->parkJungho->id)
            ->assertJsonPath('data.trainer.name', '박정호');

        $this->assertDatabaseHas('pt_products', [
            'id' => $response->json('data.id'),
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->parkJungho->id,
            'lesson_minutes' => 60,
            'subtitle' => null,
            'is_visible' => 1,
        ]);

        // 0원이면 무료 체험이다. 휴직 중인 트레이너도 고를 수 있다
        $onLeaveTrainer = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $this->json('post', '/api/owner/pt-products', $this->ownerForm(['name' => 'PT 무료 체험', 'lesson_count' => 1, 'price' => 0, 'trainer_id' => $onLeaveTrainer->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.type', PtProductType::TRIAL)
            ->assertJsonPath('data.trainer.id', $onLeaveTrainer->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_센터_소속이_아닌_트레이너로_PT_상품을_추가할_수_없다()
    {
        $otherCenterTrainer = $this->createTrainer('선릉점 트레이너', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $resignedTrainer = $this->createTrainer('퇴사 트레이너', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);
        $withdrawnTrainer = $this->createTrainer('탈퇴 트레이너', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $withdrawnTrainer->delete();
        $gangnamUser = User::factory()->create(['center_id' => $this->gangnam->id]);

        foreach ([$otherCenterTrainer, $resignedTrainer, $withdrawnTrainer, $gangnamUser] as $user) {
            $this->actingAs($this->owner)
                ->json('post', '/api/owner/pt-products', $this->ownerForm(['trainer_id' => $user->id]))
                ->assertStatus(403)
                ->assertJsonPath('message', '이 헬스장 트레이너만 고를 수 있습니다.');
        }

        $this->assertEquals(0, PtProduct::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이용이_정지된_트레이너를_PT_상품의_담당으로_고를_수_없다()
    {
        $this->actingAs($this->owner)->json('post', '/api/owner/pt-products', $this->ownerForm(['trainer_id' => $this->kimMinsu->id]))->assertStatus(200);
        $product = PtProduct::query()->sole();
        $this->parkJungho->changeSuspension(true);

        $this->json('post', '/api/owner/pt-products', $this->ownerForm())
            ->assertStatus(403)
            ->assertJsonPath('message', '이용이 정지된 트레이너는 담당으로 선택할 수 없습니다.');
        $this->json('patch', "/api/owner/pt-products/{$product->id}", $this->ownerForm())
            ->assertStatus(403)
            ->assertJsonPath('message', '이용이 정지된 트레이너는 담당으로 선택할 수 없습니다.');
        $this->assertEquals($this->kimMinsu->id, PtProduct::query()->sole()->trainer_id);

        // 지금 담당이 정지돼도 다른 칸은 고칠 수 있다
        $this->kimMinsu->changeSuspension(true);
        $this->json('patch', "/api/owner/pt-products/{$product->id}", $this->ownerForm(['trainer_id' => $this->kimMinsu->id, 'name' => 'PT 새 이름']))->assertStatus(200);
        $this->assertEquals('PT 새 이름', $product->fresh()->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_범위를_넘는_숫자로_PT_상품을_추가할_수_없다()
    {
        $invalidForms = [
            'lesson_count' => [['lesson_count' => 0], ['lesson_count' => 1000]],
            'price' => [['price' => 10000000000], ['price' => -1]],
            'valid_months' => [['valid_months' => 0], ['valid_months' => 1000]],
            'trainer_id' => [['trainer_id' => null], ['trainer_id' => '박정호']],
        ];

        foreach ($invalidForms as $field => $forms) {
            foreach ($forms as $overrides) {
                $this->actingAs($this->owner)
                    ->json('post', '/api/owner/pt-products', $this->ownerForm($overrides))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, PtProduct::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_PT_상품을_수정할_수_있다()
    {
        // 트레이너가 만든 상품
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, [
            'name' => '1회 PT권',
            'subtitle' => '신규회원 한정!',
            'lesson_count' => 1,
            'lesson_minutes' => 50,
            'price' => 60000,
            'valid_months' => 12,
            'is_visible' => 0,
        ]);

        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/pt-products/{$product->id}", $this->ownerForm(['name' => 'PT 30회', 'lesson_count' => 30, 'price' => 2000000, 'valid_months' => 12]))
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'PT 30회')
            ->assertJsonPath('data.trainer.id', $this->parkJungho->id)
            ->assertJsonPath('data.price_per_lesson', 66666);

        $this->assertDatabaseHas('pt_products', [
            'id' => $product->id,
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->parkJungho->id,
            'name' => 'PT 30회',
            'lesson_count' => 30,
            'price' => 2000000,
            'valid_months' => 12,
            'type' => PtProductType::NORMAL,
            // 대표 모달에 없는 칸은 그대로다
            'subtitle' => '신규회원 한정!',
            'lesson_minutes' => 50,
            'is_visible' => 0,
        ]);

        // 0원으로 고치면 무료 체험이 된다
        $this->json('patch', "/api/owner/pt-products/{$product->id}", $this->ownerForm(['price' => 0]))
            ->assertStatus(200)
            ->assertJsonPath('data.type', PtProductType::TRIAL);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터의_PT_상품을_수정할_수_없다()
    {
        $yeoksamProduct = PtProduct::factory()->create(['center_id' => $this->yeoksam->id, 'name' => '역삼점 PT', 'price' => 500000]);
        $seolleungProduct = $this->createProduct($this->kimMinsu, $this->seolleung, ['name' => '선릉점 PT', 'price' => 500000]);

        foreach ([$yeoksamProduct, $seolleungProduct] as $product) {
            $this->actingAs($this->owner)
                ->json('patch', "/api/owner/pt-products/{$product->id}", $this->ownerForm())
                ->assertStatus(403)
                ->assertJsonPath('message', '자기 헬스장 상품만 고칠 수 있습니다.');

            $this->assertEquals([500000, $product->trainer_id], [$product->fresh()->price, $product->fresh()->trainer_id]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_센터_소속이_아닌_트레이너로_PT_상품을_수정할_수_없다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권']);
        $otherCenterTrainer = $this->createTrainer('선릉점 트레이너', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);

        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/pt-products/{$product->id}", $this->ownerForm(['trainer_id' => $otherCenterTrainer->id]))
            ->assertStatus(403)
            ->assertJsonPath('message', '이 헬스장 트레이너만 고를 수 있습니다.');
        $this->assertEquals([$this->kimMinsu->id, '1회 PT권'], [$product->fresh()->trainer_id, $product->fresh()->name]);

        // 담당 트레이너가 퇴사한 상품도 담당을 그대로 두면 다른 칸은 고칠 수 있다
        $resignedTrainer = $this->createTrainer('퇴사 트레이너', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);
        $resignedProduct = $this->createProduct($resignedTrainer, $this->gangnam, ['name' => 'PT 10회']);

        $this->json('patch', "/api/owner/pt-products/{$resignedProduct->id}", $this->ownerForm(['name' => 'PT 10회 특가', 'trainer_id' => $resignedTrainer->id]))
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'PT 10회 특가')
            ->assertJsonPath('data.trainer.id', $resignedTrainer->id);
    }

    // ─────────────────────────────────────────────────────────────
    // 관리자
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_상품_목록을_조건으로_조회할_수_있다()
    {
        $single = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권', 'lesson_count' => 1, 'price' => 60000]);
        $trial = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => 'PT 무료 체험', 'type' => PtProductType::TRIAL, 'lesson_count' => 1, 'price' => 0]);
        $hidden = $this->createProduct($this->parkJungho, $this->gangnam, ['name' => 'PT 30회', 'lesson_count' => 30, 'price' => 2000000, 'is_visible' => 0]);
        $seolleung = $this->createProduct($this->kimMinsu, $this->seolleung, ['name' => '선릉점 PT 10회', 'lesson_count' => 10, 'price' => 700000]);

        $this->actingAs($this->admin, 'admin');

        // 정렬을 보내지 않으면 최근에 만든 것부터
        $this->json('get', '/api/admin/pt-products')
            ->assertStatus(200)
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.id', $seolleung->id)
            ->assertJsonPath('data.0.trainer.name', '김민수')
            // 여러 센터에 소속된 트레이너의 같은 이름 상품을 구분할 수 있게 센터를 싣는다
            ->assertJsonPath('data.0.center.id', $this->seolleung->id);

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/pt-products', $query)->assertStatus(200)->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertEquals([$seolleung->id], $idsOf(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$hidden->id], $idsOf(['trainer_id' => $this->parkJungho->id]));
        $this->assertEquals([$trial->id], $idsOf(['type' => PtProductType::TRIAL]));
        $this->assertEquals([$hidden->id], $idsOf(['is_visible' => 0]));
        $this->assertEquals([$seolleung->id], $idsOf(['word' => '선릉']));

        $priceOrder = $this->json('get', '/api/admin/pt-products', ['order_by' => 'price', 'order_direction' => 'asc', 'per_page' => 2])->assertStatus(200);
        $this->assertEquals([$trial->id, $single->id], collect($priceOrder->json('data'))->pluck('id')->all());
        $priceOrder->assertJsonPath('meta.per_page', 2);

        // 정렬은 id, order, price 만, 종류는 PtProductType 값만 받는다
        $this->json('get', '/api/admin/pt-products', ['order_by' => 'name'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/pt-products', ['type' => 'FREE'])->assertStatus(422)->assertJsonValidationErrors('type');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_상품_상세를_조회할_수_있다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권']);

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/pt-products/{$product->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.name', '1회 PT권')
            ->assertJsonPath('data.trainer.id', $this->kimMinsu->id)
            ->assertJsonPath('data.center.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_상품을_수정할_수_있다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권', 'lesson_count' => 1, 'price' => 60000]);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/pt-products/{$product->id}", [
                'name' => 'PT 무료 체험',
                'subtitle' => '신규 회원 1회 가능',
                'lesson_count' => 1,
                'lesson_minutes' => 50,
                'price' => 0,
                'valid_months' => 1,
                'is_visible' => 0,
                // 센터, 담당 트레이너, 종류는 받지 않는다
                'center_id' => $this->seolleung->id,
                'trainer_id' => $this->parkJungho->id,
                'type' => PtProductType::NORMAL,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.type', PtProductType::TRIAL)
            ->assertJsonPath('data.is_visible', 0);

        $this->assertDatabaseHas('pt_products', [
            'id' => $product->id,
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->kimMinsu->id,
            'type' => PtProductType::TRIAL,
            'name' => 'PT 무료 체험',
            'subtitle' => '신규 회원 1회 가능',
            'lesson_count' => 1,
            'lesson_minutes' => 50,
            'price' => 0,
            'valid_months' => 1,
            'is_visible' => 0,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_PT_상품을_여러_개_삭제할_수_있다()
    {
        $first = $this->createProduct($this->kimMinsu, $this->gangnam);
        $second = $this->createProduct($this->parkJungho, $this->gangnam);
        $kept = $this->createProduct($this->kimMinsu, $this->seolleung);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/pt-products', ['ids' => [$first->id, $second->id]])
            ->assertStatus(200);

        $this->assertSoftDeleted('pt_products', ['id' => $first->id]);
        $this->assertSoftDeleted('pt_products', ['id' => $second->id]);
        $this->assertNotSoftDeleted('pt_products', ['id' => $kept->id]);

        $this->json('delete', '/api/admin/pt-products')->assertStatus(422)->assertJsonValidationErrors('ids');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_PT_상품_순서를_바꾸면_같은_센터_상품과_자리를_바꾼다()
    {
        // 강남점 상품 사이에 순서 값으로 끼는 다른 센터 상품
        $first = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권', 'order' => 1]);
        $otherCenter = $this->createProduct($this->kimMinsu, $this->seolleung, ['name' => '선릉점 PT', 'order' => 2]);
        $second = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => 'PT 15회', 'order' => 3]);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/sequence', ['model_url' => "/api/admin/pt-products/{$second->id}", 'direction' => 'up'])
            ->assertStatus(200);

        // 강남점 상품끼리 자리를 바꿔 트레이너, 대표 목록 순서가 바뀐다. 다른 센터 상품은 그대로다
        $this->assertEquals([3, 1, 2], [$first->fresh()->order, $second->fresh()->order, $otherCenter->fresh()->order]);
        $this->assertEquals([$second->id, $first->id], collect($this->getOwnerProducts()->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_PT_상품_가격과_종류를_바꿀_수_없다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권', 'type' => PtProductType::NORMAL, 'lesson_count' => 1, 'price' => 60000]);

        $this->actingAs($this->admin, 'admin');

        // 가격을 바꾸면 종류(무료 체험)를 같이 정해야 해서 관리자 PT 상품 수정 API 로만 바꾼다
        foreach ([['price' => 0], ['type' => PtProductType::TRIAL], ['price' => 0, 'type' => PtProductType::TRIAL]] as $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/pt-products/{$product->id}", ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', 'PT 상품은 PT 상품 수정에서 바꿔 주세요.');
        }

        $this->assertEquals([60000, PtProductType::NORMAL], [$product->fresh()->price, $product->fresh()->type]);

        // 목록 배지 토글(노출)은 그대로 쓴다
        $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/pt-products/{$product->id}", 'is_visible' => 0])->assertStatus(200);
        $this->assertEquals(0, $product->fresh()->is_visible);
    }

    // ─────────────────────────────────────────────────────────────
    // 역할
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_API_를_쓸_수_없다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $this->user->update(['center_id' => $this->gangnam->id]);

        $this->json('get', '/api/trainer/pt-products')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('post', '/api/trainer/pt-products', $this->trainerForm())->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertEquals(0, PtProduct::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_API_를_쓸_수_없다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam);

        $this->actingAs($this->owner);

        $this->json('get', '/api/admin/pt-products')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('delete', '/api/admin/pt-products', ['ids' => [$product->id]])->assertStatus(401);
        $this->json('get', '/api/admin/payments')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertNotSoftDeleted('pt_products', ['id' => $product->id]);
    }

    // ─────────────────────────────────────────────────────────────
    // 데이터
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_PT_상품_값을_조회할_수_있다()
    {
        $product = $this->createProduct($this->kimMinsu, $this->gangnam, [
            'type' => PtProductType::NORMAL,
            'name' => 'PT 15회',
            'subtitle' => '여름맞이 몸만들기',
            'lesson_count' => 15,
            'lesson_minutes' => 60,
            'price' => 800000,
            'valid_months' => 6,
            'is_visible' => 0,
            'order' => 2,
        ]);

        $this->getTrainerProducts()
            ->assertStatus(200)
            ->assertJsonPath('data.0', [
                'id' => $product->id,
                'trainer_id' => $this->kimMinsu->id,
                'type' => PtProductType::NORMAL,
                'name' => 'PT 15회',
                'subtitle' => '여름맞이 몸만들기',
                'lesson_count' => 15,
                'lesson_minutes' => 60,
                'price' => 800000,
                'valid_months' => 6,
                'valid_days' => null,
                'is_visible' => 0,
                'pause_rule' => null,
                'order' => 2,
                'price_per_lesson' => 53333,
            ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회당_금액을_조회할_수_있다()
    {
        $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => 'PT 15회', 'lesson_count' => 15, 'price' => 800000]);
        $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권', 'lesson_count' => 1, 'price' => 60000]);
        $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => 'PT 무료 체험', 'type' => PtProductType::TRIAL, 'lesson_count' => 1, 'price' => 0]);

        $response = $this->getOwnerProducts()->assertStatus(200);

        // 원 아래는 버린다 (800,000 / 15 = 53,333.33)
        $this->assertEquals([53333, 60000, 0], collect($response->json('data'))->pluck('price_per_lesson')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_담당_트레이너를_조회할_수_있다()
    {
        $this->createProduct($this->kimMinsu, $this->gangnam, ['name' => '1회 PT권']);
        $withdrawnTrainer = $this->createTrainer('탈퇴 트레이너', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createProduct($withdrawnTrainer, $this->gangnam, ['name' => 'PT 10회']);
        $withdrawnTrainer->delete();

        $this->getOwnerProducts()
            ->assertStatus(200)
            ->assertJsonPath('data.0.trainer.id', $this->kimMinsu->id)
            ->assertJsonPath('data.0.trainer.name', '김민수')
            // 탈퇴한 트레이너의 상품도 담당 트레이너가 보인다
            ->assertJsonPath('data.1.trainer.id', $withdrawnTrainer->id)
            ->assertJsonPath('data.1.trainer.name', '탈퇴 트레이너');

        $this->assertNotNull($this->getOwnerProducts()->json('data.1.trainer.deleted_at'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 상품은_일수나_기간_없음으로_저장하고_예전_개월_입력도_받는다()
    {
        foreach ([[30, 30], [0, 0]] as [$days, $saved]) {
            $form = $this->trainerForm(['name' => "기간 {$days}", 'valid_days' => $days]);
            unset($form['valid_months']);

            $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/pt-products', $form)
                ->assertStatus(200)->assertJsonPath('data.valid_days', $saved)->assertJsonPath('data.valid_months', 0);
        }

        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/pt-products', $this->trainerForm(['name' => '개월', 'valid_months' => 3]))
            ->assertStatus(200)->assertJsonPath('data.valid_days', null)->assertJsonPath('data.valid_months', 3);

        $form = $this->trainerForm();
        unset($form['valid_months']);
        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/pt-products', $form)->assertStatus(422)->assertJsonValidationErrors('valid_months');
    }
}
