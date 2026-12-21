<?php

namespace App\Traits;

use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\AuthUtils;
use App\Utils\Constants;

trait RespondsWithToken
{
    protected function respondWithToken(User|Trainer|Owner $account, int $ttlMinutes, array $data = [])
    {
        $guard = AuthUtils::getGuard($account);
        $token = auth($guard)->setTTL($ttlMinutes)->login($account);
        auth()->shouldUse($guard);
        $account->ignoreRequestedCenter();

        return $this->success([
            ...$data,
            'token' => $token,
            AuthUtils::getResponseKey($account) => AuthUtils::makeResource($account->load('center')),
        ]);
    }

    protected function respondWithRenewedToken()
    {
        $account = auth()->user();
        $blacklist = auth()->blacklist();
        $gracePeriod = $blacklist->getGracePeriod();

        try {
            $blacklist->setGracePeriod(Constants::RENEWED_TOKEN_GRACE_SECONDS);
            auth()->invalidate();
        } finally {
            $blacklist->setGracePeriod($gracePeriod);
        }

        return $this->success([
            'token' => auth()->setTTL((int) config('jwt.ttl'))->login($account),
        ]);
    }
}
