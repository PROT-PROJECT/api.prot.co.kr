<?php

namespace App\Http\Requests\Owner;

use App\Http\Requests\BaseFormRequest;
use App\Models\UserCoupon;
use Illuminate\Validation\Rule;

class UserCouponRequest extends BaseFormRequest
{
    const TAB_ISSUED = 'issued';

    const TAB_USED = 'used';

    const TAB_EXPIRED = 'expired';

    public function index()
    {
        return [
            'tab' => ['required', 'string', Rule::in([self::TAB_ISSUED, self::TAB_USED, self::TAB_EXPIRED])],
            ...self::periodRules(),
            'word' => ['nullable', 'string', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function summary()
    {
        return self::periodRules();
    }

    public function revoke()
    {
        return [
            'reason' => ['required', 'string', 'max:' . UserCoupon::REVOKE_REASON_MAX_LENGTH],
        ];
    }

    public static function periodRules(): array
    {
        return [
            'started_at' => ['nullable', 'date'],
            'ended_at' => ['nullable', 'date', 'after_or_equal:started_at'],
        ];
    }

    public function attributes(): array
    {
        return [
            'reason' => '회수 사유',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
