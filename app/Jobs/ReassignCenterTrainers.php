<?php

namespace App\Jobs;

use App\Models\CenterTrainer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ReassignCenterTrainers implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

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
