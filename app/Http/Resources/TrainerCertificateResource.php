<?php

namespace App\Http\Resources;

use App\Models\TrainerCertificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrainerCertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'issuer' => $this->issuer,
            'acquired_year' => $this->acquired_year,
            'verified_at' => $this->verified_at,
            'trainer_profile' => TrainerProfileResource::make($this->whenLoaded('trainerProfile')),
        ];
    }
}
