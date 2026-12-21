<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Models\PointHistory;

class PointRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function histories()
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function adjust()
    {
        return [
            'center_user_id' => ['required', 'integer'],
            'point' => ['required', 'integer', 'not_in:0', 'min:-' . PointHistory::ADJUST_MAX_POINT, 'max:' . PointHistory::ADJUST_MAX_POINT],
            'memo' => ['required', 'string', 'max:' . PointHistory::MEMO_MAX_LENGTH],
        ];
    }

    public function attributes(): array
    {
        return [
            'center_user_id' => '회원',
            'point' => '조정 포인트',
            'memo' => '조정 사유',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
