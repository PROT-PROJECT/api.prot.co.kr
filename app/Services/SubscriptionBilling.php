<?php

namespace App\Services;

use App\Services\Notifier;
use App\Enums\NotificationType;
use App\Enums\SubscriptionEndReason;
use App\Enums\SubscriptionPaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\TossPaymentException;
use App\Jobs\CloseEndedCenter;
use App\Jobs\DeleteTossBillingKey;
use App\Jobs\ReassignCenterTrainers;
use App\Models\Center;
use App\Models\CenterContract;
use App\Models\CenterSubscription;
use App\Models\Notice;
use App\Models\Owner;
use App\Models\SubscriptionPayment;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/*
 * 센터 이용요금의 결제, 실패 처리, 이용 종료 (고객 답 12-14, 설계서 17 이용요금.md). 예약 명령, 대표 API, 관리자 API 가 모두 여기를 거친다.
 * 구독을 바꿀 때는 늘 구독 행을 먼저 잠근다 (그다음 결제 행). 트랜잭션의 첫 조회가 잠그는 조회라야 기다리는 사이 바뀐 값을 읽는다.
 *
 * 결제 한 번의 순서 (이중 결제 방지)
 *   1. 구독 행을 잠그고 결제 행을 확인 중(CONFIRMING)으로 저장한 뒤 커밋한다
 *   2. 트랜잭션 밖에서 토스페이먼츠를 부른다 (토스를 기다리는 동안 잠금을 쥐지 않게)
 *   3. 구독 행을 다시 잠그고 결과를 저장한다. 결제됐는지 모르면 확인 중으로 두고 confirm 이 주문번호로 조회해 끝낸다
 * 확인 중인 결제가 있는 동안 새 결제, 카드 변경, 해지, 금액 변경을 받지 않는다 (CenterSubscription::CONFIRMING_MESSAGE)
 *
 * 문자, 알림, 큐 작업은 커밋 뒤에 하고 하나가 실패해도 나머지를 계속한다 (runAfterCommit)
 */
class SubscriptionBilling
{
    // 첫 실패 다음 날부터 하루 한 번씩 다시 결제하는 횟수 (고객 답 12-14)
    const RETRY_MAX_COUNT = 3;

    // 토스가 승인을 기다리는 중이라고 답한 결제를 결제되지 않은 것으로 끝내기까지의 시간(분). 승인하지 않은 결제는 토스가 만료한다
    const WAITING_EXPIRE_MINUTES = 60;

    // 토스페이먼츠 결제창, 영수증, 카드 매출전표에 보이는 상품 이름
    const ORDER_NAME = 'PROT 이용요금';

    const NOT_FOUND_MESSAGE = '토스페이먼츠에 결제된 내역이 없습니다.';

    public function __construct(private readonly Sms $sms)
    {
    }

    // 예약 명령의 정기결제 (subscriptions:charge). 명령이 고른 뒤 해지하거나 결제해서 결제할 것이 없어졌으면 아무것도 하지 않는다
    public function chargeScheduled(int $subscriptionId): void
    {
        $payment = DB::transaction(function () use ($subscriptionId) {
            $subscription = $this->lock($subscriptionId);
            $isChargeable = CenterSubscription::query()->whereKey($subscriptionId)->whereChargeable()->exists();

            if (!$isChargeable || $subscription->hasConfirmingPayment()) {
                return null;
            }

            // 카드가 없는 구독 (센터 대표가 바뀌어 이전 대표의 카드를 끊은 센터). 결제할 수 없으니 결제 실패와 같이 다음 날부터 재시도하고, 마지막까지 카드가 없으면 이용을 끝낸다.
            // 자동결제 시크릿 키가 없는 서버는 카드가 없는 것이 아니라 설정 오류라 아래 openPayment 의 오류로 둔다
            if ($subscription->billing_key === null && TossBilling::isEnabled()) {
                $this->countFailure($subscription, null);

                return null;
            }

            return $this->openPayment($subscription, true);
        });

        if ($payment !== null) {
            $this->pay($payment);
        }
    }

