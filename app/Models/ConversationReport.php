<?php

namespace App\Models;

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

    const NOTHING_TO_HANDLE_MESSAGE = '처리할 신고가 없습니다.';

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 관리자가 처리하기 전의 신고
    public function scopePending(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('handled_at'));
    }

    // 최초 확인 기한: 영업일(주말, 공휴일 제외) 기준 24시간. 쉬는 날 접수하면 다음 영업일 0시부터 센다
    public static function getFirstCheckDueAt(Carbon $reportedAt): Carbon
    {
        $isHoliday = fn (Carbon $date) => $date->isWeekend() || Holiday::query()->where('date', $date->toDateString())->exists();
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
