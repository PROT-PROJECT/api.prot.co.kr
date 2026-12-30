<?php

namespace App\Http\Requests\Owner;

use Illuminate\Foundation\Http\FormRequest;

class PauseRuleRequest extends FormRequest
{
    public function rules(): array
    {
        // 횟수·일수는 비우면 제한 없음
        return [
            'is_allowed' => ['required', 'boolean'],
            'count' => ['nullable', 'integer', 'min:1', 'max:999'],
            'max_days' => ['nullable', 'integer', 'min:1', 'max:999'],
            'total_days' => ['nullable', 'integer', 'min:1', 'max:999'],
        ];
    }

    public function toPauseRule(): array
    {
        $isAllowed = $this->boolean('is_allowed');
        $limit = fn (string $key) => $isAllowed && $this->filled($key) ? (int) $this->input($key) : null;

        return [
            'is_allowed' => $isAllowed ? 1 : 0,
            'count' => $limit('count'),
            'max_days' => $limit('max_days'),
            'total_days' => $limit('total_days'),
        ];
    }

    public function attributes(): array
    {
        return [
            'is_allowed' => '허용 여부',
            'count' => '휴회 횟수',
            'max_days' => '1회 최대 일수',
            'total_days' => '누적 최대 일수',
        ];
    }
}
