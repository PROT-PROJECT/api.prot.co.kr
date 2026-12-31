<?php

namespace Tests\Feature;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Services\SubscriptionBilling;
use App\Enums\SubscriptionStatus;
use App\Models\Admin;
use App\Models\CenterContract;
use App\Models\CenterSubscription;
use App\Models\Owner;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesSubscriptions;

/*
 * 지점별 이용요금 계약 조건 (무상 개월, 할인 개월, 정가). 등록, 할인 계산, 대표 동의, 청구하지 않는 것까지다. 금액은 지어낸 값이다.
 * 2027년 1월 5일 15시가 지금이다
 */
class CenterContractTest extends BaseTestCase
{
    use CreatesSubscriptions;

    private const TERMS = [
        'usage_started_on' => '2027-01-31',
        'free_months' => 1,
        'discount_months' => 2,
        'discount_supply_amount' => 30000,
        'regular_supply_amount' => 70000,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeBilling();
        Carbon::setTestNow('2027-01-05 15:00:00');
    }

    private function save(CenterSubscription $subscription, array $terms = [])
    {
        return $this->actingAs($this->admin)->json('put', "/api/admin/centers/{$subscription->center_id}/contract", [...self::TERMS, ...$terms]);
    }

    private function agree(CenterSubscription $subscription, int $contractId, ?Owner $owner = null)
    {
        return $this->actingAs($owner ?? $subscription->center->owner)->json('post', '/api/owner/subscription/contract/agreement', ['contract_id' => $contractId]);
    }

    private function ownerContract(CenterSubscription $subscription)
    {
        return $this->actingAs($subscription->center->owner->fresh())->json('get', '/api/owner/subscription/contract');
    }

    private function contractOf(CenterSubscription $subscription): CenterContract
    {
        return $subscription->contract()->sole();
    }

