<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;

/*
 * 트레이너 회원 만족도 (Figma 회원 만족도 · 트레이너 1:8729, 마이_트레이너 1:8441 의 "만족 128명", 회원 만족도 행 "신규 2").
 * 트레이너에게는 누가 어떻게 응답했는지 보이지 않고 만족한 회원 수만 보인다 (Figma "회원 프로필에는 이 숫자만 표시돼요.")
 */
class SatisfactionController extends ApiController
{
    /** 만족한 회원 수(satisfied_user_count)와 회원 만족도 화면을 마지막으로 연 뒤 들어온 좋아요 수(new_count)
     */
    public function show()
    {
        $trainer = auth()->user();

        return $this->success([
            'satisfied_user_count' => $trainer->getSatisfiedUserCount(),
            'new_count' => $trainer->getNewSatisfactionCount(),
            'keyword_counts' => $trainer->getKeywordCounts(),
        ]);
    }

    /** 회원 만족도 화면을 열었다. 지금까지 들어온 좋아요는 신규로 세지 않는다
     */
    public function check()
    {
        auth()->user()->trainerProfile->update(['satisfaction_checked_at' => now()->format('Y-m-d H:i:s')]);

        return $this->success();
    }
}
