<?php

namespace App\Console\Commands;

use App\Enums\LessonConfirmStatus;
use App\Models\Lesson;
use Illuminate\Console\Command;

class AutoConfirmLessons extends Command
{
    protected $signature = 'lessons:auto-confirm';

    protected $description = '회원이 기한 안에 답하지 않은 수업 확인을 자동 완료한다';

    public function handle(): void
    {
        // 답하는 중인 회원과 겹치지 않게 대기인 행만 한 번에 바꾼다
        $now = now()->format('Y-m-d H:i:s');

        Lesson::query()
            ->where('member_confirm_status', LessonConfirmStatus::PENDING)
            ->where('member_confirm_due_at', '<=', $now)
            ->update(['member_confirm_status' => LessonConfirmStatus::AUTO_CONFIRMED, 'member_confirm_resolved_at' => $now, 'auto_confirmed_at' => $now]);
    }
}
