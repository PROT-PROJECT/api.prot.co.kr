<?php

namespace App\Http\Requests;

use App\Enums\MemberTitle;

// 회원 성장의 대표 칭호 변경 (칭호 보관함 [리듬 메이커로 변경])
class GrowthRequest extends BaseFormRequest
{
    public function updateRepresentativeTitle()
    {
        return [
            'representative_title' => ['required', 'string', MemberTitle::ruleIn()],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
