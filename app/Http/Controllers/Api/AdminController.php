<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AdminRequest;
use App\Http\Resources\AdminResource;
use App\Utils\LoginThrottle;

class AdminController extends ApiController
{
    public function login(AdminRequest $request)
    {
        $loginResult = LoginThrottle::attempt('admin', $request);

        if ($loginResult->isFailed()) {
            return $this->failed($loginResult->getMessage());
        }

        return $this->success([
            "token" => $loginResult->getData(),
            "admin" => AdminResource::make(auth('admin')->user())
        ]);
    }

    public function show()
    {
        return $this->success(AdminResource::make(auth('admin')->user()));
    }
}
