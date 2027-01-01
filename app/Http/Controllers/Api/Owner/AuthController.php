<?php

namespace App\Http\Controllers\Api\Owner;

use App\Enums\ConsentDocument;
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

/*
 * 대표 센터 가입, 로그인(헬스장 코드와 비밀번호), 비밀번호 찾기, 로그아웃. 대표자 휴대폰 인증은 회원과 같은 순서다 (AuthenticatesByContact 설명).
 * 계정은 owners 표, 토큰은 owner 가드다. 휴대폰 중복과 인증은 대표 표 안에서 봐서 회원, 트레이너 계정과 같은 번호로도 가입한다
 */
class AuthController extends ApiController
{
    use AuthenticatesByContact;

    const SIGN_IN_FAILED_MESSAGE = '헬스장 코드 또는 비밀번호가 맞지 않습니다.';

    const EMAIL_TAKEN_MESSAGE = '이미 사용 중인 이메일입니다.';

    // 로그인 상태 유지를 끈 대표 로그인 토큰의 유지 시간. 1일(1440분). 켜면 config('jwt.ttl')(30일)이다
    const SHORT_LOGIN_TTL_MINUTES = 1440;

    // 대표 토큰을 만드는 가드. 로그인 실패도 이 가드의 계정으로 센다 (LoginThrottle). 관리자(admin 가드)와 id 가 겹쳐도 따로 센다
    const GUARD = 'owner';

    /** 센터 가입 1단계 사업자 등록 상태 확인
     */
    public function verifyBusinessNumber(AuthRequest $request, BusinessNumberChecker $checker)
    {
        $rejectedMessage = $checker->getRejectedMessage($request->business_number);
        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        return $this->success();
    }

    /** 센터 가입. 대표 계정, 센터, 운영 시간과 상담 시간(Center 생성 이벤트)을 만든다.
     * 늘 새 대표 계정을 만든다. 가진 대표의 지점 추가는 로그인한 채 Owner\CenterController store 로 한다 (정해야할것 00-3, 대표-2)
     */
    public function signUp(AuthRequest $request, BusinessNumberChecker $checker)
    {
        $data = $request->safe();
        $contact = StringUtils::extractNumber($data['contact']);

        /*
         * 1단계 확인을 믿지 않고 가입 요청에서 사업자를 다시 확인한다.
         * 이메일은 사업자 확인 뒤에 본다. 앞에 두면 휴대폰 인증만으로 아무 이메일의 가입 여부를 맞춰 볼 수 있다.
         * owners.email unique 인덱스가 탈퇴 계정까지 잡아 탈퇴 계정 이메일도 막는다
         */
        $findRejectedMessage = fn () => $checker->getRejectedMessage($data['business_number'])
            ?? $checker->getMismatchMessage($data['business_number'], $data['name'], $data['opened_on'])
            ?? (Center::isAlreadyRegistered($data['business_number'], $data['address']) ? Center::ALREADY_REGISTERED_MESSAGE : null)
            ?? (($data['email'] ?? null) !== null && Owner::withTrashed()->where('email', $data['email'])->exists() ? self::EMAIL_TAKEN_MESSAGE : null);

        try {
            return $this->signUpByContact(Owner::class, $contact, fn () => $this->createOwner($data, $contact), $findRejectedMessage);
        } catch (UniqueConstraintViolationException $exception) {
            // 같은 이메일 가입이 동시에 들어오면 둘 다 이메일 확인을 통과하고 뒤 insert 가 unique 에 걸린다. 트랜잭션은 되돌려져 인증도 남는다
            if (!Owner::isUniqueViolationOf($exception, 'email')) {
                throw $exception;
            }

            return $this->failed(self::EMAIL_TAKEN_MESSAGE);
        }
    }

    /** 대표 로그인. 어느 지점 코드로 들어와도 같은 대표 계정이고 들어온 지점이 지금 센터가 된다 (정해야할것 00-3)
     */
    public function signIn(AuthRequest $request)
    {
        $code = StringUtils::normalizeCode($request->code);
        $center = Center::query()->where('code', $code)->first();
        $owner = $center ? $this->findOwner($center) : null;

        // 실패 횟수는 대표 계정으로 센다. 지점이 여럿이어도 어느 지점 코드로 틀리든 같은 계정의 실패다 (LoginThrottle::key)
        $limiterKey = LoginThrottle::key(self::GUARD, $owner, $code, $request->ip());

        $lockedMessage = LoginThrottle::getLockedMessage($limiterKey);
        if ($lockedMessage) {
            return $this->failed($lockedMessage);
        }

        // 센터가 없거나 대표가 탈퇴했어도 비밀번호가 틀린 것과 같은 응답을 준다 (어느 코드가 있는지 드러나지 않게)
        if (!$owner || !Hash::check($request->password, $owner->password)) {
            LoginThrottle::hit($limiterKey);

            return $this->failed(self::SIGN_IN_FAILED_MESSAGE);
        }

        LoginThrottle::clear($limiterKey);

        $owner->update(['center_id' => $center->id]);

        // 로그인 상태 유지를 끄면 1일 토큰을 준다 (정해야할것 01-D)
        $ttlMinutes = $request->boolean('keep_login') ? config('jwt.ttl') : self::SHORT_LOGIN_TTL_MINUTES;

        return $this->respondWithToken($owner, (int) $ttlMinutes);
    }

    /** 대표 비밀번호 바꾸기 (헬스장 코드와 대표자 휴대폰 인증). 바꾼 시각을 남겨 그전에 발급한 토큰은 다른 기기 것도 막는다 (OwnerMiddleware, 정해야할것 01-M)
     */
    public function resetPassword(AuthRequest $request)
    {
        $contact = StringUtils::extractNumber($request->contact);

        // 인증부터 본다. 인증하지 않은 사람이 코드와 휴대폰 짝을 맞춰 보며 대표 휴대폰을 알아내지 못하게 한다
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

        // 잠긴 로그인을 비밀번호를 바꿔 풀 수 있게 한다. 횟수는 대표 계정과 IP 로 세어 이 요청의 IP 것만 지운다
        LoginThrottle::clear(LoginThrottle::key(self::GUARD, $owner, $center->code, $request->ip()));

        return $this->success();
    }

    /** 로그아웃. 대표 토큰을 무효화한다
     */
    public function logout()
    {
        auth()->logout();

        return $this->success();
    }

    // 대표 계정과 센터를 만들고 그 센터를 지금 센터로 둔다. 인증을 소비한 트랜잭션 안에서 부른다
    private function createOwner(ValidatedInput $data, string $contact): Owner
    {
        $owner = Owner::query()->create([
            'name' => $data['name'],
            'contact' => $contact,
            'email' => $data['email'] ?? null,
            'password' => Hash::make($data['password']),
            'terms_agreed_at' => now()->toDateTimeString(),
        ]);

        $owner->recordConsent(ConsentDocument::OWNER_TERMS);
        $owner->addCenter($data);

        return $owner;
    }

    // 탈퇴하지 않은 대표. 관계(owner)는 지운 대표도 이름이 보이게 withTrashed 라 로그인에는 따로 찾는다
    private function findOwner(Center $center): ?Owner
    {
        return Owner::query()->find($center->owner_id);
    }
}
