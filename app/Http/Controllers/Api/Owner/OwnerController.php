<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\OwnerResource;

// 대표 본인의 내 정보 (회원의 GET /api/users/me 에 해당). 가진 지점 목록과 지금 센터 정보는 CenterController 다
class OwnerController extends ApiController
{
    /** 내 정보와 지금 센터
     */
    public function show()
    {
        return $this->success(OwnerResource::make(auth()->user()->load('center')));
    }
}
