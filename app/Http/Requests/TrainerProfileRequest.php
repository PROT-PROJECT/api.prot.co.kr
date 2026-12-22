<?php

namespace App\Http\Requests;

use App\Enums\TrainerSpecialty;
use App\Models\TrainerProfile;
use Illuminate\Validation\Rule;

// 관리자 트레이너 프로필 (목록, 상세, 수정). 트레이너 본인 저장은 Trainer\TrainerProfileRequest 를 쓴다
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

    // 경력은 시작한 해로 받는다. 트레이너는 바꾸지 않고, 자격증은 관리자 자격증 수정에서 고친다. 전문분야, 사진 칸은 없으면 그대로 두고 빈 값이면 비운다
    public function update()
    {
        if ($this->isAdmin) {
            return [
                // 트레이너앱 프로필 편집과 같은 1~50년차다 (TrainerProfile::getCareerYears). 벗어나면 트레이너가 그 값을 다시 보내 프로필을 저장하지 못한다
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
