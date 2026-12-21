<?php

namespace App\Http\Resources;

use App\Models\Inquiry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InquiryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isUserHidden = $request->is('api/owner/*') && $this->is_anonymous;

        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'center_user_id' => $isUserHidden ? null : $this->center_user_id,
            'type' => $this->type,
            'title' => $this->title,
            'description' => $this->description,
            'is_anonymous' => $this->is_anonymous,
            'answer' => $this->answer,
            'answered_at' => $this->answered_at,
            'status' => $this->getStatus(),
            'photo_imgs' => $this->photoImgs()->useMedia(),
            'created_at' => $this->created_at,
            'center' => CenterResource::make($this->whenLoaded('center')),
            'center_user' => $isUserHidden ? null : CenterUserResource::make($this->whenLoaded('centerUser')),
            'assigned_admin' => AdminResource::make($this->whenLoaded('assignedAdmin')),
            'can_view_original' => $this->when($request->is('api/admin/*'), fn () => (int) $this->resource->canViewOriginalBy(auth()->user())),
        ];
    }
}
