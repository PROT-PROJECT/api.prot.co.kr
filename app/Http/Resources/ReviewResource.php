<?php

namespace App\Http\Resources;

use App\Models\Review;
use App\Traits\MasksMemberInfo;
use App\Utils\StringUtils;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ReviewResource extends JsonResource
{
    use MasksMemberInfo;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'trainer_id' => $this->trainer_id,
            'lesson_id' => $this->lesson_id,
            'content' => $this->content,
            'reply' => $this->reply,
            'replied_at' => $this->replied_at,
            'is_private' => $this->when(!self::isUserPath($request), fn () => $this->is_private),
            'hidden_by_admin' => $this->when($request->is('api/admin/*'), fn () => (int) $this->hidden_by_admin),
            'created_at' => $this->created_at,
            'round' => $this->whenLoaded('lesson', fn () => $this->lesson->round),
            'author_name' => $this->whenLoaded('centerUser', fn () => self::isUserPath($request) ? StringUtils::maskName($this->centerUser->name) : self::toMemberName($this->centerUser->name, $request)),
            'is_mine' => $this->when(self::isUserPath($request) && $this->relationLoaded('centerUser'), fn () => (int) $this->isWrittenBy(auth()->id())),
            'report_count' => $this->whenCounted('reports'),
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
        ];
    }

    private static function isUserPath(Request $request): bool
    {
        return !$request->is('api/trainer/*', 'api/owner/*', 'api/admin/*');
    }
}
