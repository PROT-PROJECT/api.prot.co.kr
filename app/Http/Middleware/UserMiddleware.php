<?php

namespace App\Http\Middleware;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable;

class UserMiddleware extends GuardMiddleware
{
    protected string $guard = 'api';

    protected function isRevokedToken(Authenticatable $account): bool
    {
        return $account->isSuspended();
    }
}
