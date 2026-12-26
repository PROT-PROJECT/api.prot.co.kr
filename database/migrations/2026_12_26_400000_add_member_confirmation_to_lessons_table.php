<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // confirmed_at 은 트레이너의 진행 확인이라 회원 확인은 따로 둔다. 이미 끝난 수업은 비어 있어 차감된 것으로 본다
        Schema::table('lessons', function (Blueprint $table) {
            $table->string('member_confirm_status')->nullable();
            $table->dateTime('member_confirm_requested_at')->nullable();
            $table->dateTime('member_confirm_due_at')->nullable();
            $table->dateTime('member_confirm_resolved_at')->nullable();
            $table->boolean('is_no_show')->default(false);
            $table->dateTime('restored_at')->nullable();
            $table->string('restore_reason', 200)->nullable();
            $table->index(['member_confirm_status', 'member_confirm_due_at']);
        });

        Schema::table('centers', function (Blueprint $table) {
            $table->unsignedInteger('lesson_confirm_hours')->default(48);
        });
    }

    public function down(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropIndex(['member_confirm_status', 'member_confirm_due_at']);
            $table->dropColumn(['member_confirm_status', 'member_confirm_requested_at', 'member_confirm_due_at', 'member_confirm_resolved_at', 'is_no_show', 'restored_at', 'restore_reason']);
        });
        Schema::table('centers', function (Blueprint $table) {
            $table->dropColumn('lesson_confirm_hours');
        });
    }
};
