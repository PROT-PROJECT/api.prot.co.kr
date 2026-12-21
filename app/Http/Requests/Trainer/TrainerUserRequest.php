<?php

namespace App\Http\Requests\Trainer;

use App\Enums\UserStatus;
use App\Http\Requests\BaseFormRequest;
use App\Models\TrainerUser;
use Illuminate\Validation\Rule;

class TrainerUserRequest extends BaseFormRequest
{
    public function index()
    {
        return self::listRules();
    }

    public function updateCoachingMemo()
    {
        return [
            'coaching_memo' => ['nullable', 'string', 'max:' . TrainerUser::COACHING_MEMO_MAX_LENGTH],
        ];
    }

    public static function listRules(): array
    {
        return [
            'status' => ['nullable', Rule::in(UserStatus::getTrainerValues())],
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
