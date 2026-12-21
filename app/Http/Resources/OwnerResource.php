<?php

namespace App\Http\Resources;

use App\Models\Owner;
use App\Traits\RespondsCurrentCenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OwnerResource extends JsonResource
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
            'email' => $this->when($canSeeContact, $this->email),
            ...$this->getCurrentCenterFields(),
            'created_at' => $this->created_at,
            'deleted_at' => $this->deleted_at,
        ];
    }
}
