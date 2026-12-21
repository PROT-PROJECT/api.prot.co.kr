<?php

namespace App\Http\Resources;

use App\Models\TrainerUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TrainerUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'center_user_id' => $this->center_user_id,
            'source' => $this->source,
            'coaching_memo' => $this->coaching_memo,
            'memo_updated_at' => $this->memo_updated_at,
            'created_at' => $this->created_at,
            'status' => $this->whenHas('has_completed_lesson', fn () => $this->getUserStatus()),
            'last_activity_at' => $this->whenHas('last_activity_at'),
            'lesson_number' => $this->whenHas('completed_lesson_count', fn () => $this->getLessonNumber()),
            'today_lesson' => LessonResource::make($this->whenLoaded('todayLesson')),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
            'center_user' => $this->whenLoaded('centerUser', fn () => [
                'id' => $this->centerUser->id,
                'name' => $this->centerUser->name,
            ]),
        ];
    }
}
