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

    // 누구나 센터 목록 (이름 검색, 위치가 오면 가까운 순과 거리). 관리자 목록
    public function index()
    {
        if ($this->isAdmin) {
            return [
                'word' => ['nullable', 'string', 'max:500'],
                // 프로티에 내는 이용요금의 구독 상태. 결제 없이 이용하는 센터는 따로 거른다 (CenterSubscription::whereStatusFilter)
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
            // 보낸 위치가 기기에서 받은 사람의 위치인지 (내 주변보기). 길찾기 지도가 보내는 센터 좌표와 나눠, 사람의 위치일 때만 이용 사실을 남긴다 (LocationUsage)
            'is_device_location' => ['nullable', 'boolean'],
            // 로그인 없이 열린 목록이라 한 번에 내려주는 수를 막는다
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    // 누구나 센터 자세히보기. 위치가 오면 거리를 계산한다
    public function show()
    {
        if ($this->isAdmin) {
            return [];
        }

        return self::locationRules();
    }

    // 관리자 센터 수정. 헬스장 가입 코드는 대표 로그인 식별자라 받지 않는다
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
                // 체크인 비콘 UUID 와 번호 (iBeacon UUID, major). UUID 가 없는 센터는 비콘으로 체크인하지 않는다. 번호만 넣는 것과 센터끼리 겹치는 것은 컨트롤러가 막는다 (정해야할것 04-G)
                'beacon_uuid' => ['nullable', 'string', 'uuid'],
                'beacon_major' => ['nullable', 'integer', 'between:0,65535'],
                // 프로티에 내는 월 이용요금(부가세 별도)과 결제 없이 이용. 보내지 않으면 바꾸지 않는다 (SubscriptionBilling::updateTerms)
                // 부가세(10%)에 원 미만이 생기지 않게 100원 단위로 받는다
                'monthly_price' => ['nullable', 'integer', 'min:100', 'max_digits:9', 'multiple_of:100'],
                'is_exempt' => ['sometimes', 'required', 'in:0,1'],
            ];
        }

        return [];
    }

    // 지점별 이용요금 계약 조건. 금액은 공급가액(부가세 별도)이고 부가세에 원 미만이 생기지 않게 100원 단위로 받는다
    public function saveContract()
    {
        return [
            // MySQL DATE 범위를 벗어난 값이 저장되지 않게 (무상, 할인 개월을 더한 날까지 들어가야 한다)
            'usage_started_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2099-12-31'],
            'free_months' => ['required', 'integer', 'between:0,12'],
            'discount_months' => ['required', 'integer', 'between:0,60'],
            'discount_supply_amount' => ['present', 'nullable', 'required_unless:discount_months,0', 'integer', 'min:100', 'max_digits:9', 'multiple_of:100'],
            'regular_supply_amount' => ['required', 'integer', 'min:100', 'max_digits:9', 'multiple_of:100'],
        ];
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
