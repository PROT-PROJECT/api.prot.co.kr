<?php

namespace App\Jobs;

use App\Models\PushToken;
use App\Services\Fcm;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class SendPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;

    public $backoff = 60;

    public ?int $notificationId = null;

    public ?int $centerId = null;

    public function __construct(
        public int $pushTokenId,
        public string $accountType,
        public int $accountId,
        public string $title,
        public string $body,
        public string $url,
        ?int $notificationId = null,
        ?int $centerId = null,
    ) {
        $this->notificationId = $notificationId;
        $this->centerId = $centerId;
    }

    public function handle(Fcm $fcm): void
    {
        $pushToken = PushToken::query()
            ->whereKey($this->pushTokenId)
            ->where('account_type', $this->accountType)
            ->where('account_id', $this->accountId)
            ->first();

        if ($pushToken === null) {
            return;
        }

        if (!$fcm->send($pushToken->token, $this->title, $this->body, $this->url, $this->notificationId, $this->centerId)) {
            $pushToken->delete();
        }
    }
}
