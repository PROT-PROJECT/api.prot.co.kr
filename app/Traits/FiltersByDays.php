<?php

namespace App\Traits;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

// 목록의 날짜 기간 필터 (관리자 목록, 대표 결제 내역)
trait FiltersByDays
{
    // 이 컬럼의 시각이 날짜 범위 안이다. 시작일은 그날 00:00:00 부터, 끝일은 그날 23:59:59 까지이고 null 인 쪽은 거르지 않는다
    public function scopeWhereWithinDays(Builder $query, string $column, ?string $startedOn, ?string $endedOn): void
    {
        $column = $query->qualifyColumn($column);

        if ($startedOn !== null) {
            $query->where($column, '>=', Carbon::parse($startedOn)->startOfDay()->format('Y-m-d H:i:s'));
        }

        if ($endedOn !== null) {
            $query->where($column, '<=', Carbon::parse($endedOn)->endOfDay()->format('Y-m-d H:i:s'));
        }
    }
}
