<?php

namespace App\Http\Requests;

// 회원 출석(체크인 화면)과 관리자 출석
class CheckInRequest extends BaseFormRequest
{
    // 회원: month 가 있으면 그달 출석 (달력 per_page 31), 없으면 최근 출석 (per_page 3)
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'center_user_id' => ['nullable', 'integer'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date'],
                'order_by' => ['nullable', 'in:id,checked_in_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'month' => ['nullable', 'date_format:Y-m'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    // 입장. 감지한 센터 비콘(iBeacon)이나 찍은 센터 체크인 QR 코드 값 하나를 보낸다. QR 은 비콘이 없는 센터에서만 받는다 (사용자 지시 11-30, 12-11, CheckInController::store)
    // 비콘은 minor 를 보지 않는다 (한 센터에 비콘 여러 대, 정해야할것 04-G). 비콘 번호(major)는 센터가 번호를 비웠으면 보내지 않아도 된다 (Center::getBeaconRejectedMessage)
    // 감지한 비콘의 minor(beacon_minor)와 신호 세기(beacon_rssi, dBm)는 비콘 체크인 출석에 남기기만 하고 체크인 판단에는 쓰지 않는다 (사용자 지시 12-15). 보내기 전 앱 화면도 체크인하게 비워도 된다
    //   값의 범위만 본다. iBeacon minor 는 0 ~ 65535 이고 블루투스 신호 세기는 -127 까지다. 앱은 신호 세기를 받지 못한 비콘(0 이상)으로 체크인하지 않는다
    // QR 코드 값은 조회에 쓰는 글자라 string 이다. 숫자 0 이 와도 다른 센터 코드와 같다고 보지 않게 한다
    public function store()
    {
        if ($this->isAdmin) {
            return [];
        }

        return [
            'beacon_uuid' => ['required_without:check_in_code', 'prohibits:check_in_code', 'string'],
            'beacon_major' => ['nullable', 'integer', 'between:0,65535'],
            'beacon_minor' => ['nullable', 'integer', 'between:0,65535'],
            'beacon_rssi' => ['nullable', 'integer', 'between:-127,-1'],
            'check_in_code' => ['required_without:beacon_uuid', 'string', 'max:64'],
        ];
    }

    // 관리자 입장, 퇴장 시각 수정. 입장한 날은 입장 시각의 날짜로 다시 채운다
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'checked_in_at' => ['required', 'date'],
                // 관리자 화면은 초를 버리고 보내서 같은 분에 들어오고 나간 출석은 두 시각이 같다
                'checked_out_at' => ['nullable', 'date', 'after_or_equal:checked_in_at'],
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
