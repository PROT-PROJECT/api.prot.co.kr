<?php

namespace App\Http\Requests;

use App\Models\TrainerCertificate;

class TrainerCertificateRequest extends BaseFormRequest
{
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'word' => ['nullable', 'string', 'max:500'],
                'is_verified' => ['nullable', 'boolean'],
                'order_by' => ['nullable', 'in:id,acquired_year,created_at'],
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
                'name' => ['required', 'string', 'max:' . TrainerCertificate::NAME_MAX_LENGTH],
                'issuer' => ['required', 'string', 'max:' . TrainerCertificate::ISSUER_MAX_LENGTH],
                'acquired_year' => ['required', 'integer', 'digits:4', 'max:' . now()->year],
                'verified_at' => ['nullable', 'date'],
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
