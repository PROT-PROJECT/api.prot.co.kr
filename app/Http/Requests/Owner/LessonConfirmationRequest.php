<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class LessonConfirmationRequest extends BaseFormRequest
{
    public function update()
    {
        return ['is_deducted' => ['required', 'boolean']];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
