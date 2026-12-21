<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class MembershipProductRequest extends BaseFormRequest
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
            'months' => ['required', 'integer', 'min:1', 'max:999'],
            'price' => ['required', 'integer', 'min:0', 'max:9999999999'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
