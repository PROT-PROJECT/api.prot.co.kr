<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;

class ContactVerification extends BaseModel
{
    use HasFactory, MassPrunable;

    const MAX_ATTEMPTS = 5;

    const CODE_TTL_MINUTES = 3;

    const MAX_SENDS_PER_MINUTE = 10;

    const VERIFIED_TTL_MINUTES = 30;

    const KEEP_DAYS = 1;

    const REQUIRED_MESSAGE = '휴대폰 인증을 완료해 주세요.';

    public function prunable(): Builder
    {
        return static::query()->where('updated_at', '<', now()->subDays(self::KEEP_DAYS));
    }

    public static function consume(string $accountClass, string $contact): bool
    {
        $verification = static::verifiedQuery($accountClass, $contact)->lockForUpdate()->first();

        if (!$verification) {
            return false;
        }

        $verification->delete();

        return true;
    }

    public static function isVerified(string $accountClass, string $contact): bool
    {
        return static::verifiedQuery($accountClass, $contact)->exists();
    }

    public static function reviewCode(string $contact): ?string
    {
        $reviewCode = (string) config('app.review_code');

        if ($reviewCode === '' || !in_array($contact, config('app.review_contacts'), true)) {
            return null;
        }

        return $reviewCode;
    }

    public static function getAccountType(string $accountClass): string
    {
        return (new $accountClass())->getMorphClass();
    }

    private static function verifiedQuery(string $accountClass, string $contact): Builder
    {
        $contact = str_replace('-', '', $contact);

        return static::query()
            ->where('contact', $contact)
            ->where('account_type', self::getAccountType($accountClass))
            ->where('verified_at', '>=', now()->subMinutes(self::VERIFIED_TTL_MINUTES));
    }
}
