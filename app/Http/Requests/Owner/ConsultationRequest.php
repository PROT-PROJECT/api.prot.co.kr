<?php

namespace App\Http\Requests\Owner;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\Consultation;

class ConsultationRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            ...self::filterRules(),
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function counts()
    {
        return collect(self::filterRules())->only(['word', 'started_at', 'ended_at'])->all();
    }

    public function calendar()
    {
        return [
            ...self::filterRules(),
            'started_at' => ['required', 'date'],
            'ended_at' => ['required', 'date', 'after_or_equal:started_at'],
        ];
    }

    public function reject()
    {
        return [
            'reject_reason' => ['required', 'string', 'max:' . Consultation::REJECT_REASON_MAX_LENGTH],
        ];
    }

    public static function filterRules(): array
    {
        return [
            'status' => ['nullable', ConsultationStatus::ruleIn()],
            'purpose' => ['nullable', ConsultationPurpose::ruleIn()],
            'word' => ['nullable', 'string', 'max:500'],
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
