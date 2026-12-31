<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\SmsException;
use App\Http\Requests\ContactVerificationRequest;
use App\Models\ContactVerification;
use App\Models\User;
use App\Services\Sms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * 회원앱의 휴대폰 인증 (회원 가입, 로그인, 계정 복구).
 * 인증은 계정 표(ACCOUNT_CLASS)마다 따로 둔다. 트레이너앱은 /api/trainer/contact-verifications (Trainer\ContactVerificationController),
 * 대표 웹은 /api/owner/contact-verifications (Owner\ContactVerificationController) 를 쓴다
 */
class ContactVerificationController extends ApiController
{
    // 인증을 쓸 계정 표. 같은 번호의 회원, 트레이너, 대표 계정이 서로의 인증번호와 인증을 쓰지 않게 나눈다
    protected const ACCOUNT_CLASS = User::class;

    // 인증번호 문자 (인증번호, 유효 시간 분)
    const CODE_MESSAGE = '[PROT] 인증번호는 %s입니다. %d분 안에 입력해주세요.';

    /** 연락처 인증번호 발송
     */
    public function store(ContactVerificationRequest $request, Sms $sms)
    {
        $contact = str_replace('-', '', $request->contact);

        // 실제 문자를 보내는 번호인지 (운영의 모든 번호, 로컬과 개발서버의 시험 번호)
        $reaches = Sms::reaches($contact);

        // 한도 확인과 세기를 한 번에 한다
        // 한도가 IP 와 번호 둘이라 둘 다 잠근다. 항상 IP 다음에 번호 순서로 잡는다
        $rejectedMessage = Cache::lock('contact-verification-send-ip:' . $request->ip(), 10)->block(5, fn () => Cache::lock('contact-verification-send:' . $contact, 10)
            ->block(5, fn () => $this->reserveSend($request->ip(), $contact, $reaches)));

        if ($rejectedMessage !== null) {
            return $this->failed($rejectedMessage);
        }

        // 로컬과 개발서버는 시험 번호(SMS_TEST_CONTACTS)가 아니면 고정 코드(123456)를 쓰고 실제 발송하지 않는다. 개발서버는 테스트 휴대폰에서 바로 인증하려고 고정한다 (사용자 결정 12-01)
        //   개발서버 주소를 아는 사람은 아무 번호로나 가입, 로그인할 수 있다. 개발서버에는 테스트 데이터만 둔다
        // 스토어 심사용 번호는 어느 환경이든 .env 에 정한 인증번호를 쓰고 문자를 보내지 않는다 (사용자 결정 12-02)
        $reviewCode = ContactVerification::reviewCode($contact);
        $code = $reviewCode ?? ($reaches ? (string) random_int(100000, 999999) : '123456');

        // 문자를 보내지 못하면 저장을 되돌려 먼저 받은 인증번호를 그대로 쓸 수 있게 한다
        try {
            DB::transaction(function () use ($request, $sms, $contact, $code, $reviewCode, $reaches) {
                ContactVerification::updateOrCreate(
                    ['contact' => $contact, 'account_type' => ContactVerification::getAccountType(static::ACCOUNT_CLASS)],
                    [
                        'code' => $code,
                        'ip' => $request->ip(),
                        'attempts' => 0,
                        'expires_at' => now()->addMinutes(ContactVerification::CODE_TTL_MINUTES),
                        'verified_at' => null,
                        'token_hash' => null,
                    ]
                );

                // 심사용 번호($reviewCode 가 있는 번호)에는 보내지 않는다
                if ($reaches && $reviewCode === null) {
                    $sms->send([$contact], sprintf(self::CODE_MESSAGE, $code, ContactVerification::CODE_TTL_MINUTES));
                }
            });
        } catch (SmsException $exception) {
            return $this->failed($exception->getMessage());
        }

        return $this->success();
    }

    // 발송 한도를 확인하고 센다. 한도를 넘었으면 안내 문구를 돌려준다
    private function reserveSend(string $ip, string $contact, bool $reaches): ?string
    {
        /*
         * 행 수가 아니라 RateLimiter 로 발송 횟수를 센다.
         * updateOrCreate 라 같은 연락처 재발송은 행이 늘지 않아 행 수 기준으로는 반복 발송을 막을 수 없다
         */
        $limiterKey = 'contact-verification:' . $ip;

        if (RateLimiter::tooManyAttempts($limiterKey, ContactVerification::MAX_SENDS_PER_MINUTE)) {
            return '잠시 후 다시 시도해주세요.';
        }

        // 하루 한도는 문자가 실제로 나가는 번호에만 본다. 번호 한도는 세 앱을 합쳐 센다
        $dailyLimits = $reaches ? [
            'contact-verification-day:contact:' . $contact => ContactVerification::MAX_SENDS_PER_DAY_BY_CONTACT,
            'contact-verification-day:ip:' . $ip => ContactVerification::MAX_SENDS_PER_DAY_BY_IP,
        ] : [];

        foreach ($dailyLimits as $dailyKey => $maxSends) {
            if (RateLimiter::tooManyAttempts($dailyKey, $maxSends)) {
                return '하루에 받을 수 있는 인증번호 횟수를 초과했습니다. 내일 다시 시도해주세요.';
            }
        }

        RateLimiter::hit($limiterKey, 60);

        foreach (array_keys($dailyLimits) as $dailyKey) {
            RateLimiter::hit($dailyKey, 60 * 60 * 24);
        }

        return null;
    }

    /** 연락처 인증번호 확인
     */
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

        // 캐스트를 쓰지 않으므로 expires_at 은 문자열, Carbon 변환 후 비교
        if ($verification->expires_at && Carbon::parse($verification->expires_at)->isPast()) {
            return $this->failed('인증번호가 만료되었습니다. 다시 발송해주세요.');
        }

        // 시도 횟수 확인과 세기를 한 번에 한다
        $claimed = ContactVerification::query()
            ->whereKey($verification->getKey())
            ->where('attempts', '<', ContactVerification::MAX_ATTEMPTS)
            ->increment('attempts');

        if (!$claimed) {
            return $this->failed('입력 횟수를 초과했습니다. 인증번호를 다시 발송해주세요.');
        }

        if ($verification->code !== (string) $request->code) {
            return $this->failed('유효하지 않은 인증번호입니다.');
        }

        // 맞은 인증번호는 시도 횟수에 넣지 않는다
        // 후속 단계에서 쓸 확인값
        $token = Str::random(40);

        ContactVerification::query()
            ->whereKey($verification->getKey())
            ->update(['verified_at' => now(), 'attempts' => $verification->attempts, 'token_hash' => hash('sha256', $token)]);

        return $this->success(['verification_token' => $token]);
    }
}
