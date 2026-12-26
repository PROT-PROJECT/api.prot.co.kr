<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

class LessonRestoreRequest extends BaseFormRequest
{
    public function restore()
    {
        return ['reason' => ['required', 'string', 'max:200']];
    }

    public function attributes(): array
    {
        return ['reason' => '복구 사유'];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
