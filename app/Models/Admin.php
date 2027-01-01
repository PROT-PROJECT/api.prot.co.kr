<?php

namespace App\Models;

use App\Enums\AdminRole;
use App\Traits\HashesPassword;
use App\Traits\RevokesTokensOnPasswordChange;
use App\Utils\Totp;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Tymon\JWTAuth\Contracts\JWTSubject;

/*
 * 관리자 계정. 회원(User)과 테이블(admins), 가드(admin), 로그인 API(/api/admin/login)를 따로 쓴다.
 * 관리자 API(/api/admin/...)는 admin 미들웨어(AdminMiddleware)가 이 가드의 토큰으로만 통과시킨다
 */
class Admin extends Authenticatable implements JWTSubject
{
    use HasFactory, HashesPassword, SoftDeletes;
    use RevokesTokensOnPasswordChange {
        isTokenIssuedBeforePasswordChange as isIssuedBeforePasswordChange;
    }

    // 관리자 로그인 유지 시간(분). 회원, 트레이너, 대표(config jwt.ttl)보다 짧다
    const TOKEN_TTL_MINUTES = 720;

    const DUPLICATE_EMAIL_MESSAGE = '이미 등록된 이메일입니다.';

    const SELF_ROLE_MESSAGE = '내 계정의 역할은 바꿀 수 없습니다.';

    const SELF_DESTROY_MESSAGE = '내 계정은 삭제할 수 없습니다.';

    const NOT_FOUND_MESSAGE = '관리자를 찾을 수 없습니다.';

    const SETTLEMENT_ASSIGNEE_MESSAGE = '정산 담당자에게는 배정할 수 없습니다.';

    const NOT_ASSIGNED_MESSAGE = '배정된 담당자만 원문을 열람할 수 있습니다.';

    const CLOSED_CASE_MESSAGE = '처리가 끝난 건은 원문을 열람할 수 없습니다.';

    const APPROVAL_NEEDED_MESSAGE = '원문 열람 승인이 필요합니다.';

    const NOT_ASSIGNED_HANDLE_MESSAGE = '배정된 담당자만 처리할 수 있습니다.';

    const TOTP_WRONG_MESSAGE = '인증 코드가 맞지 않습니다.';

    const TOTP_LOCKED_MESSAGE = '인증 코드를 여러 번 잘못 입력했습니다. 15분 후 다시 시도해주세요.';

    const TOTP_MAX_ATTEMPTS = 10;

    const ASSIGNEE_ME = 'me';

    const ASSIGNEE_NONE = 'unassigned';

    protected $guarded = ["id"];

    protected $hidden = [
        'password',
        'totp_secret',
        'totp_last_step',
    ];

    protected $casts = [
        'totp_secret' => 'encrypted',
        'totp_confirmed_at' => 'datetime',
    ];

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [];
    }

    // 관리자 토큰은 비밀번호를 바꾸기 전에 발급했거나 발급한 지 TOKEN_TTL_MINUTES 가 지났으면 막는다 (토큰의 exp 가 더 길어도)
    public function isTokenIssuedBeforePasswordChange(int $issuedAt): bool
    {
        return $issuedAt <= now()->subMinutes(self::TOKEN_TTL_MINUTES)->timestamp || $this->isIssuedBeforePasswordChange($issuedAt);
    }

    public function hasTwoFactor(): bool
    {
        return $this->totp_confirmed_at !== null;
    }

    /*
     * 코드가 맞으면 true. 틀리면 code 칸의 검증 오류, 많이 틀리면 false.
     * 횟수는 IP 와 상관없이 계정으로 센다. 한 번 쓴 시간 칸(과 그 이전)은 다시 받지 않는다
     */
    public function consumeTotpCode(string $code): bool
    {
        $key = 'admin-totp|' . $this->id;
        if (RateLimiter::hit($key, 900) > self::TOTP_MAX_ATTEMPTS) {
            return false;
        }

        $step = Totp::matchedStep($this->totp_secret, $code);
        $isUsed = $step !== null && static::query()
            ->whereKey($this->id)
            ->where('totp_secret', $this->getRawOriginal('totp_secret'))
            ->where(fn (Builder $query) => $query->whereNull('totp_last_step')->orWhere('totp_last_step', '<', $step))
            ->toBase()
            ->update(['totp_last_step' => $step]) === 1;

        if (!$isUsed) {
            throw ValidationException::withMessages(['code' => [self::TOTP_WRONG_MESSAGE]]);
        }

        RateLimiter::clear($key);

        return true;
    }

    public function isSuper(): bool
    {
        return $this->role === AdminRole::SUPER;
    }

    public function hasRole(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function canTakeCase(): bool
    {
        return $this->hasRole(AdminRole::SUPER, AdminRole::GENERAL);
    }

    public static function lockForAccountChange(Admin $actor, array $targetIds): ?Collection
    {
        $lockedAdmins = static::query()->whereIn('id', [$actor->id, ...$targetIds])->orderBy('id')->lockForUpdate()->get();
        $lockedActor = $lockedAdmins->find($actor->id);

        if ($lockedActor === null || !$lockedActor->isSuper()) {
            return null;
        }

        return $lockedAdmins->only($targetIds);
    }

    public static function releaseOpenCases(array $adminIds): void
    {
        Inquiry::query()->whereIn('assigned_admin_id', $adminIds)->pending()->update(['assigned_admin_id' => null]);
        Conversation::query()
            ->whereIn('assigned_admin_id', $adminIds)
            ->whereHas('reports', fn (Builder $reportQuery) => $reportQuery->pending())
            ->update(['assigned_admin_id' => null]);
    }
}
