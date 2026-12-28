<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lessons', function (Blueprint $table) {
            $table->dateTime('auto_confirmed_at')->nullable();
        });

        Schema::create('admin_access_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_id')->constrained('admins');
            $table->foreignId('approver_admin_id')->nullable()->constrained('admins');
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->string('reason', 200);
            $table->string('scope', 200);
            $table->dateTime('requested_until');
            $table->string('status', 20)->default('PENDING');
            $table->string('decision_reason', 200)->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();
            // 같은 대상에 대기 중인 신청은 하나만. 대기가 아니면 null 이라 유니크에 걸리지 않는다
            $table->string('pending_key', 41)->nullable()->virtualAs("case when status = 'PENDING' then concat(target_type, ':', target_id) end")->unique();
            $table->index(['target_type', 'target_id', 'status']);
            $table->index(['admin_id', 'created_at']);
            $table->index(['status', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_access_requests');
        Schema::table('lessons', function (Blueprint $table) {
            $table->dropColumn('auto_confirmed_at');
        });
    }
};
