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

class PtBookingController extends ApiController
{
    const NOT_MY_BOOKING_TO_RESCHEDULE_MESSAGE = '내 신청만 바꿀 수 있습니다.';

    public function options(Trainer $trainer)
    {
        $centerUser = $this->getBookingCenterUserOrFail($trainer);

        $products = PtProduct::query()
            ->bookableFor($centerUser->center_id, $trainer->id)
            ->ordered()
            ->get();

        $trialProducts = $centerUser->hasUsedTrial() ? collect() : $products->where('type', PtProductType::TRIAL);

        $ptTickets = PtTicket::query()
            ->usableFor($centerUser->id, $trainer->id)
            ->alive()
            ->withUsedCount()
            ->withPendingBookingCount()
            ->orderBy('expired_on')
            ->orderBy('id')
            ->get()
            ->filter(fn (PtTicket $ptTicket) => $ptTicket->getBookableCount() >= 1)
            ->values();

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

    public function index(PtBookingRequest $request)
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $ptBookings = PtBooking::query()
            ->with(['trainer.trainerProfile', 'lesson', 'centerSubscription', 'centerUser', 'ptTicket', 'bookableCenterTrainers'])
            ->where('center_user_id', $centerUser->id)
            ->latest()
            ->latest('id')
            ->paginate($request->per_page ?? 10);

        return PtBookingResource::collection($ptBookings);
    }

    public function show(PtBooking $ptBooking)
    {
        if (!$ptBooking->isOwnedBy(auth()->user())) {
            return $this->failed('내 신청만 볼 수 있습니다.');
        }

        return $this->success(PtBookingResource::make($ptBooking->load(['trainer.trainerProfile', 'lesson', 'center'])));
    }

    public function store(PtBookingRequest $request)
    {
        $trainer = Trainer::query()->find($request->trainer_id);
        $centerUser = $this->getBookingCenterUserOrFail($trainer);
        $cancelHours = $request->filled('cancel_hours') ? $request->integer('cancel_hours') : null;

        if (!$centerUser->center->hasBookingCancelPolicy($request->cancel_policy, $cancelHours)) {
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

        $scheduleRejectedMessage = $this->getScheduleRejectedMessage($trainer, $centerUser->center, $centerUser->id, $request->date, $request->start_time, $ptProduct->lesson_minutes, null);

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
            'date' => $request->date,
            'start_time' => $request->start_time,
            'purposes' => $request->purposes,
            'description' => $request->description,
            'cancel_policy' => $request->cancel_policy,
            'cancel_hours' => $cancelHours,
        ]);

