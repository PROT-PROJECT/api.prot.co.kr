<?php

namespace App\Traits;

use App\Utils\StringUtils;
use Illuminate\Database\Eloquent\Builder;

/*
 * 휴대폰으로 가입하는 계정 (회원 User, 트레이너 Trainer, 대표 Owner). 휴대폰 중복은 계정 표마다 본다.
 * 같은 번호로 회원, 트레이너, 대표 계정을 따로 가질 수 있다
 */
trait JoinsByContact
{
    // 탈퇴 뒤 같은 휴대폰으로 새로 가입할 수 없는 기간이자 회원이 계정을 복구할 수 있는 기간(일). 계정복구 모달 문구 '7일 동안' 에 맞춘다 (정해야할것 00-10)
    const REJOIN_BLOCKED_DAYS = 7;

    /*
     * 이 휴대폰으로 이 표에 새 계정을 만들 수 없는 이유. 만들 수 있으면 null (회원, 트레이너, 대표 가입이 같이 쓴다)
     * 표 안에서 휴대폰 하나에 탈퇴하지 않은 계정 하나다 (정해야할것 00-1). 탈퇴 후 7일 안에는 같은 번호로 새로 가입할 수 없다 (00-10)
     */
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

    // 7일 안에 탈퇴한 계정 (재가입 막기, 계정 복구)
    public function scopeRecentlyWithdrawn(Builder $query): void
    {
        $query->onlyTrashed()->where($query->qualifyColumn('deleted_at'), '>', now()->subDays(self::REJOIN_BLOCKED_DAYS));
    }

    public function setContactAttribute($contact)
    {
        $this->attributes['contact'] = StringUtils::extractNumber($contact);
    }
}
