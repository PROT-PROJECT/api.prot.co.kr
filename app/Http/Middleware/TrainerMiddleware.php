<?php

namespace App\Http\Middleware;

use App\Models\Trainer;
use Illuminate\Contracts\Auth\Authenticatable;

class TrainerMiddleware extends GuardMiddleware
{
    protected string $guard = 'trainer';

    protected function isRevokedToken(Authenticatable $account): bool
    {
        return $account->isSuspended();
    }
}
