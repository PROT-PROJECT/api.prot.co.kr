<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\TossPaymentException;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\SubscriptionPaymentRequest;
use App\Http\Resources\SubscriptionPaymentResource;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;
use Illuminate\Database\Eloquent\Builder;

/*
 * 센터가 프로티에 내는 이용요금의 결제 목록, 상세와 환불 (고객 답 12-14, 설계서 17 이용요금.md). 회원이 센터에 내는 PT 결제는 PaymentController 다.
 * 결제를 시도할 때마다 한 행이라 실패한 결제도 나온다. 결제 기록은 관리자가 만들거나 고치거나 지우지 않는다
 */
class SubscriptionPaymentController extends ApiController
{
    public function index(SubscriptionPaymentRequest $request)
    {
        $query = SubscriptionPayment::query()
            ->with('subscription.center')
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->whereHas('subscription', fn (Builder $subscriptionQuery) => $subscriptionQuery->where('center_id', $request->center_id));
            })
            ->when($request->filled('status'), function (Builder $query) use ($request) {
                $query->where('status', $request->status);
            })
            ->whereWithinDays('created_at', $request->started_at, $request->ended_at);

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (SubscriptionPaymentRequest 의 order_by)
        $this->sortByRequest($query, $request);

        return SubscriptionPaymentResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(SubscriptionPayment $subscriptionPayment)
    {
        return $this->success(SubscriptionPaymentResource::make($subscriptionPayment->load('subscription.center')));
    }

    /** 환불. 해지만으로는 환불하지 않고, 센터가 따로 요청하면 프로티가 확인해 금액을 넣는다 (고객 답 12-14). 한 결제는 한 번만 환불하고 이용 기간은 그대로다
     */
    public function refund(SubscriptionPaymentRequest $request, SubscriptionPayment $subscriptionPayment, SubscriptionBilling $billing)
    {
        try {
            $rejectedMessage = $billing->refund($subscriptionPayment, (int) $request->refund_amount, $request->refund_reason);
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(SubscriptionPaymentResource::make($subscriptionPayment->refresh()->load('subscription.center')));
    }
}
