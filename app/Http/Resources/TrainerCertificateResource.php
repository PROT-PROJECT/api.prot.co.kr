<?php

namespace App\Http\Resources;

use App\Models\TrainerCertificate;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrainerCertificate */
class TrainerCertificateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'issuer' => $this->issuer,
            'acquired_year' => $this->acquired_year,
            // 관리자가 인증한 시각 (프로필 배지). 인증 전이면 null
            'verified_at' => $this->verified_at,
            // 관리자 자격증 목록, 상세에서 trainerProfile.trainer 를 load 한다 (트레이너 이름)
            'trainer_profile' => TrainerProfileResource::make($this->whenLoaded('trainerProfile')),
        ];
    }
}
