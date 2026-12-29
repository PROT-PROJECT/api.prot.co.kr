<?php

namespace Tests\Feature;

use App\Enums\SubscriptionEndReason;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\SmsException;
use App\Models\SubscriptionPayment;
use App\Services\Sms;
use App\Services\SubscriptionBilling;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesSubscriptions;

/*
 * 센터 이용요금의 매월 결제, 결제 실패 뒤 재시도, 결과를 모르는 결제 확인 (고객 답 12-14, 설계서 17 이용요금.md).
 * 최초 실패 다음 날부터 3일 동안 하루 한 번 다시 결제하고, 성공하면 남은 재시도를 멈추며, 마지막까지 실패하면 이용이 끝난다
 */
class SubscriptionPaymentsTest extends BaseTestCase
{
    use CreatesSubscriptions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeBilling();
        Carbon::setTestNow('2026-12-20 10:00:00');
    }

    private function confirmPayments(): void
    {
        $this->artisan('subscriptions:confirm-payments')->assertSuccessful();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제일이_되면_등록한_카드로_부가세를_더해_결제하고_이용_기간을_옮긴다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->assertPeriod($subscription, '2026-12-20', '2027-01-19', '2027-01-20');

        $this->runChargesOn('2027-01-19');
        $this->assertSame(0, $this->countTossCharges());

        $this->runChargesOn('2027-01-20');

        $this->assertPeriod($subscription, '2027-01-20', '2027-02-19', '2027-02-20');
        $payment = $this->getLastPayment($subscription);
        $this->assertSame(
            [SubscriptionPaymentStatus::PAID, 159000, 15900, 174900, '2027-01-20', '2027-02-19', '2027-01-20 10:00:00', '신한카드', '43301234****123*', '00000012', 1],
            [$payment->status, (int) $payment->supply_amount, (int) $payment->tax_amount, (int) $payment->amount, $payment->period_started_on, $payment->period_ended_on, $payment->paid_at, $payment->card_company, $payment->card_number, $payment->card_approval_number, (int) $payment->is_scheduled],
        );
        $this->assertSame("payment-key-{$payment->order_id}", $payment->toss_payment_key);
        $this->assertSame("https://dashboard.tosspayments.com/receipt/{$payment->order_id}", $payment->receipt_url);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.tosspayments.com/v1/billing/billing-key-1'
            && $request['amount'] === 174900
            && $request['customerKey'] === $subscription->customer_key
            && $request['orderId'] === $payment->order_id);
        // 결제됐다는 문자는 보내지 않는다. 대표 웹 알림에는 남긴다
        $this->assertSame([], $this->sms->sentMessages);
        $this->assertDatabaseHas('notifications', ['account_type' => 'owner', 'type' => 'OWNER_SUBSCRIPTION_PAID', 'title' => '1월 구독료 결제가 완료되었습니다.']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_날_명령이_두_번_돌아도_한_번만_결제한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');

        $this->runChargesOn('2027-01-20');
        $this->runChargesOn('2027-01-20');

        $this->assertSame([1, 1], [$this->countTossCharges(), $subscription->payments()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제일이_31일이면_그_날이_없는_달은_말일에_결제하고_다음_달은_다시_31일이다()
    {
        $subscription = $this->createActiveSubscription('2027-01-31');
        $this->assertPeriod($subscription, '2027-01-31', '2027-02-27', '2027-02-28');

        $this->runChargesOn('2027-02-28');
        $this->assertPeriod($subscription, '2027-02-28', '2027-03-30', '2027-03-31');

        $this->runChargesOn('2027-03-31');
        $this->assertPeriod($subscription, '2027-03-31', '2027-04-29', '2027-04-30');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 재시도에서_결제되면_결제일이_밀리지_않고_남은_재시도를_멈춘다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [$this->rejectCard(), $this->rejectCard()];

        $this->runChargesOn('2027-01-20');
        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::PAST_DUE, 0, '2027-01-21'], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on]);
        $this->assertTrue($subscription->isUsable());

        $this->runChargesOn('2027-01-21');
        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::PAST_DUE, 1, '2027-01-22'], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on]);

        $this->runChargesOn('2027-01-22');
        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::ACTIVE, 0], [$subscription->status, (int) $subscription->retry_count]);
        $this->assertPeriod($subscription, '2027-01-20', '2027-02-19', '2027-02-20');

        // 성공한 뒤에는 남은 재시도가 없다
        $this->runChargesOn('2027-01-23');
        $this->assertSame(3, $this->countTossCharges());

        // 첫 실패만 알린다
        $this->assertCount(1, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 첫_실패와_3일_재시도가_모두_실패하면_이용이_끝나고_대표에게_첫_실패와_마지막_실패를_알린다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [$this->rejectCard(), $this->rejectCard(), $this->rejectCard(), $this->rejectCard()];

        foreach (['2027-01-20', '2027-01-21', '2027-01-22'] as $date) {
            $this->runChargesOn($date);
            $this->assertTrue($subscription->fresh()->isUsable(), $date);
        }
        $this->runChargesOn('2027-01-23');

        $subscription->refresh();
        $this->assertSame(
            [SubscriptionStatus::ENDED, SubscriptionEndReason::PAYMENT_FAILED, '2027-01-23 10:00:00', null, null, null, null],
            [$subscription->status, $subscription->end_reason, $subscription->ended_at, $subscription->next_charge_on, $subscription->billing_key, $subscription->card_company, $subscription->card_number],
        );
        $this->assertFalse($subscription->isUsable());
        $this->assertSame(['billing-key-1'], $this->getDeletedBillingKeys());

        $payment = $this->getLastPayment($subscription);
        $this->assertSame(
            [SubscriptionPaymentStatus::FAILED, 'REJECT_CARD_PAYMENT', '한도초과 혹은 잔액부족으로 결제에 실패했습니다.', '신한카드'],
            [$payment->status, $payment->failure_code, $payment->failure_message, $payment->card_company],
        );

        $this->assertSame([
            ['01011112222', '[PROT] 스트롱핏 강남점의 이용요금 174,900원이 결제되지 않았습니다. 사유: 한도초과 혹은 잔액부족으로 결제에 실패했습니다. 내일부터 3일 동안 하루 한 번 다시 결제합니다. 대표 웹 설정의 요금 결제에서 카드를 변경하실 수 있습니다.'],
            ['01011112222', '[PROT] 스트롱핏 강남점의 이용요금이 결제되지 않아 구독 갱신이 중단되었습니다. 대표 웹에서 카드를 다시 등록하시면 이어서 이용하실 수 있습니다.'],
        ], $this->sms->sentMessages);

        // 이용이 끝난 센터는 더 결제하지 않는다
        $this->runChargesOn('2027-01-24');
        $this->assertSame([4, 4], [$this->countTossCharges(), $subscription->payments()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_뒤_다시_결제하면_그날이_새_결제일이다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', [
            'status' => SubscriptionStatus::ENDED,
            'end_reason' => SubscriptionEndReason::PAYMENT_FAILED,
            'ended_at' => '2027-01-23 10:00:00',
            'next_charge_on' => null,
        ]);
        Carbon::setTestNow('2027-02-10 15:00:00');

        $payment = app(SubscriptionBilling::class)->chargeNow($subscription->id, ['amount' => 174900, 'billing_day' => 10]);

        $this->assertSame([SubscriptionPaymentStatus::PAID, 0], [$payment->status, (int) $payment->is_scheduled]);
        $subscription->refresh();
        $this->assertPeriod($subscription, '2027-02-10', '2027-03-09', '2027-03-10');
        $this->assertSame([SubscriptionStatus::ACTIVE, 10, null, null], [$subscription->status, (int) $subscription->billing_day, $subscription->ended_at, $subscription->end_reason]);
    }

    // 결제됐는지 모르면 실패로 세지 않는다. 결제된 요금을 다시 결제하거나 돈을 낸 센터의 이용을 끝내지 않게 한다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스의_답을_받지_못한_결제는_2분_뒤_주문번호로_조회해_결제됐으면_성공으로_끝낸다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [$this->loseTossAnswer(isPaid: true)];

        $this->runChargesOn('2027-01-20');

        $this->assertSame([SubscriptionPaymentStatus::CONFIRMING, SubscriptionStatus::ACTIVE, '2027-01-20'], [$this->getLastPayment($subscription)->status, $subscription->fresh()->status, $subscription->fresh()->next_charge_on]);
        $this->assertSame([], $this->sms->sentMessages);

        // 확인하는 동안 다시 결제하지 않는다
        $this->runChargesOn('2027-01-20');
        $this->assertSame(1, $this->countTossCharges());

        // 토스가 아직 처리하고 있을 수 있어 2분이 지난 결제만 조회한다
        Carbon::setTestNow('2027-01-20 10:01:59');
        $this->confirmPayments();
        $this->assertSame(SubscriptionPaymentStatus::CONFIRMING, $this->getLastPayment($subscription)->status);

        Carbon::setTestNow('2027-01-20 10:02:00');
        $this->confirmPayments();
        $this->assertSame([SubscriptionPaymentStatus::PAID, '2027-01-20 10:00:00'], [$this->getLastPayment($subscription)->status, $this->getLastPayment($subscription)->paid_at]);
        $this->assertPeriod($subscription, '2027-01-20', '2027-02-19', '2027-02-20');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 조회해서_결제되지_않았으면_횟수를_세지_않고_다음_날_다시_결제한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [$this->loseTossAnswer(isPaid: false)];

        $this->runChargesOn('2027-01-20');
        Carbon::setTestNow('2027-01-20 10:02:00');
        $this->confirmPayments();

        $subscription->refresh();
        $this->assertSame(SubscriptionPaymentStatus::FAILED, $this->getLastPayment($subscription)->status);
        $this->assertSame([SubscriptionStatus::ACTIVE, 0, '2027-01-21'], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on]);
        $this->assertSame([], $this->sms->sentMessages);

        $this->runChargesOn('2027-01-21');
        $this->assertPeriod($subscription, '2027-01-20', '2027-02-19', '2027-02-20');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스_오류와_처리_중과_중복된_주문번호도_결제됐는지_모르는_결제다()
    {
        $answers = [
            [500, 'FAILED_INTERNAL_SYSTEM_PROCESSING'],
            [409, 'IDEMPOTENT_REQUEST_PROCESSING'],
            [400, 'DUPLICATED_ORDER_ID'],
        ];

        foreach ($answers as [$httpStatus, $code]) {
            $subscription = $this->createActiveSubscription('2026-12-20');
            $this->tossCharges = [fn () => Http::response(['code' => $code, 'message' => '처리하지 못했습니다.'], $httpStatus)];

            $this->runChargesOn('2027-01-20');

            $this->assertSame([SubscriptionPaymentStatus::CONFIRMING, SubscriptionStatus::ACTIVE], [$this->getLastPayment($subscription)->status, $subscription->fresh()->status], $code);
        }
    }

    // 승인을 기다리는 결제는 토스가 만료할 때까지 기다리고, 토스에 연결하지 못하면 다음에 다시 조회한다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스가_아직_처리하고_있는_결제는_한_시간까지_기다린다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [function (HttpRequest $request) {
            $this->tossPayments[$request['orderId']] = ['status' => 'IN_PROGRESS', 'orderId' => $request['orderId']];

            return Http::response(['code' => 'FAILED_INTERNAL_SYSTEM_PROCESSING', 'message' => '내부 시스템 처리 작업이 실패했습니다.'], 500);
        }];
        $this->runChargesOn('2027-01-20');

        Carbon::setTestNow('2027-01-20 10:59:00');
        $this->confirmPayments();
        $this->assertSame(SubscriptionPaymentStatus::CONFIRMING, $this->getLastPayment($subscription)->status);

        Carbon::setTestNow('2027-01-20 11:00:00');
        $this->confirmPayments();
        $this->assertSame([SubscriptionPaymentStatus::FAILED, '2027-01-21'], [$this->getLastPayment($subscription)->status, $subscription->fresh()->next_charge_on]);
    }

    // 키를 잘못 넣었을 때 모든 센터가 결제 실패로 처리되고 이용이 끝나는 일을 막는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 상점_키나_계약_오류는_실패로_세지_않고_문자도_보내지_않으며_다음_날_다시_결제한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [
            fn () => Http::response(['code' => 'UNAUTHORIZED_KEY', 'message' => '인증되지 않은 시크릿 키 혹은 클라이언트 키 입니다.'], 401),
            fn () => Http::response(['code' => 'NOT_SUPPORTED_METHOD', 'message' => '지원되지 않는 결제수단입니다.'], 400),
            fn () => Http::response(['code' => 'NOT_SUPPORTED_METHOD', 'message' => '지원되지 않는 결제수단입니다.'], 400),
            fn () => Http::response(['code' => 'NOT_SUPPORTED_METHOD', 'message' => '지원되지 않는 결제수단입니다.'], 400),
        ];

        foreach (['2027-01-20' => '2027-01-21', '2027-01-21' => '2027-01-22', '2027-01-22' => '2027-01-23', '2027-01-23' => '2027-01-24'] as $date => $nextChargeOn) {
            $this->runChargesOn($date);

            $subscription->refresh();
            $this->assertSame([SubscriptionStatus::ACTIVE, 0, $nextChargeOn], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on]);
            $this->assertSame(SubscriptionPaymentStatus::FAILED, $this->getLastPayment($subscription)->status);
        }
        $this->assertSame([], $this->sms->sentMessages);

        $this->runChargesOn('2027-01-24');
        $this->assertPeriod($subscription, '2027-01-20', '2027-02-19', '2027-02-20');
    }

    // 재시도하는 중의 설정 오류는 횟수를 쓰지 않는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 재시도_중의_설정_오류는_남은_재시도_횟수를_줄이지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [
            $this->rejectCard(),
            $this->rejectCard(),
            $this->rejectCard(),
            fn () => Http::response(['code' => 'UNAUTHORIZED_KEY', 'message' => '인증되지 않은 시크릿 키 혹은 클라이언트 키 입니다.'], 401),
            $this->rejectCard(),
        ];

        foreach (['2027-01-20', '2027-01-21', '2027-01-22', '2027-01-23'] as $date) {
            $this->runChargesOn($date);
        }
        $this->assertSame([SubscriptionStatus::PAST_DUE, 2], [$subscription->fresh()->status, (int) $subscription->fresh()->retry_count]);

        $this->runChargesOn('2027-01-24');
        $this->assertSame(SubscriptionStatus::ENDED, $subscription->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하지_않는_센터는_건너뛴다()
    {
        $this->createActiveSubscription('2026-12-20', ['is_exempt' => 1]);
        $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED]);
        $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::ENDED]);
        $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::PENDING]);
        $this->createActiveSubscription('2026-12-20')->center->delete();

        $this->runChargesOn('2027-01-20');

        $this->assertSame(0, $this->countTossCharges());
        $this->assertSame(0, SubscriptionPayment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 한_센터에서_오류가_나도_다음_센터를_결제한다()
    {
        $broken = $this->createActiveSubscription('2026-12-20');
        $next = $this->createActiveSubscription('2026-12-20');
        // 암호를 풀 수 없는 빌링키
        DB::table('center_subscriptions')->where('id', $broken->id)->update(['billing_key' => 'broken']);

        Carbon::setTestNow('2027-01-20 10:00:00');
        $this->artisan('subscriptions:charge')->assertFailed();

        $this->assertPeriod($next, '2027-01-20', '2027-02-19', '2027-02-20');
        $this->assertSame('2027-01-20', $broken->fresh()->next_charge_on);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 문자를_보내지_못해도_결제_실패_처리는_그대로_남는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->app->instance(Sms::class, new class extends Sms {
            public function send(array $contacts, string $message): void
            {
                throw new SmsException(Sms::FAILED_MESSAGE);
            }
        });
        $this->tossCharges = [$this->rejectCard()];

        $this->runChargesOn('2027-01-20');

        $this->assertSame([SubscriptionStatus::PAST_DUE, '2027-01-21'], [$subscription->fresh()->status, $subscription->fresh()->next_charge_on]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 바꾼_금액은_적용하는_결제일부터_결제한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['scheduled_monthly_price' => 99000, 'scheduled_price_on' => '2027-02-20']);

        $this->runChargesOn('2027-01-20');
        $this->assertSame([174900, 159000, 99000], [(int) $this->getLastPayment($subscription)->amount, (int) $subscription->fresh()->monthly_price, (int) $subscription->fresh()->scheduled_monthly_price]);

        $this->runChargesOn('2027-02-20');
        $this->assertSame([108900, 99000, null, null], [(int) $this->getLastPayment($subscription)->amount, (int) $subscription->fresh()->monthly_price, $subscription->fresh()->scheduled_monthly_price, $subscription->fresh()->scheduled_price_on]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴한_대표에게는_문자를_보내지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $subscription->center->owner->delete();
        $this->tossCharges = [$this->rejectCard()];

        $this->runChargesOn('2027-01-20');

        $this->assertSame(SubscriptionStatus::PAST_DUE, $subscription->fresh()->status);
        $this->assertSame([], $this->sms->sentMessages);
    }

    // 센터 대표가 바뀌어 이전 대표의 카드를 끊은 센터 (카드, 카드사, 카드번호가 없고 이용 기간은 그대로)
    private function createCardlessSubscription(array $attributes = [])
    {
        return $this->createActiveSubscription('2026-12-20', ['billing_key' => null, 'card_company' => null, 'card_number' => null, ...$attributes]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드가_없는_센터는_결제일에_토스를_부르지_않고_결제_실패처럼_재시도하다_이용을_끝낸다()
    {
        $subscription = $this->createCardlessSubscription();

        // 결제한 기간(1월 19일까지)은 그대로 이용한다
        $this->runChargesOn('2027-01-19');
        $this->assertSame([SubscriptionStatus::ACTIVE, '2027-01-20'], [$subscription->fresh()->status, $subscription->fresh()->next_charge_on]);

        foreach ([['2027-01-20', 0, '2027-01-21'], ['2027-01-21', 1, '2027-01-22'], ['2027-01-22', 2, '2027-01-23']] as [$date, $retryCount, $nextChargeOn]) {
            $this->runChargesOn($date);
            $subscription->refresh();
            $this->assertSame([SubscriptionStatus::PAST_DUE, $retryCount, $nextChargeOn], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on], $date);
            $this->assertTrue($subscription->isUsable(), $date);
        }
        $this->runChargesOn('2027-01-23');

        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::ENDED, SubscriptionEndReason::PAYMENT_FAILED], [$subscription->status, $subscription->end_reason]);
        $this->assertFalse($subscription->isUsable());

        // 토스를 부르지 않고 결제 내역도 남기지 않는다. 지울 빌링키도 없다
        $this->assertSame([0, 0, []], [$this->countTossCharges(), $subscription->payments()->count(), $this->getDeletedBillingKeys()]);

        // 첫 실패는 카드를 등록하라고 알리고(내일부터 다시 결제한다는 문구가 아니다), 마지막에 갱신 중단을 알린다
        $this->assertSame([
            ['01011112222', '[PROT] 스트롱핏 강남점의 이용요금을 결제할 카드가 등록되어 있지 않습니다. 대표 웹 설정의 요금 결제에서 카드를 등록해주세요. 등록하지 않으면 며칠 뒤 이용이 종료됩니다.'],
            ['01011112222', '[PROT] 스트롱핏 강남점의 이용요금이 결제되지 않아 구독 갱신이 중단되었습니다. 대표 웹에서 카드를 다시 등록하시면 이어서 이용하실 수 있습니다.'],
        ], $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드가_없어도_결제_없이_이용하는_센터는_그대로_이용한다()
    {
        $subscription = $this->createCardlessSubscription(['is_exempt' => 1]);

        foreach (['2027-01-20', '2027-01-21', '2027-01-25'] as $date) {
            $this->runChargesOn($date);
        }

        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::ACTIVE, 0, '2027-01-20'], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on]);
        $this->assertTrue($subscription->isUsable());
        $this->assertSame([0, 0, []], [$this->countTossCharges(), $subscription->payments()->count(), $this->sms->sentMessages]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동결제_시크릿_키가_없는_서버는_카드가_없어도_결제_실패로_세지_않고_오류로_둔다()
    {
        $subscription = $this->createCardlessSubscription();
        config(['services.toss_billing.secret_key' => null]);

        Carbon::setTestNow('2027-01-20 10:00:00');
        $this->artisan('subscriptions:charge')->assertFailed();

        $subscription->refresh();
        $this->assertSame([SubscriptionStatus::ACTIVE, 0, '2027-01-20'], [$subscription->status, (int) $subscription->retry_count, $subscription->next_charge_on]);
        $this->assertSame([[], 0], [$this->sms->sentMessages, $subscription->payments()->count()]);
    }
}
