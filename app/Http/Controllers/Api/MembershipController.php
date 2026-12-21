<?php

namespace App\Http\Controllers\Api;

use App\Http\Resources\MembershipResource;

class MembershipController extends ApiController
{
    public function current()
    {
        $centerUser = $this->getCurrentCenterUserOrFail();

        $membership = $centerUser->currentMembership()->with('center')->first();

        return $this->success($membership === null ? null : MembershipResource::make($membership));
    }
}
