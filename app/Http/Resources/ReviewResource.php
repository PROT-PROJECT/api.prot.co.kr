<?php

namespace App\Http\Resources;

use App\Models\Review;
use App\Traits\MasksMemberInfo;
use App\Utils\StringUtils;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Review */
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
            // 회원 리뷰 카드 "PT 8회차". 수업을 load 한 API 에서
            'round' => $this->whenLoaded('lesson', fn () => $this->lesson->round),
            'author_name' => $this->whenLoaded('centerUser', fn () => self::isUserPath($request) ? StringUtils::maskName($this->centerUser->name) : self::toMemberName($this->centerUser->name, $request)),
            'is_mine' => $this->when(self::isUserPath($request) && $this->relationLoaded('centerUser'), fn () => (int) $this->isWrittenBy(auth()->id())),
            // 신고 수. 관리자 리뷰 목록에서 센다
            'report_count' => $this->whenCounted('reports'),
            // 받은 트레이너. 관리자 리뷰 목록에서 load 한다
            'trainer' => TrainerResource::make($this->whenLoaded('trainer')),
        ];
    }

    // 회원 API(/api 경로)에서는 다른 회원 이름을 가린다 ("이○○"). 트레이너, 대표, 관리자 API 는 이름 그대로다
    private static function isUserPath(Request $request): bool
    {
        return !$request->is('api/trainer/*', 'api/owner/*', 'api/admin/*');
    }
}
