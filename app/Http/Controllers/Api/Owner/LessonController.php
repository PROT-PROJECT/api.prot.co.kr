<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\LessonResource;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Services\LinkPreview;
use Illuminate\Http\Exceptions\HttpResponseException;

/*
 * 대표 웹 수업일지 패널 (Figma 에 없어 앱 수업일지확인을 바탕으로 정한 기본안). 트레이너 관리 회원별 정보의 PT 내역 카드와 대시보드 방금 작성된 수업 일지 행이 연다.
 * 지금 센터 수업만 본다. 보기만 하고, 회원에게 보내지 않은 일지의 총평과 코멘트는 LessonJournalResource 가 비워서 내린다 (회원에게 보이는 일지만 대표에게도 보인다)
 */
class LessonController extends ApiController
{
    const NOT_MY_CENTER_LESSON_MESSAGE = '자기 센터 수업만 볼 수 있습니다.';

    /** 수업일지: 회원 이름과 회차, 트레이너, 날짜와 수업 시간, 운동 카드(대표 세트, 코멘트), 오늘 총평, 첨부 링크.
     * 시작하지 않은 수업은 journal 이 null 이다. 화면은 journal 이 없거나 written_at 이 비면 작성 전 안내를 그린다
     */
    public function show(Lesson $lesson)
    {
        $this->checkCenterLessonOrFail($lesson);

        $lesson->load(['trainer', 'centerUser', ...LessonJournal::getExerciseRelations('journal.')]);

        return $this->success(LessonResource::make($lesson));
    }

    /** 첨부 자료 카드: 수업일지에 붙인 외부 링크의 미리보기. 회원 경로(LessonLinkPreviewController)와 같이 주소 대신 수업을 받아 그 일지에 붙은 링크만 읽는다
     */
    public function linkPreview(Lesson $lesson, LinkPreview $linkPreview)
    {
        $this->checkCenterLessonOrFail($lesson);

        return $this->respondJournalLinkPreview($lesson, $linkPreview);
    }

    // 같은 대표의 다른 지점 수업도 지금 센터가 아니면 볼 수 없다 (트레이너 관리 회원별 정보 패널과 같은 기준)
    private function checkCenterLessonOrFail(Lesson $lesson): void
    {
        if ($lesson->center_id !== $this->getCurrentCenterOrFail()->id) {
            throw new HttpResponseException($this->failed(self::NOT_MY_CENTER_LESSON_MESSAGE));
        }
    }
}
