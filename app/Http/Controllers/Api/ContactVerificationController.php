<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\SmsException;
use App\Http\Requests\ContactVerificationRequest;
use App\Models\ContactVerification;
use App\Models\User;
use App\Services\Sms;
use App\Utils\Environment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class ContactVerificationController extends ApiController
{
    protected const ACCOUNT_CLASS = User::class;

    const CODE_MESSAGE = '[PROT] 인증번호는 %s입니다. %d분 안에 입력해주세요.';

    public function store(ContactVerificationRequest $request, Sms $sms)
    {
        $contact = str_replace('-', '', $request->contact);

        $limiterKey = 'contact-verification:' . $request->ip();

        if (RateLimiter::tooManyAttempts($limiterKey, ContactVerification::MAX_SENDS_PER_MINUTE)) {
            return $this->failed('잠시 후 다시 시도해주세요.');
        }

        RateLimiter::hit($limiterKey, 60);

        $reviewCode = ContactVerification::reviewCode($contact);
        $code = $reviewCode ?? (Environment::isProd() ? (string) random_int(100000, 999999) : '123456');

        try {
            DB::transaction(function () use ($request, $sms, $contact, $code, $reviewCode) {
                ContactVerification::updateOrCreate(
                    ['contact' => $contact, 'account_type' => ContactVerification::getAccountType(static::ACCOUNT_CLASS)],
                    [
                        'code' => $code,
                        'ip' => $request->ip(),
                        'attempts' => 0,
                        'expires_at' => now()->addMinutes(ContactVerification::CODE_TTL_MINUTES),
                        'verified_at' => null,
                    ]
                );

                if (Environment::isProd() && $reviewCode === null) {
                    $sms->send([$contact], sprintf(self::CODE_MESSAGE, $code, ContactVerification::CODE_TTL_MINUTES));
                }
            });
        } catch (SmsException $exception) {
            return $this->failed($exception->getMessage());
        }

        return $this->success();
    }

    public function verify(ContactVerificationRequest $request)
    {
        $contact = str_replace('-', '', $request->contact);

        $verification = ContactVerification::query()
            ->where('contact', $contact)
            ->where('account_type', ContactVerification::getAccountType(static::ACCOUNT_CLASS))
            ->first();

        if (!$verification) {
            return $this->failed('유효하지 않은 인증번호입니다.');
        }

        if ($verification->expires_at && Carbon::parse($verification->expires_at)->isPast()) {
            return $this->failed('인증번호가 만료되었습니다. 다시 발송해주세요.');
        }

        if ($verification->attempts >= ContactVerification::MAX_ATTEMPTS) {
            return $this->failed('입력 횟수를 초과했습니다. 인증번호를 다시 발송해주세요.');
        }

        if ($verification->code !== (string) $request->code) {
            $verification->increment('attempts');
            return $this->failed('유효하지 않은 인증번호입니다.');
        }

        $verification->update(['verified_at' => now()]);

        return $this->success();
    }
}
