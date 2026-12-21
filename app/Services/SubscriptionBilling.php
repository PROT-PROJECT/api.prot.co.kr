<?php

namespace App\Services;

use App\Enums\NotificationType;
use App\Enums\SubscriptionEndReason;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\TossPaymentException;
use App\Jobs\CloseEndedCenter;
use App\Jobs\DeleteTossBillingKey;
use App\Jobs\ReassignCenterTrainers;
use App\Models\CenterSubscription;
use App\Models\Notice;
use App\Models\SubscriptionPayment;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

class SubscriptionBilling
{
    const RETRY_MAX_COUNT = 3;

    const WAITING_EXPIRE_MINUTES = 60;

    const ORDER_NAME = 'PROT 이용요금';

    const NOT_FOUND_MESSAGE = '토스페이먼츠에 결제된 내역이 없습니다.';

    public function __construct(private readonly Sms $sms)
    {
    }

    public function chargeScheduled(int $subscriptionId): void
    {
        $payment = DB::transaction(function () use ($subscriptionId) {
            $subscription = $this->lock($subscriptionId);
            $isChargeable = CenterSubscription::query()->whereKey($subscriptionId)->whereChargeable()->exists();

            return $isChargeable && !$subscription->hasConfirmingPayment() ? $this->openPayment($subscription, true) : null;
        });

        if ($payment !== null) {
            $this->pay($payment);
        }
    }

    public function chargeNow(int $subscriptionId, ?array $agreedTerms): SubscriptionPayment|string
    {
        $payment = DB::transaction(function () use ($subscriptionId, $agreedTerms) {
            $subscription = $this->lock($subscriptionId);
            $rejectedMessage = $subscription->getPaymentRejectedMessage($agreedTerms);

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            if ($subscription->getNewBillingDay() !== null) {
                $subscription->update(['terms_agreed_at' => now()->format('Y-m-d H:i:s')]);
            }

            return $this->openPayment($subscription, false);
        });

        if ($payment instanceof SubscriptionPayment) {
            $this->pay($payment);

            return $payment->refresh();
        }

        return $payment;
    }

    public function registerCard(CenterSubscription $subscription, string $authKey, ?array $agreedTerms): SubscriptionPayment|string|null
    {
        $rejectedMessage = $subscription->getCardRejectedMessage($agreedTerms);

        if ($rejectedMessage !== null) {
            return $rejectedMessage;
        }

        $billing = TossBilling::issue($authKey, $subscription->customer_key);

        $rejectedMessage = DB::transaction(function () use ($subscription, $billing, $agreedTerms) {
            $subscription = $this->lock($subscription->id);
            $rejectedMessage = $subscription->getCardRejectedMessage($agreedTerms);

            if ($rejectedMessage !== null) {
                $this->deleteBillingKey($billing['billingKey']);

                return $rejectedMessage;
            }

            $this->deleteBillingKey($subscription->billing_key);
            $subscription->update([
                'billing_key' => $billing['billingKey'],
                'card_company' => TossBilling::getCardCompany($billing),
                'card_number' => TossBilling::getCardNumber($billing),
            ]);

            return null;
        });

        return $rejectedMessage ?? ($subscription->refresh()->needsPayment() ? $this->chargeNow($subscription->id, $agreedTerms) : null);
    }

    public function cancel(CenterSubscription $subscription, bool $isByAdmin = false): ?string
    {
        return DB::transaction(function () use ($subscription, $isByAdmin) {
            $subscription = $this->lock($subscription->id);
            $rejectedMessage = $subscription->getCancelRejectedMessage($isByAdmin);

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            $subscription->update(['cancel_requested_at' => now()->format('Y-m-d H:i:s')]);

            if ($subscription->isExempt() || $subscription->isPeriodEnded()) {
                $this->notifyCenter($subscription, '이용 종료 안내', 'PROT 이용이 종료되었어요. 헬스장과 관련된 정보는 삭제될 예정이에요.');
                $this->end($subscription, SubscriptionEndReason::CANCELED);

                return null;
            }

            $subscription->update(['status' => SubscriptionStatus::CANCEL_RESERVED, 'next_charge_on' => null]);
            $endedOn = Carbon::parse($subscription->period_ended_on)->format('Y년 n월 j일');
            $this->notifyCenter($subscription, '이용 종료 안내', "{$endedOn}까지 이용하실 수 있어요. 이용이 끝나면 헬스장과 관련된 정보는 삭제될 예정이에요.");

            return null;
        });
    }

