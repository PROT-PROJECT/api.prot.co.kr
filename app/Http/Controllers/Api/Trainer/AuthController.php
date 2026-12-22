<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\ConsentDocument;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\AuthRequest;
use App\Models\Trainer;
use App\Models\TrainerProfile;
use App\Traits\AuthenticatesByContact;
use App\Utils\StringUtils;

/*
 * 트레이너 가입, 로그인, 로그아웃. 회원과 같은 휴대폰 인증이다 (AuthenticatesByContact, 정해야할것 00-2).
 * 계정은 trainers 표, 토큰은 trainer 가드다. 휴대폰 중복과 인증은 트레이너 표 안에서 봐서 회원 계정과 같은 번호로도 가입한다
 */
class AuthController extends ApiController
{
    use AuthenticatesByContact;

    /** 트레이너 가입. 소속 센터는 02 의 헬스장 추가로 더한다
     */
    public function signUp(AuthRequest $request)
    {
        $data = $request->safe();
        $contact = StringUtils::extractNumber($data['contact']);

        return $this->signUpByContact(Trainer::class, $contact, function () use ($data, $contact) {
            $trainer = Trainer::createWithTrainerCode([
                'name' => $data['name'],
                'gender' => $data['gender'],
                'contact' => $contact,
                'terms_agreed_at' => now()->toDateTimeString(),
            ]);

            // 트레이너마다 프로필 한 행. 경력, 소개는 프로필 편집에서 채운다 (06)
            TrainerProfile::query()->create(['trainer_id' => $trainer->id]);

            $trainer->recordConsent(ConsentDocument::TRAINER_TERMS);
            $trainer->recordConsent(ConsentDocument::TRAINER_PROFILE);

            return $trainer;
        }, fn () => Trainer::isContactSuspended($contact) ? Trainer::SUSPENDED_MESSAGE : null);
    }

    /** 트레이너 로그인. 트레이너 계정 복구 화면이 없어 탈퇴한 계정은 찾지 않는다
     */
    public function signIn(AuthRequest $request)
    {
        return $this->signInByContact(
            Trainer::class,
            StringUtils::extractNumber($request->contact),
            fn () => $this->success(['result' => self::SIGN_IN_NOT_REGISTERED]),
        );
    }

    /** 토큰 재발급. 트레이너앱을 열 때 지금 토큰으로 새 30일 토큰을 받는다 (RespondsWithToken::respondWithRenewedToken)
     */
    public function renewToken()
    {
        return $this->respondWithRenewedToken();
    }

    /** 로그아웃. 트레이너 토큰을 무효화한다
     */
    public function logout()
    {
        auth()->logout();

        return $this->success();
    }
}
