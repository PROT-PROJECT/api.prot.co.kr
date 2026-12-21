<?php

namespace App\Http\Resources;

use App\Models\Notice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class NoticeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'center_id' => $this->center_id,
            'type' => $this->type,
            'title' => $this->title,
            'description' => $this->description,
            'published_at' => $this->published_at,
            'started_on' => $this->started_on,
            'ended_on' => $this->ended_on,
            'is_banner' => $this->is_banner,
            'is_push' => $this->is_push,
            'audiences' => $this->audiences,
            'created_at' => $this->created_at,
            'status' => $this->getStatus(),
            'imgs' => $this->imgs()->useMedia(),
            'owner' => OwnerResource::make($this->whenLoaded('owner')),
            'center' => CenterResource::make($this->whenLoaded('center')),
            'view_count' => $this->whenCounted('views'),
        ];
    }
}
