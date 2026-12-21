<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\LessonJournal;
use App\Models\LessonJournalExercise;
use App\Models\RoutineSet;

class LessonJournalRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'review' => ['required', 'string', 'max:' . LessonJournal::REVIEW_MAX_LENGTH],
            ...self::exerciseCommentRules(),
            ...self::exerciseRecordRules(),
            ...self::linkRules(),
            'send' => ['nullable', 'boolean'],
        ];
    }

    public function send()
    {
        return [];
    }

    public static function exerciseCommentRules(): array
    {
        return [
            'exercises' => ['nullable', 'array'],
            'exercises.*.id' => ['required', 'integer'],
            'exercises.*.comment' => ['nullable', 'string', 'max:' . LessonJournalExercise::COMMENT_MAX_LENGTH],
        ];
    }

    public static function linkRules(): array
    {
        return [
            'link_url' => ['nullable', ...self::linkUrlRules()],
        ];
    }

    public static function linkUrlRules(): array
    {
        return ['string', 'url:http,https', 'max:' . LessonJournal::LINK_URL_MAX_LENGTH];
    }

    public static function exerciseRecordRules(): array
    {
        return [
            'exercises.*.weight' => ['nullable', 'required_with:exercises.*.reps', 'numeric', 'decimal:0,1', 'min:0', 'max:' . RoutineSet::MAX_WEIGHT],
            'exercises.*.reps' => ['nullable', 'required_with:exercises.*.weight', 'integer', 'min:0', 'max:' . RoutineSet::MAX_REPS],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
