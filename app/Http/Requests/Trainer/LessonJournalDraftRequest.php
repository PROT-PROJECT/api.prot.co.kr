<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\LessonJournal;

// 수업일지 작성, 수정 화면의 임시저장과 임시저장 내역 시트
class LessonJournalDraftRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 작성 칸 값 그대로 받는다. 오늘 총평, 코멘트, 고친 무게와 횟수, 외부 링크가 모두 비어 있으면 컨트롤러가 막는다
    public function store()
    {
        return [
            'review' => ['nullable', 'string', 'max:' . LessonJournal::REVIEW_MAX_LENGTH],
            ...LessonJournalRequest::exerciseCommentRules(),
            ...LessonJournalRequest::exerciseRecordRules(),
            ...LessonJournalRequest::linkRules(),
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
