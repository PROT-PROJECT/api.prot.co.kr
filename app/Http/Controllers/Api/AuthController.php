<?php

namespace App\Http\Controllers\Api;

use App\Enums\ConsentDocument;
use App\Http\Requests\AuthRequest;
use App\Models\ContactVerification;
use App\Models\User;
use App\Traits\AuthenticatesByContact;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\DB;

class AuthController extends ApiController
{
    use AuthenticatesByContact;

    public function signUp(AuthRequest $request)
    {
        $data = $request->safe();
        $contact = StringUtils::extractNumber($data['contact']);
        $isMarketingAgreed = $request->boolean('agrees.marketing');

        return $this->signUpByContact(User::class, $contact, function () use ($data, $contact, $isMarketingAgreed) {
            $user = User::query()->create([
                'name' => $data['name'],
                'contact' => $contact,
                'terms_agreed_at' => now()->toDateTimeString(),
                'marketing_agreed_at' => $isMarketingAgreed ? now()->toDateTimeString() : null,
            ]);

            $user->recordConsent(ConsentDocument::USER_TERMS);
            if ($isMarketingAgreed) {
                $user->recordConsent(ConsentDocument::MARKETING);
            }

            return $user;
        }, fn () => User::isContactSuspended($contact) ? User::SUSPENDED_MESSAGE : null);
    }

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
                'withdrawn_user' => [
                    'name' => $withdrawnUser->name,
                    'nickname' => $withdrawnUser->nickname,
                    'created_at' => $withdrawnUser->created_at->toDateTimeString(),
                    'center_name' => $withdrawnUser->center?->name,
                ],
            ]);
        });
    }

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

            $user->withdraw_reason = null;
            $user->restore();

            return true;
        });

        if (!$isRestored) {
            return $this->failed(ContactVerification::REQUIRED_MESSAGE);
        }

        return $this->respondWithToken($user, (int) config('jwt.ttl'));
    }

    public function renewToken()
    {
        return $this->respondWithRenewedToken();
    }

    public function logout()
    {
        auth()->logout();

        return $this->success();
    }

    private function findRestorableUser(string $contact): ?User
    {
        return User::query()
            ->recentlyWithdrawn()
            ->where('contact', $contact)
            ->latest('deleted_at')
            ->first();
    }
}
