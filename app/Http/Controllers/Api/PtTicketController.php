<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\PtTicketResource;

class PtTicketController extends ApiController
{
    public function current()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $ptTicket = $centerUser->currentPtTicket()->withUsedCount()->first();

        return $this->success($ptTicket === null ? null : PtTicketResource::make($ptTicket));
    }
}
