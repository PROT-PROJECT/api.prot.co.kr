<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\PtProductType;
use App\Exceptions\TossConnectionException;
use App\Exceptions\TossPaymentException;
use App\Http\Requests\PtBookingRequest;
use App\Http\Resources\PtBookingOrderResource;
use App\Http\Resources\PtBookingResource;
use App\Http\Resources\PtProductResource;
use App\Http\Resources\PtTicketResource;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\MembershipPause;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtBookingOrder;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\UserCoupon;
use App\Services\Notifier;
use App\Services\TossPayments;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/*
 * 회원 PT 예약 (예약 옵션, 예약 신청, 신청내역, 예약 변경, 취소). 회원은 지금 센터 명부 행으로 신청하고 요청에서 센터를 받지 않는다.
 * 결제 상품(PT 결제 묶음, PtProduct::requiresAppPayment)은 신청 때 토스페이먼츠로 결제한다: 결제 주문(storeOrder) → 결제창 → 결제 승인(confirmOrder)이 신청을 만든다.
 * 운영서버는 센터가 등록한 토스페이먼츠 키로 받고, 키가 없는 센터는 값을 받는 상품도 결제 없이 신청하고 값은 센터에서 받는다 (사용자 결정 12-11, CenterTossKey).
 * 로컬과 개발서버는 센터 키와 상관없이 모든 센터가 .env 의 토스 테스트 키로 결제한다 (사용자 지시 12-11, Center::receivesAppPayment).
 * 무료 체험과 가진 다회권은 결제 없이 신청(store)한다. 상품을 고른 신청은 트레이너가 수락할 때 이용권이 생기고, 결제가 있으면 그 결제에 이용권을 잇는다 (사용자 지시 11-30, 정해야할것 00-5, 07-9)
 */
class PtBookingController extends ApiController
{
    const NOT_MY_BOOKING_TO_RESCHEDULE_MESSAGE = '내 신청만 바꿀 수 있습니다.';

    /** 예약 옵션 세 묶음 (트레이너 등록 상품, PT 결제, 다회권 보유. 정해야할것 07-2)
     */
    public function options(Trainer $trainer)
    {
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        $products = PtProduct::query()
            ->bookableFor($centerUser->center_id, $trainer->id)
            ->ordered()
            ->get();

        // 무료 체험은 명부 행마다 한 번이다. 받았거나(지운 이용권 포함, 제때 취소로 돌려준 것은 빼고) 신청 중이면 묶음을 비운다
        $trialProducts = $centerUser->hasUsedTrial() ? collect() : $products->where('type', PtProductType::TRIAL);

        // 지금 PT 이용권 기준(기간 안, 남은 횟수 1 이상)에 이 트레이너, 환불 안 함, 대기 신청 수를 뺀 남은 횟수를 더한다
        $ptTickets = PtTicket::query()
            ->usableFor($centerUser->id, $trainer->id)
            ->alive()
            ->withUsedCount()
            ->withPendingBookingCount()
            ->orderBy('expired_on')
            ->orderBy('id')
            ->get()
            ->filter(fn (PtTicket $ptTicket) => $ptTicket->getBookableCount() >= 1)
            // 예약 화면의 남은 횟수는 확인 전 예약도 뺀 값이다
            ->each(fn (PtTicket $ptTicket) => $ptTicket->deducted_count = $ptTicket->getUsedCount())
            ->values();

        /*
         * 상품마다 회원앱이 예약하기 때 토스페이먼츠 결제창을 띄울지(requires_payment, 1, 0, PtProduct::requiresAppPayment)를 더한다.
         * 운영서버에서 키가 없는 센터는 결제 상품도 결제 없이 신청한다 (사용자 결정 12-11). 상품은 모두 지금 센터 상품이라 읽어 둔 센터를 붙여 센터와 키를 한 번만 읽는다
         *   센터는 응답을 만든 뒤에 붙인다. 먼저 붙이면 PtProductResource 가 상품마다 센터를 싣는다
         */
        $toBookingProduct = function (PtProduct $ptProduct) use ($centerUser) {
            $bookingProduct = PtProductResource::make($ptProduct)->resolve();
            $ptProduct->setRelation('center', $centerUser->center);

            return [...$bookingProduct, 'requires_payment' => $ptProduct->requiresAppPayment() ? 1 : 0];
        };

        return $this->success([
            'trial_products' => $trialProducts->values()->map($toBookingProduct),
            'products' => $products->where('type', PtProductType::NORMAL)->values()->map($toBookingProduct),
            'pt_tickets' => PtTicketResource::collection($ptTickets),
        ]);
    }

    /** 신청내역. 지금 센터 명부 행의 모든 상태 신청, 최근에 신청한 것부터 (05 상담은 넣지 않는다, 정해야할것 07-1).
     * 카드 버튼을 그릴 is_reschedulable, is_cancelable, is_cancel_penalized 가 승인된 신청의 수업과 예약 변경이 막는 명부 행, 이용권, 트레이너 소속을 보므로
     * 신청마다 묻지 않게 같이 읽는다 (응답에는 트레이너만 넣는다)
     */
    public function index(PtBookingRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $ptBookings = PtBooking::query()
            ->with(['trainer.trainerProfile', 'lesson', 'centerSubscription', 'centerUser', 'ptTicket', 'bookableCenterTrainers', 'payment'])
            ->where('center_user_id', $centerUser->id)
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return PtBookingResource::collection($ptBookings);
    }

