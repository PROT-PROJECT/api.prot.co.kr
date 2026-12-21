<?php

namespace App\Http\Requests\Trainer;

use App\Enums\TrainerSpecialty;
use App\Http\Requests\BaseFormRequest;
use App\Models\TrainerCertificate;
use App\Models\TrainerProfile;
use Illuminate\Validation\Rule;

class TrainerProfileRequest extends BaseFormRequest
{
    public function update()
    {
        return [
            'career_years' => ['nullable', 'integer', 'min:' . TrainerProfile::MIN_CAREER_YEARS, 'max:' . TrainerProfile::MAX_CAREER_YEARS],
            'specialties' => ['nullable', 'array'],
            'specialties.*' => ['required', TrainerSpecialty::ruleIn(), 'distinct'],
            'introduction' => ['nullable', 'string', 'max:' . TrainerProfile::INTRODUCTION_MAX_LENGTH],
            'one_line_introduction' => ['nullable', 'string', 'max:' . TrainerProfile::ONE_LINE_INTRODUCTION_MAX_LENGTH],
            'certificates' => ['nullable', 'array'],
            'certificates.*.id' => ['nullable', 'integer', 'distinct'],
            'certificates.*.name' => ['required', 'string', 'max:' . TrainerCertificate::NAME_MAX_LENGTH],
            'certificates.*.issuer' => ['required', 'string', 'max:' . TrainerCertificate::ISSUER_MAX_LENGTH],
            'certificates.*.acquired_year' => ['required', 'integer', 'digits:4', 'max:' . now()->year],
            'img' => $this->mediaRules($this->img),
            'photo_imgs' => ['nullable', 'array', 'max:' . TrainerProfile::MAX_PHOTO_COUNT],
            'photo_imgs.*' => Rule::forEach(fn ($photoImg) => $this->mediaRules($photoImg)),
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
