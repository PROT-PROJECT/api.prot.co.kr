<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\MembershipResource;

// 회원권 정보 (이용 중인 회원권 카드)
class MembershipController extends ApiController
{
    /** 지금 센터 명부 행의 지금 회원권 하나 (CenterUser::currentMembership 기준, 정해야할것 04-C). 없으면 null
     */
    public function current()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $membership = $centerUser->currentMembership()->with('center')->first();

        return $this->success($membership === null ? null : MembershipResource::make($membership));
    }
}