    public function undoCancel(CenterSubscription $subscription): ?string
    {
        return DB::transaction(function () use ($subscription) {
            $subscription = $this->lock($subscription->id);

            if ($subscription->status !== SubscriptionStatus::CANCEL_RESERVED || $subscription->isPeriodEnded()) {
                return CenterSubscription::CANCEL_NOT_UNDOABLE_MESSAGE;
            }

            $this->restore($subscription);

            return null;
        });
    }

    public function endCanceled(int $subscriptionId): void
    {
        DB::transaction(function () use ($subscriptionId) {
            $subscription = $this->lock($subscriptionId);

            if ($subscription->isCancelExpired()) {
                $this->end($subscription, SubscriptionEndReason::CANCELED);
            }
        });
    }

    public function updateTerms(CenterSubscription $subscription, array $terms): ?string
    {
        return DB::transaction(function () use ($subscription, $terms) {
            $subscription = $this->lock($subscription->id);
            $monthlyPrice = array_key_exists('monthly_price', $terms) ? $terms['monthly_price'] : $subscription->getEnteredPrice();
            $monthlyPrice = $monthlyPrice === null ? null : (int) $monthlyPrice;
            $isExempt = (int) ($terms['is_exempt'] ?? $subscription->is_exempt) === 1;
            $rejectedMessage = $subscription->getTermsRejectedMessage($monthlyPrice, $isExempt);

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            if ($isExempt !== $subscription->isExempt()) {
                $isExempt ? $this->startExemption($subscription) : $this->stopExemption($subscription);
            }

            if ($monthlyPrice !== $subscription->getEnteredPrice()) {
                $this->changePrice($subscription, $monthlyPrice);
            }

            return null;
        });
    }

    public function refund(SubscriptionPayment $payment, int $refundAmount, string $refundReason): ?string
    {
        return DB::transaction(function () use ($payment, $refundAmount, $refundReason) {
            $payment = SubscriptionPayment::query()->lockForUpdate()->findOrFail($payment->id);
            $rejectedMessage = $payment->getRefundRejectedMessage() ?? ($refundAmount > $payment->amount ? SubscriptionPayment::REFUND_EXCEEDED_MESSAGE : null);

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            $payment->update([
                'status' => SubscriptionPaymentStatus::REFUNDED,
                'refund_amount' => $refundAmount,
                'refund_reason' => $refundReason,
                'refunded_at' => now()->format('Y-m-d H:i:s'),
            ]);

            TossBilling::cancel($payment->toss_payment_key, $refundReason, $refundAmount);

            return null;
        });
    }

    public function stopBilling(CenterSubscription $subscription): void
    {
        $this->removeCard($subscription);
        $subscription->update(['monthly_price' => null]);
    }

    public function confirm(int $paymentId): void
    {
        $payment = SubscriptionPayment::query()->findOrFail($paymentId);
        $tossPayment = TossBilling::findByOrderId($payment->order_id);

        match (true) {
            $tossPayment === null, in_array($tossPayment['status'], TossPayments::ENDED_STATUSES, true) => $this->fail($paymentId, null),
            $tossPayment['status'] === TossPayments::DONE_STATUS => $this->complete($paymentId, $tossPayment),
            in_array($tossPayment['status'], TossPayments::WAITING_STATUSES, true) => Carbon::parse($payment->created_at)->addMinutes(self::WAITING_EXPIRE_MINUTES)->isFuture() ? null : $this->fail($paymentId, null),
        };
    }

