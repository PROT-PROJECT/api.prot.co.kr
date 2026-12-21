<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\PaymentStatus;
use App\Exceptions\TossPaymentException;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\PaymentRequest;
use App\Http\Resources\PaymentResource;
use App\Models\CenterUser;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Utils\MathUtils;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class PaymentController extends ApiController
{
    public function summary(PaymentRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $startedOn = Carbon::parse($request->started_at ?? today()->startOfMonth())->toDateString();
        $endedOn = Carbon::parse($request->ended_at ?? today())->toDateString();

        $paymentQuery = fn () => Payment::query()->where('center_id', $center->id);

        $salesAmount = (int) $paymentQuery()->paidWithin($startedOn, $endedOn)->sum('amount');

        $previousSalesAmount = (int) $paymentQuery()
            ->paidWithin(Carbon::parse($startedOn)->subMonthNoOverflow()->toDateString(), Carbon::parse($endedOn)->subMonthNoOverflow()->toDateString())
            ->sum('amount');

        $singlePtQuery = $paymentQuery()->paidWithin($startedOn, $endedOn)->whereSinglePt();
        $membershipQuery = $paymentQuery()->paidWithin($startedOn, $endedOn)->whereNotNull('membership_id');
        $refundQuery = $paymentQuery()->where('status', PaymentStatus::REFUNDED)->refundedWithin($startedOn, $endedOn);

        return $this->success([
            'started_at' => $startedOn,
            'ended_at' => $endedOn,
            'sales_amount' => $salesAmount,
            'sales_change_rate' => MathUtils::getChangeRate($salesAmount, $previousSalesAmount),
            'single_pt_amount' => (int) $singlePtQuery->clone()->sum('amount'),
            'single_pt_count' => $singlePtQuery->count(),
            'membership_amount' => (int) $membershipQuery->clone()->sum('amount'),
            'membership_count' => $membershipQuery->count(),
            'refund_amount' => (int) $refundQuery->clone()->sum('refund_amount'),
            'refund_count' => $refundQuery->count(),
        ]);
    }

    public function index(PaymentRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $payments = Payment::query()
            ->with(['centerUser', 'trainer', 'ptBooking'])
            ->where('center_id', $center->id)
            ->paidWithin($request->started_at, $request->ended_at)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate($request->per_page ?? 10);

        return PaymentResource::collection($payments);
    }

    public function show(Payment $payment)
    {
        if (!$this->isCurrentCenterPayment($payment)) {
            return $this->failed('자기 헬스장 결제만 볼 수 있습니다.');
        }

        return $this->success(PaymentResource::make($payment->load(['centerUser', 'trainer', 'center.owner', 'ptBooking'])));
    }

    public function receipt(Payment $payment)
    {
        if (!$this->isCurrentCenterPayment($payment)) {
            return $this->failed('자기 헬스장 결제만 볼 수 있습니다.');
        }

        if (!$payment->isTossPayment()) {
            return $this->failed(Payment::NOT_TOSS_PAYMENT_RECEIPT_MESSAGE);
        }

        try {
            $receipt = $payment->getTossReceipt();
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        if ($receipt === null) {
            return $this->failed(Payment::RECEIPT_NOT_FOUND_MESSAGE);
        }

        return $this->success($receipt);
    }

    public function store(PaymentRequest $request)
    {
        $installmentRejectedMessage = Payment::getInstallmentRejectedMessage($request->input('method'), (int) $request->installment_months);

        if ($installmentRejectedMessage) {
            return $this->failed($installmentRejectedMessage);
        }

        $ptTicket = PtTicket::query()->find($request->pt_ticket_id);

        if (!$ptTicket || $ptTicket->center_id !== $this->getCurrentCenterOrFail()->id) {
            return $this->failed('자기 헬스장 이용권에만 결제를 남길 수 있습니다.');
        }

        $result = DB::transaction(function () use ($request, $ptTicket) {
            Trainer::withTrashed()->whereKey($ptTicket->trainer_id)->sharedLock()->first();
            CenterUser::withTrashed()->whereKey($ptTicket->center_user_id)->sharedLock()->first();
            $ptTicket = PtTicket::query()->lockForUpdate()->find($ptTicket->id);

            if (!$ptTicket) {
                return '자기 헬스장 이용권에만 결제를 남길 수 있습니다.';
            }

            if ((int) $ptTicket->price === 0) {
                return '0원 이용권은 결제를 남기지 않습니다.';
            }

            if (Payment::query()->where('pt_ticket_id', $ptTicket->id)->exists()) {
                return '이미 결제를 남긴 이용권입니다.';
            }

            return Payment::createPaid($ptTicket, $request->input('method'), (int) ($request->installment_months ?? 0));
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PaymentResource::make($result->refresh()->load(['centerUser', 'trainer', 'ptBooking'])));
    }

    public function refund(PaymentRequest $request, Payment $payment)
    {
        if (!$this->isCurrentCenterPayment($payment)) {
            return $this->failed('자기 헬스장 결제만 환불할 수 있습니다.');
        }

        $refundAmount = (int) $request->refund_amount;

        try {
            $rejectedMessage = DB::transaction(fn () => $this->refundInTransaction($payment, $refundAmount));
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        return $this->success(PaymentResource::make($payment->refresh()->load(['centerUser', 'trainer', 'ptBooking'])));
    }

    private function refundInTransaction(Payment $payment, int $refundAmount): ?string
    {
        $ptBooking = $payment->pt_booking_id === null ? null : PtBooking::query()->lockForUpdate()->find($payment->pt_booking_id);

        $payment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
        $payment->setRelation('ptBooking', $ptBooking);

        $rejectedMessage = $payment->getRefundRejectedMessage();

        if ($rejectedMessage) {
            return $rejectedMessage;
        }

        if ($refundAmount > $payment->amount) {
            return '환불 금액은 결제 금액보다 클 수 없습니다.';
        }

        $payment->refundWithToss($refundAmount, Payment::OWNER_REFUND_REASON);

        return null;
    }

    private function isCurrentCenterPayment(Payment $payment): bool
    {
        return $payment->center_id === $this->getCurrentCenterOrFail()->id;
    }
}
