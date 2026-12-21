<?php

namespace App\Http\Requests;

class BlockRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'trainer_id' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
