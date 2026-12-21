<?php

namespace App\Http\Requests;

class PtTicketRequest extends BaseFormRequest
{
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
