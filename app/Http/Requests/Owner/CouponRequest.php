<?php

namespace App\Http\Requests\Owner;

use App\Enums\CouponTarget;
use App\Http\Requests\BaseFormRequest;
use App\Models\Coupon;
use Illuminate\Validation\Rule;

class CouponRequest extends BaseFormRequest
{
    public function index()
    {
        return [
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function store()
    {
        return $this->couponRules();
    }

    public function update()
    {
        return $this->couponRules();
    }

    public function updateVisibility()
    {
        return [
            'is_visible' => ['required', 'integer', 'in:0,1'],
        ];
    }

    private function couponRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:' . Coupon::NAME_MAX_LENGTH],
            'required_point' => ['required', 'integer', 'min:1', 'max:' . Coupon::MAX_POINT],
            'discount_amount' => ['required', 'integer', 'min:1', 'max:' . Coupon::MAX_AMOUNT],
            'target' => ['required', 'string', CouponTarget::ruleIn()],
            'pt_product_ids' => [Rule::requiredIf(fn () => $this->target === CouponTarget::PRODUCT), 'nullable', 'array'],
            'pt_product_ids.*' => ['integer', 'distinct'],
            'min_payment_amount' => ['nullable', 'integer', 'min:0', 'max:' . Coupon::MAX_AMOUNT],
            'valid_days' => ['required', 'integer', 'min:1', 'max:' . Coupon::MAX_VALID_DAYS],
            'monthly_limit' => ['nullable', 'integer', 'min:1', 'max:' . Coupon::MAX_MONTHLY_LIMIT],
            'is_visible' => ['required', 'integer', 'in:0,1'],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => '쿠폰 이름',
            'required_point' => '필요 포인트',
            'discount_amount' => '할인 금액',
            'target' => '쓸 수 있는 상품',
            'pt_product_ids' => '상품',
            'min_payment_amount' => '최소 결제 금액',
            'valid_days' => '유효기간',
            'monthly_limit' => '한 달 교환 한도',
            'is_visible' => '노출',
        ];
    }

    public function rules(): array
    {
        return parent::rules();
    }
}
