<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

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
