<?php

namespace App\Models;

use App\Enums\AdminRole;
use App\Traits\HashesPassword;
use App\Traits\RevokesTokensOnPasswordChange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Tymon\JWTAuth\Contracts\JWTSubject;

/*
 * 관리자 계정. 회원(User)과 테이블(admins), 가드(admin), 로그인 API(/api/admin/login)를 따로 쓴다.
 * 관리자 API(/api/admin/...)는 admin 미들웨어(AdminMiddleware)가 이 가드의 토큰으로만 통과시킨다
 */
class Admin extends Authenticatable implements JWTSubject
{
    use HasFactory, HashesPassword, RevokesTokensOnPasswordChange, SoftDeletes;

    const DUPLICATE_EMAIL_MESSAGE = '이미 등록된 이메일입니다.';

    const SELF_ROLE_MESSAGE = '내 계정의 역할은 바꿀 수 없습니다.';

    const SELF_DESTROY_MESSAGE = '내 계정은 삭제할 수 없습니다.';

    const NOT_FOUND_MESSAGE = '관리자를 찾을 수 없습니다.';

    const SETTLEMENT_ASSIGNEE_MESSAGE = '정산 담당자에게는 배정할 수 없습니다.';

    const NOT_ASSIGNED_MESSAGE = '배정된 담당자만 원문을 열람할 수 있습니다.';

    const CLOSED_CASE_MESSAGE = '처리가 끝난 건은 원문을 열람할 수 없습니다.';

    const APPROVAL_NEEDED_MESSAGE = '원문 열람 승인이 필요합니다.';

    const NOT_ASSIGNED_HANDLE_MESSAGE = '배정된 담당자만 처리할 수 있습니다.';

    const ASSIGNEE_ME = 'me';

    const ASSIGNEE_NONE = 'unassigned';

    protected $guarded = ["id"];

    protected $hidden = [
        'password',
    ];

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [];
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
