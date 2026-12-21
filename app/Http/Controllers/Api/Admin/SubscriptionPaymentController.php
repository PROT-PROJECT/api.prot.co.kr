<?php

namespace App\Http\Controllers\Api\Admin;

use App\Exceptions\TossPaymentException;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\SubscriptionPaymentRequest;
use App\Http\Resources\SubscriptionPaymentResource;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;
use Illuminate\Database\Eloquent\Builder;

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

        $this->sortByRequest($query, $request);

        return SubscriptionPaymentResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(SubscriptionPayment $subscriptionPayment)
    {
        return $this->success(SubscriptionPaymentResource::make($subscriptionPayment->load('subscription.center')));
    }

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
