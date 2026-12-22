<?php

namespace App\Http\Resources;

use App\Models\Exercise;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Exercise */
class ExerciseResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'equipment' => $this->equipment,
            'part' => $this->part,
            'order' => $this->order,
            // 지금 센터의 보유 기구인지 (대표 웹 보유 기구 표, 트레이너앱 기구 라이브러리, Exercise::scopeWithIsOwned)
            'is_owned' => $this->whenHas('is_owned', fn () => $this->is_owned ? 1 : 0),
        ];
    }
}
