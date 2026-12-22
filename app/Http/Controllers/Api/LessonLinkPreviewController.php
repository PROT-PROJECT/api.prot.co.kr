<?php

namespace App\Http\Controllers\Api;

use App\Models\Lesson;
use App\Services\LinkPreview;

/*
 * 회원앱 수업일지확인의 첨부 자료 카드 (트레이너가 수업일지에 붙인 외부 링크의 미리보기, 정해야할것 트레이너-19).
 * 회원이 아무 주소나 서버에 읽히지 않게, 주소 대신 수업을 받아 그 수업일지에 붙은 링크만 읽는다 (ApiController::respondJournalLinkPreview). 수업일지 보기(LessonController@show)와 같은 기준으로 연다
 */
class LessonLinkPreviewController extends ApiController
{
    public function show(Lesson $lesson, LinkPreview $linkPreview)
    {
        if (!$lesson->isTakenBy(auth()->user())) {
            return $this->failed(Lesson::NOT_MY_LESSON_MESSAGE);
        }

        return $this->respondJournalLinkPreview($lesson, $linkPreview);
    }
}
