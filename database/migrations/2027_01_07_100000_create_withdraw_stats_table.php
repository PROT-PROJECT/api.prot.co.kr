<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 파기한 탈퇴 계정의 익명 통계. 계정, 지점, 직접 쓴 글은 남기지 않는다
    public function up(): void
    {
        Schema::create('withdraw_stats', function (Blueprint $table) {
            $table->id();
            $table->string('month', 7);
            $table->string('account_type', 20);
            $table->string('reason', 50)->default('');
            $table->unsignedInteger('count')->default(0);
            $table->unique(['month', 'account_type', 'reason']);
        });

        $this->moveErasedReasons();
    }

    // 이 마이그레이션 전에 이미 개인정보를 지운 계정의 탈퇴 사유도 통계로 옮기고 비운다
    public function moveErasedReasons(): void
    {
        DB::transaction(function () {
            foreach (['users' => 'user', 'trainers' => 'trainer'] as $accounts => $accountType) {
                $erased = fn () => DB::table($accounts)->whereNotNull('personal_info_erased_at')->whereNotNull('withdraw_reason');

                $groups = $erased()->get(['deleted_at', 'withdraw_reason'])
                    ->countBy(fn ($account) => substr($account->deleted_at, 0, 7) . '|' . $account->withdraw_reason);

                foreach ($groups as $group => $count) {
                    [$month, $reason] = explode('|', $group, 2);
                    $key = ['month' => $month, 'account_type' => $accountType, 'reason' => $reason];
                    DB::table('withdraw_stats')->insertOrIgnore($key);
                    DB::table('withdraw_stats')->where($key)->increment('count', $count);
                }

                $erased()->update(['withdraw_reason' => null]);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withdraw_stats');
    }
};
