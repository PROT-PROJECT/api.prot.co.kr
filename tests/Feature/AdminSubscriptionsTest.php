<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\SubscriptionEndReason;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\CenterUser;
use App\Models\Notice;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\PtBooking;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesSubscriptions;
use Tests\Concerns\CreatesTrainers;

/*
 * 관리자 웹의 센터 이용요금: 월 금액과 결제 없이 이용, 해지 접수, 이용요금 결제 목록과 환불 (고객 답 12-14, 설계서 17 이용요금.md).
 * 2027년 1월 5일(화) 15시가 지금이다
 */
class AdminSubscriptionsTest extends BaseTestCase
{
    use CreatesSubscriptions, CreatesTrainers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeBilling();
        Carbon::setTestNow('2027-01-05 15:00:00');
    }

    // 관리자 센터 수정. 화면처럼 센터 정보를 모두 보내고 $terms 에 바꿀 이용요금 값을 더한다
    private function updateCenter(CenterSubscription $subscription, array $terms)
    {
        $center = $subscription->center;

        return $this->actingAs($this->admin)->json('patch', "/api/admin/centers/{$center->id}", [
            'name' => $center->name,
            'business_number' => $center->business_number,
            'address' => $center->address,
            ...$terms,
        ]);
    }

    private function cancelByAdmin(CenterSubscription $subscription)
    {
        return $this->actingAs($this->admin)->json('patch', "/api/admin/centers/{$subscription->center_id}/subscription/cancel");
    }

    private function refund(SubscriptionPayment $payment, array $form = [])
    {
        return $this->actingAs($this->admin)->json('patch', "/api/admin/subscription-payments/{$payment->id}/refund", [
            'refund_amount' => $payment->amount,
            'refund_reason' => '센터 요청으로 환불',
            ...$form,
        ]);
    }

    private function createPayment(CenterSubscription $subscription, array $attributes = []): SubscriptionPayment
    {
        $orderId = SubscriptionPayment::generateOrderId();

        return $subscription->payments()->create([
            'order_id' => $orderId,
            'is_scheduled' => 0,
            'period_started_on' => '2026-12-20',
            'period_ended_on' => '2027-01-19',
            'supply_amount' => 159000,
            'tax_amount' => 15900,
            'amount' => 174900,
            'status' => SubscriptionPaymentStatus::PAID,
            'toss_payment_key' => "payment-key-{$orderId}",
            'paid_at' => '2026-12-20 10:00:00',
            ...$attributes,
        ]);
    }

    // 결제됐는지 확인하고 있는 결제
    private function createConfirmingPayment(CenterSubscription $subscription): SubscriptionPayment
    {
        return $this->createPayment($subscription, ['status' => SubscriptionPaymentStatus::CONFIRMING, 'paid_at' => null, 'toss_payment_key' => null]);
    }

    // ─────────────────────────────────────────────────────────────
    // 월 금액
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처음_금액을_넣으면_대표가_결제할_수_있고_문자를_한_번_보낸다()
    {
        $subscription = $this->createSubscription(['monthly_price' => null]);

        $this->updateCenter($subscription, ['monthly_price' => 159000])->assertStatus(200)
            ->assertJsonPath('data.is_usable', 0)
            ->assertJsonPath('data.subscription.status', SubscriptionStatus::PENDING)
            ->assertJsonPath('data.subscription.monthly_price', 159000)
            ->assertJsonPath('data.subscription.charge_amount', 174900)
            ->assertJsonMissingPath('data.subscription.customer_key')
            ->assertJsonMissingPath('data.subscription.billing_key');

        $messages = [['01011112222', '[PROT] 스트롱핏 강남점의 이용요금이 월 159,000원(부가세 별도)으로 등록되었습니다. 대표 웹 설정의 요금 결제에서 카드를 등록해주세요.']];
        $this->assertSame($messages, $this->sms->sentMessages);

        // 같은 금액을 다시 저장하거나 금액을 보내지 않고 센터 정보만 저장하면 아무것도 바뀌지 않는다
        $this->updateCenter($subscription, ['monthly_price' => 159000, 'is_exempt' => 0])->assertStatus(200);
        $this->updateCenter($subscription, ['name' => '스트롱핏 강남 본점'])->assertStatus(200)->assertJsonPath('data.name', '스트롱핏 강남 본점');
        $this->assertSame($messages, $this->sms->sentMessages);
        $this->assertSame(159000, $subscription->fresh()->monthly_price);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하기_전의_금액은_바로_바꾸거나_비운다()
    {
        $subscription = $this->createSubscription();

        $this->updateCenter($subscription, ['monthly_price' => 99000])->assertStatus(200)->assertJsonPath('data.subscription.monthly_price', 99000);
        $this->assertSame([['01011112222', '[PROT] 스트롱핏 강남점의 이용요금이 월 99,000원(부가세 별도)으로 변경되었습니다.']], $this->sms->sentMessages);

        $this->updateCenter($subscription, ['monthly_price' => null])->assertStatus(200)
            ->assertJsonPath('data.subscription.monthly_price', null)
            ->assertJsonPath('data.subscription.charge_amount', null);
        $this->assertCount(1, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_중인_센터의_금액은_30일_뒤부터_처음_오는_결제일에_바뀐다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');

        // 30일 뒤가 2월 4일이라 1월 20일은 지금 금액으로, 2월 20일부터 바꾼 금액으로 결제한다
        $this->updateCenter($subscription, ['monthly_price' => 199000])->assertStatus(200)
            ->assertJsonPath('data.subscription.monthly_price', 159000)
            ->assertJsonPath('data.subscription.scheduled_monthly_price', 199000)
            ->assertJsonPath('data.subscription.scheduled_charge_amount', 218900)
            ->assertJsonPath('data.subscription.scheduled_price_on', '2027-02-20');
        $this->assertSame([['01011112222', '[PROT] 스트롱핏 강남점의 이용요금이 2027년 2월 20일 결제부터 월 199,000원(부가세 별도)으로 변경됩니다.']], $this->sms->sentMessages);

        // 예약한 금액을 다시 저장하면 적용일이 밀리지 않고 문자도 가지 않는다
        $this->runChargesOn('2027-01-20');
        Carbon::setTestNow('2027-01-25 15:00:00');
        $this->updateCenter($subscription, ['monthly_price' => 199000])->assertStatus(200)->assertJsonPath('data.subscription.scheduled_price_on', '2027-02-20');
        $this->assertCount(1, $this->sms->sentMessages);

        $this->runChargesOn('2027-02-20');
        $this->assertSame([174900, 218900], $subscription->payments()->orderBy('id')->pluck('amount')->all());
        $subscription->refresh();
        $this->assertSame([199000, null, null], [$subscription->monthly_price, $subscription->scheduled_monthly_price, $subscription->scheduled_price_on]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약한_금액을_원래_금액으로_되돌리면_변경을_취소하고_알린다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['scheduled_monthly_price' => 199000, 'scheduled_price_on' => '2027-02-20']);

        $this->updateCenter($subscription, ['monthly_price' => 159000])->assertStatus(200)
            ->assertJsonPath('data.subscription.monthly_price', 159000)
            ->assertJsonPath('data.subscription.scheduled_monthly_price', null)
            ->assertJsonPath('data.subscription.scheduled_price_on', null);
        $this->assertSame([['01011112222', '[PROT] 스트롱핏 강남점의 이용요금 변경이 취소되어 지금과 같이 월 159,000원(부가세 별도)으로 결제됩니다.']], $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 바꿀_수_없는_금액과_결제_없이_이용은_거절하고_센터_정보도_저장하지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');

        foreach ([99, -100, 159050, '십만원', 1000000000] as $monthlyPrice) {
            $this->updateCenter($subscription, ['monthly_price' => $monthlyPrice])->assertStatus(422)->assertJsonValidationErrors('monthly_price');
        }

        foreach ([2, null, 'Y'] as $isExempt) {
            $this->updateCenter($subscription, ['is_exempt' => $isExempt])->assertStatus(422)->assertJsonValidationErrors('is_exempt');
        }

        // 결제하고 있는 센터의 금액은 비울 수 없다
        $this->updateCenter($subscription, ['name' => '이름도 변경', 'monthly_price' => null])
            ->assertStatus(403)->assertJsonPath('message', CenterSubscription::PRICE_NOT_EMPTIABLE_MESSAGE);

        // 결제 결과를 확인하는 동안에는 바꾸지 않는다
        $this->createConfirmingPayment($subscription);
        foreach ([['monthly_price' => 199000], ['is_exempt' => 1]] as $terms) {
            $this->updateCenter($subscription, ['name' => '이름도 변경', ...$terms])
                ->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONFIRMING_MESSAGE);
        }

        $this->assertSame('스트롱핏 강남점', $subscription->center->fresh()->name);
        $this->assertSame([159000, null, 0], [$subscription->fresh()->monthly_price, $subscription->fresh()->scheduled_monthly_price, $subscription->fresh()->is_exempt]);
        $this->assertSame([], $this->sms->sentMessages);

        // 이용요금이 그대로면 확인 중이어도 센터 정보는 저장한다
        $this->updateCenter($subscription, ['name' => '이름만 변경', 'monthly_price' => 159000, 'is_exempt' => 0])->assertStatus(200)->assertJsonPath('data.name', '이름만 변경');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동결제_키가_없는_서버에서는_금액을_넣거나_결제_없이_이용을_끌_수_없다()
    {
        $subscription = $this->createSubscription(['monthly_price' => null, 'is_exempt' => 1]);
        config(['services.toss_billing.secret_key' => null]);

        foreach ([['monthly_price' => 159000], ['is_exempt' => 0]] as $terms) {
            $this->updateCenter($subscription, $terms)->assertStatus(403)->assertJsonPath('message', CenterSubscription::KEY_REQUIRED_MESSAGE);
        }

        $this->updateCenter($subscription, ['monthly_price' => null, 'is_exempt' => 1])->assertStatus(200)->assertJsonPath('data.subscription.is_billing_enabled', 0);
        $this->assertTrue($subscription->center->fresh()->isUsable());
    }

    // ─────────────────────────────────────────────────────────────
    // 결제 없이 이용
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_없이_이용하는_센터에_금액을_넣어도_이용이_끊기지_않고_첫_결제를_마치면_정기결제로_바뀐다()
    {
        $subscription = $this->createSubscription(['monthly_price' => null, 'is_exempt' => 1]);

        $this->updateCenter($subscription, ['monthly_price' => 159000])->assertStatus(200)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.subscription.is_exempt', 1);
        $this->assertCount(1, $this->sms->sentMessages);

        $this->actingAs($subscription->center->owner)->json('post', '/api/owner/subscription/card', [
            'auth_key' => 'auth-key-1',
            'customer_key' => $subscription->customer_key,
            'agreed_amount' => 174900,
            'agreed_billing_day' => 5,
        ])->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE)
            ->assertJsonPath('data.is_exempt', 0);
        $this->assertPeriod($subscription, '2027-01-05', '2027-02-04', '2027-02-05');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하던_센터를_결제_없이_이용으로_바꾸면_구독이_끝나고_끄면_첫_결제부터_다시_한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['scheduled_monthly_price' => 199000, 'scheduled_price_on' => '2027-02-20']);
        $centerUser = CenterUser::factory()->create(['center_id' => $subscription->center_id]);

        $this->updateCenter($subscription, ['is_exempt' => 1])->assertStatus(200)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.subscription.is_exempt', 1)
            ->assertJsonPath('data.subscription.status', SubscriptionStatus::PENDING);

        $subscription->refresh();
        $this->assertSame(
            [null, null, null, null, null, null, null],
            [$subscription->billing_key, $subscription->card_company, $subscription->card_number, $subscription->billing_day, $subscription->period_started_on, $subscription->period_ended_on, $subscription->next_charge_on],
        );
        // 예약해둔 금액은 지금 금액이 된다
        $this->assertSame([199000, null, null], [$subscription->monthly_price, $subscription->scheduled_monthly_price, $subscription->scheduled_price_on]);
        $this->assertSame(['billing-key-1'], $this->getDeletedBillingKeys());
        // 이용이 이어져 회원에게 알릴 것이 없다
        $this->assertSame(0, Notification::query()->count());

        // 그 사이 결제일이 지나도 결제하지 않는다
        $this->runChargesOn('2027-02-20');
        $this->assertSame(0, $this->countTossCharges());

        $this->updateCenter($subscription, ['is_exempt' => 0])->assertStatus(200)
            ->assertJsonPath('data.is_usable', 0)
            ->assertJsonPath('data.subscription.status', SubscriptionStatus::PENDING);
        $this->runChargesOn('2027-02-21');
        $this->assertSame(0, $this->countTossCharges());
        $this->actingAs($centerUser->user)->json('get', '/api/centers')->assertStatus(200)->assertJsonCount(0, 'data');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_없이_이용을_끄면_트레이너를_이용할_수_있는_다른_소속_센터로_옮기고_예약_신청은_그대로_둔다()
    {
        $subscription = $this->createSubscription(['is_exempt' => 1]);
        $center = $subscription->center;
        $usableCenter = Center::factory()->create();
        $movingTrainer = $this->createTrainer('김민수', [$center->id => CenterTrainerStatus::ACTIVE, $usableCenter->id => CenterTrainerStatus::ACTIVE]);
        $stayingTrainer = $this->createTrainer('장인범', [$center->id => CenterTrainerStatus::ACTIVE]);
        $ptBooking = PtBooking::factory()->create(['center_user_id' => CenterUser::factory()->create(['center_id' => $center->id])->id, 'trainer_id' => $movingTrainer->id]);

        $this->updateCenter($subscription, ['is_exempt' => 0])->assertStatus(200)->assertJsonPath('data.is_usable', 0);

        // 트레이너앱 홈은 지금 센터가 이용할 수 없으면 다른 센터로 바꿀 수 없어 옮긴다. 옮길 센터가 없으면 그대로 두어 대표가 결제하면 원래 센터로 일한다
        $this->assertSame([$usableCenter->id, $center->id], [(int) $movingTrainer->fresh()->center_id, (int) $stayingTrainer->fresh()->center_id]);
        // 대표가 곧 결제할 수 있어 예약 신청은 반려하지 않고 회원과 트레이너에게 알리지도 않는다
        $this->assertSame(PtBookingStatus::PENDING, $ptBooking->fresh()->status);
        $this->assertSame(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 해지_예정인_센터를_결제_없이_이용으로_바꾸면_계속_이용한다고_알린다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null, 'cancel_requested_at' => '2027-01-04 10:00:00']);
        CenterUser::factory()->create(['center_id' => $subscription->center_id]);

        $this->updateCenter($subscription, ['is_exempt' => 1])->assertStatus(200)->assertJsonPath('data.subscription.cancel_requested_at', null);

        $notification = Notification::query()->sole();
        $this->assertSame(
            [NotificationType::CENTER_USAGE, '스트롱핏 강남점 계속 이용 안내', '이용 종료가 취소되어 계속 이용하실 수 있어요.'],
            [$notification->type, $notification->title, $notification->message],
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_센터를_결제_없이_이용으로_바꾸면_열리고_멈춘_동안의_공지는_보내지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-11-20', ['status' => SubscriptionStatus::ENDED, 'billing_key' => null, 'next_charge_on' => null, 'ended_at' => '2026-12-23 10:00:00', 'end_reason' => SubscriptionEndReason::PAYMENT_FAILED]);
        $centerUser = CenterUser::factory()->create(['center_id' => $subscription->center_id]);
        $centerUser->user->update(['center_id' => $subscription->center_id]);
        $notice = Notice::factory()->scheduledAt(Carbon::parse('2027-01-04 10:00:00'))->create(['center_id' => $subscription->center_id, 'is_push' => 1]);

        $this->updateCenter($subscription, ['is_exempt' => 1])->assertStatus(200)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.subscription.ended_at', null)
            ->assertJsonPath('data.subscription.end_reason', null);

        $this->artisan('notices:push')->assertSuccessful();
        $this->assertSame(0, Notification::query()->count());
        $this->assertNotNull($notice->fresh()->pushed_at);
    }

    // 관리자가 화면을 연 뒤 대표가 첫 결제를 마쳤다. 금액만 바꿔 저장해도 시작한 구독이 사라지지 않는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 보내지_않은_값은_저장하는_때의_값을_그대로_둔다()
    {
        $subscription = $this->createSubscription(['is_exempt' => 1]);
        $this->changeAfterRead($subscription->center, fn () => CenterSubscription::query()->whereKey($subscription->id)->update([
            'is_exempt' => 0,
            'status' => SubscriptionStatus::ACTIVE,
            'billing_day' => 5,
            'period_started_on' => '2027-01-05',
            'period_ended_on' => '2027-02-04',
            'next_charge_on' => '2027-02-05',
        ]));

        $this->updateCenter($subscription, ['monthly_price' => 199000])->assertStatus(200)
            ->assertJsonPath('data.subscription.status', SubscriptionStatus::ACTIVE)
            ->assertJsonPath('data.subscription.is_exempt', 0)
            ->assertJsonPath('data.subscription.monthly_price', 159000)
            ->assertJsonPath('data.subscription.scheduled_price_on', '2027-02-05');
    }

    // ─────────────────────────────────────────────────────────────
    // 해지 접수
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_접수한_해지는_대표의_해지_신청과_같다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        CenterUser::factory()->create(['center_id' => $subscription->center_id]);

        $this->cancelByAdmin($subscription)->assertStatus(200)
            ->assertJsonPath('data.id', $subscription->center_id)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.subscription.status', SubscriptionStatus::CANCEL_RESERVED)
            ->assertJsonPath('data.subscription.cancel_requested_at', '2027-01-05 15:00:00');
        $this->assertSame('2027년 1월 19일까지 이용하실 수 있어요. 이용이 끝나면 헬스장과 관련된 정보는 삭제될 예정이에요.', Notification::query()->sole()->message);

        $this->cancelByAdmin($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::ALREADY_CANCELED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_없이_이용하는_센터의_해지는_접수한_날_끝나고_결제_전이거나_끝난_센터는_접수하지_않는다()
    {
        $subscription = $this->createSubscription(['is_exempt' => 1]);
        CenterUser::factory()->create(['center_id' => $subscription->center_id]);

        $this->cancelByAdmin($subscription)->assertStatus(200)
            ->assertJsonPath('data.is_usable', 0)
            ->assertJsonPath('data.subscription.status', SubscriptionStatus::ENDED)
            ->assertJsonPath('data.subscription.is_exempt', 0)
            ->assertJsonPath('data.subscription.end_reason', SubscriptionEndReason::CANCELED);
        $this->assertSame('PROT 이용이 종료되었어요. 헬스장과 관련된 정보는 삭제될 예정이에요.', Notification::query()->sole()->message);

        foreach ([$subscription, $this->createSubscription([], ['name' => '도입 대기 센터', 'owner_id' => Owner::factory()])] as $notPayingSubscription) {
            $this->cancelByAdmin($notPayingSubscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::NOTHING_TO_CANCEL_MESSAGE);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 센터 목록과 삭제
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터_목록을_구독_상태와_결제_없이_이용으로_거른다()
    {
        $this->createActiveSubscription('2026-12-20', [], ['name' => '이용 중 센터']);
        $this->createSubscription([], ['name' => '도입 대기 센터', 'owner_id' => Owner::factory()]);
        Center::factory()->create(['name' => '결제 없이 이용하는 센터']);

        $getNames = fn (?string $subscriptionStatus) => collect($this->actingAs($this->admin)
            ->json('get', '/api/admin/centers', ['subscription_status' => $subscriptionStatus])->assertStatus(200)->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['결제 없이 이용하는 센터', '도입 대기 센터', '이용 중 센터'], $getNames(null));
        $this->assertSame(['이용 중 센터'], $getNames(SubscriptionStatus::ACTIVE));
        // 결제 없이 이용하는 센터도 상태 값은 PENDING 이지만 도입 대기가 아니다
        $this->assertSame(['도입 대기 센터'], $getNames(SubscriptionStatus::PENDING));
        $this->assertSame(['결제 없이 이용하는 센터'], $getNames(CenterSubscription::EXEMPT_FILTER));
        $this->assertSame([], $getNames(SubscriptionStatus::ENDED));

        $this->json('get', '/api/admin/centers', ['subscription_status' => 'WRONG'])->assertStatus(422)->assertJsonValidationErrors('subscription_status');
        $this->json('get', '/api/admin/centers', ['subscription_status' => SubscriptionStatus::ACTIVE])
            ->assertJsonPath('data.0.is_usable', 1)
            ->assertJsonPath('data.0.subscription.next_charge_on', '2027-01-20');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용요금을_결제하고_있는_센터와_그_대표는_삭제할_수_없다()
    {
        $active = $this->createActiveSubscription('2026-12-20');
        $reserved = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null], ['owner_id' => Owner::factory()]);
        $confirming = $this->createSubscription(['billing_key' => 'billing-key-2'], ['owner_id' => Owner::factory()]);
        $this->createConfirmingPayment($confirming);
        $exempt = Center::factory()->create();

        foreach ([$active, $reserved, $confirming] as $subscription) {
            $this->actingAs($this->admin)->json('delete', '/api/admin/centers', ['ids' => [$exempt->id, $subscription->center_id]])
                ->assertStatus(403)->assertJsonPath('message', CenterSubscription::CENTER_NOT_DELETABLE_MESSAGE);
            $this->json('delete', '/api/admin/owners', ['ids' => [$exempt->owner_id, $subscription->center->owner_id]])
                ->assertStatus(403)->assertJsonPath('message', CenterSubscription::OWNER_NOT_DELETABLE_MESSAGE);
        }

        $this->assertSame([0, 0], [Center::onlyTrashed()->count(), Owner::onlyTrashed()->count()]);

        // 결제 없이 이용하는 센터와 그 대표는 지금처럼 삭제한다
        $this->json('delete', '/api/admin/centers', ['ids' => [$exempt->id]])->assertStatus(200);
        $this->json('delete', '/api/admin/owners', ['ids' => [$exempt->owner_id]])->assertStatus(200);
        $this->assertSame([1, 1], [Center::onlyTrashed()->count(), Owner::onlyTrashed()->count()]);
    }

    // 첫 결제가 거절돼 카드만 남은 센터를 지운다. 지우는 사이 대표가 보낸 결제가 뒤이어 처리돼도 지운 센터는 결제하지 않는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하지_않은_센터를_삭제하면_등록한_카드를_지우고_더_결제하지_않는다()
    {
        $subscription = $this->createSubscription(['billing_key' => 'billing-key-1', 'card_company' => '신한카드', 'card_number' => '43301234****123*']);

        $this->actingAs($this->admin)->json('delete', '/api/admin/centers', ['ids' => [$subscription->center_id]])->assertStatus(200);

        $this->assertSame(['billing-key-1'], $this->getDeletedBillingKeys());
        $subscription->refresh();
        $this->assertSame([null, null, null], [$subscription->billing_key, $subscription->card_number, $subscription->monthly_price]);
        $this->assertSame(CenterSubscription::PRICE_REQUIRED_MESSAGE, app(SubscriptionBilling::class)->chargeNow($subscription->id, ['amount' => 174900, 'billing_day' => 5]));
    }

    // 로그인할 수 없는 대표의 카드로 결제하거나 카드를 남겨두지 않는다. 지점이 여러 개면 모두 지운다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하지_않은_대표를_탈퇴_처리하면_등록한_카드를_지우고_더_결제하지_않는다()
    {
        $subscription = $this->createSubscription(['billing_key' => 'billing-key-1', 'card_company' => '신한카드', 'card_number' => '43301234****123*']);
        $owner = $subscription->center->owner;
        $branch = $this->createSubscription(['billing_key' => 'billing-key-2'], ['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점']);
        $other = $this->createSubscription(['billing_key' => 'billing-key-3']);

        $this->actingAs($this->admin)->json('delete', '/api/admin/owners', ['ids' => [$owner->id]])->assertStatus(200);

        $this->assertSoftDeleted($owner);
        $this->assertSame(['billing-key-1', 'billing-key-2'], $this->getDeletedBillingKeys());

        foreach ([$subscription, $branch] as $deletedOwnerSubscription) {
            $deletedOwnerSubscription->refresh();
            $this->assertSame([null, null], [$deletedOwnerSubscription->billing_key, $deletedOwnerSubscription->monthly_price]);
            $this->assertSame(CenterSubscription::PRICE_REQUIRED_MESSAGE, app(SubscriptionBilling::class)->chargeNow($deletedOwnerSubscription->id, ['amount' => 174900, 'billing_day' => 5]));
        }
        $this->assertSame(['billing-key-3', 159000], [$other->fresh()->billing_key, $other->fresh()->monthly_price]);
        $this->assertSame(0, $this->countTossCharges());
    }

    // ─────────────────────────────────────────────────────────────
    // 이용요금 결제 목록과 환불
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용요금_결제를_상태와_센터와_날짜로_거르고_상세를_조회한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $otherSubscription = $this->createActiveSubscription('2026-12-31', [], ['name' => '짐무드 역삼점', 'owner_id' => Owner::factory()]);
        $paid = $this->createPayment($subscription, ['created_at' => '2026-12-20 10:00:00']);
        $failed = $this->createPayment($otherSubscription, [
            'status' => SubscriptionPaymentStatus::FAILED,
            'paid_at' => null,
            'toss_payment_key' => null,
            'failure_code' => 'REJECT_CARD_PAYMENT',
            'failure_message' => '한도초과 혹은 잔액부족으로 결제에 실패했습니다.',
            'created_at' => '2026-12-31 10:00:00',
        ]);

        $getIds = fn (array $filters) => collect($this->actingAs($this->admin)->json('get', '/api/admin/subscription-payments', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();

        $this->assertSame([$failed->id, $paid->id], $getIds([]));
        $this->assertSame([$failed->id], $getIds(['status' => SubscriptionPaymentStatus::FAILED]));
        $this->assertSame([$paid->id], $getIds(['center_id' => $subscription->center_id]));
        $this->assertSame([$failed->id], $getIds(['started_at' => '2026-12-31', 'ended_at' => '2026-12-31']));
        $this->assertSame([$paid->id, $failed->id], $getIds(['order_by' => 'id', 'order_direction' => 'asc']));
        $this->json('get', '/api/admin/subscription-payments', ['order_by' => 'toss_payment_key'])->assertStatus(422);

        $this->json('get', "/api/admin/subscription-payments/{$failed->id}")->assertStatus(200)
            ->assertJsonPath('data.order_id', $failed->order_id)
            ->assertJsonPath('data.failure_code', 'REJECT_CARD_PAYMENT')
            ->assertJsonPath('data.is_refundable', 0)
            ->assertJsonPath('data.center.name', '짐무드 역삼점')
            ->assertJsonMissingPath('data.toss_payment_key');

        // 지운 센터의 결제도 센터 이름이 보인다
        $otherSubscription->center->delete();
        $this->json('get', "/api/admin/subscription-payments/{$failed->id}")->assertStatus(200)->assertJsonPath('data.center.name', '짐무드 역삼점');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용요금을_한_번만_환불하고_이용_기간은_그대로다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $payment = $this->createPayment($subscription);

        $this->refund($payment, ['refund_amount' => 174901])->assertStatus(403)->assertJsonPath('message', SubscriptionPayment::REFUND_EXCEEDED_MESSAGE);
        $this->refund($payment, ['refund_amount' => 0])->assertStatus(422)->assertJsonValidationErrors('refund_amount');
        $this->refund($payment, ['refund_reason' => ''])->assertStatus(422)->assertJsonValidationErrors('refund_reason');
        $this->refund($payment, ['refund_reason' => Str::repeat('가', 201)])->assertStatus(422)->assertJsonValidationErrors('refund_reason');
        Http::assertNothingSent();

        $this->refund($payment, ['refund_amount' => 100000])->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionPaymentStatus::REFUNDED)
            ->assertJsonPath('data.amount', 174900)
            ->assertJsonPath('data.refund_amount', 100000)
            ->assertJsonPath('data.refund_reason', '센터 요청으로 환불')
            ->assertJsonPath('data.refunded_at', '2027-01-05 15:00:00')
            ->assertJsonPath('data.is_refundable', 0);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/{$payment->toss_payment_key}/cancel"
            && $request['cancelAmount'] === 100000
            && $request['cancelReason'] === '센터 요청으로 환불'
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('test_sk_prot:')));

        $this->refund($payment)->assertStatus(403)->assertJsonPath('message', SubscriptionPayment::ALREADY_REFUNDED_MESSAGE);
        Http::assertSentCount(1);
        $this->assertPeriod($subscription, '2026-12-20', '2027-01-19', '2027-01-20');
        $this->assertTrue($subscription->center->fresh()->isUsable());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스가_취소를_거절하면_환불로_남기지_않고_결제되지_않은_결제는_환불하지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $payment = $this->createPayment($subscription);
        $this->tossCancels = [fn () => Http::response(['code' => 'NOT_CANCELABLE_PAYMENT', 'message' => '취소 할 수 없는 결제 입니다.'], 403)];

        $this->refund($payment)->assertStatus(403)->assertJsonPath('message', '취소 할 수 없는 결제 입니다.');
        $this->assertSame([SubscriptionPaymentStatus::PAID, null, null], [$payment->fresh()->status, $payment->fresh()->refund_amount, $payment->fresh()->refunded_at]);

        foreach ([SubscriptionPaymentStatus::FAILED, SubscriptionPaymentStatus::CONFIRMING] as $status) {
            $notPaidPayment = $this->createPayment($subscription, ['status' => $status, 'paid_at' => null, 'toss_payment_key' => null]);
            $this->refund($notPaidPayment)->assertStatus(403)->assertJsonPath('message', SubscriptionPayment::NOT_PAID_MESSAGE);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_이용요금_API_를_쓸_수_없다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $payment = $this->createPayment($subscription);
        $this->actingAs($subscription->center->owner);

        $this->json('get', '/api/admin/subscription-payments')->assertStatus(401);
        $this->json('get', "/api/admin/subscription-payments/{$payment->id}")->assertStatus(401);
        $this->json('patch', "/api/admin/subscription-payments/{$payment->id}/refund", ['refund_amount' => 174900, 'refund_reason' => '환불'])->assertStatus(401);
        $this->json('patch', "/api/admin/centers/{$subscription->center_id}/subscription/cancel")->assertStatus(401);
        Http::assertNothingSent();
    }
}
