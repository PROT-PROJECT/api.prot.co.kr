<?php

namespace App\Http\Requests;

use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Enums\PtPurpose;
use App\Utils\Regex;

class PtBookingRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'center_id' => ['nullable', 'integer'],
                'trainer_id' => ['nullable', 'integer'],
                'center_user_id' => ['nullable', 'integer'],
                'status' => ['nullable', PtBookingStatus::ruleIn()],
                'started_at' => ['nullable', 'date'],
                'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
                'order_by' => ['nullable', 'in:id,scheduled_started_at,created_at,responded_at'],
                'order_direction' => ['nullable', 'in:asc,desc'],
                'per_page' => ['nullable', 'integer', 'min:1'],
            ];
        }

        return [
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function store()
    {
        return [
            'trainer_id' => ['required', 'integer'],
            ...self::productOrTicketRules(),
            ...self::scheduleRules(),
            ...self::purposeRules(),
            ...self::cancelPolicyRules(),
        ];
    }

    public function storeOrder()
    {
        return [
            'trainer_id' => ['required', 'integer'],
            'pt_product_id' => ['required', 'integer'],
            'pt_ticket_id' => ['prohibited'],
            'user_coupon_id' => ['nullable', 'integer'],
            ...self::scheduleRules(),
            ...self::purposeRules(),
            ...self::cancelPolicyRules(),
        ];
    }

    public function confirmOrder()
    {
        return [
            'payment_key' => ['required', 'string', 'max:200'],
            'order_id' => ['required', 'string', 'max:64'],
            'amount' => ['required', 'integer', 'min:1'],
        ];
    }

    public function reschedule()
    {
        return self::scheduleRules();
    }

    public static function scheduleRules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'string', 'regex:' . Regex::HOUR_MINUTE],
        ];
    }

    public static function cancelPolicyRules(): array
    {
        return [
            'cancel_policy' => ['required', 'string', PtCancelPolicy::ruleIn()],
            'cancel_hours' => ['nullable', 'integer'],
        ];
    }

    public function update()
    {
        if ($this->isAdmin) {
            return self::purposeRules();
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

    public static function productOrTicketRules(): array
    {
        return [
            'pt_product_id' => ['nullable', 'integer', 'required_without:pt_ticket_id', 'prohibits:pt_ticket_id'],
            'pt_ticket_id' => ['nullable', 'integer', 'required_without:pt_product_id'],
        ];
    }

    public static function purposeRules(): array
    {
        return [
            'purposes' => ['nullable', 'array', 'max:' . count(PtPurpose::getValues())],
            'purposes.*' => ['required', PtPurpose::ruleIn(), 'distinct'],
            'description' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
