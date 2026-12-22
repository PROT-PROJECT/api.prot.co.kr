<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\PushTokenRequest;
use App\Models\PushToken;

// 회원 기기 토큰. 앱을 열 때, 로그인 직후, 토큰이 새로 올 때 등록하고 로그아웃 직전에 지운다
class PushTokenController extends ApiController
{
    /** 등록. 다른 계정이 쓰던 기기면 이 계정으로 옮긴다 (한 기기에서 계정을 바꿔 로그인하면 앞 계정 푸시가 오지 않는다)
     */
    public function store(PushTokenRequest $request)
    {
        PushToken::register(auth()->user(), $request->token);

        return $this->success();
    }

    /** 지우기. 자기 토큰만 지우고, 없으면 지울 것 없이 성공이다
     */
    public function destroy(PushTokenRequest $request)
    {
        PushToken::unregister(auth()->user(), $request->token);

        return $this->success();
    }
}
