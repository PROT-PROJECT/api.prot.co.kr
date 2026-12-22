<?php

namespace App\Http\Requests;

// 관리자 PT 이용권 관리. 이용권은 예약 수락(07)과 대표 회원 등록(11)이 만들어 등록이 없다
class PtTicketRequest extends BaseFormRequest
{
    // 만료일(expired_on) 기간과 목록 헤더 클릭 정렬
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'center_user_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,started_on,expired_on'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    // 기간만 고친다. 이름, 횟수, 가격, 담당 트레이너, 결제는 바꾸지 않는다
    public function update()
    {
        if ($this->isAdmin) {
            return [
                'started_on' => ['required', 'date_format:Y-m-d'],
                'expired_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:started_on'],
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
