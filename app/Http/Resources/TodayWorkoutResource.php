<?php

namespace App\Http\Resources;

use App\Models\Workout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/*
 * 회원 홈 운동 카드가 운동 중일 때 그리는 운동 타이머 카드 값 (Figma 수정본 운동 타이머 진행 중 1:6616)과 나의 운동(860:17069)의 경과 시간
 * 시작 시각, 운동 시간, 일시정지, 카드를 누르면 갈 곳을 고를 루틴. 수정본은 진행 막대와 [운동 종료] 확인 모달이 없어 세트 수를 주지 않는다
 * @mixin Workout
 */
class TodayWorkoutResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // 루틴 없이 시작한 운동(홈 [운동 시작])은 null 이다
            'routine_id' => $this->routine_id,
            'started_at' => $this->started_at,
            'paused_at' => $this->paused_at,
            'elapsed_seconds' => $this->getElapsedSeconds(),
        ];
    }
}
