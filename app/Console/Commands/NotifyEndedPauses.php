<?php

namespace App\Console\Commands;

use App\Models\MembershipPause;
use Illuminate\Console\Command;

class NotifyEndedPauses extends Command
{
    protected $signature = 'membership-pauses:notify-ended';

    protected $description = '어제 예정대로 끝난 휴회를 회원, 대표, 트레이너에게 알린다';

    public function handle(): int
    {
        MembershipPause::query()
            ->where('status', MembershipPause::APPROVED)
            ->where('ended_on', today()->subDay()->toDateString())
            ->whereNull('released_at')
            ->get()
            ->each(fn (MembershipPause $pause) => rescue(fn () => $pause->notifyEnded()));

        return self::SUCCESS;
    }
}