    private function lock(int $subscriptionId): CenterSubscription
    {
        return CenterSubscription::query()->lockForUpdate()->findOrFail($subscriptionId);
    }

    private function openPayment(CenterSubscription $subscription, bool $isScheduled): SubscriptionPayment
    {
        if ($subscription->billing_key === null || !TossBilling::isEnabled()) {
            throw new LogicException("빌링키나 자동결제 시크릿 키가 없어 결제할 수 없는 구독입니다: {$subscription->id}");
        }

        [$startedOn, $endedOn] = $subscription->getNextPeriod();

        $payment = $subscription->payments()->create([
            'order_id' => SubscriptionPayment::generateOrderId(),
            'is_scheduled' => $isScheduled ? 1 : 0,
            'period_started_on' => $startedOn,
            'period_ended_on' => $endedOn,
            ...SubscriptionPayment::getAmountsOf($subscription->getSupplyAmountOn($startedOn)),
            'status' => SubscriptionPaymentStatus::CONFIRMING,
            'card_company' => $subscription->card_company,
            'card_number' => $subscription->card_number,
        ]);

        return $payment->setRelation('subscription', $subscription);
    }

    private function pay(SubscriptionPayment $payment): void
    {
        $subscription = $payment->subscription;

        try {
            $tossPayment = TossBilling::charge($subscription->billing_key, $subscription->customer_key, $payment->amount, $payment->order_id, self::ORDER_NAME);
        } catch (TossPaymentException $exception) {
            if (!TossBilling::isResultUnknown($exception)) {
                $this->fail($payment->id, $exception);
            }

            return;
        }

        if ($tossPayment['status'] === TossPayments::DONE_STATUS) {
            $this->complete($payment->id, $tossPayment);
        }
    }

