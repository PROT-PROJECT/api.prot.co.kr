<?php

namespace App\Http\Resources;

use App\Models\PtProduct;
use App\Models\UserCoupon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserCouponResource extends JsonResource
{
    private ?PtProduct $ptProduct = null;

    private bool $isRecommended = false;

    public function forPtProduct(PtProduct $ptProduct, bool $isRecommended): static
    {
        $this->ptProduct = $ptProduct;
        $this->isRecommended = $isRecommended;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'coupon_id' => $this->coupon_id,
            'name' => $this->name,
            'required_point' => (int) $this->required_point,
            'discount_amount' => (int) $this->discount_amount,
            'target' => $this->target,
            'target_label' => $this->getTargetLabel(),
            'min_payment_amount' => (int) $this->min_payment_amount,
            'valid_until' => $this->valid_until,
            'issued_at' => $this->issued_at,
            'used_at' => $this->used_at,
            'revoked_at' => $this->revoked_at,
            'revoke_reason' => $this->revoke_reason,
            'status' => $this->getStatus(),
            'user_name' => $this->whenHas('center_user_name'),
            'payment' => $this->whenLoaded('payment', fn () => $this->payment === null ? null : [
                'id' => $this->payment->id,
                'product_name' => $this->payment->product_name,
                'amount' => (int) $this->payment->amount,
                'paid_at' => $this->payment->paid_at,
            ]),
            'revoked_owner_name' => $this->whenLoaded('revokedOwner', fn () => $this->revokedOwner?->name),
            $this->mergeWhen($this->ptProduct !== null, fn () => $this->getPtProductFields()),
        ];
    }

    private function getPtProductFields(): array
    {
        $rejectedMessage = $this->getRejectedMessageFor($this->ptProduct);

        return [
            'rejected_message' => $rejectedMessage,
            'payment_amount' => $rejectedMessage === null ? (int) $this->ptProduct->price - (int) $this->discount_amount : null,
            'is_recommended' => $this->isRecommended ? 1 : 0,
        ];
    }
}
