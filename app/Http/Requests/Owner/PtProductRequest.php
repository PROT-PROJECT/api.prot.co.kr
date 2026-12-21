<?php

namespace App\Http\Requests\Owner;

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

    public static function productRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:50'],
            'lesson_count' => ['required', 'integer', 'min:1', 'max:999'],
            'price' => ['required', 'integer', 'min:0', 'max_digits:10'],
            'valid_months' => ['required', 'integer', 'min:1', 'max:999'],
            'trainer_id' => ['required', 'integer'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
