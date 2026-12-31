<?php

namespace App\Jobs;

use App\Models\PushToken;
use App\Services\Fcm;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

// 기기(토큰) 하나에 푸시 하나. 실패하면 3번까지 돌고 그래도 안 되면 failed_jobs 에 남는다
class SendPush implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;

    // FCM 이 잠깐 넘쳤을 때(429, 503) 바로 다시 보내지 않는다
    public $backoff = 60;

    // 알림 화면에 남긴 이 계정의 알림 (푸시를 열면 읽음으로 바꾼다). 남기지 않는 알림은 null.
    // 생성자 승격이 아닌 기본값이 있는 칸으로 두어, 이 칸이 생기기 전에 큐에 쌓인 잡을 풀어도 null 로 읽힌다
    public ?int $notificationId = null;

    // 푸시가 여는 화면을 열기 전에 트레이너앱이 고를 지금 센터 (NotificationType::getCenterId). 고르지 않는 알림은 null. notificationId 와 같은 까닭으로 기본값이 있는 칸이다
    public ?int $centerId = null;

    // 광고 푸시를 보낸 지점. 광고가 아니면 null. 광고는 보낼 때마다(다시 보낼 때도) 시각, 설정, 동의를 다시 본다. notificationId 와 같은 까닭으로 기본값이 있는 칸이다
    public ?int $marketingCenterId = null;

    public function __construct(
        public int $pushTokenId,
        public string $accountType,
        public int $accountId,
        public string $title,
        public string $body,
        public string $url,
        ?int $notificationId = null,
        ?int $centerId = null,
        ?int $marketingCenterId = null,
    ) {
        $this->notificationId = $notificationId;
        $this->centerId = $centerId;
        $this->marketingCenterId = $marketingCenterId;
    }

    public function handle(Fcm $fcm): void
    {
        // 잡이 도는 사이 로그아웃했거나 다른 계정으로 옮겨진 기기에는 보내지 않는다
        $pushToken = PushToken::query()
            ->whereKey($this->pushTokenId)
            ->where('account_type', $this->accountType)
            ->where('account_id', $this->accountId)
            ->first();

        if ($pushToken === null) {
            return;
        }

        // 처음 넣을 때와 지금 사이에 밤이 됐거나 동의를 철회했으면 광고는 보내지 않는다 (다시 돌리지 않는다)
        if ($this->marketingCenterId !== null && !SendNotification::canSendMarketing($this->accountType, $this->accountId, $this->marketingCenterId)) {
            return;
        }

        // FCM 이 없어진 토큰이라고 답하면 지우고 끝낸다 (정해야할것 15-F8)
        if (!$fcm->send($pushToken->token, $this->title, $this->body, $this->url, $this->notificationId, $this->centerId)) {
            $pushToken->delete();
        }
    }
}
