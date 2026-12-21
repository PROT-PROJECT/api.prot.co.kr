<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Traits\MasksMemberInfo;
use App\Traits\RespondsCurrentCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    use MasksMemberInfo, RespondsCurrentCenter;

    public function toArray(Request $request): array
    {
        $isSelf = $this->resource->is(auth()->user());
        $canSeeContact = $isSelf || $request->is('api/owner/*') || $request->is('api/admin/*');

        return [
            'id' => $this->id,
            'name' => self::toMemberName($this->name, $request),
            'nickname' => $this->nickname,
            'contact' => $this->when($canSeeContact, fn () => self::toMemberContact($this->contact, $request)),
            ...$this->getCurrentCenterFields(),
            'marketing_agreed_at' => $this->when($isSelf || $request->is('api/admin/*'), $this->marketing_agreed_at),
            'location_agreed_at' => $this->when($isSelf, $this->location_agreed_at),
            'img' => $this->img()->useMedia(),
            'created_at' => $this->created_at,
            'deleted_at' => $this->deleted_at,
            'suspended_at' => $this->when($request->is('api/admin/*'), $this->suspended_at),
            'withdraw_reason' => $this->when($request->is('api/admin/*'), $this->withdraw_reason),
            'consent_records' => ConsentRecordResource::collection($this->whenLoaded('consentRecords')),
        ];
    }
}
