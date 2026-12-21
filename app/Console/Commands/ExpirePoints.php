<?php

namespace App\Console\Commands;

use App\Models\PointHistory;
use App\Models\User;
use App\Services\PointWallet;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpirePoints extends Command
{
    protected $signature = 'points:expire';

    protected $description = '소멸일이 된 포인트를 소멸 내역으로 남긴다';

    public function handle(): int
    {
        $today = today();

        $owners = PointHistory::query()
            ->whereLot()
            ->where('remaining_point', '>', 0)
            ->where('expires_on', '<=', $today->toDateString())
            ->distinct()
            ->get(['user_id', 'center_id']);

        foreach ($owners as $owner) {
            DB::transaction(function () use ($owner, $today) {
                User::withTrashed()->whereKey($owner->user_id)->lockForUpdate()->first();

                (new PointWallet((int) $owner->user_id, (int) $owner->center_id))->expire($today);
            });
        }

        return self::SUCCESS;
    }
}
