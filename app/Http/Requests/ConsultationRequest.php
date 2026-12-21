<?php

namespace App\Http\Requests;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Http\Requests\Owner\ConsultationRequest as OwnerConsultationRequest;
use App\Models\Consultation;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

class ConsultationRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                ...OwnerConsultationRequest::filterRules(),
                'order_by' => ['nullable', 'in:id,visited_at,created_at,answered_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    public function store()
    {
        return [
            'purpose' => ['required', ConsultationPurpose::ruleIn()],
            'visit_date' => ['required', 'date_format:Y-m-d'],
            'visit_time' => ['required', 'string', 'date_format:H:i', 'regex:' . Regex::ON_THE_HOUR],
            'description' => ['nullable', 'string', 'max:' . Consultation::DESCRIPTION_MAX_LENGTH],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'purpose' => ['required', ConsultationPurpose::ruleIn()],
                'visited_at' => ['required', 'date'],
                'description' => ['nullable', 'string', 'max:' . Consultation::DESCRIPTION_MAX_LENGTH],
                'status' => ['required', ConsultationStatus::ruleIn()],
                'reject_reason' => [
                    Rule::requiredIf(fn () => $this->status === ConsultationStatus::REJECTED),
                    'nullable',
                    'string',
                    'max:' . Consultation::REJECT_REASON_MAX_LENGTH,
                ],
            ];
        }

        return [];
    }

    public function destroy()
    {
        if ($this->isAdmin) {
            return [
                'ids' => ['required', 'array'],
                'ids.*' => ['required', 'integer'],
            ];
        }

        return [];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
