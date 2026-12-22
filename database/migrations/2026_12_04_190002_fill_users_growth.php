<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/*
 * 이미 출석 기록이 있는 회원의 누적 XP 와 출석일을 한 번 채운다 (2026_12_04_190001 이 만든 users.xp, attendance_count 는 0 으로 시작한다).
 * 이 뒤로는 체크인과 관리자 출석 수정, 삭제가 User::refreshGrowth 로 다시 센다. 계산 규칙이 MemberGrowth 에 있어 모델로 센다
 */
return new class extends Migration {
    public function up(): void
    {
        // 탈퇴(soft delete)한 회원도 채운다. 7일 안에 복구하면 그 값으로 칭호를 얻은 회원 수에 다시 들어간다
        User::withTrashed()
            ->whereHas('centerUsers', fn ($centerUserQuery) => $centerUserQuery->withTrashed()->has('checkIns'))
            ->lazyById()
            ->each(fn (User $user) => $user->refreshGrowth());
    }

    public function down(): void
    {
    }
};
