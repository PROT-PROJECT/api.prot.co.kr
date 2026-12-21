<?php

namespace App\Http\Middleware;

use App\Models\Owner;
use Illuminate\Contracts\Auth\Authenticatable;

class OwnerMiddleware extends GuardMiddleware
{
    protected string $guard = 'owner';

    protected function isRevokedToken(Authenticatable $account): bool
    {
        if (!auth($this->guard)->getToken()) {
            return false;
        }

        return $account->isTokenIssuedBeforePasswordChange((int) auth($this->guard)->getPayload()->get('iat'));
    }
}
