<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\NotificationType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Enums\PtProductType;
use App\Enums\Weekday;
use App\Models\Center;
use App\Models\CenterTossKey;
use App\Models\CenterUser;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 회원앱 PT 예약 신청 때의 토스페이먼츠 결제 (사용자 지시 11-30, 정해야할것 00-5, 07-9):
 * 결제 주문, 결제 승인, 수락 때 결제에 이용권 잇기, 반려와 회원 취소의 전액 환불, 대표 결제 내역 환불, 관리자 신청 삭제, 센터 토스페이먼츠 키 (사용자 결정 12-11).
 * 운영서버 기준으로 본다 (센터가 등록한 키로 결제). 로컬과 개발서버가 .env 키로 결제하는 것은 따로 본다 (사용자 지시 12-11).
 * 토스 API 는 Http::fake 로 바꾼다. 2026년 5월 13일(수) 10시를 지금으로 둔다. 김민수 강남점 가능시간은 수 ~ 금 08:00 ~ 12:00 이다
 */
class PtBookingPaymentsTest extends BaseTestCase
{
    use CreatesTrainers;

    private const DEV_CLIENT_URL = 'https://app.dev.prot.co.kr';

    private const PROD_CLIENT_URL = 'https://app.prot.co.kr';

    private Owner $owner;

    private Center $gangnam;

    private CenterTossKey $gangnamTossKey;

    private Trainer $kimMinsu;

    private CenterUser $leeJihoon;

    private PtProduct $singlePt;

    private PtProduct $trial;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        Http::preventStrayRequests();
        config(['app.client_url' => self::PROD_CLIENT_URL]);

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        // 강남점은 토스페이먼츠 키를 등록해 결제 상품을 신청 때 결제한다
        $this->gangnamTossKey = CenterTossKey::factory()->create(['center_id' => $this->gangnam->id, 'client_key' => 'live_gck_gangnam', 'secret_key' => 'live_gsk_gangnam']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        // 회원 이지훈(로그인한 user)은 강남점을 다닌다
        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);

