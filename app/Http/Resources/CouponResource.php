<?php

namespace App\Http\Resources;

use App\Models\Coupon;
use App\Models\PtProduct;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CouponResource extends JsonResource
{
    private ?int $memberBalance = null;

    private bool $isPointEnabled = false;

    public function forMember(int $balance, bool $isPointEnabled): static
    {
        $this->memberBalance = $balance;
        $this->isPointEnabled = $isPointEnabled;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $ptProductNames = $this->relationLoaded('ptProducts') ? $this->ptProducts->pluck('name')->all() : [];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'required_point' => (int) $this->required_point,
            'discount_amount' => (int) $this->discount_amount,
            'target' => $this->target,
            'target_label' => Coupon::describeTarget($this->target, $ptProductNames),
            'pt_products' => $this->whenLoaded('ptProducts', fn () => $this->ptProducts->map(fn (PtProduct $ptProduct) => ['id' => $ptProduct->id, 'name' => $ptProduct->name])->values()),
            'min_payment_amount' => (int) $this->min_payment_amount,
            'valid_days' => (int) $this->valid_days,
            'monthly_limit' => $this->monthly_limit === null ? null : (int) $this->monthly_limit,
            'is_visible' => (int) $this->is_visible,
            'created_at' => $this->created_at,
            'issued_count' => $this->whenHas('issued_count', fn () => (int) $this->issued_count),
            'used_count' => $this->whenHas('used_count', fn () => (int) $this->used_count),
            $this->mergeWhen($this->memberBalance !== null, fn () => $this->getMemberFields()),
        ];
    }

    private function getMemberFields(): array
    {
        $issuedThisMonthCount = (int) $this->issued_this_month_count;
        $shortagePoint = max(0, (int) $this->required_point - $this->memberBalance);
        $exchangeRejectedMessage = $this->resource->getExchangeRejectedMessage($this->isPointEnabled, $issuedThisMonthCount, $this->memberBalance);
        $exchangeState = match (true) {
            $exchangeRejectedMessage === null => Coupon::EXCHANGE_STATE_AVAILABLE,
            !$this->isPointEnabled || $this->resource->isMonthlyLimitReached($issuedThisMonthCount) => Coupon::EXCHANGE_STATE_UNAVAILABLE,
            default => Coupon::EXCHANGE_STATE_SHORTAGE,
        };

        return [
            'issued_this_month_count' => $issuedThisMonthCount,
            'shortage_point' => $shortagePoint,
            'exchange_rejected_message' => $exchangeRejectedMessage,
            'exchange_state' => $exchangeState,
        ];
    }
}
