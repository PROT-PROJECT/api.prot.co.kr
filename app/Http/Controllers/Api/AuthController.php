<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsentDocument;
use App\Http\Requests\AuthRequest;
use App\Models\ContactVerification;
use App\Models\User;
use App\Traits\AuthenticatesByContact;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\DB;

// 회원 가입, 로그인, 계정 복구는 휴대폰 인증으로 한다 (확인 순서는 AuthenticatesByContact 설명)
class AuthController extends ApiController
{
    use AuthenticatesByContact;

    /** 회원 가입
     */
    public function signUp(AuthRequest $request)
    {
        // users 에 작성자 컬럼이 없어 validated() 의 user_id/guest_id 주입을 타지 않는 safe() 를 쓴다
        $data = $request->safe();
        $contact = StringUtils::extractNumber($data['contact']);
        $isMarketingAgreed = $request->boolean('agrees.marketing');
        $isLocationAgreed = $request->boolean('agrees.location');

        return $this->signUpByContact(User::class, $contact, function () use ($data, $contact, $isMarketingAgreed, $isLocationAgreed) {
            $user = User::query()->create([
                'name' => $data['name'],
                'contact' => $contact,
                'terms_agreed_at' => now()->toDateTimeString(),
                'marketing_agreed_at' => $isMarketingAgreed ? now()->toDateTimeString() : null,
                'location_agreed_at' => $isLocationAgreed ? now()->toDateTimeString() : null,
            ]);

            $user->recordConsent(ConsentDocument::USER_TERMS);
            if ($isMarketingAgreed) {
                $user->recordConsent(ConsentDocument::MARKETING);
            }
            if ($isLocationAgreed) {
                $user->recordConsent(ConsentDocument::LOCATION_TERMS);
            }

            return $user;
        }, fn () => User::isContactSuspended($contact) ? User::SUSPENDED_MESSAGE : null);
    }

    /** 회원 로그인. 가입 정보가 없거나 탈퇴한 계정이면 토큰 없이 결과만 돌려준다.
     * 탈퇴한 계정은 계정복구 모달 카드(닉네임, 가입일, 지금 센터)를 그릴 값을 같이 준다
     */
    public function signIn(AuthRequest $request)
    {
        $contact = StringUtils::extractNumber($request->contact);

        return $this->signInByContact(User::class, $contact, function () use ($contact) {
            $withdrawnUser = $this->findRestorableUser($contact);

            if (!$withdrawnUser) {
                return $this->success(['result' => self::SIGN_IN_NOT_REGISTERED]);
            }

            return $this->success([
                'result' => self::SIGN_IN_WITHDRAWN,
                'deleted_at' => $withdrawnUser->deleted_at->toDateTimeString(),
                'restorable_until' => $withdrawnUser->getRestorableUntil(),
                // 인증을 마친 번호의 본인 계정이지만 카드에 쓰지 않는 연락처는 넣지 않는다. 지금 센터는 지운 센터도 이름이 있다 (center 관계가 withTrashed 다)
                'withdrawn_user' => [
                    'name' => $withdrawnUser->name,
                    'nickname' => $withdrawnUser->nickname,
                    'created_at' => $withdrawnUser->created_at->toDateTimeString(),
                    'center_name' => $withdrawnUser->center?->name,
                ],
            ]);
        });
    }

    /** 탈퇴한 회원 계정 복구와 로그인. 명부 행, 지금 센터, 닉네임은 탈퇴 때 지우지 않아 그대로 이어진다
     */
    public function restore(AuthRequest $request)
    {
        $contact = StringUtils::extractNumber($request->contact);

        if (!ContactVerification::isVerified(User::class, $contact)) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        if (User::isContactSuspended($contact)) {
            return $this->failed(User::SUSPENDED_MESSAGE);
        }

        $user = $this->findRestorableUser($contact);

        if (!$user) {
            return $this->failed('복구할 수 있는 계정이 없습니다.');
        }

        $isRestored = DB::transaction(function () use ($user, $contact) {
            if (!ContactVerification::consume(User::class, $contact)) {
                return false;
            }

            $user->forceFill(['withdraw_reason' => null, 'restored_at' => now()->format('Y-m-d H:i:s')])->restore();

            return true;
        });

        if (!$isRestored) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        return $this->respondWithToken($user, (int) config('jwt.ttl'));
    }

    /** 토큰 재발급. 회원앱을 열 때 지금 토큰으로 새 30일 토큰을 받는다 (RespondsWithToken::respondWithRenewedToken, 트레이너는 Trainer\AuthController::renewToken)
     */
    public function renewToken()
    {
        return $this->respondWithRenewedToken();
    }

    /** 로그아웃. 회원 토큰을 무효화한다 (트레이너는 Trainer\AuthController::logout, 대표는 Owner\AuthController::logout)
     */
    public function logout()
    {
        auth()->logout();

        return $this->success();
    }

    // 7일 안에 탈퇴한 회원 계정 중 가장 최근 것. 트레이너, 대표는 계정 복구 화면이 없어 찾지 않는다
    private function findRestorableUser(string $contact): ?User
    {
        return User::query()
            ->recentlyWithdrawn()
            ->where('contact', $contact)
            ->latest('deleted_at')
            ->first();
    }
}
