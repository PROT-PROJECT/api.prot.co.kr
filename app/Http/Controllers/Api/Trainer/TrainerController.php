<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Http\Controllers\Api\ApiController;
use App\Http\Resources\TrainerResource;

class TrainerController extends ApiController
{
    public function show()
    {
        return $this->success(TrainerResource::make(auth()->user()->load('center')));
    }

    public function agreeLocation()
    {
        auth()->user()->agreeLocationTerms();

        return $this->success(TrainerResource::make(auth()->user()->refresh()->load('center')));
    }

    public function destroy()
    {
        auth()->user()->delete();

        auth()->logout();

        return $this->success();
    }
}
