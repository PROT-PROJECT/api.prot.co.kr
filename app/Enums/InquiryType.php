<?php

namespace App\Enums;

final class InquiryType extends Enum
{
    const FACILITY = 'FACILITY';
    const HYGIENE = 'HYGIENE';
    const PROGRAM = 'PROGRAM';
    const MEMBERSHIP = 'MEMBERSHIP';
    const SUGGESTION = 'SUGGESTION';
    const ETC = 'ETC';

    public static function getLabel($value)
    {
        $items = [
            self::FACILITY => '시설/장비',
            self::HYGIENE => '청결/위생',
            self::PROGRAM => '수업/프로그램',
            self::MEMBERSHIP => '회원권/결제',
            self::SUGGESTION => '건의사항',
            self::ETC => '기타',
        ];
        return $items[$value] ?? null;
    }
}
