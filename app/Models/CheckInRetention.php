<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/*
 * 탈퇴한 회원의 지점별 출석 분리 보관 (사용자 지시 12-31). 탈퇴하고 7일 뒤 개인정보를 지울 때(User::eraseOwnRecords) 지점마다
 * 이름과 입장 시각(퇴장 시각이 있으면 그것까지)만 이 표로 옮기고, 원본 출석은 지운다. 이 표에는 회원, 명부로 이어지는 칸이 없다.
 * 보관 기간은 config('retention.check_in_days') 하나다. 지나면 check-ins:purge-retained 가 매일 지운다.
 * 출석 원본을 지우므로 탈퇴한 회원의 지난 출석은 지점 대시보드, 통계의 출석 수에서도 빠진다
 */
class CheckInRetention extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    private const CHUNK = 500;

    // 이 명부 행들의 출석을 이름과 시각만 옮기고 원본을 지운다. 옮기는 것과 지우는 것을 한 트랜잭션에 묶어 몇 번을 불러도 두 번 쌓이지 않는다
    public static function separate(iterable $centerUserIds): void
    {
        $archivedAt = now()->format('Y-m-d H:i:s');

        CheckIn::query()->whereIn('center_user_id', collect($centerUserIds))->with('centerUser:id,name')->chunkById(self::CHUNK, function ($checkIns) use ($archivedAt) {
            DB::transaction(function () use ($checkIns, $archivedAt) {
                static::query()->insert($checkIns->map(fn (CheckIn $checkIn) => [
                    'center_id' => $checkIn->center_id,
                    'name' => $checkIn->centerUser->name,
                    'checked_in_at' => $checkIn->checked_in_at,
                    // 자동으로 닫은 퇴장 시각은 실제 퇴장이 아니라 남기지 않는다
                    'checked_out_at' => $checkIn->is_auto_checked_out ? null : $checkIn->checked_out_at,
                    'archived_at' => $archivedAt,
                ])->all());

                CheckIn::query()->whereKey($checkIns->modelKeys())->delete();
            });
        });
    }

    // 보관 기간이 지난 행
    public function scopeExpired(Builder $query): void
    {
        $query->where('archived_at', '<', now()->subDays(config('retention.check_in_days')));
    }
}
