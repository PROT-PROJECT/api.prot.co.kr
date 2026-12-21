<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\LessonJournal;

class LessonJournalDraftRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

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
