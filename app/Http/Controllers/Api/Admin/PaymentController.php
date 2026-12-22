<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\PaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;

// 결제 목록과 상세. 결제 기록은 관리자가 만들거나 고치거나 지우지 않는다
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
                // Request 에 같은 이름의 속성(HTTP 메서드)이 있어 input 으로 읽는다
                $query->where('method', $request->input('method'));
            })
            ->paidWithin($request->started_at, $request->ended_at);

        // 목록 헤더 클릭 정렬. 허용 컬럼만 받는다 (PaymentRequest 의 order_by)
        $this->sortByRequest($query, $request, fn (Builder $defaultQuery) => $defaultQuery->orderByDesc('paid_at')->orderByDesc('id'));

        return PaymentResource::collection($query->paginate($request->per_page ?? 10));
    }

    public function show(Payment $payment)
    {
        return $this->success(PaymentResource::make($payment->load(['center', 'ptBooking'])));
    }
}
