<?php

namespace App\Http\Resources;

use App\Models\CenterUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CenterUserPointResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'contact' => $this->contact,
            'point_balance' => (int) $this->point_balance,
            'earned_point' => (int) $this->earned_point,
            'used_point' => -(int) $this->used_point,
            'expired_point' => -(int) $this->expired_point,
        ];
    }
}
