<?php

namespace App\Http\Controllers\Api\Owner;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Owner\AuthRequest;
use App\Models\Center;
use App\Models\ContactVerification;
use App\Models\Owner;
use App\Services\BusinessNumberChecker;
use App\Traits\AuthenticatesByContact;
use App\Utils\LoginThrottle;
use App\Utils\StringUtils;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\ValidatedInput;

class AuthController extends ApiController
{
    use AuthenticatesByContact;

    const SIGN_IN_FAILED_MESSAGE = '헬스장 코드 또는 비밀번호가 맞지 않습니다.';

    const EMAIL_TAKEN_MESSAGE = '이미 사용 중인 이메일입니다.';

    const SHORT_LOGIN_TTL_MINUTES = 1440;

    const GUARD = 'owner';

    public function verifyBusinessNumber(AuthRequest $request, BusinessNumberChecker $checker)
    {
        $rejectedMessage = $checker->getRejectedMessage($request->business_number);
        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }

    public function signUp(AuthRequest $request, BusinessNumberChecker $checker)
    {
        $data = $request->safe();
        $contact = StringUtils::extractNumber($data['contact']);

        $findRejectedMessage = fn () => $checker->getRejectedMessage($data['business_number'])
            ?? (Owner::withTrashed()->where('email', $data['email'])->exists() ? self::EMAIL_TAKEN_MESSAGE : null);

        try {
            return $this->signUpByContact(Owner::class, $contact, fn () => $this->createOwner($data, $contact), $findRejectedMessage);
        } catch (UniqueConstraintViolationException $exception) {
            if (!Owner::isUniqueViolationOf($exception, 'email')) {
                throw $exception;
            }

            return $this->failed(self::EMAIL_TAKEN_MESSAGE);
        }
    }

    public function signIn(AuthRequest $request)
    {
        $code = StringUtils::normalizeCode($request->code);
        $center = Center::query()->where('code', $code)->first();
        $owner = $center ? $this->findOwner($center) : null;

        $limiterKey = LoginThrottle::key(self::GUARD, $owner, $code, $request->ip());

        $lockedMessage = LoginThrottle::getLockedMessage($limiterKey);
        if ($lockedMessage) {
            return $this->failed($lockedMessage);
        }

        if (!$owner || !Hash::check($request->password, $owner->password)) {
            LoginThrottle::hit($limiterKey);

            return $this->failed(self::SIGN_IN_FAILED_MESSAGE);
        }

        LoginThrottle::clear($limiterKey);

        $owner->update(['center_id' => $center->id]);

        $ttlMinutes = $request->boolean('keep_login') ? config('jwt.ttl') : self::SHORT_LOGIN_TTL_MINUTES;

        return $this->respondWithToken($owner, (int) $ttlMinutes);
    }

    public function resetPassword(AuthRequest $request)
    {
        $contact = StringUtils::extractNumber($request->contact);

        if (!ContactVerification::isVerified(Owner::class, $contact)) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        $center = Center::query()->where('code', StringUtils::normalizeCode($request->code))->first();
        $owner = $center ? $this->findOwner($center) : null;

        if (!$owner || $owner->contact !== $contact) {
            return $this->failed('헬스장 코드와 대표자 휴대폰이 맞지 않습니다.');
        }

        $isChanged = DB::transaction(function () use ($owner, $contact, $request) {
            if (!ContactVerification::consume(Owner::class, $contact)) {
                return false;
            }

            $owner->update(['password' => Hash::make($request->password), 'password_changed_at' => now()]);

            return true;
        });

        if (!$isChanged) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        LoginThrottle::clear(LoginThrottle::key(self::GUARD, $owner, $center->code, $request->ip()));

        return $this->success();
    }

    public function logout()
    {
        auth()->logout();

        return $this->success();
    }

    private function createOwner(ValidatedInput $data, string $contact): Owner
    {
        $owner = Owner::query()->create([
            'name' => $data['name'],
            'contact' => $contact,
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'terms_agreed_at' => now()->toDateTimeString(),
        ]);

        $owner->addCenter($data);

        return $owner;
    }

    private function findOwner(Center $center): ?Owner
    {
        return Owner::query()->find($center->owner_id);
    }
}
