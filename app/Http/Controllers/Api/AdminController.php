<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AdminRequest;
use App\Http\Resources\AdminResource;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Utils\LoginThrottle;

// 관리자 본인의 로그인과 내 정보. 대표 로그인(Owner\AuthController::signIn)과 같은 LoginThrottle 로 실패를 세고 admin 가드에 로그인한다
class AdminController extends ApiController
{
    /** 로그인
     */
    public function login(AdminRequest $request)
    {
        $loginResult = LoginThrottle::attempt('admin', $request);

        if ($loginResult->isFailed()) {
            return $this->failed($loginResult->getMessage());
        }

        // 2단계 인증을 등록한 관리자는 코드까지 맞아야 토큰을 준다
        $admin = auth('admin')->user();
        if ($admin->hasTwoFactor()) {
            if (!$request->filled('code')) {
                return $this->success(['two_factor_required' => true]);
            }

            if (!$admin->consumeTotpCode($request->input('code'))) {
                return $this->failed(Admin::TOTP_LOCKED_MESSAGE);
            }
        }

        AdminActivityLog::recordSignIn(auth('admin')->id());

        return $this->success([
            "token" => $loginResult->getData(),
            "admin" => AdminResource::make(auth('admin')->user())
        ]);
    }

    /** 내 정보
     */
    public function show()
    {
        return $this->success(AdminResource::make(auth('admin')->user()));
    }
}
