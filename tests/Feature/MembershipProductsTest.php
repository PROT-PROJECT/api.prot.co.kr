<?php

namespace Tests\Feature;

use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Membership;
use App\Models\MembershipProduct;
use App\Models\Owner;
use App\Models\User;
use App\Utils\Constants;
use Tests\BaseTestCase;

/*
 * 04 회원권과 체크인: 대표 설정 헬스장 상품의 정기 회원권 카드와 회원권 추가, 수정 모달, 관리자 회원권 상품 API
 */
class MembershipProductsTest extends BaseTestCase
{
    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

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
    }

    // 설정 헬스장 상품 회원권 카드 4줄 (SettingsMembershipCard)
    private function createGangnamProducts(): array
    {
        return collect([[1, 89000, 1], [3, 240000, 1], [6, 450000, 1], [12, 790000, 0]])
            ->map(fn (array $row) => MembershipProduct::factory()->create([
                'center_id' => $this->gangnam->id,
                'name' => "정기 {$row[0]}개월",
                'months' => $row[0],
                'price' => $row[1],
                'is_visible' => $row[2],
            ]))
            ->all();
    }

    private function productForm(array $overrides = []): array
    {
        return ['name' => '정기 2개월', 'months' => 2, 'price' => 170000, ...$overrides];
    }

    private function createSoldMembership(MembershipProduct $product): Membership
    {
        return Membership::factory()
            ->for(CenterUser::factory()->create(['center_id' => $product->center_id]))
            ->create([
                'membership_product_id' => $product->id,
                'name' => $product->name,
                'months' => $product->months,
                'price' => $product->price,
            ]);
    }

    private function getOwnerProducts()
    {
        return $this->actingAs($this->owner)->json('get', '/api/owner/membership-products');
    }

    // ─────────────────────────────────────────────────────────────
    // 대표
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터_회원권_상품_목록을_조회할_수_있다()
    {
        $products = $this->createGangnamProducts();
        // 대표의 다른 지점, 다른 대표 센터 상품
        MembershipProduct::factory()->create(['center_id' => $this->yeoksam->id, 'name' => '역삼점 정기 1개월']);
        MembershipProduct::factory()->create(['center_id' => $this->seolleung->id, 'name' => '선릉점 정기 1개월']);

        $response = $this->getOwnerProducts()->assertStatus(200);

        // 추가한 순서이고 숨긴 상품(정기 12개월)도 온다. 페이지가 없다
        $this->assertEquals(collect($products)->pluck('id')->all(), collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals(['정기 1개월', '정기 3개월', '정기 6개월', '정기 12개월'], collect($response->json('data'))->pluck('name')->all());
        $this->assertEquals([1, 1, 1, 0], collect($response->json('data'))->pluck('is_visible')->all());
        $response->assertJsonMissingPath('meta');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원권_상품을_추가할_수_있다()
    {
        $this->createGangnamProducts();

        $response = $this->actingAs($this->owner)
            ->json('post', '/api/owner/membership-products', $this->productForm())
            ->assertStatus(200)
            ->assertJsonPath('data.name', '정기 2개월')
            ->assertJsonPath('data.months', 2)
            ->assertJsonPath('data.price', 170000)
            ->assertJsonPath('data.is_visible', 1);

        $product = MembershipProduct::query()->findOrFail($response->json('data.id'));
        $this->assertEquals($this->gangnam->id, $product->center_id);
        $this->assertEquals(MembershipProduct::query()->where('id', '!=', $product->id)->max('order') + 1, $product->order);

        // 새 상품이 카드 맨 아래에 온다
        $this->assertEquals('정기 2개월', collect($this->getOwnerProducts()->json('data'))->last()['name']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이용_기간과_판매_가격을_숫자로만_넣을_수_있다()
    {
        $invalidForms = [
            'months' => [['months' => 1000], ['months' => 0], ['months' => '한달']],
            'price' => [['price' => 10000000000], ['price' => -1], ['price' => '89,000']],
            'name' => [['name' => ''], ['name' => str_repeat('가', 51)]],
        ];

        foreach ($invalidForms as $field => $forms) {
            foreach ($forms as $overrides) {
                $this->actingAs($this->owner)
                    ->json('post', '/api/owner/membership-products', $this->productForm($overrides))
                    ->assertStatus(422)
                    ->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, MembershipProduct::query()->count());

        // 판매 가격은 숫자 10자리까지 받는다 (OwnerPriceInput priceMaxLength 10)
        $this->actingAs($this->owner)
            ->json('post', '/api/owner/membership-products', $this->productForm(['months' => 999, 'price' => 9999999999]))
            ->assertStatus(200)
            ->assertJsonPath('data.price', 9999999999);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원권_상품을_수정할_수_있다()
    {
        [$product] = $this->createGangnamProducts();
        $membership = $this->createSoldMembership($product);

        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/membership-products/{$product->id}", ['name' => '헬스 1개월', 'months' => 1, 'price' => 99000])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '헬스 1개월')
            ->assertJsonPath('data.price', 99000);

        $this->assertDatabaseHas('membership_products', ['id' => $product->id, 'name' => '헬스 1개월', 'months' => 1, 'price' => 99000]);

        // 이미 등록한 회원권은 산 때의 값 그대로다
        $membership->refresh();
        $this->assertEquals(['정기 1개월', 1, 89000], [$membership->name, $membership->months, $membership->price]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_글자로_보낸_숫자로_수정해도_응답은_숫자다()
    {
        [$product] = $this->createGangnamProducts();

        // 추가, 목록 응답과 같이 수정 응답의 months, price 도 숫자다 (저장한 값을 다시 읽어 돌려준다)
        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/membership-products/{$product->id}", ['name' => '정기 3개월', 'months' => '3', 'price' => '240000'])
            ->assertStatus(200)
            ->assertJsonPath('data.months', 3)
            ->assertJsonPath('data.price', 240000);

        $this->json('patch', "/api/owner/membership-products/{$product->id}/visibility", ['is_visible' => '0'])
            ->assertStatus(200)
            ->assertJsonPath('data.is_visible', 0)
            ->assertJsonPath('data.months', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원권_상품을_수정할_수_없다()
    {
        $yeoksamProduct = MembershipProduct::factory()->create(['center_id' => $this->yeoksam->id, 'name' => '역삼점 정기 1개월', 'months' => 1, 'price' => 89000]);
        $seolleungProduct = MembershipProduct::factory()->create(['center_id' => $this->seolleung->id, 'name' => '선릉점 정기 1개월', 'months' => 1, 'price' => 89000]);

        foreach ([$yeoksamProduct, $seolleungProduct] as $product) {
            $this->actingAs($this->owner)
                ->json('patch', "/api/owner/membership-products/{$product->id}", $this->productForm())
                ->assertStatus(403)
                ->assertJsonPath('message', '지금 센터의 상품만 수정할 수 있습니다.');

            $this->assertEquals([1, 89000], [$product->fresh()->months, $product->fresh()->price]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원권_상품_노출을_바꿀_수_있다()
    {
        [$visible, , , $hidden] = $this->createGangnamProducts();

        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/membership-products/{$visible->id}/visibility", ['is_visible' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.is_visible', 0);
        $this->assertEquals(0, $visible->fresh()->is_visible);

        $this->json('patch', "/api/owner/membership-products/{$hidden->id}/visibility", ['is_visible' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.is_visible', 1);
        $this->assertEquals(1, $hidden->fresh()->is_visible);

        // 두 번 눌려도 보낸 값 그대로다
        $this->json('patch', "/api/owner/membership-products/{$hidden->id}/visibility", ['is_visible' => true])->assertStatus(200);
        $this->assertEquals(1, $hidden->fresh()->is_visible);

        $this->json('patch', "/api/owner/membership-products/{$hidden->id}/visibility")->assertStatus(422)->assertJsonValidationErrors('is_visible');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원권_상품_노출을_바꿀_수_없다()
    {
        $product = MembershipProduct::factory()->create(['center_id' => $this->yeoksam->id]);

        $this->actingAs($this->owner)
            ->json('patch', "/api/owner/membership-products/{$product->id}/visibility", ['is_visible' => false])
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 센터의 상품만 수정할 수 있습니다.');

        $this->assertEquals(1, $product->fresh()->is_visible);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원권_상품을_삭제할_수_있다()
    {
        [$product] = $this->createGangnamProducts();
        $membership = $this->createSoldMembership($product);

        $this->actingAs($this->owner)
            ->json('delete', "/api/owner/membership-products/{$product->id}")
            ->assertStatus(200);

        $this->assertSoftDeleted('membership_products', ['id' => $product->id]);
        $this->assertNotContains($product->id, collect($this->getOwnerProducts()->json('data'))->pluck('id')->all());

        // 판매된 회원권은 남고 지운 상품도 관계로 보인다
        $membership->refresh();
        $this->assertNull($membership->deleted_at);
        $this->assertEquals($product->id, $membership->membershipProduct->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원권_상품을_삭제할_수_없다()
    {
        $product = MembershipProduct::factory()->create(['center_id' => $this->seolleung->id]);

        $this->actingAs($this->owner)
            ->json('delete', "/api/owner/membership-products/{$product->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 센터의 상품만 삭제할 수 있습니다.');

        $this->assertNotSoftDeleted('membership_products', ['id' => $product->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대표_회원권_상품_API를_쓸_수_없다()
    {
        $this->user->update(['center_id' => $this->gangnam->id]);

        // 회원 토큰은 대표 API 의 owner 가드에서 통하지 않아 401 이다
        $this->json('get', '/api/owner/membership-products')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('post', '/api/owner/membership-products', $this->productForm())->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertEquals(0, MembershipProduct::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원권_상품_값을_조회할_수_있다()
    {
        $product = MembershipProduct::factory()->create([
            'center_id' => $this->gangnam->id,
            'name' => '정기 3개월',
            'months' => 3,
            'price' => 240000,
            'is_visible' => 1,
            'order' => 2,
        ]);

        $this->getOwnerProducts()
            ->assertStatus(200)
            ->assertJsonPath('data.0', [
                'id' => $product->id,
                'name' => '정기 3개월',
                'months' => 3,
                'price' => 240000,
                'is_visible' => 1,
                'pause_rule' => null,
                'order' => 2,
            ]);
    }

    // ─────────────────────────────────────────────────────────────
    // 관리자
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권_상품_목록을_조회할_수_있다()
    {
        $products = $this->createGangnamProducts();
        $yeoksamProduct = MembershipProduct::factory()->create(['center_id' => $this->yeoksam->id, 'name' => '역삼점 헬스', 'price' => 50000]);

        $this->actingAs($this->admin, 'admin');

        $this->json('get', '/api/admin/membership-products')
            ->assertStatus(200)
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.per_page', 10);

        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/membership-products', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertEquals([$yeoksamProduct->id], $idsOf(['center_id' => $this->yeoksam->id]));
        $this->assertEquals([$yeoksamProduct->id], $idsOf(['word' => '헬스']));
        $this->assertEquals([$products[3]->id], $idsOf(['is_visible' => 0]));
        $this->assertEquals([$yeoksamProduct->id, $products[0]->id], $idsOf(['order_by' => 'price', 'order_direction' => 'asc', 'per_page' => 2]));
        $this->assertCount(4, $idsOf(['is_visible' => 1]));

        // 정렬은 id, order, price 만 받는다
        $this->json('get', '/api/admin/membership-products', ['order_by' => 'name'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권_상품_상세를_조회할_수_있다()
    {
        [$product] = $this->createGangnamProducts();

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/membership-products/{$product->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $product->id)
            ->assertJsonPath('data.name', '정기 1개월')
            ->assertJsonPath('data.center.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권_상품을_수정할_수_있다()
    {
        [$product] = $this->createGangnamProducts();

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/membership-products/{$product->id}", [
                'name' => '헬스 1개월',
                'months' => 1,
                'price' => 99000,
                'is_visible' => false,
                // 센터는 받지 않는다
                'center_id' => $this->yeoksam->id,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.is_visible', 0);

        $this->assertDatabaseHas('membership_products', [
            'id' => $product->id,
            'center_id' => $this->gangnam->id,
            'name' => '헬스 1개월',
            'months' => 1,
            'price' => 99000,
            'is_visible' => 0,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_글자로_보낸_숫자로_수정해도_응답은_숫자다()
    {
        [$product] = $this->createGangnamProducts();

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/membership-products/{$product->id}", ['name' => '정기 3개월', 'months' => '3', 'price' => '240000', 'is_visible' => '1'])
            ->assertStatus(200)
            ->assertJsonPath('data.months', 3)
            ->assertJsonPath('data.price', 240000)
            ->assertJsonPath('data.is_visible', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_회원권_상품을_일괄_삭제할_수_있다()
    {
        [$first, $second, $kept] = $this->createGangnamProducts();

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/membership-products', ['ids' => [$first->id, $second->id]])
            ->assertStatus(200);

        $this->assertSoftDeleted('membership_products', ['id' => $first->id]);
        $this->assertSoftDeleted('membership_products', ['id' => $second->id]);
        $this->assertNotSoftDeleted('membership_products', ['id' => $kept->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_회원권_상품_순서를_바꾸면_같은_센터_상품과_자리를_바꾼다()
    {
        // 강남점 상품 사이에 순서 값으로 끼는 역삼점 상품
        $first = MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'order' => 1]);
        $otherCenter = MembershipProduct::factory()->create(['center_id' => $this->yeoksam->id, 'order' => 2]);
        $second = MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'order' => 3]);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/sequence', ['model_url' => "/api/admin/membership-products/{$second->id}", 'direction' => 'up'])
            ->assertStatus(200);

        $this->assertEquals([3, 1, 2], [$first->fresh()->order, $second->fresh()->order, $otherCenter->fresh()->order]);
        $this->assertEquals([$second->id, $first->id], collect($this->getOwnerProducts()->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_회원권_상품_노출만_바꿀_수_있다()
    {
        [$product] = $this->createGangnamProducts();
        $this->actingAs($this->admin, 'admin');

        // 목록 노출 배지는 공용 수정으로 바꾼다
        $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/membership-products/{$product->id}", 'is_visible' => 0])->assertStatus(200);
        $this->assertEquals(0, $product->fresh()->is_visible);

        // 센터, 가격 같은 다른 칸은 관리자 회원권 상품 수정에서 바꾼다
        foreach ([['center_id' => $this->seolleung->id], ['price' => 1]] as $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/membership-products/{$product->id}", ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', '목록에서 켜고 끄는 값만 바꿀 수 있습니다.');
        }

        $this->assertEquals([$this->gangnam->id, 89000], [$product->fresh()->center_id, $product->fresh()->price]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원권_상품_센터를_조회할_수_있다()
    {
        $this->createGangnamProducts();

        $this->actingAs($this->admin, 'admin')
            ->json('get', '/api/admin/membership-products')
            ->assertStatus(200)
            ->assertJsonPath('data.0.center.name', '스트롱핏 강남점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_관리자_회원권_상품_API를_쓸_수_없다()
    {
        [$product] = $this->createGangnamProducts();

        $this->json('get', '/api/admin/membership-products')->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->json('delete', '/api/admin/membership-products', ['ids' => [$product->id]])->assertStatus(401);

        $this->assertNotSoftDeleted('membership_products', ['id' => $product->id]);
    }

    public function test_owner_sets_pause_rule_and_sold_membership_keeps_it(): void
    {
        $product = MembershipProduct::factory()->create(['center_id' => $this->gangnam->id]);
        $before = $this->createSoldMembership($product);

        $this->actingAs($this->owner)->json('patch', "/api/owner/membership-products/{$product->id}/pause-rule", ['is_allowed' => true, 'count' => 1, 'max_days' => 30, 'total_days' => null])
            ->assertOk()
            ->assertJsonPath('data.pause_rule', ['is_allowed' => 1, 'count' => 1, 'max_days' => 30, 'total_days' => null]);

        $sold = $this->createSoldMembership($product);
        $product->refresh()->update(['pause_rule' => ['is_allowed' => 0, 'count' => null, 'max_days' => null, 'total_days' => null]]);

        // 정하기 전에 산 것은 상품의 지금 조건, 정한 뒤에 산 것은 산 때의 조건
        $this->assertSame(0, $before->fresh()->getPauseRule()['is_allowed']);
        $this->assertSame(1, $sold->fresh()->getPauseRule()['is_allowed']);

        $otherProduct = MembershipProduct::factory()->create(['center_id' => $this->seolleung->id]);
        $this->actingAs($this->owner)->json('patch', "/api/owner/membership-products/{$otherProduct->id}/pause-rule", ['is_allowed' => true])
            ->assertForbidden();
        $this->assertNull($otherProduct->fresh()->pause_rule);
    }
}