    /** 신청 한 건 (예약 상세, 예약 관리, 예약 취소, 일정 변경 화면). 취소, 변경과 같이 헬스장을 바꾼 뒤에도 내 명부 행의 신청이면 보여 준다.
     * 장소는 신청한 센터다 (center)
     */
    public function show(PtBooking $ptBooking)
    {
        if (!$ptBooking->isOwnedBy(auth()->user())) {
            return $this->failed('내 신청만 볼 수 있습니다.');
        }

        return $this->success(PtBookingResource::make($ptBooking->load(['trainer.trainerProfile', 'lesson', 'center'])));
    }

    /** 예약 신청 (무료 체험, 가진 다회권). 트레이너에게 알림이 간다 (예약완료 모달 "트레이너 알림이 발송됩니다.").
     * 결제 상품은 결제 주문과 결제 승인으로만 신청한다 (PtBooking::PAYMENT_REQUIRED_MESSAGE)
     */
    public function store(PtBookingRequest $request)
    {
        $trainer = Trainer::query()->find($request->trainer_id);
        $centerUser = $this->getBookingCenterUserOrFail($trainer);
        $cancelHours = $request->filled('cancel_hours') ? $request->integer('cancel_hours') : null;

        $ptTicket = $request->filled('pt_ticket_id') ? PtTicket::query()->usableFor($centerUser->id, $trainer->id)->find($request->pt_ticket_id) : null;
        $isSameRule = $ptTicket
            ? $ptTicket->getCancelPolicy($centerUser->center) === [$request->cancel_policy, $cancelHours]
            : $centerUser->center->hasBookingCancelPolicy($request->cancel_policy, $cancelHours);

        if (!$isSameRule) {
            return $this->failed(PtBooking::CANCEL_POLICY_CHANGED_MESSAGE);
        }

        $input = [
            ...$request->only(['pt_product_id', 'pt_ticket_id', 'date', 'start_time', 'purposes', 'description', 'cancel_policy']),
            'cancel_hours' => $cancelHours,
        ];
        $result = DB::transaction(fn () => $this->createPendingBooking($centerUser, $trainer, $input));

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PtBookingResource::make($result->refresh()));
    }

    /** 결제 주문. 결제 상품을 신청할 때 토스페이먼츠 결제창을 띄우기 전에 부른다 (사용자 지시 11-30).
     * 신청과 같은 확인(트레이너, 상품, 시간)을 잠금 없이 먼저 해서 신청할 수 없는 시간이면 결제하기 전에 거절한다. 결제 승인 때 잠그고 다시 확인한다.
     * 금액과 주문명, 이용권을 만들 상품 값(횟수, 1회 시간, 유효 개월)은 서버가 상품으로 정해 주문에 남기고, 결제창에 넘길 주문번호, 주문명, 금액을 돌려준다.
     * 운영서버는 센터의 토스페이먼츠 키도 주문에 남기고 그 클라이언트 키를 돌려줘 회원앱이 그 키로 결제창을 띄운다. 승인, 환불은 주문에 남긴 키로 한다.
     * 로컬과 개발서버는 키를 남기지 않아 회원앱이 .env 의 클라이언트 키(NEXT_PUBLIC_TOSS_CLIENT_KEY)로 결제창을 띄우고, 승인, 환불은 .env 의 TOSS_SECRET_KEY 로 한다
     */
    public function storeOrder(PtBookingRequest $request)
    {
        $trainer = Trainer::query()->find($request->trainer_id);
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        $ptProduct = PtProduct::query()->bookableFor($centerUser->center_id, $trainer->id)->find($request->pt_product_id);

        if (!$ptProduct) {
            return $this->failed(PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE);
        }

        if (!$ptProduct->requiresAppPayment()) {
            return $this->failed('결제하지 않고 신청하는 상품입니다.');
        }

        $cancelHours = $request->filled('cancel_hours') ? $request->integer('cancel_hours') : null;

        if (!$centerUser->center->hasBookingCancelPolicy($request->cancel_policy, $cancelHours)) {
            return $this->failed(PtBooking::CANCEL_POLICY_CHANGED_MESSAGE);
        }

        $scheduleRejectedMessage = $this->getScheduleRejectedMessage($trainer, $centerUser->center, $centerUser->id, $request->date, $request->start_time, $ptProduct->lesson_minutes, null,
            lastDay: MembershipPause::getExpiryIfIssuedToday($centerUser->id, $ptProduct->valid_days, (int) $ptProduct->valid_months));

        if ($scheduleRejectedMessage) {
            return $this->failed($scheduleRejectedMessage);
        }

        $userCoupon = null;

        if ($request->filled('user_coupon_id')) {
            $userCoupon = UserCoupon::query()->where('user_id', auth()->id())->find($request->integer('user_coupon_id'));
            $couponRejectedMessage = $userCoupon ? $userCoupon->getRejectedMessageFor($ptProduct) : '쿠폰을 찾을 수 없어요.';

            if ($couponRejectedMessage !== null) {
                return $this->failed($couponRejectedMessage);
            }
        }

        $discountAmount = $userCoupon ? (int) $userCoupon->discount_amount : 0;

        $order = PtBookingOrder::query()->create([
            'order_id' => PtBookingOrder::generateOrderId(),
            'center_id' => $centerUser->center_id,
            'center_toss_key_id' => $ptProduct->center->getPaymentTossKeyId(),
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
            'pt_product_id' => $ptProduct->id,
            'order_name' => $ptProduct->name,
            'amount' => (int) $ptProduct->price - $discountAmount,
            'user_coupon_id' => $userCoupon?->id,
            'discount_amount' => $discountAmount,
            'lesson_count' => $ptProduct->lesson_count,
            'lesson_minutes' => $ptProduct->lesson_minutes,
            'valid_months' => $ptProduct->valid_months,
            'valid_days' => $ptProduct->valid_days,
            'date' => $request->date,
            'start_time' => $request->start_time,
            'purposes' => $request->purposes,
            'description' => $request->description,
            'cancel_policy' => $request->cancel_policy,
            'cancel_hours' => $cancelHours,
        ]);

        return $this->success(PtBookingOrderResource::make($order));
    }

    /** 결제 승인. 토스페이먼츠 결제창이 successUrl 로 돌려준 결제 키, 주문번호, 금액으로 부른다 (사용자 지시 11-30).
     * 순서: 주문과 금액 확인 → 잠금 없이 신청할 수 있는지 확인 → 주문에 결제 키를 남긴다 → 토스 승인 → 받는 결제인지 확인 → 짧은 트랜잭션에서 잠그고 다시 확인한 뒤 신청과 결제 기록을 만든다.
     *   토스를 기다리는 동안 트레이너, 명부 행 잠금을 쥐지 않는다. 신청할 수 없게 됐으면 승인 전에 거절해 돈이 빠져나가지 않는다 (승인하지 않은 결제는 토스에서 저절로 끝난다).
     *   승인 뒤에 신청할 수 없게 됐거나(기다리는 사이 마감된 시간 등), 끝나지 않았거나 받지 않는 수단의 결제이거나, 저장이 실패하면 토스 결제를 취소하고 그 이유를 돌려준다.
     *   승인 요청이 연결 오류(타임아웃)로 끝나면 결제를 조회해 실제 상태로 이어간다 (findPaymentAfterConnectionFailure). 끝내 알 수 없는 결제는 주문에 결제 키가 남고,
     *   payments:close-unconfirmed-orders 가 나중에 토스에 물어 승인된 결제를 취소한다. 회원이 새 주문으로 다시 결제해도 앞 결제가 승인된 채 버려지지 않는다
     * 같은 결제 키로 이미 승인한 주문을 다시 부르면(첫 응답을 받지 못한 화면) 만든 신청을 돌려준다. 승인 없이 끝낸 주문은 다시 승인하지 않는다. 응답은 예약 신청과 같은 신청 한 건이다
     */
    public function confirmOrder(PtBookingRequest $request)
    {
        $order = PtBookingOrder::query()->where('order_id', $request->order_id)->first();

        if (!$order || !$order->isOrderedBy(auth()->user())) {
            return $this->failed(PtBookingOrder::NOT_FOUND_MESSAGE);
        }

        if ((int) $request->amount !== (int) $order->amount) {
            return $this->failed(PtBookingOrder::AMOUNT_MISMATCH_MESSAGE);
        }

        if ($order->confirmed_at !== null) {
            return $this->confirmedOrderResponse($order, $request->payment_key);
        }

        if ($order->closed_at !== null) {
            return $this->failed(PtBookingOrder::CLOSED_MESSAGE);
        }

        $trainer = Trainer::query()->find($order->trainer_id);
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        // 주문한 뒤 지금 헬스장을 바꿨으면 바꾼 센터의 신청으로 만들지 않는다
        if ($centerUser->id !== $order->center_user_id) {
            return $this->failed('결제를 시작한 헬스장이 지금 헬스장과 다릅니다. 헬스장을 확인한 뒤 다시 예약해주세요.');
        }

        $rejectedMessage = $this->getOrderProductRejectedMessage($centerUser, $trainer, $order)
            ?? ($order->user_coupon_id !== null && !$order->userCoupon->isAvailable() ? PtBookingOrder::COUPON_UNUSABLE_MESSAGE : null)
            ?? $this->getScheduleRejectedMessage($trainer, $centerUser->center, $centerUser->id, Carbon::parse($order->date)->toDateString(), $order->start_time, $order->lesson_minutes, null,
                lastDay: MembershipPause::getExpiryIfIssuedToday($centerUser->id, $order->valid_days, (int) $order->valid_months));

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        // 승인 결과를 받지 못해도(연결 오류) 토스의 어느 결제인지 찾을 수 있게 승인 전에 트랜잭션 밖에서 남긴다.
        // 같은 결제 키로 다시 불러도 고친 시각을 새로 남겨, 결과를 모르는 주문을 끝내는 명령이 승인 중인 주문을 집지 않게 한다
        $order->toss_payment_key = $request->payment_key;
        $order->touch();

        try {
            $tossPayment = TossPayments::confirm($order->getTossSecretKey(), $request->payment_key, $order->order_id, (int) $order->amount);
        } catch (TossConnectionException) {
            $tossPayment = $this->findPaymentAfterConnectionFailure($order);

            if (!is_array($tossPayment)) {
                return $tossPayment;
            }
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        if ($tossPayment['status'] !== TossPayments::DONE_STATUS) {
            return $this->cancelApprovedPayment($order, '결제가 끝나지 않아 결제를 취소했습니다. 카드나 계좌이체, 간편결제로 다시 결제해주세요.');
        }

        if (TossPayments::getPaymentMethod($tossPayment) === null) {
            return $this->cancelApprovedPayment($order, '카드나 계좌이체, 간편결제로만 결제할 수 있어 결제를 취소했습니다. 다시 결제해주세요.');
        }

        try {
            $result = DB::transaction(function () use ($order, $centerUser, $trainer, $tossPayment) {
                // 같은 주문의 승인이 동시에 오면(두 번 누르기) 주문 행 잠금으로 줄을 서서 하나만 신청이 된다. 뒤 요청은 앞이 만든 신청을 돌려준다
                $order = PtBookingOrder::query()->lockForUpdate()->findOrFail($order->id);

                if ($order->confirmed_at !== null) {
                    return $order;
                }

                // 승인을 기다리는 사이 결과를 모르는 주문을 끝내는 명령이 이 결제를 취소했다
                if ($order->closed_at !== null) {
                    return PtBookingOrder::CLOSED_MESSAGE;
                }

                $userCoupon = $order->user_coupon_id === null ? null : UserCoupon::query()->lockForUpdate()->findOrFail($order->user_coupon_id);

                if ($userCoupon && !$userCoupon->isAvailable()) {
                    return PtBookingOrder::COUPON_UNUSABLE_MESSAGE;
                }

                $ptBooking = $this->createPendingBooking($centerUser, $trainer, [
                    'date' => Carbon::parse($order->date)->toDateString(),
                    'start_time' => $order->start_time,
                    'purposes' => $order->purposes,
                    'description' => $order->description,
                    ...$order->getCancelPolicyInput($centerUser->center),
                ], $order);

                if (is_string($ptBooking)) {
                    return $ptBooking;
                }

                $payment = Payment::createTossPaid($ptBooking, $order, $tossPayment);
                $userCoupon?->markUsed($payment);
                $order->update([
                    'pt_booking_id' => $ptBooking->id,
                    'confirmed_at' => now()->format('Y-m-d H:i:s'),
                ]);

                return $ptBooking;
            });
        } catch (Throwable $exception) {
            // 저장 오류는 로그에 남기고, 토스에서 끝난 결제를 취소해 돈만 빠져나간 채로 남지 않게 한다
            report($exception);

            return $this->cancelApprovedPayment($order, '결제를 저장하지 못해 결제를 취소했습니다. 다시 예약해주세요.');
        }

        if ($result instanceof PtBookingOrder) {
            return $this->confirmedOrderResponse($result, $request->payment_key);
        }

        if (is_string($result)) {
            return $this->cancelApprovedPayment($order, "{$result} 결제는 취소했습니다.");
        }

        return $this->success(PtBookingResource::make($result->refresh()));
    }

    // 이미 승인한 주문. 같은 결제 키면 그 주문이 만든 신청을 돌려주고, 다른 결제 키이거나 관리자가 신청을 지웠으면 거절한다
    private function confirmedOrderResponse(PtBookingOrder $order, string $paymentKey)
    {
        if ($order->toss_payment_key !== $paymentKey || $order->pt_booking_id === null) {
            return $this->failed(PtBookingOrder::ALREADY_CONFIRMED_MESSAGE);
        }

        return $this->success(PtBookingResource::make(PtBooking::query()->findOrFail($order->pt_booking_id)));
    }

    /*
     * 토스 승인 요청이 연결 오류로 끝났을 때 결제를 조회해 실제 상태를 본다. 승인됐으면(DONE 등) 그 결제 객체를 돌려줘 승인이 된 것처럼 이어가고,
     * 승인되지 않고 끝났거나 아직 승인 전이면 주문을 끝내고 거절한다 (돈이 오가지 않았다. 아직 승인 전인 결제는 승인하지 않으면 토스가 만료한다).
     * 조회도 연결 오류면 결제 취소를 시도한다. 취소되면 주문을 끝내고, 취소도 알 수 없으면 주문을 그대로 두어 payments:close-unconfirmed-orders 가 나중에 끝낸다
     */
    private function findPaymentAfterConnectionFailure(PtBookingOrder $order): array|JsonResponse
    {
        try {
            $tossPayment = TossPayments::find($order->getTossSecretKey(), $order->toss_payment_key);
        } catch (TossConnectionException) {
            try {
                TossPayments::cancel($order->getTossSecretKey(), $order->toss_payment_key, Payment::BOOKING_NOT_SAVED_REFUND_REASON);
            } catch (TossPaymentException $exception) {
                report($exception);

                return $this->failed(PtBookingOrder::UNKNOWN_RESULT_MESSAGE);
            }

            $order->close();

            return $this->failed('결제사 응답을 받지 못해 결제를 취소했습니다. 다시 예약해주세요.');
        } catch (TossPaymentException) {
            // 토스에 결제가 없다 (승인되지 않았다)
            $order->close();

            return $this->failed(PtBookingOrder::NOT_APPROVED_MESSAGE);
        }

        if (in_array($tossPayment['status'], [...TossPayments::ENDED_STATUSES, ...TossPayments::WAITING_STATUSES], true)) {
            $order->close();

            return $this->failed(PtBookingOrder::NOT_APPROVED_MESSAGE);
        }

        return $tossPayment;
    }

    // 토스에서 승인했지만 신청으로 남기지 않는 결제를 전액 취소하고 주문을 끝낸 뒤 $message 로 거절한다.
    // 취소도 실패하면 주문을 그대로 두어 payments:close-unconfirmed-orders 가 나중에 다시 취소한다 (주문에 결제 키가 남아 있다)
    private function cancelApprovedPayment(PtBookingOrder $order, string $message): JsonResponse
    {
        try {
            TossPayments::cancel($order->getTossSecretKey(), $order->toss_payment_key, Payment::BOOKING_NOT_SAVED_REFUND_REASON);
        } catch (TossPaymentException $exception) {
            report($exception);

            return $this->failed(PtBookingOrder::UNKNOWN_RESULT_MESSAGE);
        }

        $order->close();

        return $this->failed($message);
    }

    // 결제 주문의 상품을 지금 신청할 수 있는지. 상품을 숨겼거나 지웠으면, 값을 받는 상품이 아니게 됐거나 가격이 바뀌었으면 거절 문구다 (승인 전 확인과 승인 트랜잭션이 같이 쓴다).
    // 주문 뒤 대표가 센터 키를 바꾸거나 등록을 해제한 것은 보지 않는다. 결제창은 주문에 남긴 키로 떴고 승인도 그 키로 한다
    private function getOrderProductRejectedMessage(CenterUser $centerUser, Trainer $trainer, PtBookingOrder $order): ?string
    {
        $ptProduct = PtProduct::query()->bookableFor($centerUser->center_id, $trainer->id)->find($order->pt_product_id);

        if (!$ptProduct) {
            return PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE;
        }

        if (!$ptProduct->isPaymentProduct() || (int) $ptProduct->price !== $order->getProductPrice()) {
            return PtBookingOrder::PRICE_CHANGED_MESSAGE;
        }

        return null;
    }

    /*
     * 대기 신청을 만든다. 부르는 쪽이 트랜잭션 안에서 부르고, 만들 수 없으면 거절 문구를 돌려준다.
     * $input: pt_product_id 또는 pt_ticket_id(결제 주문이면 없다), date, start_time, purposes, description
     * $order: 결제 승인으로 만드는 신청의 결제 주문. 없으면 결제 없는 신청(store)이라 결제 상품을 거절한다.
     *   있으면 그 상품이 아직 같은 가격의 결제 상품이어야 하고, 신청의 상품명과 1회 시간은 주문 때의 상품 값이다 (PtBookingOrder::toPtProductSnapshot)
     */
    private function createPendingBooking(CenterUser $centerUser, Trainer $trainer, array $input, ?PtBookingOrder $order = null): PtBooking|string
    {
        /*
         * 수락과 같은 순서(트레이너, 명부 행, 이용권)로 잡는다. 트레이너 행은 두 회원이 같은 시각을 동시에 신청하는 것을,
         * 명부 행은 같은 회원이 다른 트레이너에게 같은 시간을 동시에 신청하는 것과 무료 체험 두 번 신청을, 이용권 행은 남은 횟수 초과를 막는다
         */
        Trainer::query()->whereKey($trainer->id)->lockForUpdate()->first();

        // 잠금 전 확인 뒤 잠금을 기다리는 사이 트레이너가 근무 센터를 지웠거나 휴직, 퇴사로 바뀌었으면 볼 수 없는 센터의 신청이 생기지 않게 다시 본다
        if (!CenterTrainer::isBookable($centerUser->center_id, $trainer)) {
            return PtBooking::NOT_BOOKABLE_TRAINER_MESSAGE;
        }

        CenterUser::query()->whereKey($centerUser->id)->lockForUpdate()->first();

        if ($order !== null) {
            $rejectedMessage = $this->getOrderProductRejectedMessage($centerUser, $trainer, $order);

            if ($rejectedMessage) {
                return $rejectedMessage;
            }

            $choice = $order->toPtProductSnapshot();
        } elseif (isset($input['pt_product_id'])) {
            $ptProduct = PtProduct::query()->bookableFor($centerUser->center_id, $trainer->id)->find($input['pt_product_id']);

            if (!$ptProduct) {
                return PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE;
            }

            if ($ptProduct->type === PtProductType::TRIAL && $centerUser->hasUsedTrial()) {
                return PtBooking::TRIAL_ONCE_MESSAGE;
            }

            if ($ptProduct->requiresAppPayment()) {
                return PtBooking::PAYMENT_REQUIRED_MESSAGE;
            }

            $choice = $ptProduct;
        } else {
            $ptTicket = PtTicket::query()->usableFor($centerUser->id, $trainer->id)->lockForUpdate()->find($input['pt_ticket_id']);

            if (!$ptTicket) {
                return PtBooking::NOT_BOOKABLE_PRODUCT_MESSAGE;
            }

            if ($ptTicket->getBookableCount() < 1) {
                return PtBooking::NO_REMAINING_MESSAGE;
            }

            $choice = $ptTicket;
        }

        $scheduleRejectedMessage = $this->getScheduleRejectedMessage(
            $trainer,
            $centerUser->center,
            $centerUser->id,
            $input['date'],
            $input['start_time'],
            $choice->lesson_minutes,
            $choice instanceof PtTicket ? $choice : null,
            lastDay: $choice instanceof PtProduct ? MembershipPause::getExpiryIfIssuedToday($centerUser->id, $choice->valid_days, (int) $choice->valid_months) : null,
        );

        if ($scheduleRejectedMessage) {
            return $scheduleRejectedMessage;
        }

        [$scheduledStartedAt, $scheduledEndedAt] = self::toScheduledRange($input['date'], $input['start_time'], $choice->lesson_minutes);

        $ptBooking = PtBooking::query()->create([
            'center_id' => $centerUser->center_id,
            'center_user_id' => $centerUser->id,
            'trainer_id' => $trainer->id,
            'pt_product_id' => $choice instanceof PtProduct ? $choice->id : null,
            'pt_ticket_id' => $choice instanceof PtTicket ? $choice->id : null,
            'product_name' => $choice->name,
            'lesson_minutes' => $choice->lesson_minutes,
            // 결제 없는 상품 신청만 남긴다 (결제한 신청은 결제 주문에 있다)
            'product_snapshot' => $choice instanceof PtProduct && $order === null ? $choice->only(['type', 'lesson_count', 'price', 'valid_months', 'valid_days', 'pause_rule']) : null,
            'scheduled_started_at' => $scheduledStartedAt,
            'scheduled_ended_at' => $scheduledEndedAt,
            'purposes' => $input['purposes'] ?? null,
            'description' => $input['description'] ?? null,
            'cancel_policy' => $input['cancel_policy'],
            'cancel_hours' => $input['cancel_hours'],
            'status' => PtBookingStatus::PENDING,
        ]);

        // 알림은 커밋 뒤에 보낸다 (Notifier). 결제 승인이 실패해 롤백되면 보내지 않는다
        Notifier::send([$trainer], NotificationType::PT_BOOKING_REQUESTED, $centerUser->name, 'PT 예약을 신청했어요', $ptBooking);

        return $ptBooking;
    }

    /** 예약 변경의 시간 칸. 오늘부터 BOOKING_DAYS 일, 날짜마다 바꿀 수 있는 시작 시각 (예약 일정 시간 칸 slots 와 같은 모양).
     * 이 신청과 이 신청으로 생긴 수업이 차지한 칸은 빈 것으로 보고, 지금 예약 시각은 뺀다 (같은 시각으로는 바꾸지 않는다)
     */
    public function slots(PtBooking $ptBooking)
    {
        $rejectedMessage = $this->getRescheduleBlockedMessage($ptBooking);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        // 이용권을 쓰는 신청(다회권 신청, 승인된 신청)은 이용권 기간 밖의 날짜를 칸 없이 내려 준다 (그 날로 바꾸면 reschedule 이 '이용권 기간 밖의 날짜입니다.' 로 거절한다)
        $trainer = Trainer::query()->findOrFail($ptBooking->trainer_id);
        $days = collect(Availability::getBookingDays($trainer, $ptBooking->center, $ptBooking->lesson_minutes, $ptBooking, $ptBooking->ptTicket,
            $ptBooking->center_user_id, $ptBooking->pt_ticket_id === null ? $this->getProductLastDay($ptBooking) : null))
            ->map(fn (array $day) => [
                ...$day,
                'slots' => collect($day['slots'])->reject(fn (string $time) => "{$day['date']} {$time}:00" === $ptBooking->scheduled_started_at)->values()->all(),
            ]);

        return $this->success(Availability::withCancelDeadlines($days->all(), $ptBooking->cancel_policy, $ptBooking->cancel_hours));
    }

    /** 예약 변경 (예약확정 시트 '예약 후 24시간 이내 1회 변경 가능해요.'). 신청한 지 24시간 안에 한 번, 시작 전인 대기 신청이나 승인된 신청의 시간을 바꾼다.
     * 승인된 신청은 수업 시작 24시간 전까지만 바꾼다 (늦은 취소 구간에 들어오면 바꾸지 못한다). 바꿀 수 있는지는 시간 칸과 같은 확인(getRescheduleBlockedMessage)이다.
     * 새 시각은 신청과 같은 확인(트레이너 가능시간, 다른 신청과 수업, 오늘부터 BOOKING_DAYS 일, 지난 시각, 다회권 기간)을 하고 이 신청이 차지한 칸은 빈 것으로 본다.
     * 승인된 신청은 수업 시각도 같이 옮기고 승인 그대로 둔다 (트레이너 가능시간 안이라 다시 묻지 않는다, 정해야할것 07-18). 트레이너에게 알림이 간다
     */
    public function reschedule(PtBookingRequest $request, PtBooking $ptBooking)
    {
        $result = DB::transaction(function () use ($request, $ptBooking) {
            /*
             * 신청, 수락과 같은 순서(트레이너, 신청, 명부 행, 이용권, 수업)로 잡는다. 트레이너 행은 다른 회원이 같은 시각을 동시에 신청하거나 바꾸는 것과 수락, 수업 시작을,
             * 신청 행은 같은 신청의 두 번 변경과 취소, 수락을, 명부 행은 같은 회원의 다른 신청과 겹치는 것을, 이용권 행은 대표 환불을 막는다. 탈퇴한 트레이너는 잡지 않고 아래에서 막는다
             */
            $trainer = Trainer::query()->lockForUpdate()->find($ptBooking->trainer_id);
            $ptBooking = PtBooking::query()->lockForUpdate()->findOrFail($ptBooking->id);
            $ptBooking->setRelation('centerUser', $ptBooking->centerUser()->lockForUpdate()->firstOrFail());

            if ($ptBooking->pt_ticket_id !== null) {
                $ptBooking->setRelation('ptTicket', $ptBooking->ptTicket()->lockForUpdate()->firstOrFail());
            }

            if ($ptBooking->status === PtBookingStatus::ACCEPTED) {
                $ptBooking->setRelation('lesson', $ptBooking->lesson()->lockForUpdate()->firstOrFail());
            }

            // 탈퇴한 트레이너($trainer null)의 신청은 이 판정이 트레이너 소속으로 막는다
            $rejectedMessage = $this->getRescheduleBlockedMessage($ptBooking);

            if ($rejectedMessage) {
                return $rejectedMessage;
            }

            [$scheduledStartedAt, $scheduledEndedAt] = self::toScheduledRange($request->date, $request->start_time, $ptBooking->lesson_minutes);

            if ($scheduledStartedAt === $ptBooking->scheduled_started_at) {
                return '지금 예약과 같은 시간입니다.';
            }

            $scheduleRejectedMessage = $this->getScheduleRejectedMessage(
                $trainer,
                $ptBooking->center,
                $ptBooking->center_user_id,
                $request->date,
                $request->start_time,
                $ptBooking->lesson_minutes,
                $ptBooking->ptTicket,
                $ptBooking,
                $ptBooking->pt_ticket_id === null ? $this->getProductLastDay($ptBooking) : null,
            );

            if ($scheduleRejectedMessage) {
                return $scheduleRejectedMessage;
            }

            $ptBooking->update([
                'scheduled_started_at' => $scheduledStartedAt,
                'scheduled_ended_at' => $scheduledEndedAt,
                'rescheduled_at' => now()->format('Y-m-d H:i:s'),
            ]);

            // 승인된 신청의 수업도 같은 시각으로 옮긴다. 회차, 이용권은 그대로다
            // 옮긴 시각은 수업 30분 전 알림이 본다 (시작 30분 안으로 옮긴 수업은 보내지 않는다, SendLessonReminders)
            if ($ptBooking->status === PtBookingStatus::ACCEPTED) {
                $ptBooking->lesson->update([
                    'scheduled_started_at' => $scheduledStartedAt,
                    'scheduled_ended_at' => $scheduledEndedAt,
                    'rescheduled_at' => now()->format('Y-m-d H:i:s'),
                ]);
            }

            Notifier::send([$trainer], NotificationType::PT_BOOKING_RESCHEDULED, $ptBooking->centerUser->name, 'PT 예약 시간을 바꿨어요', $ptBooking);

            return $ptBooking;
        });

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PtBookingResource::make($result->load(['trainer', 'lesson'])));
    }

    /** 취소. 대기 신청은 언제든, 승인된 신청은 수업이 예정이고 시작 전이면 신청과 수업을 취소한다. 트레이너에게 알림이 간다.
     * 승인된 신청을 수업 시작 24시간 안에 취소하면 늦은 취소로 그 수업을 쓴 것으로 센다 (이용권 횟수가 돌아오지 않고 무료 체험은 다시 신청할 수 없다).
     * 24시간 전에 취소하면 횟수가 돌아오고, 상품 신청을 수락해 만든 무료 체험 이용권은 돌려줘 다시 신청할 수 있다 (정해야할것 07-17).
     * 신청 때 결제한 대기 신청은 토스 결제를 전액 취소한다. 토스 취소가 실패하면 롤백하고 토스 문구를 돌려준다.
     * 승인된 신청은 이용권이 생겨 취소해도 환불하지 않는다 (횟수는 위 규칙대로 돌아온다. 환불은 대표가 결제 내역에서 한다)
     */
    public function cancel(PtBooking $ptBooking)
    {
        // 헬스장을 바꾼 뒤에도 내 명부 행(어느 센터든)의 신청이면 취소한다
        if (!$ptBooking->isOwnedBy(auth()->user())) {
            return $this->failed('내 신청만 취소할 수 있습니다.');
        }

        try {
            $result = DB::transaction(fn () => $this->cancelInTransaction($ptBooking));
        } catch (TossPaymentException $exception) {
            Payment::recordRefundFailure($ptBooking, $exception);

            return $this->failed($exception->getMessage());
        }

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PtBookingResource::make($result->load(['trainer', 'lesson'])));
    }

    // 취소의 트랜잭션 안 처리. 취소할 수 없으면 거절 문구를 돌려준다
    private function cancelInTransaction(PtBooking $ptBooking): PtBooking|string
    {
        /*
         * 트레이너의 수락, 반려와 회원의 예약 변경이 동시에 오면 신청 행 잠금으로 줄을 서서 차례로 된다. 먼저 끝난 쪽에 따라 뒤 요청을 다시 판정한다:
         * 반려가 먼저면 취소는 막히고, 수락이 먼저면 승인 뒤 취소가 되고(수업 시작 24시간 안이면 늦은 취소), 취소가 먼저면 수락, 반려, 변경이 막힌다.
         * 승인된 신청은 이용권, 수업 순서로 잡는다 (대표 환불과 같은 순서). 트레이너의 수업 시작과 동시에 오면 수업 행 잠금으로 하나만 된다
         */
        $ptBooking = PtBooking::query()->lockForUpdate()->findOrFail($ptBooking->id);
        $isAccepted = $ptBooking->status === PtBookingStatus::ACCEPTED;
        $ptTicket = null;

        // 대기 중인 신청으로 보고 누른 취소는, 그사이 승인됐으면 바로 취소하지 않는다
        if ($isAccepted && request()->boolean('only_pending')) {
            return '트레이너가 이미 승인한 예약이에요. 화면을 새로고침한 뒤 다시 확인해 주세요.';
        }

        if ($isAccepted) {
            $ptTicket = $ptBooking->ptTicket()->lockForUpdate()->firstOrFail();
            $ptBooking->setRelation('lesson', $ptBooking->lesson()->lockForUpdate()->firstOrFail());
        }

        $rejectedMessage = $ptBooking->getCancelRejectedMessage();

        if ($rejectedMessage) {
            return $rejectedMessage;
        }

        if ($isAccepted) {
            $isLateCanceled = $ptBooking->cancel_policy === null && $ptBooking->lesson->isLateCancelNow();

            $ptBooking->lesson->update([
                'status' => LessonStatus::CANCELED,
                'is_late_canceled' => $isLateCanceled,
            ]);

            /*
             * 제때 취소는 횟수를 돌려준다. 뒤 회차를 당겨 다음 수업 회차와 겹치지 않게 하고, 상품 신청을 수락해 만든 무료 체험 이용권은 돌려준다 (다시 신청할 수 있다).
             * 늦게 취소하면 쓴 것으로 남겨 회차도 그대로 둔다
             */
            if (!$isLateCanceled) {
                $ptTicket->decrementRoundsAfter($ptBooking->lesson->round);

                if ($ptBooking->pt_product_id !== null) {
                    $ptTicket->returnIfUnusedTrial();
                }
            }
        }

        $ptBooking->update([
            'status' => PtBookingStatus::CANCELED,
            'canceled_at' => now()->format('Y-m-d H:i:s'),
        ]);

        $message = $isAccepted ? 'PT 예약을 취소했어요' : 'PT 예약 신청을 취소했어요';
        Notifier::send([$ptBooking->trainer], NotificationType::PT_BOOKING_CANCELED, $ptBooking->centerUser->name, $message, $ptBooking);

        // 신청 때 결제한 대기 신청은 DB 를 바꾼 뒤 마지막에 토스 결제를 취소한다. 실패하면 TossPaymentException 으로 위 취소가 롤백된다
        if (!$isAccepted) {
            Payment::refundForBooking($ptBooking, Payment::BOOKING_CANCELED_REFUND_REASON);
        }

        return $ptBooking;
    }

    /*
     * 이 신청의 시간을 지금 바꿀 수 없는 이유. 바꿀 수 있으면 null 이다 (예약 변경과 그 시간 칸이 같이 쓴다. 고른 새 시각은 보지 않는다).
     * 내 명부 행(어느 센터든, 헬스장을 바꾼 뒤의 예전 센터 신청도)의 신청이어야 하고, 나머지는 신청내역 is_reschedulable 과 같은 판정이다
     * (상태, 시각, 이용할 수 있는 센터, 한 번, 24시간, 늦은 취소 구간, 명부 행, 이용권, 트레이너 소속. PtBooking::getRescheduleRejectedMessage).
     * centerUser, ptTicket, lesson 관계는 예약 변경이 잡은 행을 넣어 두고, 시간 칸은 그대로 읽는다
     */
    private function getRescheduleBlockedMessage(PtBooking $ptBooking): ?string
    {
        if (!$ptBooking->isOwnedBy(auth()->user())) {
            return self::NOT_MY_BOOKING_TO_RESCHEDULE_MESSAGE;
        }

        return $ptBooking->getRescheduleRejectedMessage();
    }

    // 아직 이용권이 없는 상품 신청에서 고를 수 있는 마지막 날. 결제한 신청은 주문 때의 기간 값을 쓴다
    private function getProductLastDay(PtBooking $ptBooking): string
    {
        $product = $ptBooking->getProductAtRequest();

        return MembershipPause::getExpiryIfIssuedToday($ptBooking->center_user_id, $product->valid_days, (int) $product->valid_months);
    }

    /*
     * 고른 날짜, 시작 시각으로 신청할 수 없는 이유. 신청할 수 있으면 null 이다 (신청과 예약 변경이 같은 확인을 쓴다).
     *   다회권이면 그 날짜가 이용권 기간 안이어야 한다
     *   오늘부터 BOOKING_DAYS 일 안이고, 그 트레이너의 그 센터 가능시간에서 빈 시작 시각이어야 한다 (07 빈 시간 계산. 지난 시각, 다른 신청과 수업이 차지한 칸은 빠진다)
     *   이 회원(명부 행)에게 같은 시간 대기 신청이나 수업이 없어야 한다 (트레이너는 가리지 않는다)
     * $movingBooking 은 시간을 바꾸는 신청이다. 그 신청과 그 신청으로 생긴 수업이 차지한 칸은 빈 것으로 본다
     */
    private function getScheduleRejectedMessage(
        Trainer $trainer,
        Center $center,
        int $centerUserId,
        string $date,
        string $startTime,
        int $lessonMinutes,
        ?PtTicket $ptTicket,
        ?PtBooking $movingBooking = null,
        ?string $lastDay = null,
    ): ?string {
        if ($ptTicket && !$ptTicket->coversDate($date)) {
            return PtBooking::OUT_OF_TICKET_PERIOD_MESSAGE;
        }

        if (!$ptTicket && MembershipPause::isPausedOn($centerUserId, $date)) {
            return MembershipPause::PAUSED_MESSAGE;
        }

        if ($lastDay !== null && $date > $lastDay) {
            return '상품 이용 기간 밖의 날짜입니다.';
        }

        $bookingDate = Carbon::parse($date);
        $freeSlots = Availability::isWithinBookingDays($bookingDate)
            ? Availability::getFreeSlots($trainer, $center, $bookingDate, $lessonMinutes, $movingBooking)
            : [];

        if (!in_array($startTime, $freeSlots, true)) {
            return PtBooking::NOT_FREE_TIME_MESSAGE;
        }

        [$scheduledStartedAt, $scheduledEndedAt] = self::toScheduledRange($date, $startTime, $lessonMinutes);

        if (PtBooking::hasUserScheduleOverlapping($centerUserId, $scheduledStartedAt, $scheduledEndedAt, $movingBooking)) {
            return PtBooking::USER_SCHEDULE_OVERLAPPED_MESSAGE;
        }

        return null;
    }

    // 날짜와 시작 시각으로 만든 예정 시각 ['Y-m-d H:i:s' 시작, 시작 + 1회 시간]
    private static function toScheduledRange(string $date, string $startTime, int $lessonMinutes): array
    {
        $scheduledStartedAt = Carbon::parse($date)->setTimeFromTimeString($startTime);

        return [
            $scheduledStartedAt->format('Y-m-d H:i:s'),
            $scheduledStartedAt->copy()->addMinutes($lessonMinutes)->format('Y-m-d H:i:s'),
        ];
    }
}
