<?php

namespace App\Http\Resources;

use App\Enums\AdminRole;
use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterHour;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CenterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = auth()->user();

        $isOperationAdmin = $request->is('api/admin/*') && $user instanceof Admin && $user->hasRole(AdminRole::SUPER, AdminRole::GENERAL);
        $isOwnerOrAdmin = $request->is('api/owner/*') || $isOperationAdmin;

        $isUserCurrentCenter = $user instanceof User && $user->getRespondedCenterId() === $this->id;
        $isBeaconShown = $isOwnerOrAdmin || $isUserCurrentCenter;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact' => $this->contact,
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'introduction' => $this->introduction,
            ...$this->getCancelRule(),
            'booking_cancel_scheduled' => $this->getPendingCancelRule(),
            'lesson_confirm_hours' => (int) ($this->lesson_confirm_hours ?? 24),
            'is_point_enabled' => (int) $this->is_point_enabled,
            'can_enable_point' => $this->when($request->is('api/owner/*'), fn () => $this->canEnablePoint() ? 1 : 0),
            'logo_img' => $this->logoImg()->useMedia(),
            'photo_imgs' => $this->photoImgs()->useMedia(),
            'code' => $this->when($isOwnerOrAdmin, $this->code),
            'trainer_invite_code' => $this->when($isOwnerOrAdmin, $this->trainer_invite_code),
            'trainer_invite_expires_at' => $this->when($isOwnerOrAdmin, fn () => $this->trainer_invite_expires_at?->format('Y-m-d H:i:s')),
            'business_number' => $this->when($isOwnerOrAdmin, $this->business_number),
            'beacon_uuid' => $this->when($isBeaconShown, $this->beacon_uuid),
            'beacon_major' => $this->when($isBeaconShown, $this->beacon_major),
            'check_in_code' => $this->when($isOwnerOrAdmin, $this->check_in_code),
            'created_at' => $this->when($isOwnerOrAdmin, $this->created_at),
            'toss_client_key' => $this->whenLoaded('tossKey', fn () => $this->tossKey->client_key),
            'is_usable' => $this->whenLoaded('subscription', fn () => $this->isUsable() ? 1 : 0),
            'subscription' => $this->when($isOwnerOrAdmin && $this->resource->relationLoaded('subscription'), fn () => CenterSubscriptionResource::make($this->subscription)),
            'distance' => $this->distance,
            'today_hour' => CenterHourResource::make($this->whenLoaded('todayOperationHour')),
            'hours' => CenterHourResource::collection($this->whenLoaded('operationHours', fn () => CenterHour::sortByWeekday($this->operationHours))),
            'consultation_hours' => CenterHourResource::collection($this->whenLoaded('consultationHours', fn () => CenterHour::sortByWeekday($this->consultationHours))),
            'facilities' => CenterFacilityResource::collection($this->whenLoaded('facilities')),
            'membership_products' => MembershipProductResource::collection($this->whenLoaded('membershipProducts')),
            'owner' => OwnerResource::make($this->whenLoaded('owner')),
            'users_count' => $this->whenCounted('centerUsers'),
            'trainers_count' => $this->whenCounted('centerTrainers'),
        ];
    }
}