    private function complete(int $paymentId, array $tossPayment): void
    {
        $this->finish($paymentId, function (CenterSubscription $subscription, SubscriptionPayment $payment) use ($tossPayment) {
            $payment->update([
                'status' => SubscriptionPaymentStatus::PAID,
                'toss_payment_key' => $tossPayment['paymentKey'],
                'receipt_url' => data_get($tossPayment, 'receipt.url'),
                'card_approval_number' => data_get($tossPayment, 'card.approveNo'),
                'paid_at' => Carbon::parse($tossPayment['approvedAt'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
            ]);

            $this->prepareOpening($subscription);
            $subscription->update([
                'status' => SubscriptionStatus::ACTIVE,
                'is_exempt' => 0,
                'billing_day' => $subscription->isRenewing() ? $subscription->billing_day : Carbon::parse($payment->period_started_on)->day,
                'period_started_on' => $payment->period_started_on,
                'period_ended_on' => $payment->period_ended_on,
                'next_charge_on' => Carbon::parse($payment->period_ended_on)->addDay()->toDateString(),
                'retry_count' => 0,
                'cancel_requested_at' => null,
                'ended_at' => null,
                'end_reason' => null,
                ...($subscription->isScheduledPriceApplied($payment->period_started_on) ? $subscription->getScheduledPriceValues() : []),
            ]);
        });
    }

    private function fail(int $paymentId, ?TossPaymentException $exception): void
    {
        $isConfigurationError = $exception !== null && TossBilling::isConfigurationError($exception);

        if ($isConfigurationError) {
            report($exception);
        }

        $this->finish($paymentId, function (CenterSubscription $subscription, SubscriptionPayment $payment) use ($exception, $isConfigurationError) {
            $payment->update([
                'status' => SubscriptionPaymentStatus::FAILED,
                'failure_code' => $exception?->tossCode,
                'failure_message' => $exception === null ? self::NOT_FOUND_MESSAGE : Str::substr($exception->getMessage(), 0, SubscriptionPayment::FAILURE_MESSAGE_MAX_LENGTH),
            ]);

            if ((int) $payment->is_scheduled === 0) {
                return;
            }

            if ($exception === null || $isConfigurationError) {
                $subscription->update(['next_charge_on' => today()->addDay()->toDateString()]);

                return;
            }

            $this->countFailure($subscription, $payment);
        });
    }

    private function countFailure(CenterSubscription $subscription, SubscriptionPayment $payment): void
    {
        $isFirstFailure = $subscription->status === SubscriptionStatus::ACTIVE;
        $retryCount = $isFirstFailure ? 0 : $subscription->retry_count + 1;
        $centerName = $subscription->center->name;

        if ($retryCount >= self::RETRY_MAX_COUNT) {
            $this->sendSms($subscription, "[PROT] {$centerName}의 이용요금이 결제되지 않아 구독 갱신이 중단되었습니다. 대표 웹에서 카드를 다시 등록하시면 이어서 이용하실 수 있습니다.");
            $this->notifyCenter($subscription, '이용 종료 안내', 'PROT 이용이 종료되었어요. 자세한 내용은 헬스장에 문의해주세요.');
            $this->end($subscription, SubscriptionEndReason::PAYMENT_FAILED);

            return;
        }

        $subscription->update([
            'status' => SubscriptionStatus::PAST_DUE,
            'retry_count' => $retryCount,
            'next_charge_on' => today()->addDay()->toDateString(),
        ]);

        if ($isFirstFailure) {
            $amount = number_format($payment->amount);
            $this->sendSms($subscription, "[PROT] {$centerName}의 이용요금 {$amount}원이 결제되지 않았습니다. 사유: {$payment->failure_message} 내일부터 3일 동안 하루 한 번 다시 결제합니다. 대표 웹 설정의 요금 결제에서 카드를 변경하실 수 있습니다.");
        }
    }

    private function end(CenterSubscription $subscription, string $endReason): void
    {
        $this->removeCard($subscription);

        $subscription->update([
            'status' => SubscriptionStatus::ENDED,
            'is_exempt' => 0,
            'next_charge_on' => null,
            'retry_count' => 0,
            'ended_at' => now()->format('Y-m-d H:i:s'),
            'end_reason' => $endReason,
            ...($subscription->scheduled_price_on !== null ? $subscription->getScheduledPriceValues() : []),
        ]);

        $this->runAfterCommit(fn () => CloseEndedCenter::dispatch($subscription->center_id));
    }

    private function prepareOpening(CenterSubscription $subscription): void
    {
        if ($subscription->isUsable()) {
            return;
        }

        Notice::skipMissedPushes($subscription->center_id);
        $this->runAfterCommit(fn () => ReassignCenterTrainers::dispatch($subscription->center_id));
    }

    private function restore(CenterSubscription $subscription): void
    {
        $subscription->update([
            'status' => SubscriptionStatus::ACTIVE,
            'cancel_requested_at' => null,
            'next_charge_on' => $subscription->getNextBillingOn()->toDateString(),
        ]);

        $this->notifyRestored($subscription);
    }

    private function stopExemption(CenterSubscription $subscription): void
    {
        $subscription->update(['is_exempt' => 0]);

        if (! $subscription->isUsable()) {
            $this->runAfterCommit(fn () => ReassignCenterTrainers::dispatch($subscription->center_id));
        }
    }

    private function startExemption(CenterSubscription $subscription): void
    {
        $isCancelReserved = $subscription->status === SubscriptionStatus::CANCEL_RESERVED;

        $this->prepareOpening($subscription);
        $this->removeCard($subscription);

        $subscription->update([
            'is_exempt' => 1,
            'status' => SubscriptionStatus::PENDING,
            'billing_day' => null,
            'period_started_on' => null,
            'period_ended_on' => null,
            'next_charge_on' => null,
            'retry_count' => 0,
            'cancel_requested_at' => null,
            'ended_at' => null,
            'end_reason' => null,
            ...($subscription->scheduled_price_on !== null ? $subscription->getScheduledPriceValues() : []),
        ]);

        if ($isCancelReserved) {
            $this->notifyRestored($subscription);
        }
    }

    private function changePrice(CenterSubscription $subscription, ?int $monthlyPrice): void
    {
        $centerName = $subscription->center->name;
        $priceText = '월 ' . number_format((int) $monthlyPrice) . '원(부가세 별도)';

        if (!$subscription->isPaying()) {
            $isFirstPrice = $subscription->monthly_price === null;
            $subscription->update(['monthly_price' => $monthlyPrice]);

            if ($monthlyPrice !== null) {
                $this->sendSms($subscription, $isFirstPrice
                    ? "[PROT] {$centerName}의 이용요금이 {$priceText}으로 등록되었습니다. 대표 웹 설정의 요금 결제에서 카드를 등록해주세요."
                    : "[PROT] {$centerName}의 이용요금이 {$priceText}으로 변경되었습니다.");
            }

            return;
        }

        if ($monthlyPrice === $subscription->monthly_price) {
            $subscription->update(['scheduled_monthly_price' => null, 'scheduled_price_on' => null]);
            $this->sendSms($subscription, "[PROT] {$centerName}의 이용요금 변경이 취소되어 지금과 같이 {$priceText}으로 결제됩니다.");

            return;
        }

        $changeOn = $subscription->getPriceChangeOn();
        $subscription->update(['scheduled_monthly_price' => $monthlyPrice, 'scheduled_price_on' => $changeOn]);
        $this->sendSms($subscription, "[PROT] {$centerName}의 이용요금이 " . Carbon::parse($changeOn)->format('Y년 n월 j일') . " 결제부터 {$priceText}으로 변경됩니다.");
    }

    private function removeCard(CenterSubscription $subscription): void
    {
        $this->deleteBillingKey($subscription->billing_key);

        $subscription->update([
            'billing_key' => null,
            'card_company' => null,
            'card_number' => null,
        ]);
    }

    private function deleteBillingKey(?string $billingKey): void
    {
        if ($billingKey !== null) {
            $this->runAfterCommit(fn () => DeleteTossBillingKey::dispatch($billingKey));
        }
    }

    private function finish(int $paymentId, Closure $apply): void
    {
        $subscriptionId = SubscriptionPayment::query()->findOrFail($paymentId)->center_subscription_id;

        DB::transaction(function () use ($paymentId, $subscriptionId, $apply) {
            $subscription = $this->lock($subscriptionId);
            $payment = SubscriptionPayment::query()
                ->where('status', SubscriptionPaymentStatus::CONFIRMING)
                ->lockForUpdate()
                ->find($paymentId);

            if ($payment !== null) {
                $apply($subscription, $payment);
            }
        });
    }

    private function notifyRestored(CenterSubscription $subscription): void
    {
        $this->notifyCenter($subscription, '계속 이용 안내', '이용 종료가 취소되어 계속 이용하실 수 있어요.');
    }

    private function notifyCenter(CenterSubscription $subscription, string $title, string $message): void
    {
        $center = $subscription->center;

        foreach ([$subscription->getNoticeUsers(), $subscription->getNoticeTrainers()] as $accounts) {
            $this->runAfterCommit(fn () => Notifier::send($accounts, NotificationType::CENTER_USAGE, "{$center->name} {$title}", $message, $center));
        }
    }

    private function sendSms(CenterSubscription $subscription, string $message): void
    {
        $owner = $subscription->center->owner;

        if (!$owner->trashed()) {
            $this->runAfterCommit(fn () => $this->sms->send([$owner->contact], $message));
        }
    }

    private function runAfterCommit(Closure $task): void
    {
        DB::afterCommit(function () use ($task) {
            try {
                $task();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
