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

/*
 * 대표 결제 내역 (숫자 카드, PT 등록 내역 표, 증빙 출력, 환불).
 * 결제는 11 대표 회원 등록이 현장 결제를 기록하며 만들고, 예약 수락으로 생긴 이용권은 결제 기록 남기기로 만든다 (정해야할것 07-9).
 * PT 결제와 회원권 결제를 모두 보여 준다 (정해야할것 10-B5)
 */
class PaymentController extends ApiController
{
    /** 숫자 카드 4개. 기간은 결제 시각 기준이고 보내지 않으면 이번달 1일 ~ 오늘이다 (정해야할것 10-B4).
     * 화면 문구, ₩, 부호는 프론트가 붙인다
     */
    public function summary(PaymentRequest $request)
    {
        $center = $this->getCurrentCenterOrFail();

        $startedOn = Carbon::parse($request->started_at ?? today()->startOfMonth())->toDateString();
        $endedOn = Carbon::parse($request->ended_at ?? today())->toDateString();

        $paymentQuery = fn () => Payment::query()->where('center_id', $center->id);

        // 환불한 결제도 매출에 넣는다 (환불은 환불 카드에 따로 보인다)
        $salesAmount = (int) $paymentQuery()->paidWithin($startedOn, $endedOn)->sum('amount');

        // 지난달 대비: 시작일과 끝일을 각각 한 달 앞으로 옮긴 기간 (3월 31일 → 2월 28일)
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

    /** PT 등록 내역 표. 완료와 환불 모두, 최근 결제부터
     */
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

    /** 거래명세서 출력 값. 서버가 PDF 를 만들지 않고 프론트가 이 값으로 인쇄 화면을 만든다 (정해야할것 10-B6).
     * 상호, 사업자 등록번호, 주소, 대표 전화는 center, 대표자 이름은 center.owner 에 있다
     */
    public function show(Payment $payment)
    {
        if (!$this->isCurrentCenterPayment($payment)) {
            return $this->failed('자기 헬스장 결제만 볼 수 있습니다.');
        }

        return $this->success(PaymentResource::make($payment->load(['centerUser', 'trainer', 'center.owner', 'ptBooking'])));
    }

    /** 영수증 출력. 회원앱에서 토스페이먼츠로 받은 결제의 토스 영수증 주소와 그 주소의 인증 화면에 넣을 값을 돌려준다 (사용자 결정 12-14, 정해야할것 10-B6).
     * 대표가 기록한 현장 결제는 토스 영수증이 없어 거절한다
     */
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

    /** 결제를 남기지 않은 PT 이용권에 현장 결제 기록 남기기 (정해야할것 07-9). 예약 수락으로 생긴 이용권은 결제가 없어 대표가 받은 결제를 여기서 남긴다.
     * 금액, 상품명, 트레이너는 이용권 값이다. 한 이용권에 결제는 하나다
     */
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
            /*
             * 잠그는 순서는 트레이너(공유 잠금), 명부 행(공유 잠금), 이용권이다 (00 공통 규칙). 결제 행을 넣을 때 외래 키가 트레이너, 명부 행을 공유 잠금으로 잡아서
             * 이용권을 먼저 잡으면 예약 수락(트레이너, 명부 행, 이용권 순)과 서로 기다린다. 이용권 행은 같은 이용권에 결제가 두 번 생기는 것을 막는다
             */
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

    /** 환불. 금액은 대표가 넣고(1원 이상 결제 금액 이하) 한 결제는 한 번만 환불한다 (정해야할것 10-B2).
     * 두 요청이 동시에 오면 결제 행 잠금으로 하나만 환불된다.
     * 회원앱에서 토스페이먼츠로 받은 결제는 환불로 남긴 뒤 마지막에 토스 결제 취소를 그 금액으로 부른다. 실패하면 롤백하고 토스 문구를 돌려준다 (사용자 지시 11-30).
     * 아직 수락하지 않은 신청의 결제는 여기서 환불하지 않는다. 트레이너가 반려하거나 회원이 취소하면 전액 환불된다 (환불한 뒤 수락돼 이용권이 생기지 않게 한다)
     */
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

    // 환불의 트랜잭션 안 처리. 환불할 수 없으면 거절 문구를 돌려준다
    private function refundInTransaction(Payment $payment, int $refundAmount): ?string
    {
        // 신청 때 결제한 결제는 수락, 반려, 회원 취소와 같은 신청 행을 먼저 잡아 줄을 세운다 (결제 행보다 먼저 잡는 것은 반려, 취소와 같은 순서다)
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

        // 토스페이먼츠 결제는 환불로 남긴 뒤 마지막에 토스 결제를 취소한다. 실패하면 TossPaymentException 으로 위 환불이 롤백된다
        $payment->refundWithToss($refundAmount, Payment::OWNER_REFUND_REASON);

        return null;
    }

    // 같은 대표의 다른 지점 결제도 지금 센터가 아니면 보거나 환불할 수 없다
    private function isCurrentCenterPayment(Payment $payment): bool
    {
        return $payment->center_id === $this->getCurrentCenterOrFail()->id;
    }
}
