<?php

namespace App\Jobs;

use App\Exceptions\TossPaymentException;
use App\Services\TossBilling;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/*
 * 더 쓰지 않는 빌링키를 토스페이먼츠에서 지운다 (이용 종료, 카드 변경, 등록하다 만 카드. App\Services\SubscriptionBilling 이 넣는다).
 * 빌링키는 구독에서 먼저 지우므로 이 작업이 유일하게 갖고 있다. 큐 표와 실패한 작업 표에 평문으로 남지 않게 작업 내용을 암호화한다
 */
class DeleteTossBillingKey implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;

    public function __construct(public string $billingKey)
    {
    }

    // 토스페이먼츠 장애가 풀릴 때까지 간격을 늘려 다시 한다 (초)
    public function backoff(): array
    {
        return [60, 600, 3600, 21600];
    }

    public function handle(): void
    {
        try {
            TossBilling::delete($this->billingKey);
        } catch (TossPaymentException $exception) {
            // 토스에 이미 없는 빌링키다 (앞 시도에서 지웠지만 답을 받지 못했다)
            if ($exception->tossCode !== TossBilling::INVALID_BILLING_KEY_CODE) {
                throw $exception;
            }
        }
    }
}
