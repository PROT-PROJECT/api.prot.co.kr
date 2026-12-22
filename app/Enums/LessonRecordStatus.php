<?php

namespace App\Enums;

/*
 * 지난 수업 기록 목록의 상태 (Figma 수정본 1005:7633 행 오른쪽 글자). 수업 상태와 일지로 계산한다 (Lesson::getRecordStatus)
 * 진행 확인 필요: 예약 시간이 끝나도록 앱에서 시작하지 않은 수업. 일지 미작성: 끝났는데 일지를 저장하지 않은 수업. 임시저장: 끝났고 저장하지 않았지만 임시저장이 있는 수업
 */
final class LessonRecordStatus extends Enum
{
    const UNCONFIRMED = 'UNCONFIRMED';
    const UNWRITTEN = 'UNWRITTEN';
    const DRAFTED = 'DRAFTED';

    public static function getLabel($value)
    {
        $items = [
            self::UNCONFIRMED => '진행 확인 필요',
            self::UNWRITTEN => '일지 미작성',
            self::DRAFTED => '임시저장',
        ];
        return $items[$value] ?? null;
    }
}
