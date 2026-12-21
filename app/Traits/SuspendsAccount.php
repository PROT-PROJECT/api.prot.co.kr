<?php

namespace App\Traits;

use App\Enums\AccountStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

trait SuspendsAccount
{
    const SUSPENDED_MESSAGE = '이용이 정지된 계정입니다.';

    public static function isContactSuspended(string $contact): bool
    {
        return static::withTrashed()->where('contact', $contact)->whereNotNull('suspended_at')->exists();
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    public function scopeWhereNotSuspended(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('suspended_at'));
    }

    public function scopeWhereAdminStatus(Builder $query, string $status): void
    {
        match ($status) {
            AccountStatus::ACTIVE => $query->whereNotSuspended(),
            AccountStatus::SUSPENDED => $query->withTrashed()->whereNotNull($query->qualifyColumn('suspended_at')),
            AccountStatus::WITHDRAWN => $query->onlyTrashed(),
        };
    }

    public function changeSuspension(bool $isSuspended): ?string
    {
        if ($this->contact === null) {
            return $isSuspended ? '개인정보를 지운 계정은 정지할 수 없습니다.' : null;
        }

        DB::transaction(fn () => static::withTrashed()->where('contact', $this->contact)->get()->each(
            fn (self $account) => $isSuspended ? $account->suspend() : $account->releaseSuspension()
        ));

        return null;
    }

    private function suspend(): void
    {
        $this->update(['suspended_at' => $this->suspended_at ?? now()->format('Y-m-d H:i:s')]);
        $this->pushTokens()->delete();
    }

    private function releaseSuspension(): void
    {
        $this->update(['suspended_at' => null, ...($this->personal_info_erased_at !== null ? ['contact' => null] : [])]);
    }
}
