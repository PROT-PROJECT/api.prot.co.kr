<?php

namespace App\Http\Requests\Trainer;

use App\Http\Requests\BaseFormRequest;
use App\Models\Review;

class ReviewRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'tab' => ['nullable', 'in:waiting,replied,private'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function reply()
    {
        return [
            'reply' => ['required', 'string', 'max:' . Review::MAX_LENGTH],
        ];
    }

    public function updatePrivate()
    {
        return [
            'is_private' => ['required', 'boolean'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
