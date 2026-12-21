<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;

class DashboardRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'started_at' => ['nullable', 'date', 'required_with:ended_at'],
            'ended_at' => ['nullable', 'date', 'required_with:started_at', 'after_or_equal:started_at'],
        ];
    }

    public function lessonJournals()
    {
        return self::pageRules();
    }

    public static function pageRules(): array
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
