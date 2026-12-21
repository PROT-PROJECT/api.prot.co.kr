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