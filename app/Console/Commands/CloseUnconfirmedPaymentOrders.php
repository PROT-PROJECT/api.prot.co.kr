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

/*
 * 결과를 모르는 회원앱 PT 예약 결제를 끝낸다 (사용자 지시 11-30). 10분마다 돈다 (Console\Kernel).
 * 결제 키를 남겼지만 승인도 끝냄도 없는 주문(PtBookingOrder::whereResultUnknown)은 승인 요청이나 취소가 연결 오류로 끝나 토스에서 승인됐는지 모르는 결제다.
 * 토스에 결제를 물어 승인돼 있으면(DONE, 가상계좌 입금 대기 등) 취소하고, 돈이 오가지 않고 끝났으면 그대로 끝낸다.
 * 아직 승인 전(READY, IN_PROGRESS)이면 한 시간이 지난 뒤에 끝낸다 (승인하지 않은 결제는 토스가 만료한다). 토스에 연결하지 못하면 다음에 다시 본다.
 * 회원이 같은 예약을 새 주문으로 다시 결제해도 앞 결제가 승인된 채 버려지지 않게 한다
 */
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

    // 주문 행을 잡고 다시 확인한 뒤 토스에 묻는다. 같은 주문을 회원이 다시 승인하면 주문 행 잠금으로 줄을 선다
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
                // 토스에 결제가 없다 (승인되지 않았다)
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
