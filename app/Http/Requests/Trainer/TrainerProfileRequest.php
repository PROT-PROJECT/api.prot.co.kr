<?php

namespace App\Http\Requests\Trainer;

use App\Enums\TrainerSpecialty;
use App\Http\Requests\BaseFormRequest;
use App\Models\TrainerCertificate;
use App\Models\TrainerProfile;
use Illuminate\Validation\Rule;

// 트레이너 내 프로필 저장 (프로필편집, 자격증 시트, 경력 시트). 관리자는 App\Http\Requests\TrainerProfileRequest 를 쓴다
class TrainerProfileRequest extends BaseFormRequest
{
    /*
     * 전문분야, 자격증, 대표 사진, 사진 칸은 요청에 없으면 그대로 두고, 빈 값(FormData 빈 글자는 null 로 온다)이면 비운다 (정해야할것 06-10).
     * 경력은 년차로 받는다. 자격증은 남길 행에 id 를 넣고 새 행은 id 없이 보낸다.
     * img 는 대표 사진 파일 또는 남길 {id, name, url}, photo_imgs 는 파일과 남길 {id, name, url} 의 배열이다
     */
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
