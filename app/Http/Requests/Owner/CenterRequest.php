<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Http\Requests\CenterRequest as PublicCenterRequest;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

class CenterRequest extends BaseFormRequest
{
    /*
     * 지금 센터 정보 저장 (설정 헬스장 정보). 가입 코드, 사업자 등록번호는 받지 않는다.
     * facilities 는 화면 칩 순서의 이름 배열이고, 빠진 요청은 빈 목록으로 본다 (FormData 는 빈 배열을 보내지 못한다).
     * logo_img 는 파일 또는 남길 {id}, photo_imgs 는 파일과 남길 {id} 의 배열이다
     */
    public function update()
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'contact' => ['nullable', 'string', Regex::PHONE_RULE],
            'address' => ['required', 'string', 'max:255'],
            ...PublicCenterRequest::locationRules(),
            'introduction' => ['nullable', 'string', 'max:1000'],
            'facilities' => ['nullable', 'array'],
            // MySQL 은 대소문자를 가리지 않아 GX, gx 가 unique (center_id, name) 에 걸린다
            'facilities.*' => ['required', 'string', 'max:20', 'distinct:ignore_case'],
            'logo_img' => $this->mediaRules($this->logo_img),
            'photo_imgs' => ['nullable', 'array'],
            'photo_imgs.*' => Rule::forEach(fn ($photoImg) => $this->mediaRules($photoImg)),
        ];
    }

    /*
     * 지점 추가 (헬스장 바꾸기 메뉴). 센터 가입 1단계에서 휴대폰 인증을 뺀 칸이고 규칙은 가입(Owner\AuthRequest signUp)과 같다.
     * business_number 는 string 이라 숫자 JSON 을 막는다
     */
    public function store()
    {
        return [
            'center_name' => ['required', 'string', 'max:50'],
            'business_number' => ['required', 'string', 'digits:10'],
            'address' => ['required', 'string', 'max:255'],
            ...PublicCenterRequest::locationRules(),
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
