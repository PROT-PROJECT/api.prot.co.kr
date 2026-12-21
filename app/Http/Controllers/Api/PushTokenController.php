<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\PushTokenRequest;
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
