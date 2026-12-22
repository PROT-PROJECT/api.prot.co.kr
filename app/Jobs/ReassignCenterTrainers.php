<?php

namespace App\Jobs;

use App\Models\CenterTrainer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

// 센터를 이용할 수 있는지 바뀐 뒤 그 센터에서 근무하는 트레이너의 지금 센터를 다시 정한다 (설계서 17 이용요금.md). SubscriptionBilling 이 커밋 뒤에 넣는다
//   이용할 수 없던 센터가 열림 (prepareOpening): 이용할 수 없는 센터에 머물던 트레이너를 이용할 수 있는 센터로 옮긴다
//   결제 없이 이용을 꺼서 이용이 멈춤 (stopExemption): 이 센터가 지금 센터인 트레이너를 이용할 수 있는 다른 소속 센터로 옮긴다
// 이용이 끝날 때의 트레이너 옮기기는 CloseEndedCenter 가 한다
class ReassignCenterTrainers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // 작업이 실패하면 1분 뒤 다시 한다. 다시 해도 결과가 같다
    public $tries = 3;

    public $backoff = 60;

    public function __construct(public int $centerId)
    {
    }

    public function handle(): void
    {
        CenterTrainer::reassignCurrentCentersOf($this->centerId);
    }
}
