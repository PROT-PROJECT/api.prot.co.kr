<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

class CenterTrainerRequest extends BaseFormRequest
{
    /*
     * 헬스장 가입 코드로 근무 센터 추가 (헬스장 추가 · 코드 입력의 센터에 등록).
     * 검색, 길찾기에서 센터를 고르고 왔으면 center_id 도 온다. 그때는 코드가 그 센터 코드여야 한다 (Figma 수정본 '센터를 선택한 뒤 초대 코드를 입력하세요.')
     * code 는 조회 조건이라 string 이 있어야 한다. 숫자 0 이 통과하면 MySQL 이 숫자로 시작하지 않는 모든 코드를 0 과 같다고 봐서 아무 센터에나 소속된다
     */
    public function store()
    {
        return [
            'code' => ['required', 'string', 'size:5'],
            'center_id' => ['nullable', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
