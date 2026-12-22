<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Contracts\Providers\Storage;

/*
 * JWT 블랙리스트 저장소. 기본 저장소는 캐시(운영은 file)라 다른 서버가 읽지 못해서 DB 테이블(jwt_blacklists)에 둔다.
 * 이 저장소로 바꾸기 전에 캐시에 들어간 항목(이미 로그아웃한 토큰)은 get 이 캐시에서도 찾아, 바꾸자마자 로그아웃한 토큰이 되살아나지 않게 한다.
 * 토큰 수명(JWT_TTL 30일)이 지나 캐시 항목이 모두 사라지면 캐시를 읽는 부분(getLegacy)은 지워도 된다.
 */
class JwtBlacklistStorage implements Storage
{
    const TABLE = 'jwt_blacklists';

    /** @param int $minutes 이 시간이 지나면 항목을 지운다 */
    public function add($key, $value, $minutes)
    {
        $this->put($key, $value['valid_until'] ?? null, now()->addMinutes($minutes));
    }

    public function forever($key, $value)
    {
        $this->put($key, null, null);
    }

    public function get($key)
    {
        $row = DB::table(self::TABLE)
            ->where('jti', $key)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();

        if ($row === null) {
            return $this->getLegacy($key);
        }

        return $row->valid_until === null ? 'forever' : ['valid_until' => (int) $row->valid_until];
    }

    public function destroy($key)
    {
        Cache::forget($key);

        return DB::table(self::TABLE)->where('jti', $key)->delete() > 0;
    }

    // 블랙리스트만 비운다. 기본 저장소처럼 캐시 전체를 비우지 않는다
    public function flush()
    {
        DB::table(self::TABLE)->delete();
    }

    // 만료된 항목 정리 (Kernel 스케줄)
    public static function prune(): int
    {
        return DB::table(self::TABLE)->where('expires_at', '<', now())->delete();
    }

    private function put(string $key, ?int $validUntil, $expiresAt): void
    {
        DB::table(self::TABLE)->upsert(
            [['jti' => $key, 'valid_until' => $validUntil, 'expires_at' => $expiresAt]],
            ['jti'],
            ['valid_until', 'expires_at']
        );
    }

    private function getLegacy(string $key)
    {
        return Cache::get($key);
    }
}
