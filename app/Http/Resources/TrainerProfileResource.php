<?php

namespace App\Http\Resources;

use App\Models\TrainerProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrainerProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'career_started_year' => $this->career_started_year,
            'career_years' => $this->getCareerYears(),
            'specialties' => $this->specialties,
            'introduction' => $this->introduction,
            'one_line_introduction' => $this->one_line_introduction,
            'allows_booking_reschedule' => (int) $this->allows_booking_reschedule,
            'photo_imgs' => $this->photoImgs()->useMedia(),
            'certificates' => TrainerCertificateResource::collection($this->whenLoaded('certificates')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
        ];
    }
}
