<?php

namespace App\Utils;

use App\Models\Admin;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/*
 * 비밀번호 로그인과 시도 제한 (관리자 이메일 로그인, 대표 헬스장 코드 로그인 공통. 마리오부킹 LoginThrottle 을 옮겼다).
 * 같은 로그인 영역(가드)에서 같은 계정, 같은 IP 로 비밀번호를 MAX_ATTEMPTS 번 틀리면
 * 첫 실패부터 DECAY_SECONDS 가 지날 때까지 그 조합의 로그인을 막는다 (비밀번호 무작위 대입 방지). 틀린 시도만 세고 로그인에 성공하면 비운다.
 * 회원, 트레이너는 휴대폰 인증번호로 로그인해 여기를 쓰지 않는다 (인증번호 입력 횟수는 ContactVerification::MAX_ATTEMPTS 로 막는다)
 */
final class LoginThrottle
{
    // 로그인 실패 허용 횟수
    public const MAX_ATTEMPTS = 5;

    // 실패 횟수를 세는 시간(초): 첫 실패부터 이 시간이 지나면 다시 시도할 수 있다
    public const DECAY_SECONDS = 300;

    /*
     * 이메일, 비밀번호로 가드에 로그인을 시도하고, 성공하면 발급한 토큰(관리자는 Admin::TOKEN_TTL_MINUTES, 그 밖에는 config('jwt.ttl'))을 data 에 담아 돌려준다.
     * 막힌 동안은 비밀번호를 확인하지 않고 남은 시간을 담은 안내로 실패한다 (호출하는 쪽이 $this->failed() 로 403 을 낸다).
     * 비밀번호가 틀리면 이메일 칸의 검증 오류(422)를 던진다. 로그인 화면이 이메일 칸 아래에 문구를 띄운다
     */
    public static function attempt(string $guard, Request $request): Result
    {
        $account = auth($guard)->getProvider()->retrieveByCredentials(['email' => $request->email]);
        $key = self::key($guard, $account, $request->email, $request->ip());

        $lockedMessage = self::getLockedMessage($key);
        if ($lockedMessage) {
            return Result::failed($lockedMessage);
        }

        $ttlMinutes = $guard === 'admin' ? Admin::TOKEN_TTL_MINUTES : (int) config('jwt.ttl');
        $token = auth($guard)->setTTL($ttlMinutes)->attempt($request->only('email', 'password'));

        if (!$token) {
            self::hit($key);

            throw ValidationException::withMessages([
                'email' => [__('comment.invalid')],
            ]);
        }

        self::clear($key);

        return Result::success(data: $token);
    }

    // 막혀 있으면 남은 시간을 담은 안내, 아니면 null
    public static function getLockedMessage(string $key): ?string
    {
        if (!RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return null;
        }

        $minutes = (int) ceil(RateLimiter::availableIn($key) / 60);

        return "로그인 시도 횟수를 초과했습니다. {$minutes}분 후 다시 시도해주세요.";
    }

    // 틀린 비밀번호 한 번을 센다
    public static function hit(string $key): void
    {
        RateLimiter::hit($key, self::DECAY_SECONDS);
    }

    // 센 횟수를 지운다 (로그인 성공, 대표 비밀번호 바꾸기)
    public static function clear(string $key): void
    {
        RateLimiter::clear($key);
    }

    /*
     * 횟수는 입력한 글자가 아니라 계정으로 센다. $account 는 입력한 값($input: 이메일, 헬스장 코드)으로 찾은 계정이다.
     * 로그인이 계정을 찾는 MySQL 비교(utf8mb4_unicode_ci)는 대소문자뿐 아니라 ā, ａ 같은 글자도 같은 글자로 봐서 ādmin@ 으로도 admin@ 계정에 로그인된다.
     * 입력한 글자로 세면 잠긴 뒤에도 글자만 바꿔 가며 같은 계정의 비밀번호를 계속 시도할 수 있다 (MySQL 에서 재현, SQLite 테스트로는 재현되지 않는다).
     * 지점이 여럿인 대표도 어느 지점 코드로 틀려도 같은 계정의 실패로 센다.
     * 없는 계정은 뚫을 계정이 없으니 입력한 값으로 센다. 대표와 관리자는 id 가 겹칠 수 있어 키에 가드를 넣는다
     */
    public static function key(string $guard, ?Authenticatable $account, string $input, ?string $ip): string
    {
        $subject = $account
            ? 'id:' . $account->getAuthIdentifier()
            : 'input:' . Str::lower($input);

        return 'login|' . $guard . '|' . $subject . '|' . $ip;
    }
}
