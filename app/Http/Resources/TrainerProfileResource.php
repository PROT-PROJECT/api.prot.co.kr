<?php

namespace App\Http\Resources;

use App\Models\TrainerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin TrainerProfile */
class TrainerProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'career_started_year' => $this->career_started_year,
            // 경력 시트, 카드의 년차. 경력이 비면 null
            'career_years' => $this->getCareerYears(),
            'specialties' => $this->specialties,
            'introduction' => $this->introduction,
            'one_line_introduction' => $this->one_line_introduction,
            'allows_booking_reschedule' => (int) $this->allows_booking_reschedule,
            'photo_imgs' => $this->photoImgs()->useMedia(),
            // 자격증 (취득연도 내림차순). 회원 트레이너 상세, 트레이너 내 프로필, 관리자 상세에서 load 한다
            'certificates' => TrainerCertificateResource::collection($this->whenLoaded('certificates')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
        ];
    }
}
