<?php

namespace App\Traits;

use App\Models\ContactVerification;
use Illuminate\Support\Facades\DB;

/*
 * 휴대폰 인증으로 하는 가입(회원, 트레이너, 대표)과 로그인(회원앱, 트레이너앱). ApiController 를 상속한 컨트롤러가 쓴다.
 * $accountClass 는 계정 표(User, Trainer, Owner)다. 휴대폰 중복과 인증은 그 표 안에서 본다 (같은 번호로 회원, 트레이너, 대표 계정을 따로 가질 수 있다).
 * 인증을 마쳤는지 먼저 보고(isVerified), 거절될 수 있는 확인을 한 뒤, 계정을 만들거나 로그인하는 트랜잭션 안에서 인증을 소비한다(consume).
 * 인증하지 않은 사람에게 그 번호의 가입 여부를 알려주지 않고, 거절된 요청이 인증을 소비하지 않게 하려는 순서다
 */
trait AuthenticatesByContact
{
    use RespondsWithToken;

    // 휴대폰 로그인 응답의 result. 가입 정보가 없거나 탈퇴한 계정이면 토큰 없이 결과만 준다 (회원앱, 트레이너앱 가입정보없음 모달과 회원앱 계정복구 모달)
    const SIGN_IN_SIGNED_IN = 'signed_in';
    const SIGN_IN_NOT_REGISTERED = 'not_registered';
    const SIGN_IN_WITHDRAWN = 'withdrawn';

    /*
     * 새 계정을 만들고 토큰(30일)을 준다. 같은 휴대폰 계정 확인 뒤에 $findRejectedMessage(부르는 쪽의 거절 확인, 문구나 null)를 본다.
     * $createAccount 는 인증을 소비한 트랜잭션 안에서 부른다
     */
    protected function signUpByContact(string $accountClass, string $contact, callable $createAccount, ?callable $findRejectedMessage = null)
    {
        if (!ContactVerification::isVerified($accountClass, $contact)) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        $rejectedMessage = $accountClass::getJoinBlockedMessage($contact) ?? ($findRejectedMessage ? $findRejectedMessage() : null);
        if ($rejectedMessage) {
            return $this->failed($rejectedMessage);
        }

        $account = DB::transaction(function () use ($accountClass, $contact, $createAccount) {
            if (!ContactVerification::consume($accountClass, $contact)) {
                return null;
            }

            return $createAccount();
        });

        if (!$account) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        return $this->respondWithToken($account->refresh(), (int) config('jwt.ttl'));
    }

    /*
     * 휴대폰 로그인. 그 표에 탈퇴하지 않은 계정이 있고 $findRejectedMessage(찾은 계정을 받아 문구나 null)가 막지 않으면 인증을 소비하고 토큰(30일)을 준다.
     * 정지된 계정의 번호면 탈퇴한 계정이어도 막는다 (SuspendsAccount).
     * 계정이 없으면 인증을 소비하지 않고 $respondNotFound 의 응답(가입 정보 없음, 탈퇴한 계정)을 돌려준다. 같은 인증으로 바로 가입하거나 복구한다
     */
    protected function signInByContact(string $accountClass, string $contact, callable $respondNotFound, ?callable $findRejectedMessage = null)
    {
        if (!ContactVerification::isVerified($accountClass, $contact)) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        if ($accountClass::isContactSuspended($contact)) {
            return $this->failed($accountClass::SUSPENDED_MESSAGE);
        }

        $account = $accountClass::query()->where('contact', $contact)->first();

        if (!$account) {
            return $respondNotFound();
        }

        $signInRejectedMessage = $findRejectedMessage ? $findRejectedMessage($account) : null;
        if ($signInRejectedMessage) {
            return $this->failed($signInRejectedMessage);
        }

        if (!DB::transaction(fn () => ContactVerification::consume($accountClass, $contact))) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        return $this->respondWithToken($account, (int) config('jwt.ttl'), ['result' => self::SIGN_IN_SIGNED_IN]);
    }
}
