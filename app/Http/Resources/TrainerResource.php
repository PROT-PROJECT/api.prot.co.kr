<?php

namespace App\Http\Resources;

use App\Models\Trainer;
use App\Traits\RespondsCurrentCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrainerResource extends JsonResource
{
    use RespondsCurrentCenter;

    public function toArray(Request $request): array
    {
        $isSelf = $this->resource->is(auth()->user());
        $canSeeContact = $isSelf || $request->is('api/owner/*') || $request->is('api/admin/*');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact' => $this->when($canSeeContact, $this->contact),
            'gender' => $this->gender,
            ...$this->getCurrentCenterFields(),
            'marketing_agreed_at' => $this->when($isSelf || $request->is('api/admin/*'), $this->marketing_agreed_at),
            'location_agreed_at' => $this->when($isSelf, $this->location_agreed_at),
            'img' => $this->img()->useMedia(),
            'created_at' => $this->created_at,
            'deleted_at' => $this->deleted_at,
            'suspended_at' => $this->when($request->is('api/admin/*'), $this->suspended_at),
            'trainer_code' => $this->when($isSelf || $request->is('api/admin/*'), $this->trainer_code),
            'consent_records' => ConsentRecordResource::collection($this->whenLoaded('consentRecords')),
        ];
    }
}
