<?php

namespace App\Http\Controllers\Api\Trainer;

use App\Enums\ConsentDocument;
use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Trainer\AuthRequest;
use App\Models\ContactVerification;
use App\Models\Trainer;
use App\Models\TrainerProfile;
use App\Traits\AuthenticatesByContact;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\DB;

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

        $gender = $request->boolean('agrees.gender_collect') && $request->boolean('agrees.gender_public') ? $request->input('gender') : null;

        return $this->signUpByContact(Trainer::class, $contact, function () use ($data, $contact, $gender) {
            $trainer = Trainer::createWithTrainerCode([
                'name' => $data['name'],
                'gender' => $gender,
                'contact' => $contact,
                'terms_agreed_at' => now()->toDateTimeString(),
            ]);

            // 트레이너마다 프로필 한 행. 경력, 소개는 프로필 편집에서 채운다 (06)
            TrainerProfile::query()->create(['trainer_id' => $trainer->id]);

            $trainer->recordConsent(ConsentDocument::TRAINER_TERMS);
            $trainer->recordConsent(ConsentDocument::TRAINER_PROFILE);
            if ($gender !== null) {
                $trainer->recordConsent(ConsentDocument::TRAINER_GENDER);
            }

            return $trainer;
        }, fn () => Trainer::isContactSuspended($contact) ? Trainer::SUSPENDED_MESSAGE : null);
    }

    /** 트레이너 로그인. 탈퇴하고 7일 안인 계정은 복구할지 물을 값을 준다
     */
    public function signIn(AuthRequest $request)
    {
        $contact = StringUtils::extractNumber($request->contact);

        return $this->signInByContact(Trainer::class, $contact, function () use ($contact) {
            $trainer = $this->findRestorableTrainer($contact);

            if (!$trainer) {
                return $this->success(['result' => self::SIGN_IN_NOT_REGISTERED]);
            }

            return $this->success([
                'result' => self::SIGN_IN_WITHDRAWN,
                'restorable_until' => $trainer->deleted_at->copy()->addDays(Trainer::REJOIN_BLOCKED_DAYS)->toDateTimeString(),
                'withdrawn_trainer' => ['name' => $trainer->name, 'created_at' => $trainer->created_at->toDateTimeString()],
            ]);
        });
    }

    /** 탈퇴한 트레이너 계정 복구와 로그인. 소속(퇴사 포함)은 탈퇴 때 바꾸지 않아 지금 상태를 그대로 따른다. 탈퇴 전에 발급한 토큰은 되살리지 않는다
     */
    public function restore(AuthRequest $request)
    {
        $contact = StringUtils::extractNumber($request->contact);

        if (!ContactVerification::isVerified(Trainer::class, $contact)) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        if (Trainer::isContactSuspended($contact)) {
            return $this->failed(Trainer::SUSPENDED_MESSAGE);
        }

        $trainer = $this->findRestorableTrainer($contact);

        if (!$trainer) {
            return $this->failed('복구할 수 있는 계정이 없습니다.');
        }

        $isRestored = DB::transaction(function () use ($trainer, $contact) {
            if (!ContactVerification::consume(Trainer::class, $contact)) {
                return false;
            }

            $trainer->forceFill(['withdraw_reason' => null, 'restored_at' => now()->format('Y-m-d H:i:s')])->restore();

            return true;
        });

        if (!$isRestored) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        return $this->respondWithToken($trainer, (int) config('jwt.ttl'));
    }

    private function findRestorableTrainer(string $contact): ?Trainer
    {
        return Trainer::query()->recentlyWithdrawn()->where('contact', $contact)->latest('deleted_at')->first();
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
