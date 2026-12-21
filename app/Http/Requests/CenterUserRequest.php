<?php

namespace App\Http\Requests;

class CenterUserRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'word' => ['nullable', 'string', 'max:50'],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,name,joined_on'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    public function store()
    {
        return [
            'center_id' => ['required', 'integer'],
            'agrees.third_party' => ['nullable', 'boolean'],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'joined_on' => ['required', 'date_format:Y-m-d'],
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
