<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

// 수업일지 추가 PT 일지 링크 시트의 링크 미리보기. 수업일지에 저장할 수 있는 주소와 같은 기준으로 받는다
class LinkPreviewRequest extends BaseFormRequest
{
    public function show()
    {
        return [
            'url' => ['required', ...LessonJournalRequest::linkUrlRules()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
