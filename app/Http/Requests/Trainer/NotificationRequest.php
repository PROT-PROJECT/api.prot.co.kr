<?php

namespace App\Http\Requests\Trainer;

use App\Enums\NotificationCategory;
use App\Http\Requests\BaseFormRequest;

class NotificationRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'category' => ['nullable', NotificationCategory::ruleIn()],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function summary()
    {
        return [
            'category' => ['nullable', NotificationCategory::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
