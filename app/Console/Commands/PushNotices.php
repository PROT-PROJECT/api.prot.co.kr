<?php

namespace App\Console\Commands;

use App\Models\Notice;
use Illuminate\Console\Command;

class PushNotices extends Command
{
    protected $signature = 'notices:push';

    protected $description = '예약 시각이 지난 공지, 이벤트의 게시 알림을 보낸다';

    public function handle(): int
    {
        Notice::query()
            ->wherePushWaiting()
            ->whereCenterUsable()
            ->orderBy('published_at')
            ->orderBy('id')
            ->get()
            ->each(fn (Notice $notice) => $notice->pushIfPublished());

        return self::SUCCESS;
    }
}
