<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\LessonJournal;
use App\Models\LessonJournalExercise;
use App\Models\RoutineSet;

// 수업일지 작성완료, 수정완료와 지난 수업 기록의 저장. 오늘 총평은 꼭 쓰고 운동 코멘트는 고른다 (정해야할것 08-E)
class LessonJournalRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'review' => ['required', 'string', 'max:' . LessonJournal::REVIEW_MAX_LENGTH],
            ...self::exerciseCommentRules(),
            ...self::exerciseRecordRules(),
            ...self::linkRules(),
            // 회원에게 보내기까지 할지. 비우면 보낸다 (작성완료). 지난 수업 기록은 0 으로 저장만 한다
            'send' => ['nullable', 'boolean'],
        ];
    }

    // 회원에게 보내기 (지난 수업 기록 [확인 후 보내기]). 받는 값이 없다
    public function send()
    {
        return [];
    }

    // 운동 행(수업일지 운동 기록 id)마다의 코멘트. 작성완료, 임시저장, 관리자 수정이 같이 쓴다
    public static function exerciseCommentRules(): array
    {
        return [
            'exercises' => ['nullable', 'array'],
            'exercises.*.id' => ['required', 'integer'],
            'exercises.*.comment' => ['nullable', 'string', 'max:' . LessonJournalExercise::COMMENT_MAX_LENGTH],
        ];
    }

    // 수업일지에 붙인 외부 링크 (추가 PT 일지 링크 시트). 보내지 않으면 저장한 링크를 그대로 두고, 빈 값을 보내면 지운다. 작성완료와 임시저장이 같이 쓴다
    public static function linkRules(): array
    {
        return [
            'link_url' => ['nullable', ...self::linkUrlRules()],
        ];
    }

    // 외부 링크 주소로 받는 값 (http, https 주소). 링크 미리보기도 같은 기준으로 받는다
    public static function linkUrlRules(): array
    {
        return ['string', 'url:http,https', 'max:' . LessonJournal::LINK_URL_MAX_LENGTH];
    }

    // 운동 행마다 고친 대표 무게와 횟수 (Figma 수정본 수업일지 작성의 무게 및 횟수 조절). 고치지 않은 운동 행은 보내지 않고, 무게와 횟수는 같이 보낸다. 작성완료와 임시저장이 같이 쓴다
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
