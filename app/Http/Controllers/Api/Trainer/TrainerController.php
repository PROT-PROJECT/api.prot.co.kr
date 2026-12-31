<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\TrainerWithdrawReason;
use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrainerResource;
use Illuminate\Http\Request;

// 트레이너 본인의 내 정보와 탈퇴 (회원의 GET /api/users/me, DELETE /api/users 에 해당). 프로필과 리뷰 값은 TrainerProfileController 의 내 프로필이다
class TrainerController extends ApiController
{
    /** 내 정보와 지금 센터
     */
    public function show()
    {
        return $this->success(TrainerResource::make(auth()->user()->load('center')));
    }

    /** 위치기반서비스 이용약관 동의 (헬스장 추가의 내 주변보기를 처음 누를 때 뜨는 동의 모달). 회원(UserController::agreeLocation)과 같다. 받는 값이 없어 FormRequest 를 두지 않는다
     */
    public function agreeLocation()
    {
        auth()->user()->agreeLocationTerms();

        return $this->success(TrainerResource::make(auth()->user()->refresh()->load('center')));
    }

    /** 위치기반서비스 이용약관 동의 철회. 회원(UserController::withdrawLocation)과 같다
     */
    public function withdrawLocation()
    {
        auth()->user()->withdrawLocationTerms();

        return $this->success(TrainerResource::make(auth()->user()->refresh()->load('center')));
    }

    /** 트레이너 탈퇴 (마이 트레이너 탈퇴 모달의 해지하기, 정해야할것 16-6). 관리자 탈퇴 처리(DELETE /api/admin/trainers)와 같이 soft delete 만 한다.
     * 탈퇴 사유는 골라도 되고 안 골라도 된다. 7일 안에는 계정을 복구할 수 있다 (AuthController::restore). 소속, 담당 이용권, 예정 수업, 상품, 가능시간은 그대로 남는다 (16-10).
     * 기기 토큰은 deleted 이벤트가 지운다 (ReceivesNotifications). 탈퇴 뒤 7일 안에는 같은 번호로 다시 가입할 수 없다 (JoinsByContact)
     */
    public function destroy(Request $request)
    {
        $data = $request->validate(['withdraw_reason' => ['nullable', TrainerWithdrawReason::ruleIn()]]);
        auth()->user()->update(['withdraw_reason' => $data['withdraw_reason'] ?? null]);
        auth()->user()->delete();

        // 요청에 쓴 토큰은 blacklist 로 막는다. 다른 기기의 토큰은 trainer 가드가 지운 계정을 찾지 못해(SoftDeletes 전역 스코프) trainer 미들웨어가 막는다
        auth()->logout();

        return $this->success();
    }
}
