<?php

namespace App\Jobs;

use App\Exceptions\TossPaymentException;
use App\Services\TossBilling;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class DeleteTossBillingKey implements ShouldQueue, ShouldBeEncrypted
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 5;

    public function __construct(public string $billingKey)
    {
    }

    public function backoff(): array
    {
        return [60, 600, 3600, 21600];
    }

    public function handle(): void
    {
        try {
            TossBilling::delete($this->billingKey);
        } catch (TossPaymentException $exception) {
            if ($exception->tossCode !== TossBilling::INVALID_BILLING_KEY_CODE) {
                throw $exception;
            }
        }
    }
}
