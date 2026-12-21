<?php

namespace App\Http\Requests;

use App\Enums\NotificationCategory;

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
