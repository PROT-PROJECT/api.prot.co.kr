<?php

namespace App\Http\Requests;

use App\Enums\BodyPart;

class ExerciseRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'part' => ['nullable', BodyPart::ruleIn()],
                'word' => ['nullable', 'string', 'max:500'],
                'order_by' => ['nullable', 'in:id,name,order'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [];
    }

    public function store()
    {
        if ($this->isAdmin) {
            return [
                'name' => ['required', 'string', 'max:50'],
                'equipment' => ['nullable', 'string', 'max:50'],
                'part' => ['required', BodyPart::ruleIn()],
                'order' => ['nullable', 'integer', 'min:0'],
            ];
        }

        return [];
    }

    public function update()
    {
        return $this->store();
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