        return $this->success(PtBookingOrderResource::make($order));
    }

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

        if ($centerUser->id !== $order->center_user_id) {
            return $this->failed('결제를 시작한 헬스장이 지금 헬스장과 다릅니다. 헬스장을 확인한 뒤 다시 예약해주세요.');
        }

        $rejectedMessage = $this->getOrderProductRejectedMessage($centerUser, $trainer, $order)
            ?? ($order->user_coupon_id !== null && !$order->userCoupon->isAvailable() ? PtBookingOrder::COUPON_UNUSABLE_MESSAGE : null)
            ?? $this->getScheduleRejectedMessage($trainer, $centerUser->center, $centerUser->id, Carbon::parse($order->date)->toDateString(), $order->start_time, $order->lesson_minutes, null);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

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
                $order = PtBookingOrder::query()->lockForUpdate()->findOrFail($order->id);

                if ($order->confirmed_at !== null) {
                    return $order;
                }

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

    private function confirmedOrderResponse(PtBookingOrder $order, string $paymentKey)
    {
        if ($order->toss_payment_key !== $paymentKey || $order->pt_booking_id === null) {
            return $this->failed(PtBookingOrder::ALREADY_CONFIRMED_MESSAGE);
        }

        return $this->success(PtBookingResource::make(PtBooking::query()->findOrFail($order->pt_booking_id)));
    }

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
            $order->close();

            return $this->failed(PtBookingOrder::NOT_APPROVED_MESSAGE);
        }

        if (in_array($tossPayment['status'], [...TossPayments::ENDED_STATUSES, ...TossPayments::WAITING_STATUSES], true)) {
            $order->close();

            return $this->failed(PtBookingOrder::NOT_APPROVED_MESSAGE);
        }

        return $tossPayment;
    }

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

    private function createPendingBooking(CenterUser $centerUser, Trainer $trainer, array $input, ?PtBookingOrder $order = null): PtBooking|string
    {
        Trainer::query()->whereKey($trainer->id)->lockForUpdate()->first();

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
            'scheduled_started_at' => $scheduledStartedAt,
            'scheduled_ended_at' => $scheduledEndedAt,
            'purposes' => $input['purposes'] ?? null,
            'description' => $input['description'] ?? null,
            'cancel_policy' => $input['cancel_policy'],
            'cancel_hours' => $input['cancel_hours'],
            'status' => PtBookingStatus::PENDING,
        ]);

        Notifier::send([$trainer], NotificationType::PT_BOOKING_REQUESTED, $centerUser->name, 'PT 예약을 신청했어요', $ptBooking);

        return $ptBooking;
    }

    public function slots(PtBooking $ptBooking)
    {
        $rejectedMessage = $this->getRescheduleBlockedMessage($ptBooking);

        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        $trainer = Trainer::query()->findOrFail($ptBooking->trainer_id);
        $days = collect(Availability::getBookingDays($trainer, $ptBooking->center, $ptBooking->lesson_minutes, $ptBooking, $ptBooking->ptTicket))
            ->map(fn (array $day) => [
                ...$day,
                'slots' => collect($day['slots'])->reject(fn (string $time) => "{$day['date']} {$time}:00" === $ptBooking->scheduled_started_at)->values()->all(),
            ]);

        return $this->success(Availability::withCancelDeadlines($days->all(), $ptBooking->cancel_policy, $ptBooking->cancel_hours));
    }

    public function reschedule(PtBookingRequest $request, PtBooking $ptBooking)
    {
        $result = DB::transaction(function () use ($request, $ptBooking) {
            $trainer = Trainer::query()->lockForUpdate()->find($ptBooking->trainer_id);
            $ptBooking = PtBooking::query()->lockForUpdate()->findOrFail($ptBooking->id);
            $ptBooking->setRelation('centerUser', $ptBooking->centerUser()->lockForUpdate()->firstOrFail());

            if ($ptBooking->pt_ticket_id !== null) {
                $ptBooking->setRelation('ptTicket', $ptBooking->ptTicket()->lockForUpdate()->firstOrFail());
            }

            if ($ptBooking->status === PtBookingStatus::ACCEPTED) {
                $ptBooking->setRelation('lesson', $ptBooking->lesson()->lockForUpdate()->firstOrFail());
            }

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
            );

            if ($scheduleRejectedMessage) {
                return $scheduleRejectedMessage;
            }

            $ptBooking->update([
                'scheduled_started_at' => $scheduledStartedAt,
                'scheduled_ended_at' => $scheduledEndedAt,
                'rescheduled_at' => now()->format('Y-m-d H:i:s'),
            ]);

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

    public function cancel(PtBooking $ptBooking)
    {
        if (!$ptBooking->isOwnedBy(auth()->user())) {
            return $this->failed('내 신청만 취소할 수 있습니다.');
        }

        try {
            $result = DB::transaction(fn () => $this->cancelInTransaction($ptBooking));
        } catch (TossPaymentException $exception) {
            return $this->failed($exception->getMessage());
        }

        if (is_string($result)) {
            return $this->failed($result);
        }

        return $this->success(PtBookingResource::make($result->load(['trainer', 'lesson'])));
    }

    private function cancelInTransaction(PtBooking $ptBooking): PtBooking|string
    {
        $ptBooking = PtBooking::query()->lockForUpdate()->findOrFail($ptBooking->id);
        $isAccepted = $ptBooking->status === PtBookingStatus::ACCEPTED;
        $ptTicket = null;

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

        if (!$isAccepted) {
            Payment::refundForBooking($ptBooking, Payment::BOOKING_CANCELED_REFUND_REASON);
        }

        return $ptBooking;
    }

    private function getRescheduleBlockedMessage(PtBooking $ptBooking): ?string
    {
        if (!$ptBooking->isOwnedBy(auth()->user())) {
            return self::NOT_MY_BOOKING_TO_RESCHEDULE_MESSAGE;
        }

        return $ptBooking->getRescheduleRejectedMessage();
    }

    private function getScheduleRejectedMessage(
        Trainer $trainer,
        Center $center,
        int $centerUserId,
        string $date,
        string $startTime,
        int $lessonMinutes,
        ?PtTicket $ptTicket,
        ?PtBooking $movingBooking = null,
    ): ?string {
        if ($ptTicket && !$ptTicket->coversDate($date)) {
            return PtBooking::OUT_OF_TICKET_PERIOD_MESSAGE;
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

    private static function toScheduledRange(string $date, string $startTime, int $lessonMinutes): array
    {
        $scheduledStartedAt = Carbon::parse($date)->setTimeFromTimeString($startTime);

        return [
            $scheduledStartedAt->format('Y-m-d H:i:s'),
            $scheduledStartedAt->copy()->addMinutes($lessonMinutes)->format('Y-m-d H:i:s'),
        ];
    }
}
