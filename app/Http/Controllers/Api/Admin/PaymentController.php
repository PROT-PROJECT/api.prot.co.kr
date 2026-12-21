<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\PaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;

class PaymentController extends ApiController
{
    public function index(PaymentRequest $request)
    {
        $query = Payment::query()
            ->with(['center', 'ptBooking'])
            ->when($request->filled('center_id'), function (Builder $query) use ($request) {
                $query->where('center_id', $request->center_id);
            })
            ->when($request->filled('status'), function (Builder $query) use ($request) {
                $query->where('status', $request->status);
            })
            ->when($request->filled('method'), function (Builder $query) use ($request) {
                $query->where('method', $request->input('method'));
            })
            ->paidWithin($request->started_at, $request->ended_at);

        $this->sortByRequest($query, $request, fn (Builder $defaultQuery) => $defaultQuery->orderByDesc('paid_at')->orderByDesc('id'));

        return PaymentResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Payment $payment)
    {
        return $this->success(PaymentResource::make($payment->load(['center', 'ptBooking'])));
    }
}
