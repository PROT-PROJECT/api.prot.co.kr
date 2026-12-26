<?php

namespace App\Http\Controllers\Api;

use App\Enums\LessonStatus;
use App\Services\MemberGrowth;

/*
 * 회원앱 마이의 숫자 칸 (16). 다른 묶음이 만든 값을 지금 센터 명부 행 기준으로 모아 준다 (헬스장을 바꾸면 새 센터 기준, 정해야할것 16-3).
 * 닉네임과 센터명은 GET /api/users/me (01), 이용권 D-day 는 GET /api/memberships/current (04) 를 같이 쓴다
 */
class MypageController extends ApiController
{
    /** 총 출석, 총 PT. Figma 수정본(12-04) 마이는 연속 출석일 뱃지 대신 회원 성장의 주 단위 연속('2주 연속', GET /api/growth)을 쓴다
     */
    public function show()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        return $this->success([
            'check_in_count' => MemberGrowth::getAttendanceDates($centerUser->user_id, $centerUser->center_id)->count(),
            // 이용권(지운 것, 환불한 것 포함)과 상관없이 완료한 수업을 모두 센다
            'completed_lesson_count' => $centerUser->lessons()->where('status', LessonStatus::COMPLETED)->count(),
        ]);
    }
}
