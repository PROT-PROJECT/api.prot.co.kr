<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\PtBookingStatus;
use App\Enums\SubscriptionPaymentStatus;
use App\Exceptions\TossPaymentException;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\SubscriptionRequest;
use App\Http\Resources\CenterContractResource;
use App\Http\Resources\CenterSubscriptionResource;
use App\Http\Resources\SubscriptionPaymentResource;
use App\Models\CenterSubscription;
use App\Models\PtBooking;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;

/*
 * 대표 웹 설정의 요금 결제. 지금 센터가 프로티에 내는 월 이용요금의 카드 등록, 결제, 해지, 결제 내역이다 (고객 답 12-14, 설계서 17 이용요금.md).
 * 이용할 수 없는 센터의 대표도 쓸 수 있는 API 다 (UsableCenterMiddleware). 회원이 센터에 내는 PT 결제는 PaymentController 다
 */
class SubscriptionController extends ApiController
{
    const NOT_MY_CENTER_MESSAGE = CenterSubscription::NOT_MY_CENTER_MESSAGE;

    /** 지금 센터의 구독. 해지 확인 모달이 보여줄 사람 수(이용 종료 안내를 받을 회원과 트레이너)와 트레이너가 아직 응답하지 않은 PT 예약 신청 수(이용이 끝나면 반려하고 환불한다)를 같이 준다
     */
    public function show(SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        // 해지한 기간이 지났는데 종료 명령(subscriptions:end-canceled, 0시 5분)이 아직 돌지 않았으면 여기서 끝낸다. 대표가 기다리지 않고 바로 다시 결제할 수 있다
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

    /** 카드 등록, 변경. 낼 요금이 있으면(첫 결제, 밀린 요금, 이용 종료 뒤 다시 결제) 이어서 바로 결제한다.
     * 지금 센터가 아니라 카드 등록창을 열 때 넘긴 구매자 값으로 센터를 찾는다. 등록창이 떠 있는 사이 다른 탭에서 지점을 바꿔도 등록을 시작한 지점에 등록된다
     */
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
            $result = $billing->registerCard($subscription, $request->auth_key, $request->getAgreedTerms(), auth()->id());
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        return $this->respondCharge($subscription, $result, '카드를 등록했지만 이용요금을 결제하지 못했습니다.');
    }

    /** 등록한 카드로 지금 결제 (거절된 첫 결제, 밀린 요금)
     */
    public function pay(SubscriptionRequest $request, SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        return $this->respondCharge($subscription, $billing->chargeNow($subscription->id, $request->getAgreedTerms()), '이용요금을 결제하지 못했습니다.');
    }

    /** 해지 신청. 결제한 기간의 마지막 날까지 이용하고 다음 결제일부터 청구하지 않는다. 다시 결제하는 중이면 바로 이용이 끝난다.
     * 신청하는 즉시 회원과 트레이너에게 이용 종료일과 정보 삭제 예정을 안내한다
     */
    public function cancel(SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        return $this->respondCancel($subscription, $billing->cancel($subscription));
    }

    /** 해지 취소. 이용 기간이 남았을 때만 되고, 회원과 트레이너에게 계속 이용한다고 안내한다
     */
    public function undoCancel(SubscriptionBilling $billing)
    {
        $subscription = $this->getCurrentSubscription();

        return $this->respondCancel($subscription, $billing->undoCancel($subscription));
    }

    /** 지금 센터의 이용요금 계약 조건. 등록한 조건이 없으면 data 가 null 이다
     */
    public function contract()
    {
        $contract = $this->getCurrentSubscription()->contract()->first();

        return $this->success($contract === null ? null : CenterContractResource::make($contract));
    }

    /** 계약 조건의 금액과 일정에 동의
     */
    public function agreeContract(SubscriptionRequest $request, SubscriptionBilling $billing)
    {
        $rejectedMessage = $billing->agreeContract($this->getCurrentSubscription(), (int) $request->contract_id, auth()->id());

        return $rejectedMessage === null ? $this->contract() : $this->failed($rejectedMessage);
    }

    /** 결제 내역. 실패한 결제도 이유와 함께 보여준다
     */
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

    // $result 는 결제(결제할 요금이 없었으면 null)나 거절 문구다. 결제됐는지 모르면 성공으로 답하고 화면이 has_confirming_payment 를 보고 기다린다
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
