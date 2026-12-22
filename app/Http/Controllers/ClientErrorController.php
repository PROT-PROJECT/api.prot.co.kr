<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ClientErrorRequest;
use App\Models\ClientError;
use App\Utils\AuthUtils;

class ClientErrorController extends ApiController
{

    public function store(ClientErrorRequest $request)
    {
        // 로그인 없이 열린 경로라 기본 가드(api)만 보면 트레이너, 대표, 관리자 화면의 오류는 계정이 비어 남는다
        $account = AuthUtils::getAccount();

        ClientError::create([
            'message' => $request->message,
            'url' => $request->url,
            'account_type' => $account?->getMorphClass(),
            'account_id' => $account?->getKey(),
            'ip' => $request->ip()
        ]);
        return $this->success();
    }

}