<?php

namespace App\Http\Requests;

class AvailabilityRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    public function slots()
    {
        return PtBookingRequest::productOrTicketRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
