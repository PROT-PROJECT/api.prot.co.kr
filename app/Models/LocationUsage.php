<?php

namespace App\Models;

use App\Utils\AuthUtils;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;

/*
 * 위치정보 이용 사실 확인자료 (위치정보법 제16조 제2항, 앱 위치기반서비스 이용약관). 어느 계정이 언제 어떤 기능에 위치를 썼는지 남긴다.
 * 위치는 거리 계산에만 쓰고 저장하지 않으므로 좌표 칸을 두지 않는다. 앱이 기기 안에서만 쓰는 위치(지도 가운데를 내 위치로 옮기기)는 서버로 오지 않아 남지 않는다
 */
class LocationUsage extends BaseModel
{
    use MassPrunable;

    // 보관하는 달 수. 앱 약관과 개인정보처리방침에 적은 기간이라 바꾸면 그 글도 같이 바꾼다
    const KEEP_MONTHS = 6;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    // 요청에 위치가 왔을 때 그 요청의 계정으로 남긴다. 센터 목록은 로그인 없이도 열리는 경로라 계정이 없으면(토큰 없음) 남기지 않는다
    public static function record(string $type, ?float $latitude): void
    {
        $account = $latitude === null ? null : AuthUtils::getAccount();

        if ($account === null) {
            return;
        }

        $locationUsage = new static(['type' => $type]);
        $locationUsage->account()->associate($account);
        $locationUsage->save();
    }

    // 위치 동의를 하지 않았거나 철회한 회원, 트레이너가 보낸 기기 위치는 쓰지 않는다. 로그인하지 않은 요청은 계정이 없어 해당하지 않는다
    public static function isRefused(): bool
    {
        $account = AuthUtils::getAccount();

        return ($account instanceof User || $account instanceof Trainer) && $account->location_agreed_at === null;
    }

    // model:prune 이 매일 지운다 (Kernel 스케줄)
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonthsNoOverflow(self::KEEP_MONTHS));
    }

    // 위치를 쓴 계정 (회원 User, 트레이너 Trainer)
    public function account()
    {
        return $this->morphTo()->withTrashed();
    }
}
