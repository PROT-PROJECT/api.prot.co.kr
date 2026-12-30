<?php

namespace App\Http\Resources;

use App\Models\CenterContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CenterContract */
class CenterContractResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'usage_started_on' => $this->usage_started_on,
            'free_months' => (int) $this->free_months,
            'discount_months' => (int) $this->discount_months,
            'discount_supply_amount' => $this->discount_supply_amount,
            'regular_supply_amount' => $this->regular_supply_amount,
            'phases' => $this->getPhases(),
            // 이전 대표의 동의는 null 로 준다
            'agreed_at' => $this->isAgreed() ? $this->agreed_at : null,
            'next_charge' => $this->getNextCharge(),
        ];
    }
}
