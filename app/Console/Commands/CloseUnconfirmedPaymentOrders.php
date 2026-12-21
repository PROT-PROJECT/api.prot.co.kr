<?php

namespace App\Console\Commands;

use App\Exceptions\TossConnectionException;
use App\Exceptions\TossPaymentException;
use App\Models\Payment;
use App\Models\PtBookingOrder;
use App\Services\TossPayments;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CloseUnconfirmedPaymentOrders extends Command
{
    protected $signature = 'payments:close-unconfirmed-orders';

    protected $description = '결과를 모르는 PT 예약 결제를 토스페이먼츠에 물어 승인된 결제는 취소하고 주문을 끝낸다';

    public function handle(): int
    {
        PtBookingOrder::query()
            ->whereResultUnknown()
            ->orderBy('id')
            ->pluck('id')
            ->each(fn (int $orderId) => $this->closeOrder($orderId));

        return self::SUCCESS;
    }

    private function closeOrder(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $order = PtBookingOrder::query()->whereResultUnknown()->lockForUpdate()->find($orderId);

            if (!$order) {
                return;
            }

            try {
                $tossPayment = TossPayments::find($order->getTossSecretKey(), $order->toss_payment_key);
            } catch (TossConnectionException) {
                return;
            } catch (TossPaymentException) {
                $order->close();

                return;
            }

            if (in_array($tossPayment['status'], TossPayments::WAITING_STATUSES, true)) {
                if (Carbon::parse($order->updated_at)->addMinutes(PtBookingOrder::WAITING_EXPIRE_MINUTES)->isPast()) {
                    $order->close();
                }

                return;
            }

            if (!in_array($tossPayment['status'], TossPayments::ENDED_STATUSES, true)) {
                try {
                    TossPayments::cancel($order->getTossSecretKey(), $order->toss_payment_key, Payment::BOOKING_NOT_SAVED_REFUND_REASON);
                } catch (TossPaymentException $exception) {
                    report($exception);

                    return;
                }
            }

            $order->close();
        });
    }
}
