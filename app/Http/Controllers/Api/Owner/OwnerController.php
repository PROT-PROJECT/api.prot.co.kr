<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\OwnerResource;

class OwnerController extends ApiController
{
    public function show()
    {
        return $this->success(OwnerResource::make(auth()->user()->load('center')));
    }
}
