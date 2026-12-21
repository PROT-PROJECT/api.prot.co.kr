<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;

class PtProductRequest extends BaseFormRequest
{
    public function store()
    {
        return self::productRules();
    }

    public function update()
    {
        return self::productRules();
    }

    public function visibility()
    {
        return [
            'is_visible' => ['required', 'boolean'],
        ];
    }

    public static function productRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'subtitle' => ['nullable', 'string', 'max:50'],
            'lesson_count' => ['required', 'integer', 'min:1', 'max:999'],
            'lesson_minutes' => ['required', 'integer', 'min:1', 'max:999'],
            'price' => ['required', 'integer', 'min:0', 'max_digits:10'],
            'valid_months' => ['required', 'integer', 'min:1', 'max:999'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
