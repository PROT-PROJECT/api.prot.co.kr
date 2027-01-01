<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\CouponTarget;
use App\Enums\NotificationType;
use App\Enums\PaymentStatus;
use App\Enums\PointReason;
use App\Enums\PtCancelPolicy;
use App\Enums\UserCouponStatus;
use App\Enums\Weekday;
use App\Models\Center;
use App\Models\CenterTossKey;
use App\Models\CenterUser;
use App\Models\Coupon;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PointHistory;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Models\UserCoupon;
use App\Services\PointWallet;
use Carbon\Carbon;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

class CouponsTest extends BaseTestCase
{
    use CreatesTrainers;

    private const PROD_CLIENT_URL = 'https://app.prot.co.kr';

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Trainer $kimMinsu;

    private CenterUser $leeJihoon;

    private PtProduct $singlePt;

    private bool $isTossConfirmRejected = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        config(['app.client_url' => self::PROD_CLIENT_URL]);
        $this->fakeToss();

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점', 'is_point_enabled' => 1]);
        $this->yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점', 'is_point_enabled' => 1]);
        $this->owner->update(['center_id' => $this->gangnam->id]);
        CenterTossKey::factory()->create(['center_id' => $this->gangnam->id, 'client_key' => 'live_gck_gangnam', 'secret_key' => 'live_gsk_gangnam']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        foreach ([Weekday::WED, Weekday::THU, Weekday::FRI] as $day) {
            $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, $day, '08:00', '12:00');
        }

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'name' => '이지훈']);

        $this->singlePt = PtProduct::factory()->create([
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->kimMinsu->id,
            'name' => '1회 PT권',
            'lesson_count' => 1,
            'lesson_minutes' => 60,
            'price' => 50000,
            'valid_months' => 12,
        ]);
    }

    private function fakeToss(): void
    {
        Http::preventStrayRequests();
        Http::fake(function (HttpRequest $request) {
            if (str_ends_with($request->url(), '/payments/confirm')) {
                return $this->isTossConfirmRejected
                    ? Http::response(['code' => 'REJECT_CARD_COMPANY', 'message' => '결제 승인이 거절되었습니다.'], 403)
                    : Http::response([
                        'paymentKey' => $request['paymentKey'],
                        'orderId' => $request['orderId'],
                        'totalAmount' => $request['amount'],
                        'status' => 'DONE',
                        'method' => '카드',
                        'approvedAt' => now()->toIso8601String(),
                        'card' => ['installmentPlanMonths' => 0],
                    ]);
            }

            return str_ends_with($request->url(), '/cancel') ? Http::response(['status' => 'CANCELED']) : Http::response(['message' => '없는 주소'], 404);
        });
    }

    private function createCoupon(array $attributes = []): Coupon
    {
        return Coupon::factory()->create(['center_id' => $this->gangnam->id, ...$attributes]);
    }

    private function givePoint(int $point, ?Center $center = null, ?User $user = null): void
    {
        (new PointWallet(($user ?? $this->user)->id, ($center ?? $this->gangnam)->id))->earn(PointReason::ADJUST, $point, ['memo' => '이벤트 참여 적립']);
    }

    private function getBalance(): int
    {
        return (new PointWallet($this->user->id, $this->gangnam->id))->getBalance();
    }

    private function exchange(Coupon $coupon, ?string $exchangeKey = null)
    {
        return $this->actingAs($this->user)->json('post', "/api/coupons/{$coupon->id}/exchange", ['exchange_key' => $exchangeKey ?? (string) Str::uuid()]);
    }

    private function issueCoupon(Coupon $coupon, ?User $user = null): UserCoupon
    {
        $this->givePoint((int) $coupon->required_point, $coupon->center, $user);

        return UserCoupon::exchange($user ?? $this->user, $coupon, (string) Str::uuid());
    }

    private function getCouponNotifications()
    {
        return Notification::query()->where('type', NotificationType::COUPON_EXPIRING);
    }

    private function getCouponBox(string $tab)
    {
        return $this->actingAs($this->user)->json('get', '/api/user-coupons', ['tab' => $tab]);
    }

    private function storeOrder(?UserCoupon $userCoupon, array $data = [])
    {
        return $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders', [
            'trainer_id' => $this->kimMinsu->id,
            'pt_product_id' => $this->singlePt->id,
            'date' => '2026-05-14',
            'start_time' => '08:00',
            'purposes' => ['DIET'],
            'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY,
            'user_coupon_id' => $userCoupon?->id,
            ...$data,
        ]);
    }

    private function confirm(string $orderId, int $amount)
    {
        return $this->actingAs($this->user)->json('post', '/api/pt-bookings/orders/confirm', [
            'payment_key' => "tgen_{$orderId}",
            'order_id' => $orderId,
            'amount' => $amount,
        ]);
    }

    private function createPaidBooking(UserCoupon $userCoupon, array $data = []): PtBooking
    {
        $order = $this->storeOrder($userCoupon, $data)->assertStatus(200)->json('data');

        return PtBooking::query()->findOrFail($this->confirm($order['order_id'], $order['amount'])->assertStatus(200)->json('data.id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_쿠폰을_고치면_그_뒤_교환분부터_바뀌고_발급한_쿠폰은_발급_때_값_그대로다()
    {
        $couponId = $this->actingAs($this->owner)->json('post', '/api/owner/coupons', [
            'name' => 'PT 3,000원 할인권',
            'required_point' => 1000,
            'discount_amount' => 3000,
            'target' => CouponTarget::ALL,
            'min_payment_amount' => 30000,
            'valid_days' => 30,
            'monthly_limit' => null,
            'is_visible' => 1,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.target_label', '전체 상품')
            ->assertJsonPath('data.monthly_limit', null)
            ->json('data.id');
        $coupon = Coupon::query()->findOrFail($couponId);
        $this->assertEquals([$this->gangnam->id, 'PT 3,000원 할인권', 1000, 3000, 30000, 30], [$coupon->center_id, $coupon->name, $coupon->required_point, $coupon->discount_amount, $coupon->min_payment_amount, $coupon->valid_days]);

        $issued = $this->issueCoupon($coupon);

        $this->actingAs($this->owner)->json('patch', "/api/owner/coupons/{$coupon->id}", [
            'name' => 'PT 5,000원 할인권',
            'required_point' => 1500,
            'discount_amount' => 5000,
            'target' => CouponTarget::ALL,
            'min_payment_amount' => 0,
            'valid_days' => 14,
            'monthly_limit' => 2,
            'is_visible' => 1,
        ])->assertStatus(200)->assertJsonPath('data.monthly_limit', 2);

        $this->assertEquals(['PT 3,000원 할인권', 3000, 30000, '2026-06-11'], [$issued->refresh()->name, $issued->discount_amount, $issued->min_payment_amount, $issued->valid_until]);
        $this->assertEquals(['PT 5,000원 할인권', 5000, '2026-05-26'], [$this->issueCoupon($coupon->refresh())->name, UserCoupon::query()->latest('id')->first()->discount_amount, UserCoupon::query()->latest('id')->first()->valid_until]);

        $this->actingAs($this->owner)->json('get', '/api/owner/coupons')
            ->assertStatus(200)
            ->assertJsonPath('data.0.name', 'PT 5,000원 할인권')
            ->assertJsonPath('data.0.issued_count', 2)
            ->assertJsonPath('data.0.used_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 특정_상품_쿠폰은_지금_헬스장_PT_상품을_하나_이상_골라야_한다()
    {
        $data = [
            'name' => '1회 PT권 할인권',
            'required_point' => 800,
            'discount_amount' => 2000,
            'target' => CouponTarget::PRODUCT,
            'valid_days' => 30,
            'is_visible' => 1,
        ];
        $yeoksamProduct = PtProduct::factory()->create(['center_id' => $this->yeoksam->id, 'name' => '역삼 1회 PT권']);

        $this->actingAs($this->owner)->json('post', '/api/owner/coupons', $data)->assertStatus(422)->assertJsonValidationErrors('pt_product_ids');
        $this->actingAs($this->owner)->json('post', '/api/owner/coupons', [...$data, 'pt_product_ids' => [$this->singlePt->id, $yeoksamProduct->id]])
            ->assertStatus(403)
            ->assertJsonPath('message', '지금 헬스장의 PT 상품만 고를 수 있습니다.');
        $this->assertEquals(0, Coupon::query()->count());

        $this->actingAs($this->owner)->json('post', '/api/owner/coupons', [...$data, 'pt_product_ids' => [$this->singlePt->id]])
            ->assertStatus(200)
            ->assertJsonPath('data.target_label', '1회 PT권')
            ->assertJsonPath('data.pt_products.0.id', $this->singlePt->id);

        $yeoksamCoupon = $this->createCoupon(['center_id' => $this->yeoksam->id]);
        $this->actingAs($this->owner)->json('patch', "/api/owner/coupons/{$yeoksamCoupon->id}", [...$data, 'target' => CouponTarget::ALL])
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 헬스장 쿠폰만 수정할 수 있습니다.');
        $this->actingAs($this->owner)->json('delete', "/api/owner/coupons/{$yeoksamCoupon->id}")->assertStatus(403);
        $this->assertNotSoftDeleted($yeoksamCoupon);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 숨기거나_지운_쿠폰은_교환_목록에서_빠지고_발급한_쿠폰은_그대로_쓴다()
    {
        $coupon = $this->createCoupon();
        $hidden = $this->createCoupon(['name' => 'PT 1,000원 할인권', 'is_visible' => 0]);
        $issued = $this->issueCoupon($coupon);
        $this->givePoint(2000);

        $this->actingAs($this->user)->json('get', '/api/coupons')->assertStatus(200)->assertJsonCount(1, 'data.coupons');
        $this->exchange($hidden)->assertStatus(403)->assertJsonPath('message', Coupon::NOT_EXCHANGEABLE_MESSAGE);

        $this->actingAs($this->owner)->json('delete', "/api/owner/coupons/{$coupon->id}")->assertStatus(200);

        $this->actingAs($this->user)->json('get', '/api/coupons')->assertStatus(200)->assertJsonCount(0, 'data.coupons');
        $this->exchange($coupon)->assertStatus(403)->assertJsonPath('message', Coupon::NOT_EXCHANGEABLE_MESSAGE);
        $this->assertEquals(2000, $this->getBalance());

        $this->getCouponBox(UserCoupon::TAB_AVAILABLE)->assertStatus(200)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $issued->id);
        $this->storeOrder($issued)->assertStatus(200)->assertJsonPath('data.amount', 47000);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 포인트가_모자라면_교환을_막고_모자란_포인트를_알린다()
    {
        $coupon = $this->createCoupon(['name' => 'PT 10,000원 할인권', 'required_point' => 3000, 'discount_amount' => 10000]);
        $this->givePoint(2900);

        $this->actingAs($this->user)->json('get', '/api/coupons')
            ->assertStatus(200)
            ->assertJsonPath('data.balance', 2900)
            ->assertJsonPath('data.is_point_enabled', 1)
            ->assertJsonPath('data.coupons.0.shortage_point', 100)
            ->assertJsonPath('data.coupons.0.exchange_rejected_message', '100 P가 모자라요.')
            ->assertJsonPath('data.coupons.0.exchange_state', Coupon::EXCHANGE_STATE_SHORTAGE);

        $this->exchange($coupon)->assertStatus(403)->assertJsonPath('message', '100 P가 모자라요.');

        $this->assertEquals([2900, 0], [$this->getBalance(), UserCoupon::query()->count()]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_교환을_연달아_보내도_쿠폰은_한_장만_발급하고_포인트는_한_번만_뺀다()
    {
        $coupon = $this->createCoupon(['name' => 'PT 10,000원 할인권', 'required_point' => 3000, 'discount_amount' => 10000]);
        $this->givePoint(3000);
        $exchangeKey = (string) Str::uuid();

        $first = $this->exchange($coupon, $exchangeKey)
            ->assertStatus(200)
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.user_coupon.name', 'PT 10,000원 할인권')
            ->assertJsonPath('data.user_coupon.status', UserCouponStatus::AVAILABLE)
            ->assertJsonPath('data.user_coupon.valid_until', '2026-06-11')
            ->json('data.user_coupon.id');
        $this->exchange($coupon, $exchangeKey)->assertStatus(200)->assertJsonPath('data.user_coupon.id', $first)->assertJsonPath('data.balance', 0);

        $this->assertEquals(1, UserCoupon::query()->count());
        $this->assertEquals([[-3000, $first]], PointHistory::query()->where('reason', PointReason::COUPON_EXCHANGE)->get()
            ->map(fn (PointHistory $history) => [$history->point, $history->user_coupon_id])->all());

        $this->exchange($coupon)->assertStatus(403)->assertJsonPath('message', '3,000 P가 모자라요.');

        $this->givePoint(1000);
        $this->exchange($this->createCoupon(['name' => 'PT 3,000원 할인권']), $exchangeKey)
            ->assertStatus(403)
            ->assertJsonPath('message', '요청을 처리할 수 없어요. 화면을 다시 열어주세요.');
        $this->assertEquals([1, 1000], [UserCoupon::query()->count(), $this->getBalance()]);

        $this->exchange($coupon, '')->assertStatus(422);
        $this->actingAs($this->user)->json('post', "/api/coupons/{$coupon->id}/exchange", ['exchange_key' => 0])->assertStatus(422)->assertJsonValidationErrors('exchange_key');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 한_달_교환_한도를_넘으면_막고_다음_달에는_다시_바꿀_수_있다()
    {
        $coupon = $this->createCoupon(['monthly_limit' => 1]);
        $this->givePoint(3000);

        $issuedId = $this->exchange($coupon)->assertStatus(200)->json('data.user_coupon.id');
        $this->exchange($coupon)->assertStatus(403)->assertJsonPath('message', '이번 달에는 더 교환할 수 없어요. (한 달 1장)');
        $this->actingAs($this->user)->json('get', '/api/coupons')
            ->assertJsonPath('data.coupons.0.issued_this_month_count', 1)
            ->assertJsonPath('data.coupons.0.exchange_rejected_message', '이번 달에는 더 교환할 수 없어요. (한 달 1장)')
            ->assertJsonPath('data.coupons.0.exchange_state', Coupon::EXCHANGE_STATE_UNAVAILABLE);

        $this->actingAs($this->owner)->json('patch', "/api/owner/user-coupons/{$issuedId}/revoke", ['reason' => '잘못 교환한 쿠폰'])->assertStatus(200);
        $this->exchange($coupon)->assertStatus(403)->assertJsonPath('message', '이번 달에는 더 교환할 수 없어요. (한 달 1장)');

        $this->travelTo(Carbon::parse('2026-06-01 00:00:00'));
        // 회수로 돌려받은 1000 이 남아 있다
        $this->exchange($coupon)->assertStatus(200)->assertJsonPath('data.balance', 2000);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_센터_쿠폰은_지금_헬스장_포인트로_바꿀_수_없다()
    {
        $yeoksamCoupon = $this->createCoupon(['center_id' => $this->yeoksam->id]);
        $this->givePoint(1000);
        $this->givePoint(1000, $this->yeoksam);

        $this->exchange($yeoksamCoupon)->assertStatus(403)->assertJsonPath('message', Coupon::NOT_EXCHANGEABLE_MESSAGE);

        $this->assertEquals(0, UserCoupon::query()->count());
        $this->assertEquals(2000, PointHistory::query()->sum('remaining_point'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 쿠폰함은_사용_가능_사용_완료_만료로_나누고_유효기간_마지막_날까지_쓸_수_있다()
    {
        $coupon = $this->createCoupon(['valid_days' => 30]);
        $expiring = $this->issueCoupon($coupon);
        $used = $this->issueCoupon($coupon);
        $revoked = $this->issueCoupon($coupon);
        $this->issueCoupon($this->createCoupon(['center_id' => $this->yeoksam->id]));

        $this->createPaidBooking($used);
        UserCoupon::revoke($revoked->id, $this->owner, '잘못 교환한 쿠폰');

        $this->getCouponBox(UserCoupon::TAB_AVAILABLE)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $expiring->id)->assertJsonPath('data.0.valid_until', '2026-06-11');
        $this->getCouponBox(UserCoupon::TAB_USED)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $used->id)->assertJsonPath('data.0.status', UserCouponStatus::USED);
        $this->getCouponBox(UserCoupon::TAB_EXPIRED)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.status', UserCouponStatus::REVOKED)
            ->assertJsonPath('data.0.revoke_reason', '잘못 교환한 쿠폰');

        $this->travelTo(Carbon::parse('2026-06-11 23:59:59'));
        $this->getCouponBox(UserCoupon::TAB_AVAILABLE)->assertJsonPath('meta.total', 1);

        $this->travelTo(Carbon::parse('2026-06-12 00:00:00'));
        $this->getCouponBox(UserCoupon::TAB_AVAILABLE)->assertJsonPath('meta.total', 0);
        $this->getCouponBox(UserCoupon::TAB_EXPIRED)->assertJsonPath('meta.total', 2)->assertJsonPath('data.1.status', UserCouponStatus::EXPIRED);
        $this->storeOrder($expiring, ['date' => '2026-06-12'])->assertStatus(403)->assertJsonPath('message', '유효기간이 지난 쿠폰이에요.');

        $this->getCouponBox('all')->assertStatus(422)->assertJsonValidationErrors('tab');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 쓸_수_있는_마지막_날_3일_전에_만료_예정_알림을_한_번_보낸다()
    {
        $coupon = $this->createCoupon(['valid_days' => 30]);
        $this->issueCoupon($coupon);
        $this->issueCoupon($coupon);
        $used = $this->issueCoupon($coupon);
        $this->createPaidBooking($used);
        UserCoupon::revoke($this->issueCoupon($coupon)->id, $this->owner, '잘못 교환한 쿠폰');
        $this->issueCoupon($this->createCoupon(['name' => 'PT 2,000원 할인권', 'discount_amount' => 2000, 'valid_days' => 31]));

        $this->travelTo(Carbon::parse('2026-06-07 10:00:00'));
        $this->artisan('coupons:notify-expiring')->assertExitCode(0);
        $this->assertEquals(0, $this->getCouponNotifications()->count());

        $this->travelTo(Carbon::parse('2026-06-08 10:00:00'));
        $this->artisan('coupons:notify-expiring')->assertExitCode(0);
        $this->artisan('coupons:notify-expiring')->assertExitCode(0);

        $notification = $this->getCouponNotifications()->sole();
        $this->assertEquals(
            [$this->user->id, NotificationType::COUPON_EXPIRING, '곧 만료되는 쿠폰이 있어요', "스트롱핏 강남점 'PT 3,000원 할인권' 외 1장은 6월 11일까지 사용할 수 있어요."],
            [$notification->account_id, $notification->type, $notification->title, $notification->message]
        );
        $this->actingAs($this->user)->json('get', '/api/notifications')->assertStatus(200)
            ->assertJsonPath('data.0.url', "/mypage/coupons?center_id={$this->gangnam->id}")
            ->assertJsonPath('data.0.center_id', null);

        $this->travelTo(Carbon::parse('2026-06-09 10:00:00'));
        $this->artisan('coupons:notify-expiring')->assertExitCode(0);
        $this->assertEquals("스트롱핏 강남점 'PT 2,000원 할인권' 쿠폰은 6월 12일까지 사용할 수 있어요.", $this->getCouponNotifications()->latest('id')->first()->message);
        $this->assertEquals(2, $this->getCouponNotifications()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_회원_관리에서_지운_회원에게는_쿠폰_만료_예정과_포인트_소멸_예정_알림을_보내지_않는다()
    {
        $kimSeoyeon = User::factory()->create(['name' => '김서연', 'center_id' => $this->gangnam->id]);
        $kimSeoyeonCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $kimSeoyeon->id, 'name' => '김서연']);
        $coupon = $this->createCoupon(['valid_days' => 30]);
        $this->issueCoupon($coupon);
        $this->issueCoupon($coupon, $kimSeoyeon);
        $this->givePoint(500);
        $this->givePoint(500, user: $kimSeoyeon);
        $kimSeoyeonCenterUser->delete();

        $this->travelTo(Carbon::parse('2026-06-08 10:00:00'));
        $this->artisan('coupons:notify-expiring')->assertExitCode(0);
        $this->travelTo(Carbon::parse('2027-04-13 10:00:00'));
        $this->artisan('points:notify-expiring')->assertExitCode(0);

        $this->assertEquals(
            [[$this->user->id, NotificationType::COUPON_EXPIRING], [$this->user->id, NotificationType::POINT_EXPIRING]],
            Notification::query()
                ->whereIn('type', [NotificationType::COUPON_EXPIRING, NotificationType::POINT_EXPIRING])
                ->orderBy('id')
                ->get()
                ->map(fn (Notification $notification) => [$notification->account_id, $notification->type])
                ->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_쿠폰_고르기는_할인이_가장_큰_쿠폰을_고르고_쓸_수_없는_쿠폰에는_이유를_싣는다()
    {
        $small = $this->issueCoupon($this->createCoupon(['name' => 'PT 2,000원 할인권', 'discount_amount' => 2000]));
        $large = $this->issueCoupon($this->createCoupon(['name' => 'PT 3,000원 할인권', 'discount_amount' => 3000]));
        $minAmount = $this->issueCoupon($this->createCoupon(['name' => '10회권 20,000원 할인권', 'discount_amount' => 20000, 'min_payment_amount' => 300000]));
        $this->issueCoupon($this->createCoupon(['center_id' => $this->yeoksam->id, 'discount_amount' => 9000]));

        $data = $this->actingAs($this->user)->json('get', '/api/user-coupons/for-payment', ['pt_product_id' => $this->singlePt->id])->assertStatus(200)->json('data');

        $this->assertEquals([
            [$large->id, null, 47000, 1],
            [$small->id, null, 48000, 0],
            [$minAmount->id, '300,000원 이상 결제할 때 사용할 수 있어요.', null, 0],
        ], collect($data)->map(fn (array $userCoupon) => [$userCoupon['id'], $userCoupon['rejected_message'], $userCoupon['payment_amount'], $userCoupon['is_recommended']])->all());

        $yeoksamProduct = PtProduct::factory()->create(['center_id' => $this->yeoksam->id]);
        $this->actingAs($this->user)->json('get', '/api/user-coupons/for-payment', ['pt_product_id' => $yeoksamProduct->id])->assertStatus(403)->assertJsonPath('message', '결제할 상품을 찾을 수 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 쿠폰을_고르면_할인한_금액으로_결제하고_결제가_끝나면_쿠폰을_사용으로_남긴다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());

        $order = $this->storeOrder($userCoupon)->assertStatus(200)->assertJsonPath('data.amount', 47000)->assertJsonPath('data.user_coupon_id', $userCoupon->id)->assertJsonPath('data.discount_amount', 3000)->json('data');
        $this->assertEquals([$userCoupon->id, 3000, 47000], [PtBookingOrder::query()->sole()->user_coupon_id, PtBookingOrder::query()->sole()->discount_amount, PtBookingOrder::query()->sole()->amount]);
        $this->assertTrue($userCoupon->refresh()->isAvailable());

        $ptBookingId = $this->confirm($order['order_id'], 47000)->assertStatus(200)->json('data.id');
        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/payments/confirm') && $request['amount'] === 47000);

        $payment = Payment::query()->sole();
        $this->assertEquals([47000, 3000, $userCoupon->id, PaymentStatus::PAID], [$payment->amount, $payment->discount_amount, $payment->user_coupon_id, $payment->status]);
        $this->assertEquals([UserCouponStatus::USED, $payment->id, '2026-05-13 10:00:00'], [$userCoupon->refresh()->getStatus(), $userCoupon->payment_id, $userCoupon->used_at]);
        $this->assertDatabaseHas('notifications', ['account_type' => 'owner', 'type' => 'OWNER_COUPON_USED', 'notifiable_id' => $userCoupon->center_id]);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBookingId}/accept")->assertStatus(200);
        $this->assertEquals(50000, PtTicket::query()->sole()->price);

        $this->actingAs($this->owner)->json('get', '/api/owner/payments')->assertStatus(200)->assertJsonPath('data.0.amount', 47000)->assertJsonPath('data.0.discount_amount', 3000);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 쓸_수_없는_쿠폰으로는_주문하지_않고_결제가_실패하면_쿠폰은_그대로다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());
        $otherCoupon = $this->issueCoupon($this->createCoupon(), $this->other);
        $minAmountCoupon = $this->issueCoupon($this->createCoupon(['min_payment_amount' => 60000]));
        $largeCoupon = $this->issueCoupon($this->createCoupon(['discount_amount' => 50000]));

        $this->storeOrder($otherCoupon)->assertStatus(403)->assertJsonPath('message', '쿠폰을 찾을 수 없어요.');
        $this->storeOrder($minAmountCoupon)->assertStatus(403)->assertJsonPath('message', '60,000원 이상 결제할 때 사용할 수 있어요.');
        $this->storeOrder($largeCoupon)->assertStatus(403)->assertJsonPath('message', '할인 금액이 결제 금액 이상이라 사용할 수 없어요.');
        $this->storeOrder(null, ['user_coupon_id' => '첫 쿠폰'])->assertStatus(422)->assertJsonValidationErrors('user_coupon_id');
        $this->assertEquals(0, PtBookingOrder::query()->count());

        $this->isTossConfirmRejected = true;
        $orderId = $this->storeOrder($userCoupon)->assertStatus(200)->json('data.order_id');
        $this->confirm($orderId, 47000)->assertStatus(403)->assertJsonPath('message', '결제 승인이 거절되었습니다.');
        $this->assertTrue($userCoupon->refresh()->isAvailable());
        $this->assertEquals(0, Payment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_쿠폰을_고른_두_주문은_먼저_결제한_주문만_쓰고_다른_주문은_승인하지_않는다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());
        $firstOrderId = $this->storeOrder($userCoupon)->assertStatus(200)->json('data.order_id');
        $secondOrderId = $this->storeOrder($userCoupon, ['start_time' => '10:00'])->assertStatus(200)->json('data.order_id');

        $this->confirm($firstOrderId, 47000)->assertStatus(200);
        $this->confirm($secondOrderId, 47000)->assertStatus(403)->assertJsonPath('message', PtBookingOrder::COUPON_UNUSABLE_MESSAGE);

        Http::assertSentCount(1);
        $this->assertEquals([1, 1], [PtBooking::query()->count(), Payment::query()->count()]);
        $this->storeOrder($userCoupon, ['start_time' => '11:00'])->assertStatus(403)->assertJsonPath('message', '이미 사용한 쿠폰이에요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 쿠폰을_쓴_결제를_전액_환불하면_쿠폰을_다시_쓸_수_있다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());
        $ptBooking = $this->createPaidBooking($userCoupon);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject")->assertStatus(200);

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/cancel') && $request['cancelAmount'] === 47000);
        $this->assertEquals([PaymentStatus::REFUNDED, 47000], [Payment::query()->sole()->status, Payment::query()->sole()->refund_amount]);
        $this->assertEquals([UserCouponStatus::AVAILABLE, null, null], [$userCoupon->refresh()->getStatus(), $userCoupon->used_at, $userCoupon->payment_id]);

        $this->createPaidBooking($userCoupon, ['start_time' => '10:00']);
        $this->assertEquals(UserCouponStatus::USED, $userCoupon->refresh()->getStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 전액_환불할_때_유효기간이_지났으면_쿠폰은_만료로_보인다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon(['valid_days' => 1]));
        $ptBooking = $this->createPaidBooking($userCoupon, ['date' => '2026-05-15']);

        $this->travelTo(Carbon::parse('2026-05-14 09:00:00'));
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/reject")->assertStatus(200);

        $this->assertEquals([UserCouponStatus::EXPIRED, null], [$userCoupon->refresh()->getStatus(), $userCoupon->used_at]);
        $this->getCouponBox(UserCoupon::TAB_EXPIRED)->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.status', UserCouponStatus::EXPIRED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 일부_환불하면_쿠폰은_사용한_채로_남고_결제_금액보다_많이_환불할_수_없다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());
        $ptBooking = $this->createPaidBooking($userCoupon);
        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/pt-bookings/{$ptBooking->id}/accept")->assertStatus(200);
        $payment = Payment::query()->sole();

        $this->actingAs($this->owner)->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => 50000])
            ->assertStatus(403)
            ->assertJsonPath('message', '환불 금액은 결제 금액보다 클 수 없습니다.');

        $this->actingAs($this->owner)->json('patch', "/api/owner/payments/{$payment->id}/refund", ['refund_amount' => 20000])->assertStatus(200);

        $this->assertEquals([PaymentStatus::REFUNDED, 20000], [$payment->refresh()->status, $payment->refund_amount]);
        $this->assertEquals([UserCouponStatus::USED, $payment->id], [$userCoupon->refresh()->getStatus(), $userCoupon->payment_id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 포인트_제공을_끈_센터도_발급한_쿠폰은_유효기간까지_결제에_쓴다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());
        $this->gangnam->update(['is_point_enabled' => 0]);

        $this->actingAs($this->user)->json('get', '/api/user-coupons/for-payment', ['pt_product_id' => $this->singlePt->id])
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $userCoupon->id)
            ->assertJsonPath('data.0.rejected_message', null);
        $this->createPaidBooking($userCoupon);

        $this->assertEquals(UserCouponStatus::USED, $userCoupon->refresh()->getStatus());
        $this->actingAs($this->user)->json('get', '/api/points')->assertJsonPath('data.is_menu_visible', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_쿠폰_내역의_기간별_합계는_탭_내역을_더한_값과_같다()
    {
        $kimSeoyeon = User::factory()->create(['name' => '김서연']);
        $kimSeoyeonRow = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $kimSeoyeon->id, 'name' => '김서연']);

        $issue = function (string $issuedAt, array $attributes = [], ?User $user = null) {
            $this->travelTo(Carbon::parse($issuedAt));

            return $this->issueCoupon($this->createCoupon($attributes), $user);
        };
        $use = function (UserCoupon $userCoupon, string $usedAt, CenterUser $centerUser) {
            $this->travelTo(Carbon::parse($usedAt));
            $payment = Payment::factory()->create(['center_user_id' => $centerUser->id, 'amount' => 50000 - $userCoupon->discount_amount, 'user_coupon_id' => $userCoupon->id, 'discount_amount' => $userCoupon->discount_amount]);
            $userCoupon->markUsed($payment);
        };

        $use($issue('2026-04-28 10:00:00'), '2026-05-02 18:00:00', $this->leeJihoon);
        $use($issue('2026-05-03 10:00:00', ['discount_amount' => 5000], $kimSeoyeon), '2026-05-10 19:00:00', $kimSeoyeonRow);
        $issue('2026-05-05 10:00:00', ['valid_days' => 5]);
        $revoked = $issue('2026-05-06 10:00:00');
        UserCoupon::revoke($revoked->id, $this->owner, '잘못 교환한 쿠폰');
        $refunded = $issue('2026-05-08 10:00:00');
        $use($refunded, '2026-05-09 10:00:00', $this->leeJihoon);
        $refunded->markUnused();
        $issue('2026-04-01 10:00:00', ['valid_days' => 30]);
        $use($issue('2026-06-01 10:00:00'), '2026-06-02 10:00:00', $this->leeJihoon);
        $issue('2026-05-10 10:00:00', ['center_id' => $this->yeoksam->id]);

        $this->travelTo(Carbon::parse('2026-06-03 10:00:00'));
        $period = ['started_at' => '2026-05-01', 'ended_at' => '2026-05-31'];

        $this->actingAs($this->owner)->json('get', '/api/owner/user-coupons/summary', $period)
            ->assertStatus(200)
            ->assertJsonPath('data.issued_count', 4)
            ->assertJsonPath('data.used_count', 2)
            ->assertJsonPath('data.used_discount_amount', 8000)
            ->assertJsonPath('data.expired_count', 1);

        $getTab = fn (string $tab, array $query = []) => $this->actingAs($this->owner)->json('get', '/api/owner/user-coupons', ['tab' => $tab, ...$period, 'per_page' => 50, ...$query])->assertStatus(200);
        $this->assertEquals(4, $getTab('issued')->json('meta.total'));
        $usedRows = $getTab('used')->json('data');
        $this->assertEquals([2, 8000], [count($usedRows), collect($usedRows)->sum('discount_amount')]);
        $this->assertEquals(['김서연', 45000], [$usedRows[0]['user_name'], $usedRows[0]['payment']['amount']]);
        $this->assertEquals(1, $getTab('expired')->json('meta.total'));
        $this->assertEquals(1, $getTab('used', ['word' => '서연'])->json('meta.total'));

        $this->actingAs($this->owner)->json('get', '/api/owner/user-coupons/summary')
            ->assertJsonPath('data.started_at', '2026-06-01')
            ->assertJsonPath('data.ended_at', '2026-06-03')
            ->assertJsonPath('data.issued_count', 1)
            ->assertJsonPath('data.used_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 윤일에_회수해_돌려준_포인트는_다음_해_3월_1일에_소멸한다()
    {
        $this->travelTo(Carbon::parse('2028-02-29 10:00:00'));
        $userCoupon = $this->issueCoupon($this->createCoupon());

        UserCoupon::revoke($userCoupon->id, $this->owner, '잘못 교환한 쿠폰');

        $refund = PointHistory::query()->where('reason', PointReason::COUPON_REFUND)->sole();
        $this->assertEquals('2029-03-01', substr((string) $refund->expires_on, 0, 10));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 교환_차감_내역이_없는_쿠폰은_회수해도_포인트를_주지_않는다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());
        PointHistory::query()->where('user_coupon_id', $userCoupon->id)->delete();
        $balance = $this->getBalance();

        UserCoupon::revoke($userCoupon->id, $this->owner, '잘못 교환한 쿠폰');

        $this->assertEquals($balance, $this->getBalance());
        $this->assertEquals(0, PointHistory::query()->where('reason', PointReason::COUPON_REFUND)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_쓰지_않은_쿠폰을_사유와_함께_회수하고_포인트를_한_번만_돌려준다()
    {
        $userCoupon = $this->issueCoupon($this->createCoupon());
        $this->travelTo(Carbon::parse('2026-05-13 15:20:00'));

        $this->actingAs($this->owner)->json('patch', "/api/owner/user-coupons/{$userCoupon->id}/revoke", ['reason' => ''])->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($this->owner)->json('patch', "/api/owner/user-coupons/{$userCoupon->id}/revoke", ['reason' => '잘못 교환한 쿠폰'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', UserCouponStatus::REVOKED)
            ->assertJsonPath('data.revoke_reason', '잘못 교환한 쿠폰')
            ->assertJsonPath('data.revoked_owner_name', '박지훈')
            ->assertJsonPath('data.revoked_at', '2026-05-13 15:20:00');
        $this->assertEquals((int) $userCoupon->required_point, $this->getBalance());
        $refund = PointHistory::query()->where('reason', PointReason::COUPON_REFUND)->sole();
        $this->assertEquals(
            [(int) $userCoupon->required_point, '2027-05-13', $userCoupon->id, "{$userCoupon->name} 회수 포인트 반환"],
            [(int) $refund->point, substr((string) $refund->expires_on, 0, 10), (int) $refund->user_coupon_id, $refund->getReasonLabel()],
        );

        $this->actingAs($this->owner)->json('patch', "/api/owner/user-coupons/{$userCoupon->id}/revoke", ['reason' => '잘못 교환한 쿠폰'])
            ->assertStatus(403)
            ->assertJsonPath('message', '사용 가능한 쿠폰만 회수할 수 있습니다.');
        $this->assertEquals(1, PointHistory::query()->where('reason', PointReason::COUPON_REFUND)->count());
        $this->storeOrder($userCoupon)->assertStatus(403)->assertJsonPath('message', '센터에서 회수한 쿠폰이에요.');

        $yeoksamCoupon = $this->issueCoupon($this->createCoupon(['center_id' => $this->yeoksam->id]));
        $this->actingAs($this->owner)->json('patch', "/api/owner/user-coupons/{$yeoksamCoupon->id}/revoke", ['reason' => '잘못 교환한 쿠폰'])
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 헬스장 쿠폰만 회수할 수 있습니다.');
        $this->assertTrue($yeoksamCoupon->refresh()->isAvailable());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 특정_상품_쿠폰은_지운_상품을_빼고_보여주고_상품을_모두_지우면_교환할_수_없다()
    {
        $tenPt = PtProduct::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id, 'name' => '10회 PT권']);
        $coupon = $this->createCoupon(['name' => 'PT 3,000원 할인권', 'target' => CouponTarget::PRODUCT]);
        $coupon->ptProducts()->sync([$this->singlePt->id, $tenPt->id]);
        $this->givePoint(2000);

        $tenPt->delete();

        $this->actingAs($this->user)->json('get', '/api/coupons')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.coupons')
            ->assertJsonPath('data.coupons.0.target_label', '1회 PT권')
            ->assertJsonPath('data.coupons.0.exchange_state', Coupon::EXCHANGE_STATE_AVAILABLE);
        $this->actingAs($this->owner)->json('get', '/api/owner/coupons')
            ->assertStatus(200)
            ->assertJsonPath('data.0.target_label', '1회 PT권')
            ->assertJsonCount(1, 'data.0.pt_products');

        $issuedId = $this->exchange($coupon)->assertStatus(200)->assertJsonPath('data.user_coupon.target_label', '1회 PT권')->json('data.user_coupon.id');
        $this->assertEquals([$this->singlePt->id], UserCoupon::query()->findOrFail($issuedId)->getPtProductIds());

        $this->singlePt->delete();

        $this->actingAs($this->user)->json('get', '/api/coupons')->assertStatus(200)->assertJsonCount(0, 'data.coupons');
        $this->exchange($coupon)->assertStatus(403)->assertJsonPath('message', Coupon::NOT_EXCHANGEABLE_MESSAGE);
        $this->assertEquals([1000, 1], [$this->getBalance(), UserCoupon::query()->count()]);
        $this->actingAs($this->owner)->json('get', '/api/owner/coupons')
            ->assertStatus(200)
            ->assertJsonPath('data.0.target_label', Coupon::NO_PT_PRODUCT_LABEL)
            ->assertJsonCount(0, 'data.0.pt_products');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_노출_스위치로_노출만_바꾸고_상품을_모두_지운_쿠폰도_숨길_수_있다()
    {
        $coupon = $this->createCoupon(['name' => '1회 PT권 할인권', 'target' => CouponTarget::PRODUCT]);
        $coupon->ptProducts()->sync([$this->singlePt->id]);
        $this->singlePt->delete();

        $this->actingAs($this->owner)->json('patch', "/api/owner/coupons/{$coupon->id}/visibility", ['is_visible' => 2])->assertStatus(422)->assertJsonValidationErrors('is_visible');
        $this->actingAs($this->owner)->json('patch', "/api/owner/coupons/{$coupon->id}/visibility", ['is_visible' => 0])
            ->assertStatus(200)
            ->assertJsonPath('data.is_visible', 0)
            ->assertJsonPath('data.name', '1회 PT권 할인권');
        $coupon->refresh();
        $this->assertEquals([0, '1회 PT권 할인권', CouponTarget::PRODUCT, 1000], [(int) $coupon->is_visible, $coupon->name, $coupon->target, (int) $coupon->required_point]);

        $yeoksamCoupon = $this->createCoupon(['center_id' => $this->yeoksam->id]);
        $this->actingAs($this->owner)->json('patch', "/api/owner/coupons/{$yeoksamCoupon->id}/visibility", ['is_visible' => 0])
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 헬스장 쿠폰만 수정할 수 있습니다.');
        $this->assertEquals(1, (int) $yeoksamCoupon->refresh()->is_visible);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_쿠폰_내역의_회원_이름은_회원_관리_이름으로_보이고_그_이름으로_찾는다()
    {
        $this->leeJihoon->update(['name' => '이지훈 오전반']);
        $userCoupon = $this->issueCoupon($this->createCoupon());

        $this->actingAs($this->owner)->json('get', '/api/owner/user-coupons', ['tab' => 'issued', 'word' => '오전반'])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $userCoupon->id)
            ->assertJsonPath('data.0.user_name', '이지훈 오전반');

        $this->leeJihoon->delete();
        $this->actingAs($this->owner)->json('patch', "/api/owner/user-coupons/{$userCoupon->id}/revoke", ['reason' => '잘못 교환한 쿠폰'])
            ->assertStatus(200)
            ->assertJsonPath('data.user_name', '이지훈 오전반');
        $this->actingAs($this->owner)->json('get', '/api/owner/user-coupons', ['tab' => 'issued', 'word' => '오전반'])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $userCoupon->id)
            ->assertJsonPath('data.0.user_name', '이지훈 오전반');
    }
}
