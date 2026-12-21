<?php

namespace App\Http\Requests;

use App\Http\Controllers\Api\Admin\CenterAppStatController;
use App\Services\CenterAppStats;
use Illuminate\Validation\Rule;

class CenterAppStatRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'period' => ['required', 'integer', Rule::in(CenterAppStats::PERIOD_DAYS)],
            'word' => ['nullable', 'string', 'max:500'],
            'order_by' => ['nullable', Rule::in(CenterAppStatController::ORDER_COLUMNS)],
            'order_direction' => ['nullable', 'in:asc,desc'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function summary()
    {
        return [
            'period' => ['required', 'integer', Rule::in(CenterAppStats::PERIOD_DAYS)],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
