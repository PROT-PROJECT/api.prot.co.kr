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

trait CreatesSubscriptions
{
    protected array $tossCharges = [];

    protected array $tossIssues = [];

    protected array $tossCancels = [];

    protected array $tossDeletes = [];

    protected array $requestedCharges = [];

    protected array $tossPayments = [];

    protected Sms $sms;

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

    protected function rejectCard(): Closure
    {
        return fn () => Http::response(['code' => 'REJECT_CARD_PAYMENT', 'message' => '한도초과 혹은 잔액부족으로 결제에 실패했습니다.'], 403);
    }

    protected function loseTossAnswer(bool $isPaid): Closure
    {
        return function (HttpRequest $request) use ($isPaid) {
            if ($isPaid) {
                $this->payToss($request);
            }

            throw new ConnectionException('timeout');
        };
    }

    protected function failToss(): Closure
    {
        return fn () => Http::response(['code' => 'FAILED_INTERNAL_SYSTEM_PROCESSING', 'message' => '내부 시스템 처리 작업이 실패했습니다.'], 500);
    }

    protected function failPushes(): void
    {
        $this->app->instance(Fcm::class, new class extends Fcm {
            public function send(string $token, string $title, string $body, string $url, ?int $notificationId = null, ?int $centerId = null): bool
            {
                throw new RuntimeException('푸시를 보내지 못했습니다.');
            }
        });
    }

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

    protected function runChargesOn(string $date): void
    {
        Carbon::setTestNow("{$date} 10:00:00");
        $this->artisan('subscriptions:charge')->assertSuccessful();
    }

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
