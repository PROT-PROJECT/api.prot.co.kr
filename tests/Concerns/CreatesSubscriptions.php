<?php

namespace Tests\Concerns;

use App\Enums\SubscriptionStatus;
use App\Models\Center;
use App\Models\CenterSubscription;
use App\Models\Owner;
use App\Models\SubscriptionPayment;
use App\Services\Fcm;
use App\Services\Sms;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/*
 * 센터 이용요금 테스트의 구독과 토스페이먼츠 자동결제 흉내 (SubscriptionPaymentsTest, OwnerSubscriptionsTest, SubscriptionCancelsTest, UnusableCentersTest, AdminSubscriptionsTest).
 * 토스 답은 $tossCharges(결제), $tossIssues(카드 등록), $tossCancels(환불), $tossDeletes(빌링키 삭제)에 넣은 순서대로 하나씩 쓰고, 비어 있으면 성공이다
 */
trait CreatesSubscriptions
{
    protected array $tossCharges = [];

    protected array $tossIssues = [];

    protected array $tossCancels = [];

    protected array $tossDeletes = [];

    // 토스가 받은 결제 요청. 답을 잃은 요청은 Http::recorded 에 남지 않아 따로 적는다
    protected array $requestedCharges = [];

    // 토스에서 결제된 주문 (주문번호 => 토스 Payment 객체). 주문번호로 조회하면 이 결제를 돌려주고 없으면 404 다
    protected array $tossPayments = [];

    protected Sms $sms;

    // 자동결제 키를 넣고 토스 API 와 문자를 흉내 낸다
    protected function fakeBilling(): void
    {
        config(['services.toss_billing.secret_key' => 'test_sk_prot']);

        Http::preventStrayRequests();
        Http::fake(fn (HttpRequest $request) => Str::startsWith($request->url(), 'https://api.tosspayments.com/') ? $this->answerToss($request) : null);

        $this->sms = new class extends Sms {
            public array $sentMessages = [];

            public function send(array $contacts, string $message): void
            {
                foreach ($contacts as $contact) {
                    $this->sentMessages[] = [$contact, $message];
                }
            }
        };
        $this->app->instance(Sms::class, $this->sms);
    }

    private function answerToss(HttpRequest $request)
    {
        $path = Str::after($request->url(), 'https://api.tosspayments.com/v1/');

        return match (true) {
            $path === 'billing/authorizations/issue' => $this->takeTossAnswer($this->tossIssues, $request, fn () => Http::response([
                'customerKey' => $request['customerKey'],
                'billingKey' => "billing-key-of-{$request['authKey']}",
                'card' => ['issuerCode' => '41', 'number' => '43301234****123*'],
            ])),
            Str::startsWith($path, 'billing/') && $request->method() === 'DELETE' => $this->takeTossAnswer($this->tossDeletes, $request, fn () => Http::response('', 200)),
            Str::startsWith($path, 'billing/') => $this->answerTossCharge($request),
            Str::startsWith($path, 'payments/orders/') => $this->findTossPayment(Str::after($path, 'payments/orders/')),
            Str::endsWith($path, '/cancel') => $this->takeTossAnswer($this->tossCancels, $request, fn () => Http::response(['status' => 'CANCELED'])),
        };
    }

    private function answerTossCharge(HttpRequest $request)
    {
        $this->requestedCharges[] = $request;

        return $this->takeTossAnswer($this->tossCharges, $request, fn () => Http::response($this->payToss($request)));
    }

    private function takeTossAnswer(array &$answers, HttpRequest $request, Closure $success)
    {
        $answer = array_shift($answers) ?? $success;

        return $answer instanceof Closure ? $answer($request) : $answer;
    }

    private function findTossPayment(string $orderId)
    {
        return isset($this->tossPayments[$orderId])
            ? Http::response($this->tossPayments[$orderId])
            : Http::response(['code' => 'NOT_FOUND_PAYMENT', 'message' => '존재하지 않는 결제 정보 입니다.'], 404);
    }

    // 토스에서 이 결제 요청이 승인됐다
    protected function payToss(HttpRequest $request): array
    {
        return $this->tossPayments[$request['orderId']] = [
            'paymentKey' => "payment-key-{$request['orderId']}",
            'orderId' => $request['orderId'],
            'status' => 'DONE',
            'totalAmount' => $request['amount'],
            'approvedAt' => now()->setTimezone('Asia/Seoul')->toIso8601String(),
            'receipt' => ['url' => "https://dashboard.tosspayments.com/receipt/{$request['orderId']}"],
            'card' => ['issuerCode' => '41', 'number' => '43301234****123*', 'approveNo' => '00000012'],
        ];
    }

