<?php

namespace App\Console\Commands;

use App\Models\Notice;
use Illuminate\Console\Command;

/*
 * 매분 돈다 (Kernel 스케줄). 예약 시각이 지나 게시중이 된 글 가운데 푸시 알림 발송을 켜고 아직 보내지 않은 글의 게시 알림을 보낸다 (13 알림을 만드는 사건).
 * 밤(21시 ~ 8시)에 게시된 이벤트는 Notice::pushIfPublished 가 보내지 않고 남겨서 8시에 도는 작업이 보낸다. 그 전에 기간이 끝난 이벤트는 보내지 않는다.
 * 지운 글, 임시저장 글, 푸시를 끈 글, 발행 전에 기간이 끝난 글, 이용요금 결제가 끝난 센터의 글은 찾지 않는다. 읽은 뒤 대표 수정으로 바뀐 글은 Notice::pushIfPublished 가 보낼 때의 값으로 다시 거르고,
 * 한 글에 한 번은 그 pushed_at 조건부 수정이 지킨다
 */
class PushNotices extends Command
{
    protected $signature = 'notices:push';

    protected $description = '예약 시각이 지난 공지, 이벤트의 게시 알림을 보낸다';

    public function handle(): int
    {
        // 보낸 글은 pushed_at 이 채워져 조건에서 빠지므로 나눠 읽지 않고 한 번에 읽는다 (나눠 읽으면 뒤 묶음을 건너뛴다)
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
