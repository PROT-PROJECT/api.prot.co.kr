<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Exceptions\TossConnectionException;
use App\Exceptions\TossPaymentException;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\Owner;
use App\Services\TossBilling;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

/*
 * 센터 이용요금 구독 행과 토스페이먼츠 자동결제 연동 (고객 답 12-14, 설계서 17 이용요금.md).
 * 결제 순서와 실패 처리는 SubscriptionPaymentsTest, 대표 화면 API 는 OwnerSubscriptionsTest 가 본다
 */
class TossBillingTest extends BaseTestCase
{
    private const SECRET_KEY = 'test_sk_prot';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-20 10:00:00');
    }

    private function enableBilling(): void
    {
        config(['services.toss_billing.secret_key' => self::SECRET_KEY]);
    }

    private function createCenterByOwner(): Center
    {
        return Owner::factory()->create()->addCenter([
            'center_name' => '스트롱핏 강남점',
            'business_number' => '1234567890',
            'address' => '서울 강남구 테헤란로 1',
        ]);
    }

    private function getTossException(\Closure $send): TossPaymentException
    {
        try {
            $send();
        } catch (TossPaymentException $exception) {
            return $exception;
        }

        $this->fail('토스페이먼츠 오류가 나지 않았습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동결제_키가_있는_서버에서_만든_센터는_결제해야_이용할_수_있다()
    {
        $this->enableBilling();

        $subscription = $this->createCenterByOwner()->subscription;

        $this->assertSame([0, SubscriptionStatus::PENDING, null], [(int) $subscription->is_exempt, $subscription->status, $subscription->monthly_price]);
        $this->assertTrue(Str::isUuid($subscription->customer_key));
        $this->assertFalse($subscription->center->isUsable());
    }

    // 새 센터에 기본 월 이용요금을 넣어 관리자가 금액을 등록하기 전에도 가입하자마자 결제할 수 있다 (사용자 지시 12-18)
    #[\PHPUnit\Framework\Attributes\Test]
    public function 기본_월_이용요금을_정한_서버에서_만든_센터는_그_금액으로_바로_결제할_수_있다()
    {
        $this->enableBilling();
        config(['app.subscription_default_monthly_price' => 159000]);

        $subscription = $this->createCenterByOwner()->subscription;

        $this->assertSame([0, SubscriptionStatus::PENDING, 159000], [(int) $subscription->is_exempt, $subscription->status, $subscription->monthly_price]);
        $this->assertNull($subscription->getCardRejectedMessage(['amount' => 174900, 'billing_day' => 20]));
    }

    // 자동결제 키가 없는 서버의 센터는 결제 없이 이용하고 금액을 넣을 수 없어(getTermsRejectedMessage) 기본 금액도 넣지 않는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동결제_키가_없는_서버에서_만든_센터에는_기본_월_이용요금을_넣지_않는다()
    {
        config(['app.subscription_default_monthly_price' => 159000]);

        $subscription = $this->createCenterByOwner()->subscription;

        $this->assertSame([1, null], [(int) $subscription->is_exempt, $subscription->monthly_price]);
    }

    // 시더와 테스트가 만드는 센터는 기본 금액을 정한 서버에서도 결제 없이 이용하고 금액이 없다 (대표 웹에 요금 결제 탭이 나오지 않는다)
    #[\PHPUnit\Framework\Attributes\Test]
    public function 팩토리로_만든_센터는_기본_월_이용요금을_정한_서버에서도_금액_없이_결제_없이_이용한다()
    {
        $this->enableBilling();
        config(['app.subscription_default_monthly_price' => 159000]);

        $subscription = Center::factory()->create()->subscription;

        $this->assertSame([1, null], [(int) $subscription->is_exempt, $subscription->monthly_price]);
    }

    // 프로티 명의 키를 받기 전의 서버는 지금처럼 동작하고, 나중에 키를 넣어도 쓰고 있던 센터가 막히지 않는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 자동결제_키가_없는_서버에서_만든_센터는_결제_없이_이용하고_나중에_키를_넣어도_이용한다()
    {
        $center = $this->createCenterByOwner();

        $this->assertSame(1, (int) $center->subscription->is_exempt);

        $this->enableBilling();
        $this->assertTrue($center->fresh()->isUsable());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용할_수_있는지는_상태와_결제한_기간으로_정하고_목록_조건도_같다()
    {
        $this->enableBilling();
        $center = $this->createCenterByOwner();

        $cases = [
            [['status' => SubscriptionStatus::PENDING], false],
            [['status' => SubscriptionStatus::ACTIVE, 'period_ended_on' => '2027-01-19'], true],
            // 결제일 아침에는 결제한 기간이 어제 끝났지만 아직 결제하기 전이다
            [['status' => SubscriptionStatus::ACTIVE, 'period_ended_on' => '2026-12-19'], true],
            [['status' => SubscriptionStatus::PAST_DUE, 'period_ended_on' => '2026-12-19'], true],
            [['status' => SubscriptionStatus::CANCEL_RESERVED, 'period_ended_on' => '2026-12-20'], true],
            [['status' => SubscriptionStatus::CANCEL_RESERVED, 'period_ended_on' => '2026-12-19'], false],
            [['status' => SubscriptionStatus::ENDED, 'period_ended_on' => '2027-01-19'], false],
            [['status' => SubscriptionStatus::ENDED, 'is_exempt' => 1], true],
            [['status' => SubscriptionStatus::PENDING, 'is_exempt' => 1], true],
        ];

        foreach ($cases as [$values, $isUsable]) {
            $center->subscription()->update(['is_exempt' => 0, 'period_ended_on' => null, ...$values]);

            $this->assertSame($isUsable, $center->fresh()->isUsable(), json_encode($values));
            $this->assertSame($isUsable, Center::query()->whereUsable()->whereKey($center->id)->exists(), json_encode($values));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 빌링키는_암호화해_저장하고_모델을_배열로_바꿔도_나오지_않는다()
    {
        $this->enableBilling();
        $subscription = $this->createCenterByOwner()->subscription;

        $subscription->update(['billing_key' => 'billing-key-1']);

        $this->assertSame('billing-key-1', CenterSubscription::query()->find($subscription->id)->billing_key);
        $this->assertStringNotContainsString('billing-key-1', DB::table('center_subscriptions')->where('id', $subscription->id)->value('billing_key'));
        $this->assertArrayNotHasKey('billing_key', $subscription->fresh()->toArray());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제는_빌링키_주소로_구매자와_금액과_주문번호를_보내고_주문번호를_멱등키로_쓴다()
    {
        $this->enableBilling();
        Http::fake(['api.tosspayments.com/*' => Http::response(['status' => 'DONE'])]);

        TossBilling::charge('Z_key/with=mark', 'customer-1', 174900, 'SB01', 'PROT 이용요금');

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.tosspayments.com/v1/billing/Z_key%2Fwith%3Dmark'
            && $request->data() === ['customerKey' => 'customer-1', 'amount' => 174900, 'orderId' => 'SB01', 'orderName' => 'PROT 이용요금']
            && $request->hasHeader('Idempotency-Key', 'billing-SB01')
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode(self::SECRET_KEY . ':')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 카드_등록은_인증_키로_빌링키를_발급받는다()
    {
        $this->enableBilling();
        Http::fake(['api.tosspayments.com/*' => Http::response([
            'billingKey' => 'billing-key-1',
            'card' => ['issuerCode' => '41', 'number' => '43301234****123*'],
        ])]);

        $billing = TossBilling::issue('auth-key-1', 'customer-1');

        $this->assertSame('billing-key-1', $billing['billingKey']);
        $this->assertSame(['신한카드', '43301234****123*'], [TossBilling::getCardCompany($billing), TossBilling::getCardNumber($billing)]);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === 'https://api.tosspayments.com/v1/billing/authorizations/issue'
            && $request->data() === ['authKey' => 'auth-key-1', 'customerKey' => 'customer-1']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 표에_없는_카드사_코드는_코드를_그대로_쓴다()
    {
        $this->assertSame('9Z', TossBilling::getCardCompany(['card' => ['issuerCode' => '9Z', 'number' => '1']]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 주문번호로_조회해_토스에_없는_결제면_null_이고_다른_오류는_그대로_난다()
    {
        $this->enableBilling();
        Http::fakeSequence('api.tosspayments.com/v1/payments/orders/SB01')
            ->push(['status' => 'DONE', 'orderId' => 'SB01'])
            ->push(['code' => 'NOT_FOUND_PAYMENT', 'message' => '존재하지 않는 결제 정보 입니다.'], 404)
            ->push(['code' => 'UNAUTHORIZED_KEY', 'message' => '인증되지 않은 시크릿 키 혹은 클라이언트 키 입니다.'], 401);

        $this->assertSame('DONE', TossBilling::findByOrderId('SB01')['status']);
        $this->assertNull(TossBilling::findByOrderId('SB01'));
        $this->assertSame('UNAUTHORIZED_KEY', $this->getTossException(fn () => TossBilling::findByOrderId('SB01'))->tossCode);
    }

    // 토스 레퍼런스는 빈 본문, 연동 가이드는 JSON 본문을 성공 응답으로 적어 둘 다 받는다
    #[\PHPUnit\Framework\Attributes\Test]
    public function 빌링키_삭제는_성공_응답에_본문이_없어도_끝난다()
    {
        $this->enableBilling();
        Http::fakeSequence('api.tosspayments.com/v1/billing/billing-key-1')
            ->push('', 200)
            ->push(['billingKey' => 'billing-key-1']);

        TossBilling::delete('billing-key-1');
        TossBilling::delete('billing-key-1');

        Http::assertSentCount(2);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'DELETE');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 결제_오류를_카드_거절과_결과를_모르는_실패와_설정_오류로_나눈다()
    {
        $this->enableBilling();

        // [HTTP 상태, 토스 오류 코드, 결제됐는지 모르는지, 우리 쪽 설정 오류인지]
        $cases = [
            // 토스 문서의 자동결제 승인 오류 표에서 카드 때문에 나는 오류 (12-14)
            [403, 'REJECT_CARD_PAYMENT', false, false],
            [403, 'REJECT_ACCOUNT_PAYMENT', false, false],
            [403, 'REJECT_CARD_COMPANY', false, false],
            [403, 'EXCEED_MAX_AUTH_COUNT', false, false],
            [403, 'KYC_BLOCKED', false, false],
            [400, 'INVALID_STOPPED_CARD', false, false],
            [400, 'INVALID_REJECT_CARD', false, false],
            [400, 'INVALID_CARD_EXPIRATION', false, false],
            [400, 'INVALID_CARD_NUMBER', false, false],
            [400, 'INVALID_CARD_LOST_OR_STOLEN', false, false],
            [400, 'INVALID_BILL_KEY_REQUEST', false, false],
            [400, 'NOT_SUPPORTED_CARD_TYPE', false, false],
            [400, 'NOT_REGISTERED_CARD_COMPANY', false, false],
            [500, 'FAILED_INTERNAL_SYSTEM_PROCESSING', true, false],
            [409, 'IDEMPOTENT_REQUEST_PROCESSING', true, false],
            [400, 'DUPLICATED_ORDER_ID', true, false],
            [400, 'ALREADY_PROCESSING_REQUEST', true, false],
            [404, 'NOT_FOUND_BILLING', false, false],
            [404, 'NOT_FOUND_MERCHANT', false, true],
            [401, 'UNAUTHORIZED_KEY', false, true],
            [429, 'TOO_MANY_REQUESTS', false, true],
            [400, 'NOT_SUPPORTED_METHOD', false, true],
            [400, 'INVALID_REQUEST', false, true],
            [400, 'NOT_MATCHES_CUSTOMER_KEY', false, true],
            [400, 'BELOW_MINIMUM_AMOUNT', false, true],
            [403, 'INCORRECT_BASIC_AUTH_FORMAT', false, true],
            [403, null, false, true],
        ];

        foreach ($cases as [$httpStatus, $tossCode, $isResultUnknown, $isConfigurationError]) {
            $exception = new TossPaymentException('결제 실패', $tossCode, $httpStatus);

            $this->assertSame($isResultUnknown, TossBilling::isResultUnknown($exception), "{$httpStatus} {$tossCode}");
            // 결과를 모르는 실패는 설정 오류인지 보지 않는다
            if (!$isResultUnknown) {
                $this->assertSame($isConfigurationError, TossBilling::isConfigurationError($exception), "{$httpStatus} {$tossCode}");
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스의_문구와_오류_코드와_HTTP_상태를_예외에_담는다()
    {
        $this->enableBilling();
        Http::fake(['api.tosspayments.com/*' => Http::response(['code' => 'REJECT_CARD_PAYMENT', 'message' => '한도초과 혹은 잔액부족으로 결제에 실패했습니다.'], 403)]);

        $exception = $this->getTossException(fn () => TossBilling::charge('billing-key-1', 'customer-1', 1000, 'SB01', 'PROT 이용요금'));

        $this->assertSame(['한도초과 혹은 잔액부족으로 결제에 실패했습니다.', 'REJECT_CARD_PAYMENT', 403], [$exception->getMessage(), $exception->tossCode, $exception->httpStatus]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 토스에_연결하지_못하면_결과를_모르는_실패다()
    {
        $this->enableBilling();
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $exception = $this->getTossException(fn () => TossBilling::charge('billing-key-1', 'customer-1', 1000, 'SB01', 'PROT 이용요금'));

        $this->assertInstanceOf(TossConnectionException::class, $exception);
        $this->assertTrue(TossBilling::isResultUnknown($exception));
    }
}