    // 카드사가 거절했다
    protected function rejectCard(): Closure
    {
        return fn () => Http::response(['code' => 'REJECT_CARD_PAYMENT', 'message' => '한도초과 혹은 잔액부족으로 결제에 실패했습니다.'], 403);
    }

    // 토스의 답을 받지 못했다. $isPaid 면 토스에서는 승인됐다
    protected function loseTossAnswer(bool $isPaid): Closure
    {
        return function (HttpRequest $request) use ($isPaid) {
            if ($isPaid) {
                $this->payToss($request);
            }

            throw new ConnectionException('timeout');
        };
    }

    // 토스 쪽 장애로 처리하지 못했다
    protected function failToss(): Closure
    {
        return fn () => Http::response(['code' => 'FAILED_INTERNAL_SYSTEM_PROCESSING', 'message' => '내부 시스템 처리 작업이 실패했습니다.'], 500);
    }

    // 기기 푸시를 보내지 못한다. 테스트는 sync 큐라(phpunit.xml) 푸시 작업의 오류가 알림을 넣은 자리로 돌아온다
    protected function failPushes(): void
    {
        $this->app->instance(Fcm::class, new class extends Fcm {
            public function send(string $token, string $title, string $body, string $url, ?int $notificationId = null, ?int $centerId = null): bool
            {
                throw new RuntimeException('푸시를 보내지 못했습니다.');
            }
        });
    }

    // 월 159,000원인 센터의 구독. 처음에는 카드를 등록하기 전(도입 대기)이다
    protected function createSubscription(array $attributes = [], array $centerAttributes = []): CenterSubscription
    {
        $center = Center::factory()->create([
            'name' => '스트롱핏 강남점',
            'owner_id' => fn () => Owner::factory()->create(['contact' => '01011112222']),
            ...$centerAttributes,
        ]);
        $center->owner->update(['center_id' => $center->id]);
        $center->subscription()->update(['is_exempt' => 0, 'monthly_price' => 159000]);

        $subscription = $center->subscription()->sole();
        $subscription->update($attributes);

        return $subscription;
    }

    // 이 날 첫 결제를 마친 센터의 구독
    protected function createActiveSubscription(string $paidOn, array $attributes = [], array $centerAttributes = []): CenterSubscription
    {
        $nextBillingOn = CenterSubscription::getBillingDateAfter(Carbon::parse($paidOn), Carbon::parse($paidOn)->day);

        return $this->createSubscription([
            'status' => SubscriptionStatus::ACTIVE,
            'billing_key' => 'billing-key-1',
            'card_company' => '신한카드',
            'card_number' => '43301234****123*',
            'billing_day' => Carbon::parse($paidOn)->day,
            'period_started_on' => $paidOn,
            'period_ended_on' => $nextBillingOn->copy()->subDay()->toDateString(),
            'next_charge_on' => $nextBillingOn->toDateString(),
            'terms_agreed_at' => "{$paidOn} 09:00:00",
            ...$attributes,
        ], $centerAttributes);
    }

    // 이 날 10시의 정기결제 명령
    protected function runChargesOn(string $date): void
    {
        Carbon::setTestNow("{$date} 10:00:00");
        $this->artisan('subscriptions:charge')->assertSuccessful();
    }

    // 이용 기간과 다음 결제 시도일
    protected function assertPeriod(CenterSubscription $subscription, string $startedOn, string $endedOn, string $nextChargeOn): void
    {
        $freshSubscription = $subscription->fresh();

        $this->assertSame(
            [$startedOn, $endedOn, $nextChargeOn],
            [$freshSubscription->period_started_on, $freshSubscription->period_ended_on, $freshSubscription->next_charge_on],
        );
    }

    protected function countTossCharges(): int
    {
        return count($this->requestedCharges);
    }

    // 토스에서 삭제한 빌링키
    protected function getDeletedBillingKeys(): array
    {
        return Http::recorded(fn (HttpRequest $request) => $request->method() === 'DELETE')
            ->map(fn (array $pair) => rawurldecode(Str::afterLast($pair[0]->url(), '/')))
            ->values()
            ->all();
    }

    protected function getLastPayment(CenterSubscription $subscription): SubscriptionPayment
    {
        return $subscription->payments()->orderByDesc('id')->firstOrFail();
    }
}
