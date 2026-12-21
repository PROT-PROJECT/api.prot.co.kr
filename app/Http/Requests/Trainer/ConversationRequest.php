<?php

namespace App\Http\Requests\Trainer;

use App\Enums\ConversationReportReason;
use App\Http\Requests\BaseFormRequest;

class ConversationRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'center_user_id' => ['required', 'integer'],
        ];
    }

    public function report()
    {
        return [
            'reason' => ['required', 'string', ConversationReportReason::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
