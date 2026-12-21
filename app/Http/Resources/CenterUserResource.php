<?php

namespace App\Http\Resources;

use App\Models\CenterUser;
use App\Models\User;
use App\Traits\MasksMemberInfo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CenterUserResource extends JsonResource
{
    use MasksMemberInfo;

    public function toArray(Request $request): array
    {
        if ($request->is('api/trainer/*')) {
            return [
                'id' => $this->id,
                'name' => $this->name,
                'status' => $this->when($this->relationLoaded('trainerUsers'), fn () => $this->getTrainerUserStatus(auth()->id())),
            ];
        }

        $isLinkedUser = auth()->user() instanceof User && auth()->id() === $this->user_id;
        $canSeeContact = $isLinkedUser || $request->is('api/owner/*') || $request->is('api/admin/*');
        $canSeeEmail = $isLinkedUser || $request->is('api/owner/*');

        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'user_id' => $this->user_id,
            'name' => self::toMemberName($this->name, $request),
            'contact' => $this->when($canSeeContact, fn () => self::toMemberContact($this->contact, $request)),
            'email' => $this->when($canSeeEmail, $this->email),
            'joined_on' => $this->joined_on,
            'created_at' => $this->created_at,
            'status' => $this->whenHas('has_alive_membership', fn () => $this->getUserStatus()),
            'check_in_count' => $this->whenCounted('checkIns'),
            'last_checked_in_at' => $this->whenHas('last_checked_in_at'),
            'membership' => MembershipResource::make($this->whenLoaded('currentMembership')),
            'pt_ticket' => PtTicketResource::make($this->whenLoaded('currentPtTicket')),
            'user' => UserResource::make($this->whenLoaded('user')),
            'center' => CenterResource::make($this->whenLoaded('center')),
        ];
    }
}
