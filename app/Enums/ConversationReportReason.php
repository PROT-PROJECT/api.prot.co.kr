<?php

namespace App\Enums;

// 대화를 신고한 사유 (회원앱, 트레이너앱 대화 머리줄의 신고). 기타도 글을 받지 않는다. 관리자가 대화 내용을 같이 본다
final class ConversationReportReason extends Enum
{
    const ABUSE = 'ABUSE';
    const SEXUAL = 'SEXUAL';
    const SPAM = 'SPAM';
    const FRAUD = 'FRAUD';
    const ETC = 'ETC';

    public static function getLabel($value)
    {
        $items = [
            self::ABUSE => '욕설이나 비방을 해요',
            self::SEXUAL => '성적인 내용을 보내요',
            self::SPAM => '광고나 같은 내용을 반복해서 보내요',
            self::FRAUD => '사기나 개인정보 요구가 의심돼요',
            self::ETC => '기타',
        ];
        return $items[$value] ?? null;
    }
}
