<?php

namespace App\Http\Requests;

use App\Enums\SubscriptionStatus;
use App\Models\CenterSubscription;
use App\Traits\ValidatesLocation;
use App\Utils\Regex;
use Illuminate\Validation\Rule;

class CenterRequest extends BaseFormRequest
{
    use ValidatesLocation;

    public function index()
    {
        if ($this->isAdmin) {
            return [
                'word' => ['nullable', 'string', 'max:500'],
                'subscription_status' => ['nullable', Rule::in([...SubscriptionStatus::getValues(), CenterSubscription::EXEMPT_FILTER])],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date'],
                'order_by' => ['nullable', 'in:id,name,created_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'word' => ['nullable', 'string', 'max:50'],
            ...self::locationRules(),
            'is_device_location' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function show()
    {
        if ($this->isAdmin) {
            return [];
        }

        return self::locationRules();
    }

    public function update()
    {
        if ($this->isAdmin) {
            return [
                'name' => ['required', 'string', 'max:50'],
                'business_number' => ['required', 'string', 'digits:10'],
                'contact' => ['nullable', 'string', Regex::PHONE_RULE],
                'address' => ['required', 'string', 'max:255'],
                ...self::locationRules(),
                'introduction' => ['nullable', 'string', 'max:1000'],
                'beacon_uuid' => ['nullable', 'string', 'uuid'],
                'beacon_major' => ['nullable', 'integer', 'between:0,65535'],
                'monthly_price' => ['nullable', 'integer', 'min:100', 'max_digits:9', 'multiple_of:100'],
                'is_exempt' => ['sometimes', 'required', 'in:0,1'],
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
