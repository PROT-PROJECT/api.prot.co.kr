<?php

namespace App\Models;

use Carbon\Carbon;

/*
 * 지점별 이용요금 계약 조건 (무상 개월, 할인 개월, 정가). 지금 조건은 canceled_at 이 없는 행이고 센터마다 하나다 (CenterSubscription::contract).
 * 할인 금액의 자동결제는 아직 없어 조건이 있는 센터는 어떤 경로로도 청구하지 않는다. 여기의 금액과 날짜는 대표에게 보여주고 동의를 받는 값이다
 */
class CenterContract extends BaseModel
{
    const CHANGED_MESSAGE = '계약 조건이 바뀌었습니다. 새로고침해 다시 확인해주세요.';

    public function center()
    {
        return $this->belongsTo(Center::class)->withTrashed();
    }

    // 지금 센터 대표가 이 조건에 동의했는지. 대표가 바뀌면 다시 동의받는다
    public function isAgreed(): bool
    {
        return $this->agreed_at !== null && (int) $this->agreed_owner_id === (int) $this->center->owner_id;
    }

    public function hasTerms(array $terms): bool
    {
        return $this->usage_started_on === $terms['usage_started_on']
            && collect(['free_months', 'discount_months', 'discount_supply_amount', 'regular_supply_amount'])
                ->every(fn (string $field) => (int) $this->{$field} === (int) $terms[$field]);
    }

    // 이용 n번째 달이 시작하는 날. 매번 시작일에서 계산해 31일에 시작한 계약이 2월을 지나며 28일로 밀리지 않는다
    public function getMonthStartedOn(int $month): Carbon
    {
        return Carbon::parse($this->usage_started_on)->addMonthsNoOverflow($month - 1);
    }

    // 무상, 할인, 정가 구간 (없는 구간은 뺀다). 정가 구간은 끝나는 날이 없다
    public function getPhases(): array
    {
        $freeMonths = (int) $this->free_months;
        $discountMonths = (int) $this->discount_months;

        return array_values(array_filter([
            $this->getPhase('free', 1, $freeMonths, 0),
            $this->getPhase('discount', $freeMonths + 1, $discountMonths, (int) $this->discount_supply_amount),
            $this->getPhase('regular', $freeMonths + $discountMonths + 1, null, (int) $this->regular_supply_amount),
        ]));
    }

    // 처음 청구할 날과 금액. 동의하기 전에 시작한 달은 나중에도 청구하지 않는다. 동의 전이면 null 이다
    public function getNextCharge(): ?array
    {
        if (!$this->isAgreed()) {
            return null;
        }

        $from = max(today()->toDateString(), substr($this->agreed_at, 0, 10));
        $month = (int) $this->free_months + 1;

        while ($this->getMonthStartedOn($month)->toDateString() < $from) {
            $month++;
        }

        $isDiscounted = $month <= (int) $this->free_months + (int) $this->discount_months;

        return [
            'on' => $this->getMonthStartedOn($month)->toDateString(),
            ...SubscriptionPayment::getAmountsOf((int) ($isDiscounted ? $this->discount_supply_amount : $this->regular_supply_amount)),
        ];
    }

    private function getPhase(string $type, int $firstMonth, ?int $months, int $supplyAmount): ?array
    {
        return $months === 0 ? null : [
            'type' => $type,
            'started_on' => $this->getMonthStartedOn($firstMonth)->toDateString(),
            'ended_on' => $months === null ? null : $this->getMonthStartedOn($firstMonth + $months)->subDay()->toDateString(),
            ...SubscriptionPayment::getAmountsOf($supplyAmount),
        ];
    }
}
