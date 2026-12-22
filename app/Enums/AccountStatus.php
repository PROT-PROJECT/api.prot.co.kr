<?php

namespace App\Enums;

/*
 * 관리자가 이용을 정지할 수 있는 계정(회원, 트레이너)의 상태. 저장하지 않고 suspended_at, deleted_at 으로 계산한다 (SuspendsAccount::whereAdminStatus).
 * 활동 중은 탈퇴도 정지도 하지 않은 계정이고, 정지된 채 탈퇴한 계정은 정지와 탈퇴에 모두 해당한다
 */
final class AccountStatus extends Enum
{
    const ACTIVE = 'ACTIVE';
    const SUSPENDED = 'SUSPENDED';
    const WITHDRAWN = 'WITHDRAWN';

    public static function getLabel($value)
    {
        $items = [
            self::ACTIVE => '활동 중',
            self::SUSPENDED => '정지',
            self::WITHDRAWN => '탈퇴',
        ];
        return $items[$value] ?? null;
    }
}