        foreach ([Weekday::WED, Weekday::THU, Weekday::FRI] as $day) {
            $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, $day, '08:00', '12:00');
        }

        $this->singlePt = $this->createProduct(['name' => '1회 PT권', 'lesson_count' => 1, 'price' => 60000, 'valid_months' => 12]);
        $this->trial = $this->createProduct(['type' => PtProductType::TRIAL, 'name' => 'PT 무료 체험', 'lesson_count' => 1, 'price' => 0, 'valid_months' => 1]);
    }

    // 김민수 강남점 상품 (1회 60분)
    private function createProduct(array $attributes = []): PtProduct
    {
        return PtProduct::factory()->create([
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->kimMinsu->id,
            'lesson_minutes' => 60,
            ...$attributes,
        ]);
    }

    public function test_a_day_product_cannot_be_ordered_for_a_date_after_its_period(): void
    {
        $this->singlePt->update(['valid_days' => 1, 'valid_months' => 0]);

        $this->storeOrder()->assertForbidden()->assertJsonPath('message', '상품 이용 기간 밖의 날짜입니다.');
        $this->assertSame(0, PtBookingOrder::query()->count());

        $this->singlePt->update(['valid_days' => 2]);
        $this->storeOrder()->assertOk();
    }

    private function storeOrder(array $data = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user)->json('post', '/api/pt-bookings/orders', [
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'date' => '2026-05-14',
            'start_time' => '08:00',
            'purposes' => ['DIET'],
            'description' => '무릎이 조금 아파요',
            'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
            ...$data,
        ]);
    }

    private function confirm(string $orderId, int $amount, ?User $user = null)
    {
        return $this->actingAs($user ?? $this->user)->json('post', '/api/pt-bookings/orders/confirm', [
            'payment_key' => "tgen_{$orderId}",
            'order_id' => $orderId,
            'amount' => $amount,
        ]);
    }

    // 토스 결제 승인이 성공하는 가짜 응답. 할부는 3개월이다
    private function fakeTossConfirmed(): void
    {
        Http::fake(['api.tosspayments.com/v1/payments/confirm' => fn (HttpRequest $request) => Http::response([
            'paymentKey' => $request['paymentKey'],
            'orderId' => $request['orderId'],
            'totalAmount' => $request['amount'],
            'status' => 'DONE',
            'method' => '카드',
            'approvedAt' => '2026-05-13T10:00:05+09:00',
            'card' => ['installmentPlanMonths' => 3],
        ])]);
    }

    // 결제 주문과 결제 승인으로 만든 이지훈의 1회 PT권 대기 신청
    private function createPaidBooking(): PtBooking
    {
        $orderId = $this->storeOrder()->assertStatus(200)->json('data.order_id');
        $this->fakeTossConfirmed();

        return PtBooking::query()->findOrFail($this->confirm($orderId, 60000)->assertStatus(200)->json('data.id'));
    }

    // 승인, 조회, 취소를 주소로 나눠 답하는 가짜 토스. 가짜 응답은 쌓이면 먼저 넣은 것이 쓰여서 한 번만 넣고 각 처리 안에서 바꾼다
    private function fakeToss(callable $confirm, callable $find, callable $cancel): void
    {
        Http::fake(function (HttpRequest $request) use ($confirm, $find, $cancel) {
            if (str_ends_with($request->url(), '/payments/confirm')) {
                return $confirm($request);
            }

            return str_ends_with($request->url(), '/cancel') ? $cancel($request) : $find($request);
        });
    }

    // 토스 결제 객체 응답
    private function tossPaymentResponse(string $paymentKey, string $status, string $method = '카드')
    {
        return Http::response(['paymentKey' => $paymentKey, 'status' => $status, 'method' => $method, 'approvedAt' => '2026-05-13T10:00:05+09:00']);
    }

    private function throwConnectionError()
    {
        throw new ConnectionException('timed out');
    }

    // 토스 요청이 이 시크릿 키의 Basic 인증인지 (시크릿 키를 사용자 이름으로, 비밀번호는 비운다)
    private function isAuthorizedWith(HttpRequest $request, string $secretKey): bool
    {
        return $request->hasHeader('Authorization', 'Basic ' . base64_encode("{$secretKey}:"));
    }

    // 대표가 대표 웹 설정에서 지금 센터(강남점)의 토스페이먼츠 키를 등록한다
    private function registerTossKey(string $clientKey, string $secretKey)
    {
        return $this->actingAs($this->owner)->json('patch', '/api/owner/center/toss-key', ['client_key' => $clientKey, 'secret_key' => $secretKey]);
    }

    // 토스 결제 취소가 성공하는 가짜 응답
    private function fakeTossCanceled(): void
    {
        Http::fake(['api.tosspayments.com/v1/payments/*/cancel' => Http::response(['status' => 'CANCELED'])]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_결제_상품을_결제_없이_예약_신청할_수_없다()
    {
        $this->actingAs($this->user)->json('post', '/api/pt-bookings', [
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'date' => '2026-05-14',
            'start_time' => '08:00',
            'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
        ])->assertStatus(403)->assertJsonPath('message', PtBooking::PAYMENT_REQUIRED_MESSAGE);

        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_결제_상품의_결제_주문을_만들고_금액은_서버가_상품_가격으로_정한다()
    {
        $data = $this->storeOrder()->assertStatus(200)->json('data');

        $this->assertMatchesRegularExpression('/^PT[0-9A-Z]{26}$/', $data['order_id']);
        // 결제창은 센터 키의 클라이언트 키로 띄운다. 시크릿 키는 내려주지 않는다
        $this->assertEquals(['1회 PT권', 60000, $this->gangnamTossKey->client_key], [$data['order_name'], $data['amount'], $data['client_key']]);
        $this->assertArrayNotHasKey('secret_key', $data);

        $order = PtBookingOrder::query()->sole();
        $this->assertEquals(
            [$this->gangnam->id, $this->gangnamTossKey->id, $this->leeJihoon->id, $this->kimMinsu->id, $this->singlePt->id, 60000, '2026-05-14', '08:00', ['DIET'], '무릎이 조금 아파요', null, null],
            [$order->center_id, $order->center_toss_key_id, $order->center_user_id, $order->trainer_id, $order->pt_product_id, $order->amount, Carbon::parse($order->date)->toDateString(), $order->start_time, $order->purposes, $order->description, $order->pt_booking_id, $order->confirmed_at]
        );
        // 결제 주문은 신청을 만들지 않는다
        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_무료_체험이나_신청할_수_없는_시간으로_결제_주문을_만들_수_없다()
    {
        $this->storeOrder(['pt_product_id' => $this->trial->id])->assertStatus(403)->assertJsonPath('message', '결제하지 않고 신청하는 상품입니다.');
        $this->storeOrder(['start_time' => '13:00'])->assertStatus(403)->assertJsonPath('message', PtBooking::NOT_FREE_TIME_MESSAGE);
        $this->storeOrder(['pt_product_id' => $this->createProduct(['is_visible' => 0])->id])->assertStatus(403)->assertJsonPath('message', PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE);
        // 주문은 상품만 받는다 (이용권 신청은 결제가 없다)
        $this->storeOrder(['pt_ticket_id' => 1])->assertStatus(422);

        $this->assertEquals(0, PtBookingOrder::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_결제를_승인하면_대기_신청과_토스_결제_기록이_생긴다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        $this->fakeTossConfirmed();

        $data = $this->confirm($orderId, 60000)->assertStatus(200)->json('data');

        // 토스에는 센터 시크릿 키 Basic 인증으로 서버 주문 금액을 보낸다
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.tosspayments.com/v1/payments/confirm'
            && $this->isAuthorizedWith($request, 'live_gsk_gangnam')
            && $request['orderId'] === $orderId
            && $request['amount'] === 60000);

        $ptBooking = PtBooking::query()->sole();
        $this->assertEquals(
            [$data['id'], PtBookingStatus::PENDING, $this->singlePt->id, null, '1회 PT권', '2026-05-14 08:00:00', ['DIET'], '무릎이 조금 아파요'],
            [$ptBooking->id, $ptBooking->status, $ptBooking->pt_product_id, $ptBooking->pt_ticket_id, $ptBooking->product_name, $ptBooking->scheduled_started_at, $ptBooking->purposes, $ptBooking->description]
        );

        $payment = Payment::query()->sole();
        $this->assertEquals(
            [$this->gangnam->id, $this->leeJihoon->id, $this->kimMinsu->id, $ptBooking->id, null, '1회 PT권', 60000, PaymentMethod::CARD, 3, PaymentStatus::PAID, "tgen_{$orderId}", $orderId, '2026-05-13 10:00:05'],
            [$payment->center_id, $payment->center_user_id, $payment->trainer_id, $payment->pt_booking_id, $payment->pt_ticket_id, $payment->product_name, $payment->amount, $payment->method, $payment->installment_months, $payment->status, $payment->toss_payment_key, $payment->toss_order_id, $payment->paid_at]
        );

        $this->assertDatabaseHas('pt_booking_orders', ['order_id' => $orderId, 'pt_booking_id' => $ptBooking->id, 'confirmed_at' => '2026-05-13 10:00:00']);
        $this->assertEquals(1, Notification::query()->where('type', NotificationType::PT_BOOKING_REQUESTED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_주문_금액과_다른_금액이나_남의_주문으로_결제를_승인할_수_없다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        $this->fakeTossConfirmed();

        $this->confirm($orderId, 100)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::AMOUNT_MISMATCH_MESSAGE);
        $this->confirm($orderId, 60000, $this->other)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::NOT_FOUND_MESSAGE);
        $this->confirm('PT_NOT_EXISTS', 60000)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::NOT_FOUND_MESSAGE);
        // 주문번호는 글자로만 받는다 (숫자 0 이 다른 주문과 같다고 비교되지 않게)
        $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders/confirm', ['payment_key' => 'tgen', 'order_id' => 0, 'amount' => 60000])->assertStatus(422);

        Http::assertNothingSent();
        $this->assertEquals([0, 0], [PtBooking::query()->count(), Payment::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인한_주문을_다른_결제_키로_다시_승인할_수_없다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        $this->fakeTossConfirmed();

        $this->confirm($orderId, 60000)->assertStatus(200);
        $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders/confirm', ['payment_key' => 'tgen_other', 'order_id' => $orderId, 'amount' => 60000])
            ->assertStatus(403)
            ->assertJsonPath('message', PtBookingOrder::ALREADY_CONFIRMED_MESSAGE);

        Http::assertSentCount(1);
        $this->assertEquals([1, 1], [PtBooking::query()->count(), Payment::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스_승인이_실패하면_신청과_결제가_남지_않는다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        Http::fake(['api.tosspayments.com/*' => Http::response(['code' => 'REJECT_CARD_COMPANY', 'message' => '결제 승인이 거절되었습니다.'], 403)]);

        $this->confirm($orderId, 60000)->assertStatus(403)->assertJsonPath('message', '결제 승인이 거절되었습니다.');

        $this->assertEquals([0, 0, 0], [PtBooking::query()->count(), Payment::query()->count(), Notification::query()->count()]);
        $this->assertNull(PtBookingOrder::query()->sole()->confirmed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 주문_뒤_가격이_바뀌거나_시간이_마감되면_결제를_승인하지_않는다()
    {
        $this->fakeTossConfirmed();

        $priceChangedOrderId = $this->storeOrder()->json('data.order_id');
        $this->singlePt->update(['price' => 70000]);
        $this->confirm($priceChangedOrderId, 60000)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::PRICE_CHANGED_MESSAGE);
        $this->singlePt->update(['price' => 60000]);

        // 주문한 사이 다른 회원이 같은 시각을 신청했다
        $closedOrderId = $this->storeOrder()->json('data.order_id');
        PtBooking::factory()->startingAt(Carbon::parse('2026-05-14 08:00:00'))->create([
            'center_user_id' => CenterUser::factory()->create(['center_id' => $this->gangnam->id])->id,
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
        ]);
        $this->confirm($closedOrderId, 60000)->assertStatus(403)->assertJsonPath('message', PtBooking::NOT_FREE_TIME_MESSAGE);

        // 승인하지 않아 돈이 빠져나가지 않는다
        Http::assertNothingSent();
        $this->assertEquals(0, Payment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_결제한_신청을_수락하면_결제에_이용권이_이어진다()
    {
        $ptBooking = $this->createPaidBooking();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);

        $ptTicket = PtTicket::query()->sole();
        $this->assertEquals([$ptTicket->id, PaymentStatus::PAID], [Payment::query()->sole()->pt_ticket_id, Payment::query()->sole()->status]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너가_결제한_신청을_반려하면_토스_결제를_전액_취소하고_환불로_남긴다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->fakeTossCanceled();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject")->assertStatus(200);

        $payment = Payment::query()->sole();
        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/{$payment->toss_payment_key}/cancel"
            && $request['cancelReason'] === Payment::BOOKING_REJECTED_REFUND_REASON
            && $request['cancelAmount'] === 60000);
        $this->assertEquals([PaymentStatus::REFUNDED, 60000, '2026-05-13 10:00:00'], [$payment->status, $payment->refund_amount, $payment->refunded_at]);
        $this->assertEquals(PtBookingStatus::REJECTED, $ptBooking->refresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스_취소가_실패하면_반려되지_않는다()
    {
        $ptBooking = $this->createPaidBooking();
        Http::fake(['api.tosspayments.com/v1/payments/*/cancel' => Http::response(['code' => 'NOT_CANCELABLE_PAYMENT', 'message' => '취소 할 수 없는 결제 입니다.'], 403)]);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject")
            ->assertStatus(403)
            ->assertJsonPath('message', '취소 할 수 없는 결제 입니다.');

        $this->assertEquals(PtBookingStatus::PENDING, $ptBooking->refresh()->status);
        $this->assertEquals(PaymentStatus::PAID, Payment::query()->sole()->status);
        $this->assertEquals(0, Notification::query()->where('type', NotificationType::PT_BOOKING_REJECTED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인_마감_환불이_실패하면_대기로_남고_다음_실행에서_한_번만_환불한다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->travelTo(Carbon::parse($ptBooking->scheduled_started_at)->addMinutes(10));
        Http::fake(['api.tosspayments.com/v1/payments/*/cancel' => Http::sequence()
            ->push(['code' => 'NOT_CANCELABLE_PAYMENT', 'message' => '취소 할 수 없는 결제 입니다.'], 403)
            ->push(['status' => 'CANCELED'])]);

        $this->artisan('pt-bookings:close-unapproved')->assertSuccessful();
        $this->assertEquals(PtBookingStatus::PENDING, $ptBooking->refresh()->status);
        $this->assertEquals(PaymentStatus::PAID, Payment::query()->sole()->status);
        $this->assertEquals(0, Notification::query()->where('type', NotificationType::PT_BOOKING_REJECTED)->count());

        $this->artisan('pt-bookings:close-unapproved')->assertSuccessful();
        $this->artisan('pt-bookings:close-unapproved')->assertSuccessful();
        $this->assertEquals(PtBookingStatus::REJECTED, $ptBooking->refresh()->status);
        $this->assertEquals(PaymentStatus::REFUNDED, Payment::query()->sole()->status);
        Http::assertSent(fn (HttpRequest $request) => ($request['cancelReason'] ?? null) === Payment::BOOKING_EXPIRED_REFUND_REASON);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_결제한_대기_신청을_취소하면_전액_환불된다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->fakeTossCanceled();

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel') && $request['cancelReason'] === Payment::BOOKING_CANCELED_REFUND_REASON);
        $this->assertEquals([PaymentStatus::REFUNDED, 60000], [Payment::query()->sole()->status, Payment::query()->sole()->refund_amount]);
        $this->assertEquals(PtBookingStatus::CANCELED, $ptBooking->refresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_결제한_신청을_수락_뒤에_취소하면_환불하지_않는다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);
        $this->fakeTossCanceled();

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")->assertStatus(200);

        // 이용권이 생겨 제때 취소한 횟수는 이용권에 돌아오고, 환불은 대표가 결제 내역에서 한다
        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel'));
        $this->assertEquals(PaymentStatus::PAID, Payment::query()->sole()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_수락하지_않은_신청의_결제를_환불할_수_없다()
    {
        $this->createPaidBooking();
        $payment = Payment::query()->sole();

        $this->actingAs($this->owner)->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => 60000])
            ->assertStatus(403)
            ->assertJsonPath('message', '아직 수락하지 않은 예약 신청의 결제입니다. 트레이너가 반려하거나 회원이 신청을 취소하면 전액 환불됩니다.');

        $this->assertEquals(PaymentStatus::PAID, $payment->refresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_토스_결제를_환불하면_토스_결제를_그_금액으로_취소한다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);
        $payment = Payment::query()->sole();
        $this->fakeTossCanceled();

        $this->actingAs($this->owner)->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => 30000])->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/{$payment->toss_payment_key}/cancel"
            && $request['cancelReason'] === Payment::OWNER_REFUND_REASON
            && $request['cancelAmount'] === 30000);
        $this->assertEquals([PaymentStatus::REFUNDED, 30000], [$payment->refresh()->status, $payment->refund_amount]);
        $this->assertNotNull(PtTicket::query()->sole()->refunded_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 환불로_취소된_예정_수업은_회원과_트레이너에게_알린다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);
        $payment = Payment::query()->sole();
        $this->fakeTossCanceled();

        $this->actingAs($this->owner)->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => 30000])->assertStatus(200);

        $this->assertSame(2, Notification::query()->where('type', 'LESSON_CANCELED')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스_취소가_실패하면_대표_환불이_남지_않는다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);
        $payment = Payment::query()->sole();
        Http::fake(['api.tosspayments.com/v1/payments/*/cancel' => Http::response(['code' => 'EXCEED_CANCEL_AMOUNT', 'message' => '취소 할 금액이 취소 가능한 금액보다 큽니다.'], 400)]);

        $this->actingAs($this->owner)->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => 60000])
            ->assertStatus(403)
            ->assertJsonPath('message', '취소 할 금액이 취소 가능한 금액보다 큽니다.');

        $this->assertEquals(PaymentStatus::PAID, $payment->refresh()->status);
        $this->assertNull(PtTicket::query()->sole()->refunded_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_결제하고_환불하지_않은_신청을_지울_수_없다()
    {
        $ptBooking = $this->createPaidBooking();

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/pt-bookings', ['ids' => [$ptBooking->id]])
            ->assertStatus(403)
            ->assertJsonPath('message', '결제한 신청은 지울 수 없습니다. 반려나 취소로 환불된 뒤에 지워주세요.');

        $this->assertDatabaseHas('pt_bookings', ['id' => $ptBooking->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_반려로_환불된_결제_신청을_지울_수_있다()
    {
        // 결제 주문이 신청을 가리켜도 지운다 (주문의 신청 칸만 비운다)
        $ptBooking = $this->createPaidBooking();
        $this->fakeTossCanceled();
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject")->assertStatus(200);

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/pt-bookings', ['ids' => [$ptBooking->id]])->assertStatus(200);

        $this->assertDatabaseMissing('pt_bookings', ['id' => $ptBooking->id]);
        $this->assertNull(PtBookingOrder::query()->sole()->pt_booking_id);
        // payments.pt_booking_id 는 있던 표에 더한 외래 키라 SQLite 테스트 DB 에는 걸리지 않는다 (MySQL 은 nullOnDelete 로 비운다)
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 주문에_상품의_일수_기간을_남긴다()
    {
        foreach ([30 => '08:00', 0 => '09:00'] as $validDays => $startTime) {
            $product = $this->createProduct(['name' => "일수 {$validDays}", 'price' => 60000, 'valid_months' => 0, 'valid_days' => $validDays]);
            $this->storeOrder(['pt_product_id' => $product->id, 'start_time' => $startTime])->assertStatus(200);
            $this->assertEquals($validDays, PtBookingOrder::query()->where('pt_product_id', $product->id)->sole()->valid_days);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제한_신청은_수락할_때_결제한_때의_상품_값으로_이용권을_만든다()
    {
        $ptBooking = $this->createPaidBooking();
        // 결제한 뒤 수락 전에 트레이너가 상품을 PT 10회로 고쳤다
        $this->singlePt->update(['name' => 'PT 10회', 'lesson_count' => 10, 'lesson_minutes' => 50, 'price' => 500000, 'valid_months' => 3]);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);

        $ptTicket = PtTicket::query()->sole();
        $this->assertEquals(
            ['1회 PT권', PtProductType::NORMAL, 1, 60, 60000, '2026-05-13', '2027-05-12'],
            [$ptTicket->name, $ptTicket->type, $ptTicket->lesson_count, $ptTicket->lesson_minutes, $ptTicket->price, $ptTicket->started_on, $ptTicket->expired_on]
        );
        $this->assertEquals($ptTicket->id, Payment::query()->sole()->pt_ticket_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_주문의_승인을_다시_부르면_만든_신청을_돌려준다()
    {
        // 첫 승인 응답을 받지 못한 화면이 같은 값으로 다시 부른다
        $orderId = $this->storeOrder()->json('data.order_id');
        $this->fakeTossConfirmed();
        $ptBookingId = $this->confirm($orderId, 60000)->assertStatus(200)->json('data.id');

        $this->confirm($orderId, 60000)->assertStatus(200)->assertJsonPath('data.id', $ptBookingId);

        Http::assertSentCount(1);
        $this->assertEquals([1, 1], [PtBooking::query()->count(), Payment::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인_요청이_연결_오류면_결제를_조회해_승인된_결제로_신청을_만든다()
    {
        // 토스는 승인했지만 응답을 받지 못했다
        $orderId = $this->storeOrder()->json('data.order_id');
        $this->fakeToss(
            fn () => $this->throwConnectionError(),
            fn (HttpRequest $request) => $this->tossPaymentResponse("tgen_{$orderId}", 'DONE'),
            fn () => Http::response(['status' => 'CANCELED']),
        );

        $data = $this->confirm($orderId, 60000)->assertStatus(200)->json('data');

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'GET' && $request->url() === "https://api.tosspayments.com/v1/payments/tgen_{$orderId}");
        Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel'));
        $this->assertEquals([$data['id'], PaymentStatus::PAID], [Payment::query()->sole()->pt_booking_id, Payment::query()->sole()->status]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인_요청이_연결_오류이고_조회에서_승인되지_않았으면_주문을_끝낸다()
    {
        foreach (['READY', 'ABORTED'] as $status) {
            $orderId = $this->storeOrder()->json('data.order_id');
            $this->fakeToss(
                fn () => $this->throwConnectionError(),
                fn (HttpRequest $request) => $this->tossPaymentResponse(str_replace('https://api.tosspayments.com/v1/payments/', '', $request->url()), $status),
                fn () => Http::response(['status' => 'CANCELED']),
            );

            $this->confirm($orderId, 60000)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::NOT_APPROVED_MESSAGE);

            // 돈이 오가지 않아 취소하지 않는다. 끝낸 주문은 다시 승인하지 않는다
            Http::assertNotSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel'));
            $this->assertNotNull(PtBookingOrder::query()->where('order_id', $orderId)->sole()->closed_at);
            $this->confirm($orderId, 60000)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::CLOSED_MESSAGE);
        }

        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인_요청과_조회가_연결_오류면_결제를_취소하고_주문을_끝낸다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        $this->fakeToss(
            fn () => $this->throwConnectionError(),
            fn () => $this->throwConnectionError(),
            fn () => Http::response(['status' => 'CANCELED']),
        );

        $this->confirm($orderId, 60000)->assertStatus(403)->assertJsonPath('message', '결제사 응답을 받지 못해 결제를 취소했습니다. 다시 예약해주세요.');

        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/tgen_{$orderId}/cancel");
        $this->assertNotNull(PtBookingOrder::query()->sole()->closed_at);
        $this->assertEquals(0, PtBooking::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결과를_끝내_알_수_없는_결제는_주문에_결제_키가_남고_명령이_나중에_취소한다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        $isTossDown = true;
        $this->fakeToss(
            fn () => $this->throwConnectionError(),
            function () use (&$isTossDown, $orderId) {
                return $isTossDown ? $this->throwConnectionError() : $this->tossPaymentResponse("tgen_{$orderId}", 'DONE');
            },
            function () use (&$isTossDown) {
                return $isTossDown ? $this->throwConnectionError() : Http::response(['status' => 'CANCELED']);
            },
        );

        $this->confirm($orderId, 60000)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::UNKNOWN_RESULT_MESSAGE);

        // 승인 요청 전에 남긴 결제 키로 어느 결제인지 찾을 수 있다
        $order = PtBookingOrder::query()->sole();
        $this->assertEquals(["tgen_{$orderId}", null, null], [$order->toss_payment_key, $order->confirmed_at, $order->closed_at]);

        // 막 고친 주문은 승인 중일 수 있어 보지 않는다
        $isTossDown = false;
        $this->artisan('payments:close-unconfirmed-orders')->assertSuccessful();
        $this->assertNull($order->refresh()->closed_at);

        // 10분 뒤 토스에 물어 승인된 결제를 취소한다
        $this->travel(PtBookingOrder::UNCONFIRMED_GRACE_MINUTES)->minutes();
        $this->artisan('payments:close-unconfirmed-orders')->assertSuccessful();

        // 주문을 결제한 센터 키로 묻고 취소한다
        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/tgen_{$orderId}/cancel"
            && $request['cancelReason'] === Payment::BOOKING_NOT_SAVED_REFUND_REASON
            && $this->isAuthorizedWith($request, 'live_gsk_gangnam'));
        $this->assertNotNull($order->refresh()->closed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결과를_모르는_결제_끝내기_명령은_토스_상태대로_주문을_끝낸다()
    {
        $statuses = [];
        $this->fakeToss(
            fn (HttpRequest $request) => $this->tossPaymentResponse($request['paymentKey'], 'DONE'),
            function (HttpRequest $request) use (&$statuses) {
                $paymentKey = str_replace('https://api.tosspayments.com/v1/payments/', '', $request->url());

                return $this->tossPaymentResponse($paymentKey, $statuses[$paymentKey]);
            },
            fn () => Http::response(['status' => 'CANCELED']),
        );

        // 승인한 주문은 보지 않는다
        $confirmedOrderId = $this->storeOrder()->json('data.order_id');
        $this->confirm($confirmedOrderId, 60000)->assertStatus(200);

        // 결과를 모르는 주문: 승인 전(READY), 그만둔 결제(ABORTED), 가상계좌 입금 대기(승인된 결제라 취소한다)
        $createUnknownOrder = function (string $status, string $startTime) use (&$statuses) {
            $order = PtBookingOrder::query()->where('order_id', $this->storeOrder(['start_time' => $startTime])->json('data.order_id'))->sole();
            $order->update(['toss_payment_key' => "tgen_{$order->order_id}"]);
            $statuses["tgen_{$order->order_id}"] = $status;

            return $order;
        };
        $readyOrder = $createUnknownOrder('READY', '09:00');
        $abortedOrder = $createUnknownOrder('ABORTED', '10:00');
        $waitingOrder = $createUnknownOrder('WAITING_FOR_DEPOSIT', '11:00');

        $this->travel(PtBookingOrder::UNCONFIRMED_GRACE_MINUTES)->minutes();
        $this->artisan('payments:close-unconfirmed-orders')->assertSuccessful();

        $this->assertNull($readyOrder->refresh()->closed_at);
        $this->assertNotNull($abortedOrder->refresh()->closed_at);
        $this->assertNotNull($waitingOrder->refresh()->closed_at);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/{$waitingOrder->toss_payment_key}/cancel");
        Http::assertNotSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/{$abortedOrder->toss_payment_key}/cancel");
        $this->assertNull(PtBookingOrder::query()->where('order_id', $confirmedOrderId)->sole()->closed_at);

        // 승인 전 결제는 한 시간이 지나면 끝낸다 (토스가 만료한다)
        $this->travel(PtBookingOrder::WAITING_EXPIRE_MINUTES)->minutes();
        $this->artisan('payments:close-unconfirmed-orders')->assertSuccessful();
        $this->assertNotNull($readyOrder->refresh()->closed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 간편결제는_간편결제로_남기고_할부는_카드_결제만_남긴다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        Http::fake(['api.tosspayments.com/v1/payments/confirm' => fn (HttpRequest $request) => Http::response([
            'paymentKey' => $request['paymentKey'],
            'status' => 'DONE',
            'method' => '간편결제',
            'approvedAt' => '2026-05-13T10:00:05+09:00',
            'easyPay' => ['provider' => '토스페이'],
            'card' => ['installmentPlanMonths' => 3],
        ])]);

        $this->confirm($orderId, 60000)->assertStatus(200);

        $this->assertEquals([PaymentMethod::EASY_PAY, 0], [Payment::query()->sole()->method, Payment::query()->sole()->installment_months]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인을_기다리는_사이_시간이_마감되면_토스_결제를_취소한다()
    {
        // 승인을 기다리는 사이 다른 회원이 같은 시각을 신청했다
        $orderId = $this->storeOrder()->json('data.order_id');
        Http::fake([
            'api.tosspayments.com/v1/payments/confirm' => function (HttpRequest $request) {
                PtBooking::factory()->startingAt(Carbon::parse('2026-05-14 08:00:00'))->create([
                    'center_user_id' => CenterUser::factory()->create(['center_id' => $this->gangnam->id])->id,
                    'trainer_id' => $this->kimMinsu->id,
                    'pt_product_id' => $this->singlePt->id,
                ]);

                return Http::response(['paymentKey' => $request['paymentKey'], 'orderId' => $request['orderId'], 'status' => 'DONE', 'method' => '카드', 'approvedAt' => '2026-05-13T10:00:05+09:00']);
            },
            'api.tosspayments.com/v1/payments/*/cancel' => Http::response(['status' => 'CANCELED']),
        ]);

        $this->confirm($orderId, 60000)->assertStatus(403)->assertJsonPath('message', PtBooking::NOT_FREE_TIME_MESSAGE . ' 결제는 취소했습니다.');
        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/tgen_{$orderId}/cancel");
        $this->assertEquals([1, 0], [PtBooking::query()->count(), Payment::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 승인_뒤_저장에_실패하면_토스_결제를_취소한다()
    {
        $failingOrderId = $this->storeOrder()->json('data.order_id');
        $this->fakeTossConfirmed();
        $this->fakeTossCanceled();
        Payment::creating(fn () => throw new \RuntimeException('저장 실패'));

        $this->confirm($failingOrderId, 60000)->assertStatus(403)->assertJsonPath('message', '결제를 저장하지 못해 결제를 취소했습니다. 다시 예약해주세요.');
        Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/tgen_{$failingOrderId}/cancel");
        // 신청과 주문 승인 표시도 롤백되고 결제 키는 주문에 남는다
        $this->assertEquals([0, 0], [PtBooking::query()->count(), Payment::query()->count()]);
        $this->assertEquals("tgen_{$failingOrderId}", PtBookingOrder::query()->sole()->toss_payment_key);
        $this->assertNull(PtBookingOrder::query()->where('order_id', $failingOrderId)->sole()->confirmed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 완료되지_않았거나_받지_않는_수단의_결제는_취소하고_신청을_만들지_않는다()
    {
        // 가짜 응답은 쌓이면 먼저 넣은 것이 쓰여서 한 번만 넣고 경우마다 응답 값을 바꾼다
        $case = null;
        Http::fake([
            'api.tosspayments.com/v1/payments/confirm' => function (HttpRequest $request) use (&$case) {
                return Http::response(['paymentKey' => $request['paymentKey'], 'orderId' => $request['orderId'], 'status' => $case['status'], 'method' => $case['method'], 'approvedAt' => '2026-05-13T10:00:05+09:00']);
            },
            'api.tosspayments.com/v1/payments/*/cancel' => Http::response(['status' => 'CANCELED']),
        ]);

        foreach ([
            ['status' => 'WAITING_FOR_DEPOSIT', 'method' => '가상계좌', 'message' => '결제가 끝나지 않아 결제를 취소했습니다. 카드나 계좌이체, 간편결제로 다시 결제해주세요.'],
            ['status' => 'DONE', 'method' => '휴대폰', 'message' => '카드나 계좌이체, 간편결제로만 결제할 수 있어 결제를 취소했습니다. 다시 결제해주세요.'],
        ] as $case) {
            $orderId = $this->storeOrder()->json('data.order_id');

            $this->confirm($orderId, 60000)->assertStatus(403)->assertJsonPath('message', $case['message']);
            Http::assertSent(fn (HttpRequest $request) => $request->url() === "https://api.tosspayments.com/v1/payments/tgen_{$orderId}/cancel");
        }

        $this->assertEquals([0, 0], [PtBooking::query()->count(), Payment::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 계좌이체_결제는_계좌이체로_남긴다()
    {
        $orderId = $this->storeOrder()->json('data.order_id');
        Http::fake(['api.tosspayments.com/v1/payments/confirm' => fn (HttpRequest $request) => Http::response(['paymentKey' => $request['paymentKey'], 'orderId' => $request['orderId'], 'status' => 'DONE', 'method' => '계좌이체', 'approvedAt' => '2026-05-13T10:00:05+09:00'])]);

        $this->confirm($orderId, 60000)->assertStatus(200);

        $this->assertEquals([PaymentMethod::TRANSFER, 0], [Payment::query()->sole()->method, Payment::query()->sole()->installment_months]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_결제_내역은_수락하지_않은_신청의_결제를_환불할_수_없다고_내려준다()
    {
        $ptBooking = $this->createPaidBooking();
        $getRefundable = fn () => $this->actingAs($this->owner)->json('get', '/api/owner/payments')->assertStatus(200)->json('data.0.is_refundable');

        $this->assertEquals(0, $getRefundable());

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);
        $this->assertEquals(1, $getRefundable());

        $this->fakeTossCanceled();
        $this->actingAs($this->owner)->json('patch', '/api/owner/payments/' . Payment::query()->sole()->id . '/refund', ['refund_amount' => 60000])->assertStatus(200);
        $this->assertEquals(0, $getRefundable());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운영서버에서_토스페이먼츠_키가_없는_센터는_결제_상품도_결제_없이_신청한다()
    {
        $getOptions = fn () => $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}/booking-options")->assertStatus(200)->json('data');

        // 키를 등록한 센터는 결제 상품에 결제창을 띄운다. 무료 체험은 결제하지 않는다
        $this->assertEquals([1, 0], [$getOptions()['products'][0]['requires_payment'], $getOptions()['trial_products'][0]['requires_payment']]);

        $this->actingAs($this->owner)->json('delete', '/api/owner/center/toss-key')->assertStatus(200);
        $this->assertEquals([0, 0], [$getOptions()['products'][0]['requires_payment'], $getOptions()['trial_products'][0]['requires_payment']]);

        // 결제 주문은 받지 않고 예약 신청으로 결제 없이 대기 신청이 생긴다. 값은 센터에서 받는다
        $this->storeOrder()->assertStatus(403)->assertJsonPath('message', '결제하지 않고 신청하는 상품입니다.');
        $this->actingAs($this->user)->json('post', '/api/pt-bookings', [
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'date' => '2026-05-14',
            'start_time' => '08:00',
            'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
        ])->assertStatus(200);

        $ptBooking = PtBooking::query()->sole();
        $this->assertEquals([PtBookingStatus::PENDING, $this->singlePt->id, '1회 PT권'], [$ptBooking->status, $ptBooking->pt_product_id, $ptBooking->product_name]);
        $this->assertEquals([0, 0], [PtBookingOrder::query()->count(), Payment::query()->count()]);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제하는_사이_대표가_키를_해제해도_주문의_키로_승인한다()
    {
        // 결제창은 주문의 클라이언트 키로 떴다
        $orderId = $this->storeOrder()->assertStatus(200)->json('data.order_id');
        $this->actingAs($this->owner)->json('delete', '/api/owner/center/toss-key')->assertStatus(200);
        $this->fakeTossConfirmed();

        $this->confirm($orderId, 60000)->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/payments/confirm') && $this->isAuthorizedWith($request, 'live_gsk_gangnam'));
        $this->assertEquals([1, 1], [PtBooking::query()->count(), Payment::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_다른_상점의_키로_바꿔도_전에_받은_결제는_결제한_키로_환불한다()
    {
        $ptBooking = $this->createPaidBooking();
        $this->registerTossKey('live_gck_newshop', 'live_gsk_newshop')->assertStatus(200);
        $this->fakeTossCanceled();

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject")->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel') && $this->isAuthorizedWith($request, 'live_gsk_gangnam'));
        $this->assertEquals(PaymentStatus::REFUNDED, Payment::query()->sole()->status);

        // 새 결제 주문은 바꾼 키로 결제창을 띄운다
        $this->assertEquals('live_gck_newshop', $this->storeOrder(['start_time' => '09:00'])->assertStatus(200)->json('data.client_key'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_상점의_시크릿_키를_다시_등록하면_전에_받은_결제도_새_시크릿_키로_환불한다()
    {
        // 토스는 시크릿 키를 재발급하면 7일 뒤 예전 시크릿 키를 만료한다
        $ptBooking = $this->createPaidBooking();
        $this->registerTossKey($this->gangnamTossKey->client_key, 'live_gsk_reissued')->assertStatus(200);
        $this->fakeTossCanceled();

        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel') && $this->isAuthorizedWith($request, 'live_gsk_reissued'));
        $this->assertEquals(PaymentStatus::REFUNDED, Payment::query()->sole()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터_키_기능_전에_만든_주문의_결제는_env_시크릿_키로_환불한다()
    {
        // 운영서버에서 센터 키 기능(12-11) 전에 만든 주문은 키가 없고 .env 의 TOSS_SECRET_KEY 로 결제했다
        $ptBooking = $this->createPaidBooking();
        PtBookingOrder::query()->update(['center_toss_key_id' => null]);
        config(['services.toss.secret_key' => 'test_gsk_legacy']);
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);
        $this->fakeTossCanceled();

        $this->actingAs($this->owner)->json('patch', '/api/owner/payments/' . Payment::query()->sole()->id . '/refund', ['refund_amount' => 60000])->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel') && $this->isAuthorizedWith($request, 'test_gsk_legacy'));
        $this->assertEquals(PaymentStatus::REFUNDED, Payment::query()->sole()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로컬과_개발서버는_센터_키와_상관없이_env_키로_결제한다()
    {
        // 대표가 등록한 키(라이브 키)로 결제하면 실제로 결제되어, 로컬과 개발서버는 .env 의 토스 문서 테스트 키로 결제한다 (사용자 지시 12-11)
        config(['app.client_url' => self::DEV_CLIENT_URL, 'services.toss.secret_key' => 'test_gsk_env']);

        // 주문에 센터 키를 남기지 않고 클라이언트 키도 내려주지 않는다. 회원앱은 .env 의 NEXT_PUBLIC_TOSS_CLIENT_KEY 로 결제창을 띄운다
        $orderData = $this->storeOrder()->assertStatus(200)->json('data');
        $this->assertNull($orderData['client_key']);
        $this->assertNull(PtBookingOrder::query()->sole()->center_toss_key_id);

        // 승인과 회원 취소의 환불은 .env 의 시크릿 키로 한다. 가짜 응답을 다시 넣으면 보낸 요청 기록이 비어서 단계마다 본다
        $this->fakeTossConfirmed();
        $ptBookingId = $this->confirm($orderData['order_id'], 60000)->assertStatus(200)->json('data.id');
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/payments/confirm') && $this->isAuthorizedWith($request, 'test_gsk_env'));

        $this->fakeTossCanceled();
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBookingId}/cancel")->assertStatus(200);
        Http::assertSentCount(1);
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel') && $this->isAuthorizedWith($request, 'test_gsk_env'));
        $this->assertEquals(PaymentStatus::REFUNDED, Payment::query()->sole()->status);

        // 키를 등록하지 않은 센터도 결제 상품은 결제한다
        $this->actingAs($this->owner)->json('delete', '/api/owner/center/toss-key')->assertStatus(200);
        $this->assertEquals(1, $this->actingAs($this->user)->json('get', "/api/trainers/{$this->kimMinsu->id}/booking-options")->assertStatus(200)->json('data.products.0.requires_payment'));
        $this->storeOrder(['start_time' => '09:00'])->assertStatus(200)->assertJsonPath('data.client_key', null);
    }

    private function fakeTossReceipt(?array $receipt, array $tossPayment = []): void
    {
        Http::fake(['api.tosspayments.com/v1/payments/tgen_*' => Http::response(['status' => 'DONE', 'method' => '카드', 'card' => ['approveNo' => '00012345'], 'transfer' => null, 'cashReceipt' => null, 'receipt' => $receipt, ...$tossPayment])]);
    }

    // 대표가 하나 있는 결제의 영수증 주소를 받는다
    private function getReceipt(?Owner $owner = null)
    {
        return $this->actingAs($owner ?? $this->owner)->json('get', '/api/owner/payments/' . Payment::query()->sole()->id . '/receipt');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원앱에서_받은_결제의_토스_영수증_주소를_받는다()
    {
        $this->createPaidBooking();
        $payment = Payment::query()->sole();
        $this->fakeTossReceipt(['url' => 'https://dashboard.tosspayments.com/receipt/redirection?transactionId=tx1']);

        // 결제 내역 표가 영수증 출력을 보여줄 결제인지 안다
        $this->actingAs($this->owner)->json('get', '/api/owner/payments')->assertStatus(200)->assertJsonPath('data.0.is_toss_payment', 1);

        $this->getReceipt()
            ->assertStatus(200)
            ->assertJsonPath('data.receipt_url', 'https://dashboard.tosspayments.com/receipt/redirection?transactionId=tx1');

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'GET'
            && str_ends_with($request->url(), "/payments/{$payment->toss_payment_key}")
            && $this->isAuthorizedWith($request, 'live_gsk_gangnam'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_키를_바꾸거나_해제해도_전에_받은_결제의_영수증은_결제한_키로_조회한다()
    {
        $this->createPaidBooking();
        $this->registerTossKey('live_gck_other', 'live_gsk_other')->assertStatus(200);
        $this->actingAs($this->owner)->json('delete', '/api/owner/center/toss-key')->assertStatus(200);
        $this->fakeTossReceipt(['url' => 'https://dashboard.tosspayments.com/receipt/redirection?transactionId=tx1']);

        $this->getReceipt()->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => $this->isAuthorizedWith($request, 'live_gsk_gangnam'));
        Http::assertNotSent(fn (HttpRequest $request) => $this->isAuthorizedWith($request, 'live_gsk_other'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_결제의_영수증을_조회할_수_없다()
    {
        $this->createPaidBooking();
        $otherOwner = Owner::factory()->create();
        $otherOwner->update(['center_id' => Center::factory()->create(['owner_id' => $otherOwner->id])->id]);
        $this->fakeTossReceipt(['url' => 'https://dashboard.tosspayments.com/receipt/redirection?transactionId=tx1']);

        $this->getReceipt($otherOwner)->assertStatus(403)->assertJsonPath('message', '자기 헬스장 결제만 볼 수 있습니다.');

        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스에_영수증이_없거나_조회가_실패하면_안내_문구로_거절한다()
    {
        $this->createPaidBooking();

        // 가짜 응답은 쌓이면 먼저 넣은 것이 쓰여서 차례로 답하게 한 번에 넣는다
        Http::fake(['api.tosspayments.com/v1/payments/tgen_*' => Http::sequence()
            ->push(['status' => 'DONE', 'method' => '간편결제', 'receipt' => null])
            ->push(['code' => 'UNAUTHORIZED_KEY', 'message' => '인증되지 않은 시크릿 키 혹은 클라이언트 키 입니다.'], 401)
            ->push('<html>Bad Gateway</html>', 502)]);

        $this->getReceipt()->assertStatus(403)->assertJsonPath('message', '토스페이먼츠에 발급된 영수증이 없습니다.');
        $this->getReceipt()->assertStatus(403)->assertJsonPath('message', '인증되지 않은 시크릿 키 혹은 클라이언트 키 입니다.');
        // 토스 문구가 없는 실패에 이미 끝난 결제를 처리하지 못했다고 하지 않는다
        $this->getReceipt()->assertStatus(403)->assertJsonPath('message', '토스페이먼츠에서 결제 정보를 조회하지 못했습니다. 잠시 뒤 다시 시도해주세요.');
    }

    // 토스 영수증 주소는 인증 화면이 먼저 나와서, 대표가 거기에 넣을 값을 같이 내려준다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드_결제의_영수증은_승인번호를_같이_내려준다()
    {
        $this->createPaidBooking();
        $this->fakeTossReceipt(['url' => 'https://dashboard.tosspayments.com/receipt/redirection?transactionId=tx1']);

        $this->getReceipt()
            ->assertStatus(200)
            ->assertJsonPath('data.card_approval_number', '00012345')
            ->assertJsonPath('data.bank_name', null)
            ->assertJsonPath('data.cash_receipt_number', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 계좌이체_결제의_영수증은_은행과_현금영수증_발급_번호를_같이_내려준다()
    {
        $this->createPaidBooking();
        $this->fakeTossReceipt(['url' => 'https://dashboard.tosspayments.com/receipt/redirection?transactionId=tx1'], [
            'method' => '계좌이체',
            'card' => null,
            'transfer' => ['bankCode' => '92', 'settlementStatus' => 'COMPLETED'],
            'cashReceipt' => ['type' => '소득공제', 'issueNumber' => 'G12345678'],
        ]);

        $this->getReceipt()
            ->assertStatus(200)
            ->assertJsonPath('data.card_approval_number', null)
            ->assertJsonPath('data.bank_name', '토스뱅크')
            ->assertJsonPath('data.cash_receipt_number', 'G12345678');
    }

    // 간편결제 머니로 결제하면 카드 정보가 없고, 인증 화면이 결제기관(간편결제사)을 묻는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 간편결제의_영수증은_간편결제사를_같이_내려준다()
    {
        $this->createPaidBooking();
        $this->fakeTossReceipt(['url' => 'https://dashboard.tosspayments.com/receipt/redirection?transactionId=tx1'], [
            'method' => '간편결제',
            'card' => null,
            'easyPay' => ['provider' => '토스페이', 'amount' => 60000, 'discountAmount' => 0],
        ]);

        $this->getReceipt()
            ->assertStatus(200)
            ->assertJsonPath('data.easy_pay_provider', '토스페이')
            ->assertJsonPath('data.card_approval_number', null)
            ->assertJsonPath('data.bank_name', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_취소가_실패하면_결제에_남기고_다시_성공하면_비운다()
    {
        $ptBooking = $this->createPaidBooking();
        $cancelStatus = 400;
        Http::fake(['api.tosspayments.com/v1/payments/*/cancel' => function () use (&$cancelStatus) {
            return Http::response($cancelStatus === 200 ? ['status' => 'CANCELED'] : ['code' => 'PROVIDER_ERROR', 'message' => '잠시 뒤 다시 해주세요.'], $cancelStatus);
        }]);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject")->assertStatus(403);
        $payment = Payment::query()->sole();
        $this->assertSame([PaymentStatus::PAID, '잠시 뒤 다시 해주세요.'], [$payment->status, $payment->refund_failure]);
        $this->assertNotNull($payment->refund_failed_at);
        $this->actingAs($this->user)->json('get', "/api/pt-bookings/{$ptBooking->id}")
            ->assertJsonPath('data.payment', ['status' => PaymentStatus::PAID, 'amount' => 60000, 'refund_amount' => null]);

        $cancelStatus = 200;
        $this->actingAs($this->user)->json('patch', "/api/pt-bookings/{$ptBooking->id}/cancel")
            ->assertStatus(200)
            ->assertJsonPath('data.payment', ['status' => PaymentStatus::REFUNDED, 'amount' => 60000, 'refund_amount' => 60000]);
        $this->assertNull($payment->refresh()->refund_failed_at);
    }
}
