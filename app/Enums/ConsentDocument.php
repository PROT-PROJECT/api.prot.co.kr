<?php

namespace App\Enums;

final class ConsentDocument extends Enum
{
    const USER_TERMS = 'USER_TERMS';
    const PT_HEALTH = 'PT_HEALTH';
    const TRAINER_TERMS = 'TRAINER_TERMS';
    const TRAINER_PROFILE = 'TRAINER_PROFILE';
    const TRAINER_GENDER = 'TRAINER_GENDER';
    const MARKETING = 'MARKETING';
    const CENTER_THIRD_PARTY = 'CENTER_THIRD_PARTY';
    const LOCATION_TERMS = 'LOCATION_TERMS';
    const PT_CANCEL_RULE = 'PT_CANCEL_RULE';
    const OWNER_TERMS = 'OWNER_TERMS';

    public static function getLabel($value)
    {
        $items = [
            self::USER_TERMS => '회원 서비스 이용약관',
            self::PT_HEALTH => 'PT 건강정보 수집·이용',
            self::TRAINER_TERMS => '트레이너 서비스 이용약관',
            self::TRAINER_PROFILE => '트레이너 프로필 공개 및 개인정보 제공',
            self::TRAINER_GENDER => '트레이너 성별 수집·이용 및 공개',
            self::MARKETING => '선택 마케팅 정보 수신',
            self::CENTER_THIRD_PARTY => '센터 개인정보 제3자 제공',
            self::LOCATION_TERMS => '위치기반서비스 이용약관',
            self::PT_CANCEL_RULE => 'PT 이용권 취소 규정 변경',
            self::OWNER_TERMS => '파트너 서비스 이용약관',
        ];
        return $items[$value] ?? null;
    }
}
