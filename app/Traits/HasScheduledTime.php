<?php

namespace App\Traits;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/*
 * 예정 시각(scheduled_started_at ~ scheduled_ended_at)을 가진 모델 (수업, 예약 신청). 07 바쁜 시간과 신청, 수락의 겹침 확인이 쓴다.
 * 시작 시각이 지났는지는 이 트레이트의 기준 하나로 본다: 시작 시각이 지금과 같거나 지났으면 지난 것이다 (정각에 시작하는 수업은 그 시각에 시작한 것으로 본다).
 * 예약 일정 시간 칸, 신청, 수락, 예약 변경, 승인 뒤 취소가 같이 써서, 정각에 신청하고 수락된 수업을 처음부터 취소할 수 없는 일이 생기지 않는다
 */
trait HasScheduledTime
{
    // 이 시간과 겹친다 ([시작, 끝) 이 서로 겹친다). 시각은 'Y-m-d H:i:s' 글자다
    public function scopeOverlapping(Builder $query, string $startedAt, string $endedAt): void
    {
        $query->where($query->qualifyColumn('scheduled_started_at'), '<', $endedAt)
            ->where($query->qualifyColumn('scheduled_ended_at'), '>', $startedAt);
    }

    // 그 시작 시각('Y-m-d H:i:s')이 지금과 같거나 지났다. 아직 행이 없는 예약 일정 시간 칸(07 빈 시간 계산)도 이 기준으로 뺀다
    public static function isStartPassed(string $startedAt): bool
    {
        return Carbon::parse($startedAt)->lte(now());
    }

    // 예정 시작 시각이 지금과 같거나 지났다 (수락은 지난 신청을 막고, 예약 변경과 승인 뒤 취소는 시작 전인 신청, 수업만 받는다)
    public function hasScheduledStartPassed(): bool
    {
        return self::isStartPassed($this->scheduled_started_at);
    }

    // 예정 시작 시각이 아직 오지 않았다 (hasScheduledStartPassed 의 반대를 쿼리로 본다. 트레이너 응답 대기 목록)
    public function scopeWhereStartNotPassed(Builder $query): void
    {
        $query->where($query->qualifyColumn('scheduled_started_at'), '>', now()->format('Y-m-d H:i:s'));
    }
}
