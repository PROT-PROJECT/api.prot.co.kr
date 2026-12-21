<?php

namespace App\Http\Requests;

use App\Enums\AdminAccessTarget;

class AdminAccessLogRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'admin_id' => ['nullable', 'integer'],
            'target_type' => ['nullable', AdminAccessTarget::ruleIn()],
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
            'order_by' => ['nullable', 'in:id,created_at'],
            'order_direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
