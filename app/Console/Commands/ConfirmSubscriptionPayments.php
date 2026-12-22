<?php

namespace App\Console\Commands;

use App\Exceptions\TossPaymentException;
use App\Models\SubscriptionPayment;
use App\Services\SubscriptionBilling;
use App\Services\TossBilling;
use Illuminate\Console\Command;
use Throwable;

/*
 * 결제됐는지 모르는 이용요금 결제를 토스페이먼츠에 주문번호로 조회해 끝낸다. 매분 돈다 (Console\Kernel).
 * 확인이 끝날 때까지 그 센터는 결제, 카드 변경, 해지를 할 수 없어 오래 두지 않는다. 자동결제 승인은 60초까지 걸려서 2분이 지난 결제만 본다 (SubscriptionPayment::whereConfirmable)
 */
class ConfirmSubscriptionPayments extends Command
{
    protected $signature = 'subscriptions:confirm-payments';

    protected $description = '결과를 모르는 이용요금 결제를 토스페이먼츠에 조회해 끝낸다';

    public function handle(SubscriptionBilling $billing): int
    {
        $hasFailed = false;

        SubscriptionPayment::query()
            ->whereConfirmable()
            ->orderBy('id')
            ->pluck('id')
            ->each(function (int $paymentId) use ($billing, &$hasFailed) {
                try {
                    $billing->confirm($paymentId);
                } catch (Throwable $exception) {
                    // 토스에 연결하지 못했거나 토스 쪽 장애면 다음에 다시 조회한다
                    if ($exception instanceof TossPaymentException && TossBilling::isResultUnknown($exception)) {
                        return;
                    }

                    report($exception);
                    $hasFailed = true;
                }
            });

        return $hasFailed ? self::FAILURE : self::SUCCESS;
    }
}
