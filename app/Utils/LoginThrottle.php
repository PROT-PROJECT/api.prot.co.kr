<?php

namespace App\Utils;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LoginThrottle
{
    public const MAX_ATTEMPTS = 5;

    public const DECAY_SECONDS = 300;

    public static function attempt(string $guard, Request $request): Result
    {
        $account = auth($guard)->getProvider()->retrieveByCredentials(['email' => $request->email]);
        $key = self::key($guard, $account, $request->email, $request->ip());

        $lockedMessage = self::getLockedMessage($key);
        if ($lockedMessage) {
            return Result::failed($lockedMessage);
        }

        $token = auth($guard)->setTTL((int) config('jwt.ttl'))->attempt($request->only('email', 'password'));

        if (!$token) {
            self::hit($key);

            throw ValidationException::withMessages([
                'email' => [__('comment.invalid')],
            ]);
        }

        self::clear($key);

        return Result::success(data: $token);
    }

    public static function getLockedMessage(string $key): ?string
    {
        if (!RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return null;
        }

        $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

        return "로그인 시도 횟수를 초과했습니다. {$minutes}분 후 다시 시도해주세요.";
    }

    public static function hit(string $key): void
    {
        RateLimiter::hit($key, self::DECAY_SECONDS);
    }

    public static function clear(string $key): void
    {
        RateLimiter::clear($key);
    }

    public static function key(string $guard, ?Authenticatable $account, string $input, ?string $ip): string
    {
        $subject = $account
            ? 'id:' . $account->getAuthIdentifier()
            : 'input:' . Str::lower($input);

        return 'login|' . $guard . '|' . $subject . '|' . $ip;
    }
}
