<?php

namespace App\Http\Requests;

class LessonConfirmationRequest extends BaseFormRequest
{
    public function update()
    {
        return ['is_received' => ['required', 'boolean']];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
