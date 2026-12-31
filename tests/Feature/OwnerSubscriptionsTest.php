<?php

namespace Tests\Feature;

use App\Enums\SubscriptionEndReason;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Owner;
use App\Models\PtBooking;
use App\Models\SubscriptionPayment;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesSubscriptions;

/*
 * 대표 웹 설정의 요금 결제 (카드 등록과 첫 결제, 카드 변경, 밀린 요금 결제, 결제 내역. 고객 답 12-14, 설계서 17 이용요금.md).
 * 매월 결제와 재시도는 SubscriptionPaymentsTest, 해지는 SubscriptionCancelsTest 가 본다
 */
class OwnerSubscriptionsTest extends BaseTestCase
{
    use CreatesSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeBilling();
        Carbon::setTestNow('2026-12-20 15:00:00');
    }

    private function show(CenterSubscription $subscription)
    {
        return $this->actingAs($subscription->center->owner)->json('get', '/api/owner/subscription');
    }

    // 대표가 매월 174,900원을 매월 오늘 날짜에 결제하는 것에 동의했다
    private function agreeToday(): array
    {
        return ['agreed_amount' => 174900, 'agreed_billing_day' => today()->day];
    }

    private function registerCard(CenterSubscription $subscription, array $form = [], ?array $agreedTerms = null)
    {
        return $this->actingAs($subscription->center->owner)->json('post', '/api/owner/subscription/card', [
            'auth_key' => 'auth-key-1',
            'customer_key' => $subscription->customer_key,
            ...($agreedTerms ?? $this->agreeToday()),
            ...$form,
        ]);
    }

    private function pay(CenterSubscription $subscription, ?array $agreedTerms = null)
    {
        return $this->actingAs($subscription->center->owner)->json('post', '/api/owner/subscription/pay', $agreedTerms ?? $this->agreeToday());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드를_등록하면_바로_첫_결제를_하고_이용을_시작한다()
    {
        $subscription = $this->createSubscription();
        $this->show($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::PENDING)
            ->assertJsonPath('data.is_usable', 0)
            ->assertJsonPath('data.is_billing_enabled', 1)
            ->assertJsonPath('data.monthly_price', 159000)
            ->assertJsonPath('data.tax_amount', 15900)
            ->assertJsonPath('data.charge_amount', 174900)
            ->assertJsonPath('data.customer_key', $subscription->customer_key)
            ->assertJsonPath('data.card_number', null)
            ->assertJsonPath('data.new_billing_day', 20);

        $response = $this->registerCard($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.period_started_on', '2026-12-20')
            ->assertJsonPath('data.period_ended_on', '2027-01-19')
            ->assertJsonPath('data.next_charge_on', '2027-01-20')
            ->assertJsonPath('data.billing_day', 20)
            ->assertJsonPath('data.card_company', '신한카드')
            ->assertJsonPath('data.card_number', '43301234****123*')
            ->assertJsonPath('data.new_billing_day', null);

        // 빌링키는 어느 응답에도 없다
        $this->assertStringNotContainsString('billing-key-of-auth-key-1', $response->getContent());
        $this->assertStringNotContainsString('billing-key-of-auth-key-1', $this->show($subscription)->getContent());

        $subscription->refresh();
        $this->assertSame(['billing-key-of-auth-key-1', '2026-12-20 15:00:00'], [$subscription->billing_key, $subscription->terms_agreed_at]);
        $payment = $this->getLastPayment($subscription);
        $this->assertSame([SubscriptionPaymentStatus::PAID, 174900, 0], [$payment->status, (int) $payment->amount, (int) $payment->is_scheduled]);
        $this->assertSame([], $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 프로티가_금액을_등록하지_않은_센터는_카드를_등록하거나_결제할_수_없다()
    {
        $subscription = $this->createSubscription(['monthly_price' => null]);

        $this->registerCard($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::PRICE_REQUIRED_MESSAGE);
        $this->pay($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::PRICE_REQUIRED_MESSAGE);

        $this->show($subscription)->assertStatus(200)->assertJsonPath('data.monthly_price', null)->assertJsonPath('data.charge_amount', null);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동결제_키가_없는_서버에서는_카드를_등록할_수_없다()
    {
        $subscription = $this->createSubscription();
        config(['services.toss_billing.secret_key' => null]);

        $this->show($subscription)->assertJsonPath('data.is_billing_enabled', 0);
        $this->registerCard($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::NOT_ENABLED_MESSAGE);
        $this->pay($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::NOT_ENABLED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_조건에_동의하지_않으면_카드를_등록할_수_없고_매달_결제하는_센터는_동의_없이_카드를_바꾸고_결제한다()
    {
        $subscription = $this->createSubscription();
        $this->registerCard($subscription, [], [])->assertStatus(403)->assertJsonPath('message', CenterSubscription::TERMS_REQUIRED_MESSAGE);
        $this->registerCard($subscription, [], ['agreed_amount' => 174900])->assertStatus(422)->assertJsonValidationErrors('agreed_billing_day');
        Http::assertNothingSent();

        $activeSubscription = $this->createActiveSubscription('2026-12-01');
        $this->registerCard($activeSubscription, [], [])->assertStatus(200);
        $this->assertSame('2026-12-01 09:00:00', $activeSubscription->fresh()->terms_agreed_at);

        $pastDueSubscription = $this->createActiveSubscription('2026-11-19', ['status' => SubscriptionStatus::PAST_DUE, 'next_charge_on' => '2026-12-21']);
        $this->show($pastDueSubscription)->assertJsonPath('data.new_billing_day', null);
        $this->pay($pastDueSubscription, [])->assertStatus(200)->assertJsonPath('data.billing_day', 19);
        $this->assertSame('2026-11-19 09:00:00', $pastDueSubscription->fresh()->terms_agreed_at);
    }

    // 첫 결제가 거절된 뒤 며칠이 지나면 결제일이 바뀌고 그 사이 금액도 바뀔 수 있다. 앞에서 한 동의로 결제하지 않는다 (이용약관 제8조 3항)
    #[\PHPUnit\Framework\Attributes\Test]
    public function 매달_결제하기_전에는_결제할_때마다_그때의_금액과_결제일에_동의받는다()
    {
        $subscription = $this->createSubscription();
        $this->tossCharges = [$this->rejectCard()];
        $this->registerCard($subscription)->assertStatus(403);

        Carbon::setTestNow('2026-12-25 15:00:00');
        $subscription->update(['monthly_price' => 200000]);
        $this->show($subscription)->assertJsonPath('data.charge_amount', 220000)->assertJsonPath('data.new_billing_day', 25);

        $this->pay($subscription, [])->assertStatus(403)->assertJsonPath('message', CenterSubscription::TERMS_REQUIRED_MESSAGE);

        foreach ([['agreed_amount' => 174900, 'agreed_billing_day' => 25], ['agreed_amount' => 220000, 'agreed_billing_day' => 20]] as $oldTerms) {
            $this->pay($subscription, $oldTerms)->assertStatus(403)->assertJsonPath('message', CenterSubscription::TERMS_CHANGED_MESSAGE);
            $this->registerCard($subscription, ['auth_key' => 'auth-key-2'], $oldTerms)->assertStatus(403)->assertJsonPath('message', CenterSubscription::TERMS_CHANGED_MESSAGE);
        }
        // 거절된 첫 결제 한 번 뒤로는 토스에 결제를 요청하지 않았고 카드도 그대로다
        $this->assertSame([1, 'billing-key-of-auth-key-1', '2026-12-20 15:00:00'], [$this->countTossCharges(), $subscription->fresh()->billing_key, $subscription->fresh()->terms_agreed_at]);

        $this->pay($subscription, ['agreed_amount' => 220000, 'agreed_billing_day' => 25])->assertStatus(200)->assertJsonPath('data.billing_day', 25);
        $this->assertSame([220000, '2026-12-25 15:00:00'], [(int) $this->getLastPayment($subscription)->amount, $subscription->fresh()->terms_agreed_at]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_대표의_센터와_삭제된_센터의_구매자_값은_거절하고_글자만_받는다()
    {
        $subscription = $this->createSubscription();
        $other = $this->createSubscription();
        $deleted = $this->createSubscription([], ['owner_id' => $subscription->center->owner_id]);
        $deleted->center->delete();

        $this->registerCard($subscription, ['customer_key' => $other->customer_key])->assertStatus(403)->assertJsonPath('message', '내 헬스장의 카드만 등록할 수 있습니다.');
        $this->registerCard($subscription, ['customer_key' => $deleted->customer_key])->assertStatus(403);
        // MySQL 은 숫자 0 을 글자로 시작하는 모든 값과 같다고 본다
        $this->registerCard($subscription, ['customer_key' => 0])->assertStatus(422)->assertJsonValidationErrors('customer_key');
        $this->registerCard($subscription, ['auth_key' => 0])->assertStatus(422)->assertJsonValidationErrors('auth_key');
        Http::assertNothingSent();
    }

    // 카드 등록창이 떠 있는 사이 다른 탭에서 지점을 바꿔도 등록을 시작한 지점에 등록된다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터가_다른_지점이어도_등록을_시작한_센터에_카드가_등록된다()
    {
        $gangnam = $this->createSubscription();
        $yeoksam = $this->createSubscription([], ['owner_id' => $gangnam->center->owner_id, 'name' => '스트롱핏 역삼점']);
        $this->assertSame($yeoksam->center_id, (int) $gangnam->center->owner->fresh()->center_id);

        $this->registerCard($gangnam)->assertStatus(200)->assertJsonPath('data.customer_key', $gangnam->customer_key);

        $this->assertSame([SubscriptionStatus::ACTIVE, SubscriptionStatus::PENDING], [$gangnam->fresh()->status, $yeoksam->fresh()->status]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 첫_결제가_거절되면_카드는_남고_지금_결제로_다시_결제한다()
    {
        $subscription = $this->createSubscription();
        $this->tossCharges = [$this->rejectCard()];

        $this->registerCard($subscription)->assertStatus(403)
            ->assertJsonPath('message', '카드를 등록했지만 이용요금을 결제하지 못했습니다. 한도초과 혹은 잔액부족으로 결제에 실패했습니다.');
        $this->show($subscription)
            ->assertJsonPath('data.status', SubscriptionStatus::PENDING)
            ->assertJsonPath('data.is_usable', 0)
            ->assertJsonPath('data.card_number', '43301234****123*')
            ->assertJsonPath('data.failure_message', '한도초과 혹은 잔액부족으로 결제에 실패했습니다.');
        // 대표가 화면에서 바로 본 실패라 문자를 보내지 않는다
        $this->assertSame([], $this->sms->sentMessages);

        $this->pay($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE)
            ->assertJsonPath('data.failure_message', null)
            ->assertJsonPath('data.period_ended_on', '2027-01-19');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드_등록을_토스가_거절하면_토스_문구를_돌려주고_아무것도_바꾸지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-01');
        $this->tossIssues = [fn () => Http::response(['code' => 'NOT_FOUND_BILLING', 'message' => '존재하지 않는 빌링 결제 인증 정보 입니다.'], 404)];

        $this->registerCard($subscription)->assertStatus(403)->assertJsonPath('message', '존재하지 않는 빌링 결제 인증 정보 입니다.');

        $this->assertSame('billing-key-1', $subscription->fresh()->billing_key);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_중에_카드를_바꾸면_결제하지_않고_예전_빌링키를_토스에서_삭제한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-01');

        $this->registerCard($subscription)->assertStatus(200)->assertJsonPath('data.next_charge_on', '2027-01-01');

        $this->assertSame('billing-key-of-auth-key-1', $subscription->fresh()->billing_key);
        $this->assertSame([0, ['billing-key-1']], [$this->countTossCharges(), $this->getDeletedBillingKeys()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 재시도_중에_카드를_바꾸면_밀린_요금을_바로_결제하고_실패해도_재시도_횟수에_넣지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-11-19', [
            'status' => SubscriptionStatus::PAST_DUE,
            'retry_count' => 2,
            'next_charge_on' => '2026-12-21',
        ]);
        $this->show($subscription)
            ->assertJsonPath('data.status', SubscriptionStatus::PAST_DUE)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.remaining_retry_count', 1)
            ->assertJsonPath('data.next_charge_on', '2026-12-21');

        $this->tossCharges = [$this->rejectCard()];
        $this->registerCard($subscription)->assertStatus(403);
        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::PAST_DUE, 2, '2026-12-21'], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on]);

        // 결제일은 밀리지 않는다
        $this->pay($subscription)->assertStatus(200)->assertJsonPath('data.status', SubscriptionStatus::ACTIVE);
        $this->assertPeriod($subscription, '2026-12-19', '2027-01-18', '2027-01-19');
        $this->assertSame(0, (int) $subscription->fresh()->retry_count);
    }

    // sync 큐(로컬, 테스트)는 빌링키 삭제 작업의 오류가 카드 등록 요청으로 돌아온다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 예전_빌링키를_토스에서_삭제하지_못해도_카드를_바꾸고_밀린_요금을_결제한다()
    {
        $subscription = $this->createActiveSubscription('2026-11-19', ['status' => SubscriptionStatus::PAST_DUE, 'next_charge_on' => '2026-12-21']);
        $this->tossDeletes = [$this->failToss()];

        $this->registerCard($subscription)->assertStatus(200)->assertJsonPath('data.status', SubscriptionStatus::ACTIVE);

        $this->assertSame(['billing-key-of-auth-key-1', ['billing-key-1'], 1], [$subscription->fresh()->billing_key, $this->getDeletedBillingKeys(), $this->countTossCharges()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_중인_센터는_지금_결제할_요금이_없다()
    {
        $this->pay($this->createActiveSubscription('2026-12-01'))->assertStatus(403)->assertJsonPath('message', CenterSubscription::NOTHING_TO_PAY_MESSAGE);
        $this->pay($this->createSubscription())->assertStatus(403)->assertJsonPath('message', CenterSubscription::CARD_REQUIRED_MESSAGE);

        $this->assertSame(0, $this->countTossCharges());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 해지를_신청한_센터는_카드를_바꿀_수_없다()
    {
        $subscription = $this->createActiveSubscription('2026-12-01', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null]);

        $this->registerCard($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::CARD_OF_CANCELED_MESSAGE);
        $this->pay($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::NOTHING_TO_PAY_MESSAGE);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_결과를_모르면_확인_중으로_답하고_끝날_때까지_결제와_카드_변경을_거절한다()
    {
        $subscription = $this->createSubscription();
        $this->tossCharges = [$this->loseTossAnswer(isPaid: true)];

        $this->registerCard($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::PENDING)
            ->assertJsonPath('data.has_confirming_payment', 1);

        $this->registerCard($subscription, ['auth_key' => 'auth-key-2'])->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONFIRMING_MESSAGE);
        $this->pay($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONFIRMING_MESSAGE);
        $this->assertSame(1, $this->countTossCharges());

        Carbon::setTestNow('2026-12-20 15:02:00');
        $this->artisan('subscriptions:confirm-payments')->assertSuccessful();
        $this->show($subscription)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE)
            ->assertJsonPath('data.has_confirming_payment', 0)
            ->assertJsonPath('data.period_started_on', '2026-12-20');
    }

    // 첫 결제는 결제한 날부터 시작한다. 자정을 넘겨 확인해도 결제를 요청한 날의 기간을 그대로 쓴다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 첫_결제를_자정_넘어_확인해도_이용_기간은_결제를_요청한_날부터다()
    {
        Carbon::setTestNow('2026-12-20 23:59:00');
        $subscription = $this->createSubscription();
        $this->tossCharges = [$this->loseTossAnswer(isPaid: true)];
        $this->registerCard($subscription)->assertStatus(200);

        Carbon::setTestNow('2026-12-21 00:01:00');
        $this->artisan('subscriptions:confirm-payments')->assertSuccessful();

        $this->assertPeriod($subscription, '2026-12-20', '2027-01-19', '2027-01-20');
        $this->assertSame(20, (int) $subscription->fresh()->billing_day);
    }

    // 카드를 발급하는 사이 10시 정기결제가 시작되면 결제에 쓰는 카드를 바꾸지 않는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드를_발급하는_사이_결제가_시작되면_새_빌링키를_지우고_거절한다()
    {
        $subscription = $this->createActiveSubscription('2026-11-20');
        $this->tossIssues = [function (HttpRequest $request) use ($subscription) {
            $subscription->payments()->create([
                'order_id' => SubscriptionPayment::generateOrderId(),
                'is_scheduled' => 1,
                'period_started_on' => '2026-12-20',
                'period_ended_on' => '2027-01-19',
                ...SubscriptionPayment::getAmountsOf(159000),
                'status' => SubscriptionPaymentStatus::CONFIRMING,
            ]);

            return Http::response(['billingKey' => 'unused-billing-key', 'card' => ['issuerCode' => '11', 'number' => '12341234****123*']]);
        }];

        $this->registerCard($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONFIRMING_MESSAGE);

        $this->assertSame(['billing-key-1', '신한카드'], [$subscription->fresh()->billing_key, $subscription->fresh()->card_company]);
        $this->assertSame(['unused-billing-key'], $this->getDeletedBillingKeys());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_없이_이용하는_센터는_첫_결제를_마치면_정기결제로_바뀐다()
    {
        $subscription = $this->createSubscription(['is_exempt' => 1]);
        $this->tossCharges = [$this->rejectCard()];

        // 결제하지 못해도 이용은 끊기지 않는다
        $this->registerCard($subscription)->assertStatus(403);
        $this->show($subscription)->assertJsonPath('data.is_exempt', 1)->assertJsonPath('data.is_usable', 1);

        $this->pay($subscription)->assertStatus(200)
            ->assertJsonPath('data.is_exempt', 0)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_센터는_다시_동의하고_카드를_등록하면_이어서_이용한다()
    {
        $subscription = $this->createActiveSubscription('2026-11-01', [
            'status' => SubscriptionStatus::ENDED,
            'end_reason' => SubscriptionEndReason::PAYMENT_FAILED,
            'ended_at' => '2026-12-04 10:00:00',
            'next_charge_on' => null,
            'billing_key' => null,
            'card_company' => null,
            'card_number' => null,
        ]);
        $this->show($subscription)
            ->assertJsonPath('data.is_usable', 0)
            ->assertJsonPath('data.billing_day', 1)
            ->assertJsonPath('data.new_billing_day', 20)
            ->assertJsonPath('data.end_reason', SubscriptionEndReason::PAYMENT_FAILED)
            ->assertJsonPath('data.ended_at', '2026-12-04 10:00:00');

        $this->registerCard($subscription, [], [])->assertStatus(403)->assertJsonPath('message', CenterSubscription::TERMS_REQUIRED_MESSAGE);
        $this->registerCard($subscription)->assertStatus(200)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.billing_day', 20)
            ->assertJsonPath('data.end_reason', null);
        $this->assertPeriod($subscription, '2026-12-20', '2027-01-19', '2027-01-20');
    }

    // 이용 종료로 바꾸는 명령은 0시 5분에 돈다. 그 전에 화면을 열었거나 명령이 돌지 않았어도 다시 결제할 수 있다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 해지한_기간이_지난_센터는_명령이_돌기_전에도_화면을_열면_이용이_끝나고_다시_결제할_수_있다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null, 'cancel_requested_at' => '2027-01-10 15:00:00']);

        Carbon::setTestNow('2027-01-19 23:59:00');
        $this->show($subscription)->assertJsonPath('data.status', SubscriptionStatus::CANCEL_RESERVED)->assertJsonPath('data.is_usable', 1);

        Carbon::setTestNow('2027-01-20 00:02:00');
        $this->show($subscription)
            ->assertJsonPath('data.status', SubscriptionStatus::ENDED)
            ->assertJsonPath('data.end_reason', SubscriptionEndReason::CANCELED)
            ->assertJsonPath('data.card_number', null)
            ->assertJsonPath('data.new_billing_day', 20);

        $this->registerCard($subscription)->assertStatus(200)->assertJsonPath('data.status', SubscriptionStatus::ACTIVE);
        $this->assertPeriod($subscription, '2027-01-20', '2027-02-19', '2027-02-20');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약한_금액은_적용하는_날과_함께_보여준다()
    {
        $subscription = $this->createActiveSubscription('2026-12-01', ['scheduled_monthly_price' => 99000, 'scheduled_price_on' => '2027-02-01']);

        $this->show($subscription)
            ->assertJsonPath('data.charge_amount', 174900)
            ->assertJsonPath('data.scheduled_monthly_price', 99000)
            ->assertJsonPath('data.scheduled_charge_amount', 108900)
            ->assertJsonPath('data.scheduled_price_on', '2027-02-01');
    }

    // 해지 확인 모달이 안내를 받을 사람 수와 반려될 예약 신청 수를 보여준다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 해지_안내를_받을_회원과_트레이너_수와_응답하지_않은_예약_신청_수를_보여준다()
    {
        $subscription = $this->createActiveSubscription('2026-12-01');
        $center = $subscription->center;
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id]);
        CenterUser::factory()->unlinked()->create(['center_id' => $center->id]);
        CenterTrainer::factory()->create(['center_id' => $center->id]);
        CenterTrainer::factory()->onLeave()->create(['center_id' => $center->id]);
        CenterTrainer::factory()->resigned()->create(['center_id' => $center->id]);
        PtBooking::factory()->create(['center_user_id' => $centerUser->id]);
        // 예약 시각이 지난 신청도 반려 대상이다
        PtBooking::factory()->startingAt(Carbon::parse('2026-12-19 10:00:00'))->create(['center_user_id' => $centerUser->id]);
        PtBooking::factory()->accepted()->create(['center_user_id' => $centerUser->id]);

        $this->show($subscription)
            ->assertJsonPath('data.user_count', 1)
            ->assertJsonPath('data.trainer_count', 2)
            ->assertJsonPath('data.pending_booking_count', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_내역은_지금_센터의_결제를_최근_것부터_보여준다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $other = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [$this->rejectCard()];
        $this->runChargesOn('2027-01-20');
        $this->runChargesOn('2027-01-21');
        $this->assertSame([2, 1], [$subscription->payments()->count(), $other->payments()->count()]);

        $response = $this->actingAs($subscription->center->owner)->json('get', '/api/owner/subscription/payments')->assertStatus(200)->assertJsonPath('meta.total', 2);

        $this->assertSame([SubscriptionPaymentStatus::PAID, SubscriptionPaymentStatus::FAILED], $response->json('data.*.status'));
        $response->assertJsonPath('data.0.amount', 174900)
            ->assertJsonPath('data.0.period_started_on', '2027-01-20')
            ->assertJsonPath('data.0.period_ended_on', '2027-02-19')
            ->assertJsonPath('data.0.paid_at', '2027-01-21 10:00:00')
            ->assertJsonPath('data.0.card_approval_number', '00000012')
            ->assertJsonPath('data.0.failure_message', null);
        $this->assertSame('한도초과 혹은 잔액부족으로 결제에 실패했습니다.', $response->json('data.1.failure_message'));
        $this->assertNotNull($response->json('data.0.receipt_url'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터_정보와_지점_목록에_이용_상태가_들어가고_회원에게는_구독_정보를_주지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-01');
        $owner = $subscription->center->owner;
        $ended = $this->createSubscription(['status' => SubscriptionStatus::ENDED], ['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점']);
        $owner->update(['center_id' => $subscription->center_id]);

        $this->actingAs($owner)->json('get', '/api/owner/center')->assertStatus(200)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.subscription.status', SubscriptionStatus::ACTIVE)
            ->assertJsonPath('data.subscription.period_ended_on', '2026-12-31');
        $this->assertSame([1, 0], $this->actingAs($owner)->json('get', '/api/owner/centers')->assertStatus(200)->json('data.*.is_usable'));

        $this->actingAs($this->user)->json('get', "/api/centers/{$subscription->center_id}")->assertStatus(200)->assertJsonMissingPath('data.subscription');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드가_없어_재시도하는_센터는_새_카드를_등록하면_바로_결제하고_이어서_이용한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', [
            'status' => SubscriptionStatus::PAST_DUE,
            'retry_count' => 1,
            'billing_key' => null,
            'card_company' => null,
            'card_number' => null,
            'next_charge_on' => '2026-12-21',
        ], ['owner_id' => fn () => Owner::factory()->create(['contact' => '01033334444'])]);
        Carbon::setTestNow('2026-12-21 11:00:00');

        $this->registerCard($subscription, [], ['agreed_amount' => 174900, 'agreed_billing_day' => 20])->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE);

        $subscription->refresh();
        $this->assertSame(['billing-key-of-auth-key-1', 1], [$subscription->billing_key, $this->countTossCharges()]);
        $this->assertSame([], $this->getDeletedBillingKeys());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드_등록창이_떠_있는_사이_대표가_바뀐_센터에는_이전_대표의_카드를_받지_않는다()
    {
        $subscription = $this->createSubscription();
        $newOwner = Owner::factory()->create();
        // 빌링키를 발급받는 사이 센터가 다른 대표에게 넘어간다
        $this->tossIssues = [function (HttpRequest $request) use ($subscription, $newOwner) {
            $subscription->center->update(['owner_id' => $newOwner->id]);

            return Http::response([
                'customerKey' => $request['customerKey'],
                'billingKey' => 'billing-key-of-old-owner',
                'card' => ['issuerCode' => '41', 'number' => '43301234****123*'],
            ]);
        }];

        $this->registerCard($subscription)->assertStatus(403)->assertJsonPath('message', '내 헬스장의 카드만 등록할 수 있습니다.');

        $this->assertNull($subscription->fresh()->billing_key);
        $this->assertSame(['billing-key-of-old-owner'], $this->getDeletedBillingKeys());
        $this->assertSame(0, $this->countTossCharges());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드_등록창이_떠_있는_사이_탈퇴한_대표의_카드는_받지_않고_결제하지_않는다()
    {
        $subscription = $this->createSubscription();
        $this->tossIssues = [function (HttpRequest $request) use ($subscription) {
            $subscription->center->owner->delete();

            return Http::response([
                'customerKey' => $request['customerKey'],
                'billingKey' => 'billing-key-of-gone-owner',
                'card' => ['issuerCode' => '41', 'number' => '43301234****123*'],
            ]);
        }];

        $this->registerCard($subscription)->assertStatus(403);

        $this->assertNull($subscription->fresh()->billing_key);
        $this->assertSame(['billing-key-of-gone-owner'], $this->getDeletedBillingKeys());
        $this->assertSame(0, $this->countTossCharges());
    }
}