    private function cardForm(CenterSubscription $subscription): array
    {
        return ['auth_key' => 'auth-key-1', 'customer_key' => $subscription->customer_key, 'agreed_amount' => 174900, 'agreed_billing_day' => today()->day];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_시작일에서_구간과_금액을_계산하고_말일_시작은_밀리지_않는다()
    {
        $subscription = $this->createSubscription();

        $this->save($subscription)->assertStatus(200)->assertJsonPath('data.phases', [
            ['type' => 'free', 'started_on' => '2027-01-31', 'ended_on' => '2027-02-27', 'supply_amount' => 0, 'tax_amount' => 0, 'amount' => 0],
            ['type' => 'discount', 'started_on' => '2027-02-28', 'ended_on' => '2027-04-29', 'supply_amount' => 30000, 'tax_amount' => 3000, 'amount' => 33000],
            ['type' => 'regular', 'started_on' => '2027-04-30', 'ended_on' => null, 'supply_amount' => 70000, 'tax_amount' => 7000, 'amount' => 77000],
        ])->assertJsonPath('data.agreed_at', null)->assertJsonPath('data.next_charge', null);

        $this->assertSame('2027-03-31', $this->contractOf($subscription)->getMonthStartedOn(3)->toDateString());

        // 무상과 할인이 없으면 정가 구간만 있다
        $this->save($subscription, ['free_months' => 0, 'discount_months' => 0, 'discount_supply_amount' => null])
            ->assertStatus(200)->assertJsonCount(1, 'data.phases')->assertJsonPath('data.phases.0.type', 'regular');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 등록하면_결제_없이_이용이_되고_같은_조건을_다시_저장해도_동의가_남는다()
    {
        $subscription = $this->createSubscription(['monthly_price' => null]);

        $this->save($subscription)->assertStatus(200);
        $this->assertSame(70000, (int) $subscription->fresh()->monthly_price);
        $this->assertSame([1, SubscriptionStatus::PENDING, true], [(int) $subscription->fresh()->is_exempt, $subscription->fresh()->status, $subscription->fresh()->isUsable()]);
        $this->assertCount(1, $this->sms->sentMessages);

        $first = $this->contractOf($subscription);
        $this->agree($subscription, $first->id)->assertStatus(200)->assertJsonPath('data.agreed_at', '2027-01-05 15:00:00');
        $this->save($subscription)->assertStatus(200)->assertJsonPath('data.id', $first->id)->assertJsonPath('data.agreed_at', '2027-01-05 15:00:00');

        // 조건을 바꾸면 다시 동의받고, 화면에 남은 예전 조건에는 동의할 수 없다
        $this->save($subscription, ['regular_supply_amount' => 80000])->assertStatus(200)->assertJsonPath('data.agreed_at', null);
        $this->agree($subscription, $first->id)->assertStatus(403)->assertJsonPath('message', CenterContract::CHANGED_MESSAGE);
        $this->assertNull($this->contractOf($subscription)->agreed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 동의_전에_시작한_달은_청구_예정에_넣지_않고_대표가_바뀌면_다시_동의받는다()
    {
        $subscription = $this->createSubscription();
        $this->save($subscription, ['usage_started_on' => '2026-10-10'])->assertStatus(200);
        $contractId = $this->contractOf($subscription)->id;

        // 2026-10-10 시작: 11/10, 12/10 은 할인, 1/10 부터 정가. 1/5 에 동의하면 1/10 이 처음이다
        $this->agree($subscription, $contractId)->assertStatus(200)
            ->assertJsonPath('data.next_charge', ['on' => '2027-01-10', 'supply_amount' => 70000, 'tax_amount' => 7000, 'amount' => 77000]);

        $newOwner = Owner::factory()->create(['center_id' => $subscription->center_id]);
        $subscription->center->update(['owner_id' => $newOwner->id]);
        $subscription->unsetRelation('center');

        $this->ownerContract($subscription)->assertStatus(200)->assertJsonPath('data.agreed_at', null)->assertJsonPath('data.next_charge', null);
        $this->agree($subscription, $contractId, $newOwner)->assertStatus(200)->assertJsonPath('data.next_charge.on', '2027-01-10');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 조건이_있는_센터는_동의_전후_모두_어떤_경로로도_청구하지_않는다()
    {
        $subscription = $this->createSubscription();
        $this->save($subscription)->assertStatus(200);

        foreach (['동의 전', '동의 후'] as $stage) {
            $this->actingAs($subscription->center->owner)->json('post', '/api/owner/subscription/card', $this->cardForm($subscription))
                ->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONTRACT_BILLING_MESSAGE);
            $this->actingAs($subscription->center->owner)->json('post', '/api/owner/subscription/pay', ['agreed_amount' => 174900, 'agreed_billing_day' => today()->day])
                ->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONTRACT_BILLING_MESSAGE);
            $this->agree($subscription, $this->contractOf($subscription)->id)->assertStatus(200);
        }

        // 결제일이 지난 이용 중 상태가 되어도 정기결제가 고르지 않는다
        $subscription->update(['is_exempt' => 0, 'status' => SubscriptionStatus::ACTIVE, 'billing_key' => 'billing-key-1', 'billing_day' => 1, 'next_charge_on' => '2027-01-01', 'period_started_on' => '2026-12-01', 'period_ended_on' => '2026-12-31']);
        $this->runChargesOn('2027-03-01');

        Http::assertNothingSent();
        $this->assertSame(0, $subscription->payments()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 조건이_있으면_금액과_결제_없이_이용을_바꾸지_못하고_조건을_취소하면_바꿀_수_있다()
    {
        $subscription = $this->createSubscription();
        $this->save($subscription)->assertStatus(200);
        $center = $subscription->center;
        $form = ['name' => $center->name, 'business_number' => $center->business_number, 'address' => $center->address];
        $patch = fn (array $terms) => $this->actingAs($this->admin)->json('patch', "/api/admin/centers/{$center->id}", [...$form, ...$terms]);

        $patch(['is_exempt' => 1, 'monthly_price' => 70000])->assertStatus(200);
        $patch(['is_exempt' => 0])->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONTRACT_TERMS_MESSAGE);
        $patch(['monthly_price' => 50000])->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONTRACT_TERMS_MESSAGE);

        $this->actingAs($this->admin)->json('delete', "/api/admin/centers/{$center->id}/contract")->assertStatus(200);
        $this->assertSame(1, (int) $subscription->fresh()->is_exempt);
        $this->actingAs($this->admin)->json('get', "/api/admin/centers/{$center->id}/contract")->assertStatus(200)->assertJsonPath('data', null);
        $patch(['is_exempt' => 0])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하고_있거나_이용이_끝난_센터에는_등록하지_않고_해지를_접수하면_조건도_취소한다()
    {
        $this->save($this->createActiveSubscription('2026-12-20'))->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONTRACT_PAYING_MESSAGE);
        $this->save($this->createSubscription(['status' => SubscriptionStatus::ENDED]))->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONTRACT_ENDED_MESSAGE);

        $subscription = $this->createSubscription();
        $this->save($subscription)->assertStatus(200);
        $this->actingAs($this->admin)->json('patch', "/api/admin/centers/{$subscription->center_id}/subscription/cancel")->assertStatus(200);
        $this->assertSame([SubscriptionStatus::ENDED, false], [$subscription->fresh()->status, $subscription->fresh()->hasContract()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 확인한_뒤_삭제된_지점에는_계약을_등록하거나_동의하지_않는다()
    {
        $subscription = $this->createSubscription();
        $this->save($subscription)->assertStatus(200);
        $contractId = $subscription->contract()->value('id');
        $ownerId = $subscription->center->owner_id;
        $subscription->center->delete();
        $billing = app(SubscriptionBilling::class);

        $this->assertSame(CenterSubscription::NOT_MY_CENTER_MESSAGE, $billing->agreeContract($subscription, $contractId, $ownerId));

        $this->expectException(ModelNotFoundException::class);
        $billing->registerContract($subscription, [...self::TERMS, 'regular_supply_amount' => 80000], $this->admin->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 할인_개월이_있으면_할인_금액이_필요하고_다른_대표는_동의할_수_없다()
    {
        $subscription = $this->createSubscription();

        // 조건이 없는 지점에서 0 으로 동의하거나, 저장할 수 없는 날짜를 넣으면 거절한다
        $this->agree($subscription, 0)->assertStatus(422);
        $this->agree($subscription, 999)->assertStatus(403)->assertJsonPath('message', CenterContract::CHANGED_MESSAGE);
        $this->save($subscription, ['usage_started_on' => '0001-01-01'])->assertStatus(422);
        $this->save($subscription, ['discount_supply_amount' => null])->assertStatus(422);
        $this->save($subscription, ['regular_supply_amount' => 70050])->assertStatus(422);
        $this->save($subscription)->assertStatus(200);

        // 다른 대표는 자기 지점의 조건만 보이고 동의된다
        $other = $this->createSubscription([], ['owner_id' => Owner::factory()->create()->id]);
        $this->agree($other, $this->contractOf($subscription)->id)->assertStatus(403)->assertJsonPath('message', CenterContract::CHANGED_MESSAGE);
        $this->assertNull($this->contractOf($subscription)->agreed_at);
    }
}
