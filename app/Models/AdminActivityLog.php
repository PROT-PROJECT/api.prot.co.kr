<?php

namespace App\Models;

use Throwable;

// 관리자 로그인과 계정·권한 변경 기록
class AdminActivityLog extends BaseModel
{
    const SIGN_IN = 'SIGN_IN';
    const ADMIN_CREATED = 'ADMIN_CREATED';
    const ADMIN_DELETED = 'ADMIN_DELETED';
    const ROLE_CHANGED = 'ROLE_CHANGED';
    const PASSWORD_CHANGED = 'PASSWORD_CHANGED';

    const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = [
    ];

    public static function record(string $action, int $adminId, ?int $targetAdminId = null, ?string $oldRole = null, ?string $newRole = null): void
    {
        static::query()->create([
            'admin_id' => $adminId,
            'action' => $action,
            'target_admin_id' => $targetAdminId,
            'old_role' => $oldRole,
            'new_role' => $newRole,
            'ip' => request()->ip(),
        ]);
    }

    // 로그인은 기록을 남기지 못해도 막지 않는다
    public static function recordSignIn(int $adminId): void
    {
        try {
            self::record(self::SIGN_IN, $adminId);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
