<?php

namespace App\Models;

use App\Enums\ConversationReportReason;
use App\Enums\NotificationType;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;

/*
 * 회원이나 트레이너가 대화를 신고한 행 (대화 머리줄의 신고, 사용자 지시 12-14 Apple 1.2 심사 대응). 신고한 사람은 회원(user_id)과 트레이너(trainer_id) 중 하나만 채운다.
 * 관리자가 대화 내용을 보고 처리를 마치면 handled_at 을 채운다. 처리하기 전의 신고가 있는 대화의 메시지는 보낸 사람이 탈퇴해도 지우지 않는다 (ErasesPersonalInfo)
 */
class ConversationReport extends BaseModel
{
    use HasFactory;

    const ALREADY_REPORTED_MESSAGE = '이미 신고한 대화입니다.';

    const WRONG_RANGE_MESSAGE = '신고할 대화 구간을 다시 선택해 주세요.';

    const DETAIL_MAX_LENGTH = 1000;

    const NOTHING_TO_HANDLE_MESSAGE = '처리할 신고가 없습니다.';

    const APPEAL_ANSWER_REQUIRED_MESSAGE = '이의제기가 있는 신고는 안내 내용을 적어 주세요.';

    const UNSEEN_APPEAL_MESSAGE = '그사이 이의제기가 들어왔습니다. 새로고침한 뒤 확인해 주세요.';

    const RESULT_MAX_LENGTH = 1000;

    // 결과를 알린 뒤 이의제기를 받는 날 수
    const APPEAL_DAYS = 7;

    const RESULT_NOTIFICATION_TITLE = '신고 처리 결과';

    const RESULT_NOTIFICATION_MESSAGE = '신고하신 내용의 처리 결과를 확인해 주세요.';

    // 처리 전인 신고를 $lastId 까지 처리하고, 안내 내용이 있으면 신고한 사람에게 알린다. 거절하면 그 이유를 돌려준다
    public static function handleUpTo(Conversation $conversation, int $lastId, ?string $message, array $seenAppealIds = []): ?string
    {
        return DB::transaction(function () use ($conversation, $lastId, $message, $seenAppealIds) {
            // 그사이 담당자가 바뀌었을 수 있어 대화 행을 먼저 잠그고 다시 본다
            if (Conversation::query()->whereKey($conversation->id)->lockForUpdate()->value('assigned_admin_id') !== auth()->id()) {
                return Admin::NOT_ASSIGNED_HANDLE_MESSAGE;
            }

            $reports = $conversation->reports()->pending()->where('id', '<=', $lastId)->with(['user', 'trainer'])->lockForUpdate()->get();

            if ($reports->isEmpty()) {
                return self::NOTHING_TO_HANDLE_MESSAGE;
            }

            // 화면을 연 뒤에 들어온 이의제기는 읽지 않은 채 종결하지 않는다
            if ($reports->contains(fn (self $report) => $report->appealed_at !== null && !in_array($report->id, $seenAppealIds))) {
                return self::UNSEEN_APPEAL_MESSAGE;
            }

            if ($message === null && $reports->contains(fn (self $report) => $report->appealed_at !== null)) {
                return self::APPEAL_ANSWER_REQUIRED_MESSAGE;
            }

            $now = now()->format('Y-m-d H:i:s');

            foreach ($reports as $report) {
                $result = [];

                if ($message !== null) {
                    $result = $report->appealed_at === null
                        ? ['result_message' => $message, 'result_notified_at' => $now]
                        : ['appeal_result_message' => $message, 'appeal_result_notified_at' => $now];
                }

                $report->update(['handled_at' => $now, ...$result]);
            }

            if ($message !== null) {
                // 한 사람이 여러 번 신고했어도 한 번만 알린다
                $reporters = $reports->map->getReporter()->unique(fn ($reporter) => $reporter->getMorphClass() . $reporter->id);
                Notifier::send($reporters, NotificationType::REPORT_RESULT, self::RESULT_NOTIFICATION_TITLE, self::RESULT_NOTIFICATION_MESSAGE);
            }

            return null;
        });
    }

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 관리자가 처리하기 전의 신고
    public function scopePending(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('handled_at'));
    }

    // 최초 확인 기한: 영업일(주말, 공휴일 제외) 기준 24시간. 쉬는 날 접수하면 다음 영업일 0시부터 센다
    const URGENT_REASONS = [ConversationReportReason::SEXUAL, ConversationReportReason::FRAUD];

    // 긴급 신고(성범죄, 사기·개인정보)는 운영시간(영업일 09~22시) 기준 1시간 (본사 취급기준 I03 5)
    public static function getFirstCheckDueAt(Carbon $reportedAt, ?string $reason = null): Carbon
    {
        $isHoliday = fn (Carbon $date) => $date->isWeekend() || Holiday::query()->where('date', $date->toDateString())->exists();

        if (self::isUrgent($reason)) {
            $startedAt = $reportedAt->copy();

            while ($isHoliday($startedAt) || $startedAt->hour >= 22) {
                $startedAt->addDay()->setTime(9, 0);
            }

            if ($startedAt->hour < 9) {
                $startedAt->setTime(9, 0);
            }

            $dueAt = $startedAt->copy()->addHour();
            $closedAt = $startedAt->copy()->setTime(22, 0);

            if ($dueAt->lte($closedAt)) {
                return $dueAt;
            }

            $seconds = $dueAt->getTimestamp() - $closedAt->getTimestamp();

            do {
                $startedAt->addDay()->setTime(9, 0);
            } while ($isHoliday($startedAt));

            return $startedAt->addSeconds($seconds);
        }

        $startedAt = $reportedAt->copy();

        while ($isHoliday($startedAt)) {
            $startedAt->addDay()->startOfDay();
        }

        $dueAt = $startedAt->addDay();

        while ($isHoliday($dueAt)) {
            $dueAt->addDay();
        }

        return $dueAt;
    }

    public static function isUrgent(?string $reason): bool
    {
        return in_array($reason, self::URGENT_REASONS, true);
    }

    // 신고한 계정 (회원이나 트레이너)
    public function getReporter(): User|Trainer
    {
        return $this->user ?? $this->trainer;
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class);
    }

    // 신고한 회원. 탈퇴한 회원의 신고도 남는다. 트레이너가 신고한 행은 비어 있다
    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    // 신고한 트레이너. 탈퇴한 트레이너의 신고도 남는다. 회원이 신고한 행은 비어 있다
    public function trainer()
    {
        return $this->belongsTo(Trainer::class)->withTrashed();
    }
}
