<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\PushTokenRequest;
use App\Models\PushToken;

class PushTokenController extends ApiController
{
    public function store(PushTokenRequest $request)
    {
        PushToken::register(auth()->user(), $request->token);

        return $this->success();
    }

    public function destroy(PushTokenRequest $request)
    {
        PushToken::unregister(auth()->user(), $request->token);

        return $this->success();
    }
}
