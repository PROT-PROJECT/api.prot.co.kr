<?php

namespace App\Http\Resources;

use App\Models\Lesson;
use Illuminate\Http\Request;

/*
 * 지난 수업 기록 목록의 수업 한 건 (Figma 수정본 1005:7633). 수업 응답에 목록 상태(진행 확인 필요, 일지 미작성, 임시저장)를 더한다.
 * 회원 명부 행(center_user)과 임시저장 수를 센 일지(journal.drafts_count)를 실어 부른다
 */
/** @mixin Lesson */
class LessonRecordResource extends LessonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'record_status' => $this->getRecordStatus(),
        ];
    }
}
