<?php

namespace App\Traits;

use App\Utils\StringUtils;
use Illuminate\Database\Eloquent\Builder;

trait JoinsByContact
{
    const REJOIN_BLOCKED_DAYS = 7;

    public static function getJoinBlockedMessage(string $contact): ?string
    {
        if (static::query()->where('contact', $contact)->exists()) {
            return '이미 가입된 휴대폰 번호입니다.';
        }

        if (static::query()->recentlyWithdrawn()->where('contact', $contact)->exists()) {
            return '탈퇴 후 ' . self::REJOIN_BLOCKED_DAYS . '일 이내에는 재가입이 불가합니다.';
        }

        return null;
    }

    public function scopeRecentlyWithdrawn(Builder $query): void
    {
        $query->onlyTrashed()->where($query->qualifyColumn('deleted_at'), '>', now()->subDays(self::REJOIN_BLOCKED_DAYS));
    }

    public function setContactAttribute($contact)
    {
        $this->attributes['contact'] = StringUtils::extractNumber($contact);
    }
}
