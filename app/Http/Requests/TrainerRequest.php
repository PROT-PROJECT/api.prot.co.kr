<?php

namespace App\Http\Requests;

use App\Enums\TrainerSpecialty;
use App\Models\TrainerProfile;
use App\Traits\ValidatesAdminAccounts;
use Illuminate\Validation\Rule;

class TrainerRequest extends BaseFormRequest
{
    use ValidatesAdminAccounts;

    public function index()
    {
        if ($this->isAdmin) {
            return $this->adminSuspendableAccountIndexRules();
        }

        return [
            'word' => ['nullable', 'string', 'max:50'],
            'specialties' => ['nullable', 'array'],
            'specialties.*' => ['required', TrainerSpecialty::ruleIn(), 'distinct'],
            'career_range' => ['nullable', Rule::in(array_keys(TrainerProfile::CAREER_RANGES))],
            'start_hour' => ['nullable', 'integer', 'between:6,23', 'required_with:end_hour'],
            'end_hour' => ['nullable', 'integer', 'between:7,24', 'gt:start_hour', 'required_with:start_hour'],
            'order_by' => ['nullable', 'in:satisfied_user_count,next_slot'],
            'is_mine' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function update()
    {
        return $this->adminAccountNameRules();
    }

    public function updateSuspension()
    {
        return $this->adminAccountSuspensionRules();
    }

    public function destroy()
    {
        return $this->adminAccountDestroyRules();
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
