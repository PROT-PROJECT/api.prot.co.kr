<?php

namespace App\Console\Commands;

use App\Models\HqNotice;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PublishHqNotices extends Command
{
    protected $signature = 'hq-notices:publish';

    protected $description = '게시 시작일이 된 본사 공지의 알림을 대표에게 보낸다';

    public function handle(): void
    {
        HqNotice::query()->whereNull('notified_at')
            ->whereDate('starts_on', '<=', today()->toDateString())
            ->where(fn ($q) => $q->whereNull('ends_on')->orWhereDate('ends_on', '>=', today()->toDateString()))
            ->get()
            ->each(fn (HqNotice $notice) => DB::transaction(fn () => $notice->notifyOwners()));
    }
}
