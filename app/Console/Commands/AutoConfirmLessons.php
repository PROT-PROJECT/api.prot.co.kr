<?php

namespace App\Console\Commands;

use App\Enums\LessonConfirmStatus;
use App\Models\Center;
use App\Models\Lesson;
use Illuminate\Console\Command;

class AutoConfirmLessons extends Command
{
    protected $signature = 'lessons:auto-confirm';

    protected $description = '회원이 기한 안에 답하지 않은 수업 확인을 자동 완료한다';

    public function handle(): void
    {
        $centerIds = Lesson::query()->where('member_confirm_status', LessonConfirmStatus::PENDING)->distinct()->pluck('center_id');

        foreach (Center::withTrashed()->findMany($centerIds) as $center) {
            // 답하는 중인 회원과 겹치지 않게 대기인 행만 한 번에 바꾼다
            Lesson::query()
                ->where('center_id', $center->id)
                ->where('member_confirm_status', LessonConfirmStatus::PENDING)
                ->where('member_confirm_requested_at', '<=', now()->subHours($center->lesson_confirm_hours)->format('Y-m-d H:i:s'))
                ->update(['member_confirm_status' => LessonConfirmStatus::AUTO_CONFIRMED, 'member_confirm_resolved_at' => now()->format('Y-m-d H:i:s')]);
        }
    }
}
