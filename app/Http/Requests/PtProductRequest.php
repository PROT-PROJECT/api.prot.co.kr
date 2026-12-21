<?php

namespace App\Http\Requests;

use App\Enums\PtProductType;
use App\Http\Requests\Trainer\PtProductRequest as TrainerPtProductRequest;

class PtProductRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'type' => ['nullable', PtProductType::ruleIn()],
                'is_visible' => ['nullable', 'boolean'],
                'word' => ['nullable', 'string', 'max:500'],
                'order_by' => ['nullable', 'in:id,order,price'],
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
                ...TrainerPtProductRequest::productRules(),
                'is_visible' => ['required', 'boolean'],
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
