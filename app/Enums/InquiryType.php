<?php

namespace App\Enums;

// 문의 유형 (회원 문의/건의 유형 칩, 문의내역 카드, 대표 문의 패널). 문구는 화면 문구 그대로다 (14)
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
