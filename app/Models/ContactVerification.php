<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;

class ContactVerification extends BaseModel
{
    use HasFactory, MassPrunable;

    // 인증번호 입력 최대 실패 횟수: 초과 시 재발송 필요
    const MAX_ATTEMPTS = 5;

    // 인증번호 유효시간(분). 회원가입 안내 "인증은 3분간 유효해요" (정해야할것 01-C)
    const CODE_TTL_MINUTES = 3;

    // 같은 IP 가 1분 안에 발송을 요청할 수 있는 최대 횟수 (발송 폭탄 방지)
    const MAX_SENDS_PER_MINUTE = 10;

    // 문자가 실제로 나가는 번호가 하루 동안 같은 번호, 같은 IP 로 발송할 수 있는 최대 횟수 (문자 요금과 인증번호 대입 방지)
    // 통신사나 헬스장 와이파이는 여러 사람이 한 IP 를 쓰므로 IP 한도는 넉넉히 둔다
    const MAX_SENDS_PER_DAY_BY_CONTACT = 10;
    const MAX_SENDS_PER_DAY_BY_IP = 200;

    // 인증 완료 후 소비까지의 유효시간(분): 인증만 해 두고 한참 뒤에 쓰는 것을 막는다
    const VERIFIED_TTL_MINUTES = 30;

    // 쓰지 않은 인증 기록을 보관하는 날 수. 쓴 기록은 바로 지우고(consume), 인증번호만 받고 가입이나 로그인을 마치지 않은 번호와 IP 가 계속 남지 않게 한다 (앱 개인정보처리방침의 보유 기간)
    const KEEP_DAYS = 1;

    // 인증 확인값을 담는 요청 헤더
    const TOKEN_HEADER = 'X-Verification-Token';

    // 인증을 마치지 않았거나 소비할 인증이 없을 때 후속 단계가 돌려주는 문구
    const REQUIRED_MESSAGE = '휴대폰 인증을 완료해 주세요.';

    // model:prune 이 매일 지운다 (Kernel 스케줄)
    public function prunable(): Builder
    {
        return static::query()->where('updated_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    /*
     * 후속 단계(가입, 로그인, 계정 복구, 비밀번호 찾기)에서 인증 여부를 확인하고 소비한다 (인증 1건 재사용 방지).
     * $accountClass 는 인증을 쓸 계정 표(User, Trainer, Owner)다. 같은 번호로 회원, 트레이너, 대표 계정을 따로 가질 수 있어
     * 회원앱에서 받은 인증은 트레이너앱 로그인이나 대표 웹 비밀번호 찾기에 쓰지 못하고 반대도 같다.
     * 부르는 쪽은 계정을 만들거나 바꾸는 일과 같은 트랜잭션 안에서 부른다. 같은 번호의 두 요청이 행 잠금에서 줄을 서고,
     * 뒤 요청은 지워진 인증 행을 찾지 못해 false 를 받는다
     */
    public static function consume(string $accountClass, string $contact): bool
    {
        $verification = static::verifiedQuery($accountClass, $contact)->lockForUpdate()->first();

        if (!$verification) {
            return false;
        }

        $verification->delete();

        return true;
    }

    // 인증을 마쳤는지만 보고 지우지 않는다. 로그인 결과(가입 정보 없음, 탈퇴한 계정)를 알려주기 전에 쓴다
    public static function isVerified(string $accountClass, string $contact): bool
    {
        return static::verifiedQuery($accountClass, $contact)->exists();
    }

    // 스토어 심사용 번호면 그 번호에 쓰는 고정 인증번호, 아니면 null (config app.review_contacts, app.review_code)
    // 심사자는 문자를 받을 수 없어 운영에서도 이 번호는 문자를 보내지 않고 이 인증번호로 인증한다
    public static function reviewCode(string $contact): ?string
    {
        $reviewCode = (string) config('app.review_code');

        if ($reviewCode === '' || !in_array($contact, config('app.review_contacts'), true)) {
            return null;
        }

        return $reviewCode;
    }

    // 인증을 쓸 계정 표의 morph 값 (account_type 칸. 회원앱 user, 트레이너앱 trainer, 대표 웹 owner)
    public static function getAccountType(string $accountClass): string
    {
        return (new $accountClass())->getMorphClass();
    }

    private static function verifiedQuery(string $accountClass, string $contact): Builder
    {
        // 저장은 하이픈 제거 값이므로 호출부가 어느 형태를 넘겨도 같게 정규화한다
        $contact = str_replace('-', '', $contact);

        return static::query()
            ->where('contact', $contact)
            ->where('account_type', self::getAccountType($accountClass))
            ->where('verified_at', '>=', now()->subMinutes(self::VERIFIED_TTL_MINUTES))
            ->where(fn (Builder $query) => $query
                ->whereNull('token_hash')
                ->orWhere('token_hash', hash('sha256', (string) request()->header(self::TOKEN_HEADER))));
    }
}
