<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\UserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

// 회원의 내 정보와 탈퇴(16), 닉네임. 트레이너 내 정보는 Trainer\TrainerController, 대표 내 정보는 Owner\OwnerController, 관리자 로그인과 내 정보는 AdminController 다
class UserController extends ApiController
{
    /** 내 정보와 지금 센터
     */
    public function show()
    {
        return $this->success(UserResource::make(auth()->user()->load('center')));
    }

    /** 닉네임 정하기 (닉네임작성, 마이 닉네임 수정). 언제든 바꿀 수 있고(수정 주기 제한 없음, 확정된 것 정책-2, 사용자 지시 12-05), 다른 값으로 바꾸면 바꾼 시각을 남긴다.
     * 처음 정하기(비어 있던 닉네임)는 바꾼 것이 아니라 시각을 남기지 않는다. 같은 값을 보내면 바꾸지 않은 것으로 본다
     */
    public function update(UserRequest $request)
    {
        $user = User::query()->findOrFail(auth()->id());
        $nickname = $request->validated('nickname');

        if ($user->nickname !== $nickname) {
            if ($rejection = $user->getNicknameRejection($nickname)) {
                return $this->failed($rejection);
            }

            try {
                $user->update([
                    'nickname' => $nickname,
                    // 처음 정하는 닉네임은 바꾼 것이 아니라 시각을 두지 않는다 (Figma 는 닉네임작성과 닉네임 수정을 나눠 부른다)
                    'nickname_changed_at' => $user->nickname === null ? $user->nickname_changed_at : now()->format('Y-m-d H:i:s'),
                ]);
            } catch (UniqueConstraintViolationException) {
                // 확인한 뒤 그 사이에 다른 회원이 먼저 저장했다
                return $this->failed(User::NICKNAME_TAKEN_MESSAGE);
            }
        }

        return $this->success(UserResource::make($user->load('center')));
    }

    /** 위치기반서비스 이용약관 동의 (앱에서 위치를 처음 쓸 때 뜨는 동의 모달). 이미 동의했으면 처음 동의한 시각을 그대로 둔다. 받는 값이 없어 FormRequest 를 두지 않는다
     */
    public function agreeLocation()
    {
        auth()->user()->agreeLocationTerms();

        return $this->success(UserResource::make(auth()->user()->refresh()->load('center')));
    }

    /** 위치기반서비스 이용약관 동의 철회. 동의하지 않은 상태면 그대로 성공이다
     */
    public function withdrawLocation()
    {
        auth()->user()->withdrawLocationTerms();

        return $this->success(UserResource::make(auth()->user()->refresh()->load('center')));
    }

    /** 회원 탈퇴 (회원탈퇴 모달의 해지하기). 사유를 남기고 soft delete 한다. 명부 행, 신청, 이용권, 결제, 기록은 그대로 두어 7일 안 계정 복구가 그대로 이어진다 (16 상태 흐름)
     */
    public function destroy(UserRequest $request)
    {
        auth()->user()->withdraw($request->withdraw_reason);

        // 요청에 쓴 토큰은 blacklist 로 막는다. 다른 기기의 토큰은 api 가드가 지운 계정을 찾지 못해(SoftDeletes 전역 스코프) user 미들웨어가 막는다
        auth()->logout();

        return $this->success();
    }
}
