<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/*
 * 탈퇴한 회원의 지점별 출석 분리 보관 (사용자 지시 12-31). 탈퇴하고 7일 뒤 개인정보를 지울 때(User::eraseOwnRecords) 지점마다
 * 이름과 입장 시각(퇴장 시각이 있으면 그것까지)만 이 표로 옮기고, 원본 출석은 지운다. 이 표에는 회원, 명부로 이어지는 칸이 없다.
 * 보관 기간은 config('retention.check_in_days') 하나다. 지나면 check-ins:purge-retained 가 매일 지운다.
 * 명부(center_users)에는 마지막 방문일(last_visited_on) 한 값만 남겨 휴면 판정과 소급 휴회 판정에 쓴다. 보관 기간이 지나면 이 값도 지운다.
 * 출석 원본을 지우므로 탈퇴한 회원의 지난 출석은 지점 대시보드, 통계의 출석 수에서도 빠진다
 */
class CheckInRetention extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    private const CHUNK = 500;

    // 이 명부 행들의 출석을 이름과 시각만 옮기고 원본을 지운다. 묶음마다 트랜잭션 안에서 원본을 잠그고 다시 읽어, 동시에 도는 다른 실행이나
    // 관리자 수정과 겹쳐도 남아 있는 행만 옮긴다. 옮긴 수와 지운 수가 다르면 되돌린다. 명부에는 마지막 방문일 한 값만 남긴다
    public static function separate(iterable $centerUserIds): void
    {
        $archivedAt = now()->format('Y-m-d H:i:s');

        CheckIn::query()->whereIn('center_user_id', collect($centerUserIds))->select('id')->chunkById(self::CHUNK, function ($chunk) use ($archivedAt) {
            DB::transaction(function () use ($chunk, $archivedAt) {
                $checkIns = CheckIn::query()->whereKey($chunk->modelKeys())->lockForUpdate()->with('centerUser:id,name')->get();

                if ($checkIns->isEmpty()) {
                    return;
                }

                static::query()->insert($checkIns->map(fn (CheckIn $checkIn) => [
                    'center_id' => $checkIn->center_id,
                    'name' => $checkIn->centerUser->name,
                    'checked_in_at' => $checkIn->checked_in_at,
                    // 자동으로 닫은 퇴장 시각은 실제 퇴장이 아니라 남기지 않는다
                    'checked_out_at' => $checkIn->is_auto_checked_out ? null : $checkIn->checked_out_at,
                    'archived_at' => $archivedAt,
                ])->all());

                if (CheckIn::query()->whereKey($checkIns->modelKeys())->delete() !== $checkIns->count()) {
                    throw new RuntimeException('분리 보관한 출석 수와 지운 원본 수가 다릅니다.');
                }

                foreach ($checkIns->groupBy('center_user_id') as $centerUserId => $rows) {
                    $lastVisitedOn = Carbon::parse($rows->max('checked_in_at'))->toDateString();

                    DB::table('center_users')->where('id', $centerUserId)
                        ->where(fn ($query) => $query->whereNull('last_visited_on')->orWhere('last_visited_on', '<', $lastVisitedOn))
                        ->update(['last_visited_on' => $lastVisitedOn]);
                }
            });
        });
    }

    // 보관 일수. 값이 없거나 비어 있으면 365일이고, 있는데 양의 정수가 아니면 예외로 막는다 (잘못된 설정으로 곧바로 지우지 않게)
    public static function days(): int
    {
        $days = config('retention.check_in_days');

        if ($days === null || $days === '') {
            return 365;
        }

        $valid = filter_var($days, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($valid === false) {
            throw new InvalidArgumentException('보관 일수(CHECK_IN_RETENTION_DAYS)는 1 이상의 정수여야 합니다.');
        }

        return $valid;
    }

    // 보관 기간이 지나면 명부의 마지막 방문일도 지운다 (방문일 기준으로 세므로 보관분보다 며칠 먼저 사라질 수 있다)
    public static function purgeLastVisitedOn(): int
    {
        return DB::table('center_users')->whereNotNull('last_visited_on')->where('last_visited_on', '<', now()->subDays(self::days())->toDateString())->update(['last_visited_on' => null]);
    }

    // 보관 기간이 지난 행
    public function scopeExpired(Builder $query): void
    {
        $query->where('archived_at', '<', now()->subDays(self::days()));
    }
}
