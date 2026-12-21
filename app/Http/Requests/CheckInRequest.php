<?php

namespace App\Http\Requests;

class CheckInRequest extends BaseFormRequest
{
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

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'checked_in_at' => ['required', 'date'],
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
