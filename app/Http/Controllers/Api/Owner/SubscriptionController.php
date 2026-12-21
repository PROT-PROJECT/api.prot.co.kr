<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\PtBookingStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Exceptions\TossPaymentException;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\SubscriptionRequest;
use App\Http\Resources\CenterSubscriptionResource;
use App\Http\Resources\SubscriptionPaymentResource;
use App\Models\CenterSubscription;
use App\Models\PtBooking;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;

class SubscriptionController extends ApiController
{
    const NOT_MY_CENTER_MESSAGE = '내 헬스장의 카드만 등록할 수 있습니다.';

    public function show(SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        if ($subscription->isCancelExpired()) {
            $billing->endCanceled($subscription->id);
            $subscription->refresh();
        }

        return $this->success([
            ...CenterSubscriptionResource::make($subscription)->resolve(),
            'user_count' => $subscription->noticeUserQuery()->count(),
            'trainer_count' => $subscription->noticeTrainerQuery()->count(),
            'pending_booking_count' => PtBooking::query()->where('center_id', $subscription->center_id)->where('status', PtBookingStatus::PENDING)->count(),
        ]);
    }

    public function registerCard(SubscriptionRequest $request, SubscriptionBilling $billing)
    {
        $subscription = CenterSubscription::query()
            ->where('customer_key', $request->customer_key)
            ->whereIn('center_id', auth()->user()->ownedCenters()->select('id'))
            ->first();

        if (!$subscription) {
            return $this->failed(self::NOT_MY_CENTER_MESSAGE);
        }

        try {
            $result = $billing->registerCard($subscription, $request->auth_key, $request->getAgreedTerms());
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        return $this->respondCharge($subscription, $result, '카드를 등록했지만 이용요금을 결제하지 못했습니다.');
    }

    public function pay(SubscriptionRequest $request, SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        return $this->respondCharge($subscription, $billing->chargeNow($subscription->id, $request->getAgreedTerms()), '이용요금을 결제하지 못했습니다.');
    }

    public function cancel(SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        return $this->respondCancel($subscription, $billing->cancel($subscription));
    }

    public function undoCancel(SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        return $this->respondCancel($subscription, $billing->undoCancel($subscription));
    }

    public function payments(SubscriptionRequest $request)
    {
        $payments = $this->getCurrentSubscription()->payments()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return SubscriptionPaymentResource::collection($payments);
    }

    private function getCurrentSubscription(): CenterSubscription
    {
        return $this->getCurrentCenterOrFail()->subscription;
    }

    private function respondCancel(CenterSubscription $subscription, ?string $rejectedMessage)
    {
        return $rejectedMessage === null
            ? $this->success(CenterSubscriptionResource::make($subscription->refresh()))
            : $this->failed($rejectedMessage);
    }

    private function respondCharge(CenterSubscription $subscription, SubscriptionPayment|string|null $result, string $failedMessage)
    {
        if (is_string($result)) {
            return $this->failed($result);
        }

        if ($result?->status === SubscriptionPaymentStatus::FAILED) {
            return $this->failed("{$failedMessage} {$result->failure_message}");
        }

        return $this->success(CenterSubscriptionResource::make($subscription->refresh()));
    }
}
