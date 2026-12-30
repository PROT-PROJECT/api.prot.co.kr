<?php

namespace App\Http\Resources;

use App\Models\AdminAccessLog;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminAccessLogResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'admin_id' => $this->admin_id,
            'target_type' => $this->target_type,
            'target_id' => $this->target_id,
            'purpose' => $this->purpose,
            'reason' => $this->reason,
            'created_at' => $this->created_at,
            'admin' => AdminResource::make($this->whenLoaded('admin')),
        ];
    }
}
