<?php

namespace App\Traits;

use App\Enums\AccountStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/*
 * 관리자가 이용을 정지할 수 있는 계정 (회원 User, 트레이너 Trainer. 사용자 지시 12-14, 정해야할것 관리자-6).
 * 정지하면 쓰던 토큰이 끊기고(UserMiddleware, TrainerMiddleware) 로그인, 계정 복구, 같은 번호의 재가입이 막힌다 (AuthenticatesByContact).
 * 탈퇴한 계정도 정지할 수 있고, 정지된 계정이 탈퇴해도 정지는 이어진다. 개인정보를 지울 때 재가입을 막을 휴대폰 번호만 남긴다 (ErasesPersonalInfo).
 * 대표 계정은 정지하면 센터 운영이 멈춰 두지 않는다
 */
trait SuspendsAccount
{
    const SUSPENDED_MESSAGE = '이용이 정지된 계정입니다.';

    // 이 휴대폰의 계정이 정지되었는지. 탈퇴한 계정도 본다 (탈퇴하고 다시 가입해 정지를 피하지 못하게 한다)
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

    // 관리자 계정 목록의 상태 탭 (AccountStatus)
    public function scopeWhereAdminStatus(Builder $query, string $status): void
    {
        match ($status) {
            AccountStatus::ACTIVE => $query->whereNotSuspended(),
            AccountStatus::SUSPENDED => $query->withTrashed()->whereNotNull($query->qualifyColumn('suspended_at')),
            AccountStatus::WITHDRAWN => $query->onlyTrashed(),
        };
    }

    /*
     * 이용을 정지하거나 정지를 해제한다. 바꿀 수 없으면 그 문구를 돌려준다.
     * 번호 없는 계정(카카오, Apple 가입)은 그 계정만 바꾼다. 번호가 있으면 정지는 휴대폰 번호로 막으므로(isContactSuspended) 같은 번호의 계정을 모두 바꾼다. 탈퇴하고 다시 가입한 사람의 예전 계정을 정지했는데 새 계정이 활동 중으로 남지 않게 한다
     */
    public function changeSuspension(bool $isSuspended): ?string
    {
        // 번호 없이 개인정보를 지운 계정은 정지할 수 없다. 정지한 채 지워진 소셜 가입 회원은 번호가 없어도 정지를 해제할 수 있다
        if ($this->contact === null && $this->personal_info_erased_at !== null && ($isSuspended || $this->suspended_at === null)) {
            return $isSuspended ? '개인정보를 지운 계정은 정지할 수 없습니다.' : null;
        }

        // where('contact', null) 은 번호 없는 계정 전체가 되므로 쓰지 않는다
        $accounts = $this->contact === null ? collect([$this]) : static::withTrashed()->where('contact', $this->contact)->get();

        DB::transaction(fn () => $accounts->each(
            fn (self $account) => $isSuspended ? $account->suspend() : $account->releaseSuspension()
        ));

        return null;
    }

    // 정지한 기기로 푸시가 가지 않게 기기 토큰도 지운다 (해제한 뒤 다시 로그인하면 앱이 다시 등록한다). 이미 정지한 계정은 처음 정지한 시각을 남긴다
    private function suspend(): void
    {
        $this->update(['suspended_at' => $this->suspended_at ?? now()->format('Y-m-d H:i:s')]);
        $this->pushTokens()->delete();
    }

    // 개인정보를 다 지운 계정은 재가입을 막으려고 남겨 둔 휴대폰 번호와 카카오, Apple 연결도 지운다. 아직 다 지우지 않은 계정은 accounts:erase-withdrawn 이 다음에 지운다
    private function releaseSuspension(): void
    {
        // 읽어 둔 뒤에 삭제 작업이 지움 표시를 했을 수 있어 행을 잠그고 다시 읽는다
        $erased = static::withTrashed()->whereKey($this->id)->lockForUpdate()->value('personal_info_erased_at') !== null;
        $this->update(['suspended_at' => null, ...($erased ? ['contact' => null] : [])]);
        if ($erased) {
            $this->deleteSocialAccounts();
        }
    }

    private function deleteSocialAccounts(): void
    {
        // user_social_accounts.user_id, trainer_social_accounts.trainer_id
        $key = $this->getForeignKey();
        DB::table(str_replace('_id', '_social_accounts', $key))->where($key, $this->id)->delete();
    }
}
