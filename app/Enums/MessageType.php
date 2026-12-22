<?php

namespace App\Enums;

// 메시지 종류. 문구는 목록의 마지막 메시지와 메시지 푸시 내용이 글이 아닐 때 쓴다
final class MessageType extends Enum
{
    const TEXT = 'TEXT';
    const PHOTO = 'PHOTO';
    const FILE = 'FILE';
    // 요청으로 받지 않는다. 08 수업 종료가 만든다 (회원앱 "오늘 PT를 마쳤어요" 카드)
    const LESSON_ENDED = 'LESSON_ENDED';
    // 요청으로 받지 않는다. 08 수업일지 첫 작성완료가 만든다 (회원앱 "수업일지가 도착했어요" 카드)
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

    // 수업을 가리키는 안내 카드 (lesson_id 가 있다). 메시지 푸시 대신 수업 종료, 수업일지 도착 알림이 간다
    public static function getLessonNoticeTypes(): array
    {
        return [self::LESSON_ENDED, self::JOURNAL_ARRIVED];
    }
}
