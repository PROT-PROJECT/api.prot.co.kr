<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

// 대표 지금 센터의 체크인 비콘 등록 (설정 체크인 비콘 카드, 사용자 지시 12-11)
class BeaconRequest extends BaseFormRequest
{
    /*
     * 비콘 설정 앱에 나오는 UUID 와 Major 를 받는다. 관리자 센터 수정(CenterRequest)과 달리 Major 를 비울 수 없다.
     * Major 를 비우면 그 UUID 비콘을 모두 이 센터 비콘으로 받아서(Center::isBeaconTaken), 같은 제조사 기본 UUID 를 그대로 쓰는 다른 센터가 비콘을 등록할 수 없게 된다
     */
    public function update()
    {
        return [
            'beacon_uuid' => ['required', 'string', 'uuid'],
            'beacon_major' => ['required', 'integer', 'between:0,65535'],
        ];
    }

    // 대표 웹 비콘 등록 모달의 칸 이름(비콘 설정 앱에 나오는 이름)에 '값'을 붙인다. 영어 이름 뒤에는 조사가 받침 있는 쪽으로 붙어 'Major을' 이 된다
    public function attributes(): array
    {
        return [
            'beacon_uuid' => 'UUID 값',
            'beacon_major' => 'Major 값',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
