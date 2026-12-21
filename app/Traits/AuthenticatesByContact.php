<?php

namespace App\Traits;

use App\Models\ContactVerification;
use Illuminate\Support\Facades\DB;

trait AuthenticatesByContact
{
    use RespondsWithToken;

    const SIGN_IN_SIGNED_IN = 'signed_in';
    const SIGN_IN_NOT_REGISTERED = 'not_registered';
    const SIGN_IN_WITHDRAWN = 'withdrawn';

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
