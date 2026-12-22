<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\NotificationType;
use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Enums\SubscriptionEndReason;
use App\Enums\SubscriptionStatus;
use App\Jobs\CloseEndedCenter;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Notification;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PushToken;
use App\Models\SubscriptionPayment;
use App\Models\Trainer;
use App\Models\User;
use App\Services\SubscriptionBilling;
use App\Services\TossPayments;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesSubscriptions;
use Tests\Concerns\CreatesTrainers;

/*
 * 센터 이용요금의 해지, 해지 취소와 이용 종료 뒤처리 (고객 답 12-14, 설계서 17 이용요금.md).
 * 해지를 신청하면 결제한 기간의 마지막 날까지 이용하고 다음 결제일부터 청구하지 않으며, 회원과 트레이너에게 바로 안내한다
 */
class SubscriptionCancelsTest extends BaseTestCase
{
    use CreatesSubscriptions, CreatesTrainers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeBilling();
        Carbon::setTestNow('2027-01-05 15:00:00');
    }

    private function cancel(CenterSubscription $subscription)
    {
        return $this->actingAs($subscription->center->owner)->json('post', '/api/owner/subscription/cancel');
    }

    private function undoCancel(CenterSubscription $subscription)
    {
        return $this->actingAs($subscription->center->owner)->json('delete', '/api/owner/subscription/cancel');
    }

    private function runEndOn(string $date): void
    {
        Carbon::setTestNow("{$date} 00:05:00");
        $this->artisan('subscriptions:end-canceled')->assertSuccessful();
    }

    // 이용 안내 알림 [제목, 내용, 받은 계정 종류:id]
    private function getUsageNotices(): array
    {
        return Notification::query()->where('type', NotificationType::CENTER_USAGE)->orderBy('id')->get()
            ->map(fn (Notification $notification) => [$notification->title, $notification->message, "{$notification->account_type}:{$notification->account_id}"])
            ->all();
    }

    // 회원이 신청할 때 토스페이먼츠로 결제한 대기 신청
    private function createPaidBooking(Center $center, Trainer $trainer, CenterUser $centerUser): PtBooking
    {
        $ptBooking = PtBooking::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);
        $ptProduct = PtProduct::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'price' => 60000]);
        $order = PtBookingOrder::query()->create([
            'order_id' => PtBookingOrder::generateOrderId(),
            'order_name' => '1회 PT권',
            'center_id' => $center->id,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
            'pt_product_id' => $ptProduct->id,
            'lesson_count' => 1,
            'lesson_minutes' => 60,
            'valid_months' => 1,
            'amount' => 60000,
            'date' => Carbon::parse($ptBooking->scheduled_started_at)->toDateString(),
            'start_time' => '10:00',
            'toss_payment_key' => "pt-payment-key-{$ptBooking->id}",
            'pt_booking_id' => $ptBooking->id,
            'confirmed_at' => now()->format('Y-m-d H:i:s'),
        ]);
        Payment::factory()->create([
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
            'pt_booking_id' => $ptBooking->id,
            'amount' => 60000,
            'toss_payment_key' => $order->toss_payment_key,
            'toss_order_id' => $order->order_id,
        ]);

        return $ptBooking;
    }

    private function getBookingPayment(PtBooking $ptBooking): Payment
    {
        return Payment::query()->where('pt_booking_id', $ptBooking->id)->sole();
    }

    // 토스페이먼츠가 답을 기다리는 최대 시간(30초)이 지나서야 답한다
    private function answerTossLate(Closure $answer): Closure
    {
        return function (HttpRequest $request) use ($answer) {
            $this->travel(TossPayments::TIMEOUT_SECONDS)->seconds();

            return $answer($request);
        };
    }

    // ─────────────────────────────────────────────────────────────
    // 해지 신청과 취소
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용_중에_해지하면_결제한_기간의_마지막_날까지_이용하고_다음_날_끝난다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');

        $this->cancel($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::CANCEL_RESERVED)
            ->assertJsonPath('data.is_usable', 1)
            ->assertJsonPath('data.period_ended_on', '2027-01-19')
            ->assertJsonPath('data.next_charge_on', null)
            ->assertJsonPath('data.cancel_requested_at', '2027-01-05 15:00:00');

        // 마지막 날에는 결제일 명령도 종료 명령도 아무것도 하지 않는다
        $this->runEndOn('2027-01-19');
        $this->assertSame([SubscriptionStatus::CANCEL_RESERVED, true], [$subscription->fresh()->status, $subscription->center->fresh()->isUsable()]);

        $this->runEndOn('2027-01-20');
        $subscription->refresh();
        $this->assertSame(
            [SubscriptionStatus::ENDED, SubscriptionEndReason::CANCELED, '2027-01-20 00:05:00', null, null],
            [$subscription->status, $subscription->end_reason, $subscription->ended_at, $subscription->billing_key, $subscription->card_number],
        );
        $this->assertSame(['billing-key-1'], $this->getDeletedBillingKeys());

        $this->runChargesOn('2027-01-20');
        $this->assertSame(0, $this->countTossCharges());
        // 해지는 신청한 때 안내했고 끝나는 날에는 다시 보내지 않는다. 대표 문자도 없다
        $this->assertSame([], $this->sms->sentMessages);
    }

    // 결제일 아침 10시 전에는 결제한 기간이 어제 끝난 상태다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제일_아침에_해지하면_바로_끝나고_10시에_결제하지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        CenterUser::factory()->create(['center_id' => $subscription->center_id]);
        Carbon::setTestNow('2027-01-20 09:00:00');

        $this->cancel($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::ENDED)
            ->assertJsonPath('data.end_reason', SubscriptionEndReason::CANCELED)
            ->assertJsonPath('data.is_usable', 0);
        $this->assertSame('PROT 이용이 종료되었어요. 헬스장과 관련된 정보는 삭제될 예정이에요.', $this->getUsageNotices()[0][1]);

        $this->runChargesOn('2027-01-20');
        $this->assertSame(0, $this->countTossCharges());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다시_결제하는_중에_해지하면_바로_끝나고_남은_재시도를_하지_않는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [$this->rejectCard()];
        $this->runChargesOn('2027-01-20');
        Carbon::setTestNow('2027-01-20 11:00:00');

        $this->cancel($subscription)->assertStatus(200)->assertJsonPath('data.status', SubscriptionStatus::ENDED);

        $this->runChargesOn('2027-01-21');
        $this->assertSame(1, $this->countTossCharges());
        // 첫 실패 문자 한 통만 간다
        $this->assertCount(1, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 해지를_취소하면_결제일_그대로_이어서_결제한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $centerUser = CenterUser::factory()->create(['center_id' => $subscription->center_id]);
        $this->cancel($subscription)->assertStatus(200);

        Carbon::setTestNow('2027-01-19 23:50:00');
        $this->undoCancel($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::ACTIVE)
            ->assertJsonPath('data.next_charge_on', '2027-01-20')
            ->assertJsonPath('data.cancel_requested_at', null);
        $this->assertSame(
            ['스트롱핏 강남점 계속 이용 안내', '이용 종료가 취소되어 계속 이용하실 수 있어요.', "user:{$centerUser->user_id}"],
            $this->getUsageNotices()[1],
        );

        $this->runEndOn('2027-01-20');
        $this->runChargesOn('2027-01-20');
        $this->assertPeriod($subscription, '2027-01-20', '2027-02-19', '2027-02-20');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 해지할_수_없는_센터는_거절한다()
    {
        $reserved = $this->createActiveSubscription('2026-12-20');
        $this->cancel($reserved)->assertStatus(200);
        $this->cancel($reserved)->assertStatus(403)->assertJsonPath('message', CenterSubscription::ALREADY_CANCELED_MESSAGE);

        $pending = $this->createSubscription();
        $this->cancel($pending)->assertStatus(403)->assertJsonPath('message', CenterSubscription::NOTHING_TO_CANCEL_MESSAGE);
        $this->undoCancel($pending)->assertStatus(403)->assertJsonPath('message', CenterSubscription::CANCEL_NOT_UNDOABLE_MESSAGE);

        $exempt = $this->createSubscription(['is_exempt' => 1]);
        $this->cancel($exempt)->assertStatus(403)->assertJsonPath('message', CenterSubscription::NOTHING_TO_CANCEL_MESSAGE);

        // 종료로 바꾸는 명령이 늦어도 기간이 지난 해지는 취소하지 못한다
        Carbon::setTestNow('2027-01-20 00:01:00');
        $this->undoCancel($reserved)->assertStatus(403)->assertJsonPath('message', CenterSubscription::CANCEL_NOT_UNDOABLE_MESSAGE);
        $this->assertSame(SubscriptionStatus::CANCEL_RESERVED, $reserved->fresh()->status);
    }

    // 해지를 접수한 뒤 결제가 성공으로 확인되어 해지가 사라지는 일을 막는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_결과를_확인하는_동안에는_해지할_수_없다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $this->tossCharges = [$this->loseTossAnswer(isPaid: true)];
        $this->runChargesOn('2027-01-20');

        $this->cancel($subscription)->assertStatus(403)->assertJsonPath('message', CenterSubscription::CONFIRMING_MESSAGE);

        Carbon::setTestNow('2027-01-20 10:03:00');
        $this->artisan('subscriptions:confirm-payments')->assertSuccessful();
        $this->cancel($subscription)->assertStatus(200)
            ->assertJsonPath('data.status', SubscriptionStatus::CANCEL_RESERVED)
            ->assertJsonPath('data.period_ended_on', '2027-02-19');
    }

    // ─────────────────────────────────────────────────────────────
    // 회원과 트레이너 안내
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 해지_안내는_앱에_가입한_회원과_퇴사하지_않은_트레이너가_받는다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $center = $subscription->center;
        $otherCenter = Center::factory()->create();

        $user = User::factory()->create(['center_id' => $center->id]);
        // 이 헬스장에 다녔다가 지금은 다른 헬스장을 고른 회원도 기록이 있어 받는다
        $movedUser = User::factory()->create(['center_id' => $otherCenter->id]);
        $withdrawnUser = User::factory()->create();
        $removedUser = User::factory()->create();
        foreach ([$user, $movedUser, $withdrawnUser, $removedUser] as $account) {
            CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => $account->id]);
        }
        $withdrawnUser->delete();
        $removedUser->centerUsers()->first()->delete();
        CenterUser::factory()->unlinked()->create(['center_id' => $center->id]);
        CenterUser::factory()->create(['center_id' => $otherCenter->id]);

        $trainer = $this->createTrainer('김민수', [$center->id => CenterTrainerStatus::ACTIVE]);
        $leaveTrainer = $this->createTrainer('장인범', [$center->id => CenterTrainerStatus::ON_LEAVE]);
        $this->createTrainer('박서준', [$center->id => CenterTrainerStatus::RESIGNED]);
        $this->createTrainer('최유진', [$otherCenter->id => CenterTrainerStatus::ACTIVE]);

        $this->cancel($subscription)->assertStatus(200);

        $message = '2027년 1월 19일까지 이용하실 수 있어요. 이용이 끝나면 헬스장과 관련된 정보는 삭제될 예정이에요.';
        $this->assertEqualsCanonicalizing([
            ['스트롱핏 강남점 이용 종료 안내', $message, "user:{$user->id}"],
            ['스트롱핏 강남점 이용 종료 안내', $message, "user:{$movedUser->id}"],
            ['스트롱핏 강남점 이용 종료 안내', $message, "trainer:{$trainer->id}"],
            ['스트롱핏 강남점 이용 종료 안내', $message, "trainer:{$leaveTrainer->id}"],
        ], $this->getUsageNotices());

        // 알림 화면의 전체에 보이고 누를 곳은 없다
        $this->actingAs($user)->json('get', '/api/notifications')->assertStatus(200)
            ->assertJsonPath('data.0.type', NotificationType::CENTER_USAGE)
            ->assertJsonPath('data.0.category', null)
            ->assertJsonPath('data.0.url', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 마지막_재시도까지_실패하면_회원과_트레이너에게_이용_종료를_안내한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $centerUser = CenterUser::factory()->create(['center_id' => $subscription->center_id]);
        $trainer = $this->createTrainer('김민수', [$subscription->center_id => CenterTrainerStatus::ACTIVE]);
        $this->tossCharges = array_fill(0, 4, $this->rejectCard());

        foreach (['2027-01-20', '2027-01-21', '2027-01-22'] as $date) {
            $this->runChargesOn($date);
        }
        $this->assertSame([], $this->getUsageNotices());

        $this->runChargesOn('2027-01-23');
        $message = 'PROT 이용이 종료되었어요. 자세한 내용은 헬스장에 문의해주세요.';
        $this->assertEqualsCanonicalizing([
            ['스트롱핏 강남점 이용 종료 안내', $message, "user:{$centerUser->user_id}"],
            ['스트롱핏 강남점 이용 종료 안내', $message, "trainer:{$trainer->id}"],
        ], $this->getUsageNotices());
    }

    // ─────────────────────────────────────────────────────────────
    // 안내나 뒤처리 하나가 실패할 때. sync 큐(로컬, 테스트)는 큐 작업의 오류가 결제와 해지를 처리하는 자리로 돌아온다
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 빌링키를_토스에서_삭제하지_못해도_마지막_실패를_모두에게_알리고_예약_신청을_반려한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::PAST_DUE, 'retry_count' => 2, 'next_charge_on' => '2027-01-23']);
        $centerUser = CenterUser::factory()->create(['center_id' => $subscription->center_id]);
        $trainer = $this->createTrainer('김민수', [$subscription->center_id => CenterTrainerStatus::ACTIVE]);
        $ptBooking = PtBooking::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);
        $this->tossCharges = [$this->rejectCard()];
        $this->tossDeletes = [$this->failToss()];

        $this->runChargesOn('2027-01-23');

        $this->assertSame([SubscriptionStatus::ENDED, null], [$subscription->fresh()->status, $subscription->fresh()->billing_key]);
        $this->assertCount(1, $this->sms->sentMessages);
        $this->assertEqualsCanonicalizing(["user:{$centerUser->user_id}", "trainer:{$trainer->id}"], collect($this->getUsageNotices())->pluck(2)->all());
        $this->assertSame(PtBookingStatus::REJECTED, $ptBooking->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 푸시를_보내지_못해도_해지를_접수하고_회원과_트레이너에게_모두_알림을_남긴다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20');
        $centerUser = CenterUser::factory()->create(['center_id' => $subscription->center_id]);
        $trainer = $this->createTrainer('김민수', [$subscription->center_id => CenterTrainerStatus::ACTIVE]);
        PushToken::factory()->for($centerUser->user, 'account')->create();
        PushToken::factory()->for($trainer, 'account')->create();
        $this->failPushes();

        $this->cancel($subscription)->assertStatus(200)->assertJsonPath('data.status', SubscriptionStatus::CANCEL_RESERVED);

        $this->assertEqualsCanonicalizing(["user:{$centerUser->user_id}", "trainer:{$trainer->id}"], collect($this->getUsageNotices())->pluck(2)->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 푸시를_보내지_못해도_마지막_실패_문자를_보내고_예약_신청을_모두_반려한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::PAST_DUE, 'retry_count' => 2, 'next_charge_on' => '2027-01-23']);
        $trainer = $this->createTrainer('김민수', [$subscription->center_id => CenterTrainerStatus::ACTIVE]);
        $centerUsers = CenterUser::factory()->count(2)->create(['center_id' => $subscription->center_id]);
        $centerUsers->each(fn (CenterUser $centerUser) => PushToken::factory()->for($centerUser->user, 'account')->create());
        $ptBookings = $centerUsers->map(fn (CenterUser $centerUser) => PtBooking::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]));
        $this->tossCharges = [$this->rejectCard()];
        $this->failPushes();

        $this->runChargesOn('2027-01-23');

        $this->assertSame(SubscriptionStatus::ENDED, $subscription->fresh()->status);
        $this->assertCount(1, $this->sms->sentMessages);
        $this->assertSame([PtBookingStatus::REJECTED, PtBookingStatus::REJECTED], $ptBookings->map(fn (PtBooking $ptBooking) => $ptBooking->fresh()->status)->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 한_센터의_뒤처리에서_오류가_나도_다른_센터의_남은_신청을_반려한다()
    {
        $ended = ['status' => SubscriptionStatus::ENDED, 'end_reason' => SubscriptionEndReason::CANCELED, 'next_charge_on' => null];
        $usableCenter = Center::factory()->create();
        $broken = $this->createActiveSubscription('2026-11-20', $ended);
        // 이용이 끝난 센터에 머물러 있어 옮겨야 하는데 저장하지 못하는 트레이너
        $brokenTrainer = $this->createTrainer('김민수', [$broken->center_id => CenterTrainerStatus::ACTIVE, $usableCenter->id => CenterTrainerStatus::ACTIVE]);
        $brokenTrainer->update(['center_id' => $broken->center_id]);
        PtBooking::factory()->create(['center_user_id' => CenterUser::factory()->create(['center_id' => $broken->center_id])->id]);
        $next = $this->createActiveSubscription('2026-11-20', $ended);
        $ptBooking = PtBooking::factory()->create(['center_user_id' => CenterUser::factory()->create(['center_id' => $next->center_id])->id]);
        Trainer::updating(fn (Trainer $trainer) => $trainer->is($brokenTrainer) ? throw new RuntimeException('저장하지 못했습니다.') : null);

        Carbon::setTestNow('2027-01-20 00:05:00');
        $this->artisan('subscriptions:end-canceled')->assertFailed();

        $this->assertSame(PtBookingStatus::REJECTED, $ptBooking->fresh()->status);
    }

    // ─────────────────────────────────────────────────────────────
    // 이용 종료 뒤처리
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝나면_응답하지_않은_예약_신청을_반려하고_결제를_전액_환불한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null]);
        $center = $subscription->center;
        $trainer = $this->createTrainer('김민수', [$center->id => CenterTrainerStatus::ACTIVE]);
        $centerUser = CenterUser::factory()->create(['center_id' => $center->id]);
        $paidBooking = $this->createPaidBooking($center, $trainer, $centerUser);
        $freeBooking = PtBooking::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);
        $acceptedBooking = PtBooking::factory()->accepted()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $trainer->id]);
        $otherBooking = PtBooking::factory()->create();

        $this->runEndOn('2027-01-20');

        $this->assertSame(
            [PtBookingStatus::REJECTED, PtBookingStatus::REJECTED, PtBookingStatus::ACCEPTED, PtBookingStatus::PENDING],
            [$paidBooking->fresh()->status, $freeBooking->fresh()->status, $acceptedBooking->fresh()->status, $otherBooking->fresh()->status],
        );
        $payment = $this->getBookingPayment($paidBooking);
        $this->assertSame([PaymentStatus::REFUNDED, 60000], [$payment->status, (int) $payment->refund_amount]);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/{$payment->toss_payment_key}/cancel" && $request['cancelAmount'] === 60000);
        $this->assertSame(2, Notification::query()->where('type', NotificationType::PT_BOOKING_REJECTED)->where('account_id', $centerUser->user_id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 환불하지_못한_신청은_대기로_남고_다음_날_명령이_다시_환불한다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null]);
        $center = $subscription->center;
        $trainer = $this->createTrainer('김민수', [$center->id => CenterTrainerStatus::ACTIVE]);
        $bookings = collect(range(1, 2))->map(fn () => $this->createPaidBooking($center, $trainer, CenterUser::factory()->create(['center_id' => $center->id])));
        $this->tossCancels = [$this->failToss()];

        // 한 신청의 환불 실패가 다른 신청의 환불을 막지 않는다
        $this->runEndOn('2027-01-20');
        $this->assertSame([PtBookingStatus::PENDING, PtBookingStatus::REJECTED], $bookings->map(fn (PtBooking $ptBooking) => $ptBooking->fresh()->status)->all());
        $this->assertSame(PaymentStatus::PAID, $this->getBookingPayment($bookings[0])->status);

        $this->runEndOn('2027-01-21');
        $this->assertSame([PtBookingStatus::REJECTED, PaymentStatus::REFUNDED], [$bookings[0]->fresh()->status, $this->getBookingPayment($bookings[0])->status]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 환불이_오래_걸리면_작업_시간_제한_전에_남은_신청을_새_작업으로_넘긴다()
    {
        Queue::fake();
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null]);
        $center = $subscription->center;
        $trainer = $this->createTrainer('김민수', [$center->id => CenterTrainerStatus::ACTIVE]);
        $bookings = collect(range(1, 3))->map(fn () => $this->createPaidBooking($center, $trainer, CenterUser::factory()->create(['center_id' => $center->id])));
        $this->runEndOn('2027-01-20');
        // 앞의 두 환불은 토스페이먼츠 답을 30초 기다리고, 첫 환불은 실패한다
        $this->tossCancels = [$this->answerTossLate($this->failToss()), $this->answerTossLate(fn () => Http::response(['status' => 'CANCELED']))];
        $getStatuses = fn () => $bookings->map(fn (PtBooking $ptBooking) => $ptBooking->fresh()->status)->all();
        $runLastJob = fn () => Queue::pushed(CloseEndedCenter::class)->last()->handle();

        $runLastJob();
        $this->assertSame([PtBookingStatus::PENDING, PtBookingStatus::PENDING, PtBookingStatus::PENDING], $getStatuses());
        $handOffJob = Queue::pushed(CloseEndedCenter::class)->last();
        $this->assertSame([$center->id, $bookings[0]->id], [$handOffJob->centerId, $handOffJob->afterBookingId]);

        $runLastJob();
        $this->assertSame([PtBookingStatus::PENDING, PtBookingStatus::REJECTED, PtBookingStatus::PENDING], $getStatuses());

        $runLastJob();
        $this->assertSame([PtBookingStatus::PENDING, PtBookingStatus::REJECTED, PtBookingStatus::REJECTED], $getStatuses());
        $this->assertCount(3, Queue::pushed(CloseEndedCenter::class));
        // 넘긴 작업은 환불에 실패한 신청을 다시 붙잡지 않는다 (다음 날 명령이 다시 환불한다)
        $failedPaymentKey = $this->getBookingPayment($bookings[0])->toss_payment_key;
        $this->assertCount(1, Http::recorded(fn (HttpRequest $request) => Str::endsWith($request->url(), "/payments/{$failedPaymentKey}/cancel")));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 뒤처리가_밀린_사이_대표가_다시_결제했으면_예약_신청을_그대로_둔다()
    {
        Queue::fake();
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null]);
        $ptBooking = PtBooking::factory()->create(['center_user_id' => CenterUser::factory()->create(['center_id' => $subscription->center_id])->id]);
        $this->runEndOn('2027-01-20');
        Queue::assertPushed(CloseEndedCenter::class, 1);

        $this->actingAs($subscription->center->owner)->json('post', '/api/owner/subscription/card', [
            'auth_key' => 'auth-key-1',
            'customer_key' => $subscription->customer_key,
            'agreed_amount' => 174900,
            'agreed_billing_day' => 20,
        ])->assertStatus(200);
        Queue::pushed(CloseEndedCenter::class)->each(fn (CloseEndedCenter $job) => $job->handle());

        $this->assertSame(PtBookingStatus::PENDING, $ptBooking->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용이_끝난_센터의_트레이너는_이용할_수_있는_다른_소속_센터로_옮긴다()
    {
        $subscription = $this->createActiveSubscription('2026-12-20', ['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null]);
        $center = $subscription->center;
        $workingCenter = Center::factory()->create();
        $usableCenter = Center::factory()->create();
        $endedCenter = $this->createSubscription(['status' => SubscriptionStatus::ENDED])->center;

        $movingTrainer = $this->createTrainer('김민수', [$center->id => CenterTrainerStatus::ACTIVE, $usableCenter->id => CenterTrainerStatus::ACTIVE, $endedCenter->id => CenterTrainerStatus::ACTIVE]);
        $stayingTrainer = $this->createTrainer('장인범', [$center->id => CenterTrainerStatus::ACTIVE, $endedCenter->id => CenterTrainerStatus::ACTIVE]);
        $elsewhereTrainer = $this->createTrainer('최유진', [$workingCenter->id => CenterTrainerStatus::ACTIVE, $center->id => CenterTrainerStatus::ACTIVE, $usableCenter->id => CenterTrainerStatus::ACTIVE]);

        $this->runEndOn('2027-01-20');

        // 옮길 센터가 없으면 그대로 두어 대표가 다시 결제하면 원래 센터로 돌아온다. 이용할 수 있는 다른 센터에서 일하던 트레이너는 건드리지 않는다
        $this->assertSame(
            [$usableCenter->id, $center->id, $workingCenter->id],
            [(int) $movingTrainer->fresh()->center_id, (int) $stayingTrainer->fresh()->center_id, (int) $elsewhereTrainer->fresh()->center_id],
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지금_센터를_다시_정할_때_이용할_수_없는_센터보다_이용할_수_있는_소속_센터를_먼저_고른다()
    {
        $usableCenter = Center::factory()->create();
        $endedCenter = $this->createSubscription(['status' => SubscriptionStatus::ENDED])->center;
        $newerEndedCenter = $this->createSubscription(['status' => SubscriptionStatus::ENDED])->center;
        $trainer = $this->createTrainer('김민수', [$usableCenter->id => CenterTrainerStatus::ACTIVE, $endedCenter->id => CenterTrainerStatus::ACTIVE]);

        // 이용할 수 있는 지금 센터는 그대로 둔다
        CenterTrainer::reassignCurrentCenter($trainer);
        $this->assertSame($usableCenter->id, $trainer->fresh()->center_id);

        // 지금 센터가 비어 있으면 이용할 수 있는 센터를 고른다 (더 늦게 더한 이용할 수 없는 센터보다 먼저)
        $trainer->update(['center_id' => null]);
        CenterTrainer::reassignCurrentCenter($trainer);
        $this->assertSame($usableCenter->id, $trainer->fresh()->center_id);

        // 이용할 수 있는 소속이 없으면 이용할 수 없는 지금 센터를 그대로 두고, 지금 센터도 없으면 가장 최근에 더한 센터다
        $usableCenter->subscription()->update(['is_exempt' => 0, 'status' => SubscriptionStatus::ENDED]);
        $trainer->update(['center_id' => $endedCenter->id]);
        CenterTrainer::factory()->create(['center_id' => $newerEndedCenter->id, 'trainer_id' => $trainer->id]);
        CenterTrainer::reassignCurrentCenter($trainer);
        $this->assertSame($endedCenter->id, $trainer->fresh()->center_id);

        $trainer->update(['center_id' => null]);
        CenterTrainer::reassignCurrentCenter($trainer);
        $this->assertSame($newerEndedCenter->id, $trainer->fresh()->center_id);
    }

    // ─────────────────────────────────────────────────────────────
    // 프로티가 접수하는 해지 (이메일, 전화)
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 프로티는_결제_없이_이용하는_센터의_해지를_접수해_바로_끝낸다()
    {
        $subscription = $this->createSubscription(['is_exempt' => 1]);
        $centerUser = CenterUser::factory()->create(['center_id' => $subscription->center_id]);

        $this->assertNull(app(SubscriptionBilling::class)->cancel($subscription, isByAdmin: true));

        $subscription->refresh();
        $this->assertSame(
            [SubscriptionStatus::ENDED, SubscriptionEndReason::CANCELED, 0, false],
            [$subscription->status, $subscription->end_reason, (int) $subscription->is_exempt, $subscription->isUsable()],
        );
        $this->assertSame(
            [['스트롱핏 강남점 이용 종료 안내', 'PROT 이용이 종료되었어요. 헬스장과 관련된 정보는 삭제될 예정이에요.', "user:{$centerUser->user_id}"]],
            $this->getUsageNotices(),
        );
        // 이미 끝난 센터는 다시 접수하지 않는다
        $this->assertSame(CenterSubscription::NOTHING_TO_CANCEL_MESSAGE, app(SubscriptionBilling::class)->cancel($subscription, isByAdmin: true));
    }
}
