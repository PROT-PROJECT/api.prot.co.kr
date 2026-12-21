<?php

namespace App\Enums;

final class MessageType extends Enum
{
    const TEXT = 'TEXT';
    const PHOTO = 'PHOTO';
    const FILE = 'FILE';
    const LESSON_ENDED = 'LESSON_ENDED';
    const JOURNAL_ARRIVED = 'JOURNAL_ARRIVED';

    public static function getLabel($value)
    {
        $items = [
            self::TEXT => '메시지',
            self::PHOTO => '사진',
            self::FILE => '파일',
            self::LESSON_ENDED => 'PT 수업이 끝났어요',
            self::JOURNAL_ARRIVED => '수업일지가 도착했어요',
        ];
        return $items[$value] ?? null;
    }

    public static function getLessonNoticeTypes(): array
    {
        return [self::LESSON_ENDED, self::JOURNAL_ARRIVED];
    }
}
