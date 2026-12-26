<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\ClientErrorRequest;
use App\Models\ClientError;
use App\Utils\AuthUtils;
use Illuminate\Support\Str;

class ClientErrorController extends ApiController
{

    public function store(ClientErrorRequest $request)
    {
        // 로그인 없이 열린 경로라 기본 가드(api)만 보면 트레이너, 대표, 관리자 화면의 오류는 계정이 비어 남는다
        $account = AuthUtils::getAccount();

        ClientError::create([
            // 칸 길이(255)를 넘는 오류도 앞부분을 남긴다
            'message' => Str::substr((string) $request->message, 0, 255),
            'url' => Str::substr((string) $request->url, 0, 255),
            'account_type' => $account?->getMorphClass(),
            'account_id' => $account?->getKey(),
            'ip' => $request->ip()
        ]);
        return $this->success();
    }

}