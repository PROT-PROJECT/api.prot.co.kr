<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\PtTicketResource;

// 회원권 정보 (잔여 PT 카드)
class PtTicketController extends ApiController
{
    /** 지금 센터 명부 행의 지금 PT 이용권 하나 (CenterUser::currentPtTicket 기준, 정해야할것 04-C). 없으면 null
     */
    public function current()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $ptTicket = $centerUser->currentPtTicket()->withUsedCount()->first();

        return $this->success($ptTicket === null ? null : PtTicketResource::make($ptTicket));
    }
}
