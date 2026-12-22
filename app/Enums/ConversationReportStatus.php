<?php

namespace App\Enums;

/*
 * 대화 신고의 처리 상태. 저장하지 않고 handled_at 으로 계산한다 (Conversation::whereReportStatus).
 * 대화 하나에 신고가 여러 건이면 처리하기 전의 신고가 하나라도 있으면 처리 전, 모두 처리했으면 처리 완료다. 신고가 없는 대화는 상태가 없다
 */
final class ConversationReportStatus extends Enum
{
    const PENDING = 'PENDING';
    const HANDLED = 'HANDLED';

    public static function getLabel($value)
    {
        $items = [
            self::PENDING => '처리 전',
            self::HANDLED => '처리 완료',
        ];
        return $items[$value] ?? null;
    }
}
