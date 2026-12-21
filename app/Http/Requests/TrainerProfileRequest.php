<?php

namespace App\Http\Requests;

use App\Enums\TrainerSpecialty;
use App\Models\TrainerProfile;
use Illuminate\Validation\Rule;

class TrainerProfileRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'word' => ['nullable', 'string', 'max:500'],
                'specialty' => ['nullable', TrainerSpecialty::ruleIn()],
                'career_range' => ['nullable', Rule::in(array_keys(TrainerProfile::CAREER_RANGES))],
                'order_by' => ['nullable', 'in:id,career_started_year,created_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'career_started_year' => [
                    'nullable',
                    'integer',
                    'digits:4',
                    'between:' . TrainerProfile::toCareerStartedYear(TrainerProfile::MAX_CAREER_YEARS) . ',' . TrainerProfile::toCareerStartedYear(TrainerProfile::MIN_CAREER_YEARS),
                ],
                'specialties' => ['nullable', 'array'],
                'specialties.*' => ['required', TrainerSpecialty::ruleIn(), 'distinct'],
                'introduction' => ['nullable', 'string', 'max:' . TrainerProfile::INTRODUCTION_MAX_LENGTH],
                'one_line_introduction' => ['nullable', 'string', 'max:' . TrainerProfile::ONE_LINE_INTRODUCTION_MAX_LENGTH],
                'photo_imgs' => ['nullable', 'array', 'max:' . TrainerProfile::MAX_PHOTO_COUNT],
                'photo_imgs.*' => Rule::forEach(fn ($photoImg) => $this->mediaRules($photoImg)),
            ];
        }

        return [];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