    /*
     * 대표가 화면에서 하는 결제 (첫 결제, 밀린 요금, 이용 종료 뒤 다시 결제). 결제할 수 없으면 거절 문구를, 결제를 요청했으면 그 결제를 돌려준다.
     * $agreedTerms 는 대표가 동의한 결제 조건이다 (CenterSubscription::getAgreementRejectedMessage)
     */
    public function chargeNow(int $subscriptionId, ?array $agreedTerms): SubscriptionPayment|string
    {
        $payment = DB::transaction(function () use ($subscriptionId, $agreedTerms) {
            $subscription = $this->lock($subscriptionId);
            // 잠금 읽기를 먼저 해야 아래 확인이 최신 값을 본다. 거절 문구는 구독 상태의 것이 먼저다
            $isOwnerGone = $this->isNotCurrentOwner($subscription, null);
            $rejectedMessage = $subscription->getPaymentRejectedMessage($agreedTerms)
                ?? ($isOwnerGone ? CenterSubscription::NOT_MY_CENTER_MESSAGE : null);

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

    /*
     * 카드를 등록하거나 바꾼다. 낼 요금이 있으면 이어서 결제하고 그 결제를, 없으면 null 을, 등록할 수 없으면 거절 문구를 돌려준다.
     * 토스페이먼츠가 카드 등록을 거절하면 TossPaymentException 을 던지고 아무것도 바꾸지 않는다.
     * 빌링키를 발급받는 사이 정기결제가 시작됐으면 결제에 쓰는 카드를 바꾸지 않고 새 빌링키를 지운다. $agreedTerms 는 chargeNow 와 같다
     */
    public function registerCard(CenterSubscription $subscription, string $authKey, ?array $agreedTerms, ?int $ownerId = null): SubscriptionPayment|string|null
    {
        $rejectedMessage = $subscription->getCardRejectedMessage($agreedTerms);

        if ($rejectedMessage !== null) {
            return $rejectedMessage;
        }

        $billing = TossBilling::issue($authKey, $subscription->customer_key);

        $rejectedMessage = DB::transaction(function () use ($subscription, $billing, $agreedTerms, $ownerId) {
            $subscription = $this->lock($subscription->id);
            // 카드 등록창이 떠 있는 사이 센터 대표가 바뀌었거나 탈퇴했으면 그 카드를 받지 않는다
            $rejectedMessage = $this->isNotCurrentOwner($subscription, $ownerId)
                ? CenterSubscription::NOT_MY_CENTER_MESSAGE
                : $subscription->getCardRejectedMessage($agreedTerms);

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

    /*
     * 해지 신청 (대표 웹, 프로티가 접수한 해지). 신청할 수 없으면 거절 문구를 돌려준다. 회원과 트레이너에게 바로 안내한다 (고객 답 12-14).
     *   결제한 기간이 남은 센터: 그 기간의 마지막 날까지 이용하고 다음 결제일부터 청구하지 않는다
     *   결제한 기간이 지난 센터(결제일 아침, 다시 결제하는 중)와 결제 없이 이용하는 센터: 바로 이용이 끝난다
     * 이용 기간이 남아도 환불하지 않는다. 환불은 프로티가 따로 확인한다
     */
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

    // 해지 취소. 이용 기간이 남았을 때만 되고 결제일은 그대로다. 취소할 수 없으면 거절 문구를 돌려준다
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

    /*
     * 관리자가 지점의 계약 조건을 등록한다. 등록할 수 없으면 거절 문구를 돌려준다. 저장된 조건과 같으면 아무것도 하지 않아 대표의 동의가 남는다.
     * 조건이 있는 센터는 청구하지 않으므로 결제 없이 이용으로 바꿔 계속 이용하게 한다
     */
    public function registerContract(CenterSubscription $subscription, array $terms, int $adminId): ?string
    {
        return DB::transaction(function () use ($subscription, $terms, $adminId) {
            $subscription = $this->lock($subscription->id);

            // 지점을 확인한 뒤 잠금을 기다리는 사이 삭제됐으면, 삭제한 지점에 계약을 남기지 않고 없는 지점으로 답한다
            Center::query()->sharedLock()->findOrFail($subscription->center_id);

            $rejectedMessage = $subscription->getContractRejectedMessage();

            if ($rejectedMessage !== null) {
                return $rejectedMessage;
            }

            $current = $subscription->contract()->first();

            if ($current?->hasTerms($terms)) {
                return null;
            }

            $this->cancelCurrentContract($subscription);

            if (!$subscription->isExempt()) {
                $this->startExemption($subscription);
            }

            CenterContract::query()->create([...$terms, 'center_id' => $subscription->center_id, 'admin_id' => $adminId]);
            // 월 이용요금이 비어 있으면 대표 웹이 요금 결제 화면을 감춰 동의할 수 없다
            $subscription->update(['monthly_price' => $terms['regular_supply_amount']]);
            $this->sendSms($subscription, "[PROT] {$subscription->center->name}의 이용요금 계약 조건이 등록되었습니다. 대표 웹 설정의 요금 결제에서 금액과 일정을 확인하고 동의해주세요.");

            return null;
        });
    }

    // 관리자가 계약 조건을 취소한다. 결제 없이 이용은 그대로 두고, 요금을 받으려면 관리자가 따로 바꾼다
    public function cancelContract(CenterSubscription $subscription): void
    {
        DB::transaction(fn () => $this->cancelCurrentContract($this->lock($subscription->id)));
    }

    // 대표가 화면에서 본 계약 조건($contractId)에 동의한다. 동의할 수 없으면 거절 문구를 돌려준다
    public function agreeContract(CenterSubscription $subscription, int $contractId, int $ownerId): ?string
    {
        return DB::transaction(function () use ($subscription, $contractId, $ownerId) {
            $subscription = $this->lock($subscription->id);

            // 그사이 삭제한 지점은 내 지점이 아니다
            if ((int) Center::query()->whereKey($subscription->center_id)->sharedLock()->value('owner_id') !== $ownerId) {
                return CenterSubscription::NOT_MY_CENTER_MESSAGE;
            }

            $contract = $subscription->contract()->first();

            if ($contract === null || (int) $contract->id !== $contractId) {
                return CenterContract::CHANGED_MESSAGE;
            }

            if (!$contract->isAgreed()) {
                $contract->update(['agreed_at' => now()->format('Y-m-d H:i:s'), 'agreed_owner_id' => $ownerId]);
            }

            return null;
        });
    }

    private function cancelCurrentContract(CenterSubscription $subscription): void
    {
        $subscription->contract()->update(['canceled_at' => now()->format('Y-m-d H:i:s')]);
    }

    // 해지하고 결제한 기간이 지난 센터의 이용을 끝낸다 (subscriptions:end-canceled). 회원과 트레이너에게는 해지를 신청한 때 안내했다
    public function endCanceled(int $subscriptionId): void
    {
        DB::transaction(function () use ($subscriptionId) {
            $subscription = $this->lock($subscriptionId);

            if ($subscription->isCancelExpired()) {
                $this->end($subscription, SubscriptionEndReason::CANCELED);
            }
        });
    }

    /*
     * 관리자가 월 금액(monthly_price)과 결제 없이 이용(is_exempt)을 바꾼다. 바꿀 수 없으면 거절 문구를 돌려준다.
     * $terms 에 없는 값은 잠근 행의 값을 그대로 둔다. 관리자가 화면을 연 뒤 대표가 첫 결제를 마쳤을 수 있어 화면에 보이던 값으로 채우지 않는다.
     * 저장된 값과 같으면 아무것도 하지 않아 센터 정보만 고쳐 저장해도 문자가 가지 않는다
     */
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

            // 결제 없이 이용으로 바꾸면 예약한 금액이 지금 금액이 되므로 금액보다 먼저 바꾼다
            if ($isExempt !== $subscription->isExempt()) {
                $isExempt ? $this->startExemption($subscription) : $this->stopExemption($subscription);
            }

            if ($monthlyPrice !== $subscription->getEnteredPrice()) {
                $this->changePrice($subscription, $monthlyPrice);
            }

            return null;
        });
    }

    /*
     * 이용요금 환불 (관리자). 환불할 수 없으면 거절 문구를 돌려준다. 이용 기간은 그대로라 이용을 끝내려면 해지를 따로 접수한다.
     * 환불로 남긴 뒤 마지막에 토스페이먼츠 결제를 취소한다. 토스가 거절하면 TossPaymentException 으로 되돌아간다 (PT 결제 환불과 같다)
     */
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

    /*
     * 삭제하는 센터나 탈퇴 처리하는 대표의 센터에서 카드와 월 금액을 지운다. 구독 행을 잠근 트랜잭션 안에서 부른다 (Admin\CenterController, Admin\OwnerController).
     * 삭제하는 사이 대표가 보낸 결제나 카드 등록이 잠금을 기다렸다가 뒤이어 처리돼도 금액이 없어 결제하지 않는다
     */
    public function stopBilling(CenterSubscription $subscription): void
    {
        $this->removeCard($subscription);
        $subscription->update(['monthly_price' => null]);
    }

    // 결제됐는지 모르는 결제를 주문번호로 조회해 끝낸다 (subscriptions:confirm-payments). 토스가 조회를 거절하거나 답하지 않으면 TossPaymentException 을 던진다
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

    // 구독 → 지점 → 대표 순서로 잠그고 읽는다 (대표 탈퇴도 같은 순서로 잠근다). 대표가 탈퇴했거나 $ownerId 가 지금 대표가 아니면 true
    private function isNotCurrentOwner(CenterSubscription $subscription, ?int $ownerId): bool
    {
        $currentOwnerId = $subscription->center()->sharedLock()->value('owner_id');

        return ($ownerId !== null && (int) $currentOwnerId !== $ownerId)
            || Owner::query()->whereKey($currentOwnerId)->sharedLock()->value('id') === null;
    }

    // 토스페이먼츠를 부르기 전에 결제를 확인 중으로 남긴다. 구독 행을 잠근 트랜잭션 안에서 부른다
    private function openPayment(CenterSubscription $subscription, bool $isScheduled): SubscriptionPayment
    {
        if ($subscription->hasContract()) {
            throw new LogicException("계약 조건이 있는 센터는 결제하지 않습니다: {$subscription->id}");
        }

        // 빌링키를 여기서 먼저 읽는다. 없거나 암호를 풀 수 없으면 결제 행을 남기지 않고 오류가 난다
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
            // 결제됐을 수 있으면 실패로 세지 않고 확인 중으로 둔다
            if (!TossBilling::isResultUnknown($exception)) {
                $this->fail($payment->id, $exception);
            }

            return;
        }

        if ($tossPayment['status'] === TossPayments::DONE_STATUS) {
            $this->complete($payment->id, $tossPayment);
        }
    }

    // 결제된 기간을 이용 기간으로 옮긴다. 첫 결제와 이용 종료 뒤 다시 한 결제는 결제일도 새로 정한다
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

            $month = Carbon::parse($payment->period_started_on)->month;
            Notifier::sendToOwner($subscription->center, NotificationType::OWNER_SUBSCRIPTION_PAID, "{$month}월 구독료 결제가 완료되었습니다.", $subscription->center->name);
        });
    }

    // 결제되지 않은 결제를 끝낸다. $exception 은 토스가 거절한 이유이고, 조회했더니 결제가 없었으면 null 이다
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

            // 대표가 화면에서 한 결제는 결과를 바로 보므로 구독을 바꾸지 않는다. 재시도하는 중이면 남은 재시도도 그대로다
            if ((int) $payment->is_scheduled === 0) {
                return;
            }

            // 카드사가 거절한 것이 아니면 실패로 세지 않고 다음 날 다시 결제한다
            if ($exception === null || $isConfigurationError) {
                $subscription->update(['next_charge_on' => today()->addDay()->toDateString()]);

                return;
            }

            $this->countFailure($subscription, $payment);
        });
    }

    // 정기결제를 카드사가 거절했거나($payment) 결제할 카드가 없다($payment 가 null). 첫 실패면 다음 날부터 다시 결제하고, 마지막 재시도까지 실패했으면 이용을 끝낸다
    private function countFailure(CenterSubscription $subscription, ?SubscriptionPayment $payment): void
    {
        $isFirstFailure = $subscription->status === SubscriptionStatus::ACTIVE;
        $retryCount = $isFirstFailure ? 0 : $subscription->retry_count + 1;
        $centerName = $subscription->center->name;

        if ($retryCount >= self::RETRY_MAX_COUNT) {
            $this->sendSms($subscription, "[PROT] {$centerName}의 이용요금이 결제되지 않아 구독 갱신이 중단되었습니다. 대표 웹에서 카드를 다시 등록하시면 이어서 이용하실 수 있습니다.");
            // 대표가 다시 결제해 이어서 이용할 수 있어 정보 삭제는 알리지 않는다
            $this->notifyCenter($subscription, '이용 종료 안내', 'PROT 이용이 종료되었어요. 자세한 내용은 헬스장에 문의해주세요.');
            $this->end($subscription, SubscriptionEndReason::PAYMENT_FAILED);

            return;
        }

        $subscription->update([
            'status' => SubscriptionStatus::PAST_DUE,
            'retry_count' => $retryCount,
            'next_charge_on' => today()->addDay()->toDateString(),
        ]);

        if ($isFirstFailure && $payment === null) {
            $this->sendSms($subscription, "[PROT] {$centerName}의 이용요금을 결제할 카드가 등록되어 있지 않습니다. 대표 웹 설정의 요금 결제에서 카드를 등록해주세요. 등록하지 않으면 며칠 뒤 이용이 종료됩니다.");
        } elseif ($isFirstFailure) {
            $amount = number_format($payment->amount);
            $this->sendSms($subscription, "[PROT] {$centerName}의 이용요금 {$amount}원이 결제되지 않았습니다. 사유: {$payment->failure_message} 내일부터 3일 동안 하루 한 번 다시 결제합니다. 대표 웹 설정의 요금 결제에서 카드를 변경하실 수 있습니다.");
        }
    }

    /*
     * 이용을 끝낸다 (마지막 재시도 실패, 해지한 기간이 지남, 바로 끝나는 해지). 구독 행을 잠근 트랜잭션 안에서 부른다.
     * 빌링키 삭제와 예약 신청 환불은 토스의 답을 기다려서, 문자와 알림이 있으면 먼저 넣고 부른다 (커밋 뒤에 넣은 순서대로 한다).
     * 카드를 지워 다시 이용하려면 카드를 새로 등록하게 한다. 예약해둔 금액은 바로 적용한다 (이용이 끝난 센터의 금액은 30일을 기다리지 않는다)
     */
    private function end(CenterSubscription $subscription, string $endReason): void
    {
        $this->removeCard($subscription);
        // 이용이 끝난 센터에 조건이 남으면 대표가 다시 결제해 이용할 수 없다
        $this->cancelCurrentContract($subscription);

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

    /*
     * 이용할 수 없던 센터를 여는 준비 (첫 결제, 이용 종료 뒤 다시 결제, 결제 없이 이용으로 바꿈). 구독을 이용할 수 있게 바꾸기 전에 부르고, 이미 이용하고 있으면 아무것도 하지 않는다.
     * 멈춘 동안 게시된 공지는 알리지 않고, 이용할 수 없는 다른 센터에 머물던 트레이너는 이 센터로 옮긴다
     */
    private function prepareOpening(CenterSubscription $subscription): void
    {
        if ($subscription->isUsable()) {
            return;
        }

        Notice::skipMissedPushes($subscription->center_id);
        $this->runAfterCommit(fn () => ReassignCenterTrainers::dispatch($subscription->center_id));
    }

    // 해지 예정인 센터를 이용 중으로 되돌린다
    private function restore(CenterSubscription $subscription): void
    {
        $subscription->update([
            'status' => SubscriptionStatus::ACTIVE,
            'cancel_requested_at' => null,
            'next_charge_on' => $subscription->getNextBillingOn()->toDateString(),
        ]);

        $this->notifyRestored($subscription);
    }

    /*
     * 결제 없이 이용을 끈다 (관리자). 대표가 결제할 때까지 이용이 멈추므로 이용이 끝날 때(CloseEndedCenter)처럼 이 센터가 지금 센터인 트레이너는 이용할 수 있는 다른 소속 센터로 옮긴다.
     * 대표가 곧 결제할 수 있어 응답하지 않은 예약 신청은 그대로 두고 회원과 트레이너에게 알리지 않는다 (정해야할것 17-20)
     */
    private function stopExemption(CenterSubscription $subscription): void
    {
        $subscription->update(['is_exempt' => 0]);

        if (! $subscription->isUsable()) {
            $this->runAfterCommit(fn () => ReassignCenterTrainers::dispatch($subscription->center_id));
        }
    }

    /*
     * 결제 없이 이용하게 한다 (관리자). 결제하던 구독을 끝내고 카드를 지워 첫 결제 전으로 되돌린다.
     * 나중에 결제 없이 이용을 끄면 첫 결제부터 다시 시작해서 그 사이 달의 요금이 한꺼번에 결제되지 않는다
     */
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

    /*
     * 월 금액을 바꾸고 대표에게 문자로 알린다 (이용약관 제8조 5항). 매달 결제하고 있지 않은 센터는 바로 바꾸고,
     * 결제하고 있는 센터는 30일 뒤부터 처음 오는 결제일에 적용하게 예약한다. 예약해둔 변경을 원래 금액으로 되돌리면 예약을 지운다
     */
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

    // 등록한 카드를 지우고 토스페이먼츠의 빌링키도 지운다. 결제 조건에 동의한 시각은 결제의 근거라 남긴다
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

    // 확인 중인 결제를 한 번만 끝낸다. 결제 요청과 확인 명령이 같은 결제를 같이 끝내려 하면 먼저 끝낸 쪽만 남는다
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

    // 이용 종료 안내를 받은 회원과 트레이너에게 계속 이용한다고 다시 알린다 (해지 취소, 해지 예정인 센터를 결제 없이 이용으로 바꿈)
    private function notifyRestored(CenterSubscription $subscription): void
    {
        $this->notifyCenter($subscription, '계속 이용 안내', '이용 종료가 취소되어 계속 이용하실 수 있어요.');
    }

    // 이 센터 회원과 트레이너에게 앱 알림과 푸시를 보낸다. 제목은 센터 이름 뒤에 붙인다. 회원에게 보내다 오류가 나도 트레이너는 안내를 받게 나눠 넣는다
    private function notifyCenter(CenterSubscription $subscription, string $title, string $message): void
    {
        $center = $subscription->center;

        foreach ([$subscription->getNoticeUsers(), $subscription->getNoticeTrainers()] as $accounts) {
            $this->runAfterCommit(fn () => Notifier::send($accounts, NotificationType::CENTER_USAGE, "{$center->name} {$title}", $message, $center));
        }
    }

    // 대표에게 문자를 보낸다 (대표는 앱 알림이 없다). 탈퇴한 대표에게는 보내지 않는다
    private function sendSms(CenterSubscription $subscription, string $message): void
    {
        $owner = $subscription->center->owner;

        if (!$owner->trashed()) {
            $this->runAfterCommit(fn () => $this->sms->send([$owner->contact], $message));
        }
    }

    /*
     * 커밋 뒤에 할 일 (문자, 알림, 큐 작업). 하나가 실패해도 이미 저장한 결제 상태와 나머지 일은 그대로 되게 오류만 남긴다.
     * sync 큐(로컬, 테스트)는 큐 작업이 이 자리에서 돌아서 작업의 오류도 여기로 온다. 개발서버와 운영서버는 큐 작업자가 따로 처리한다 (12-15 부터)
     */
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
