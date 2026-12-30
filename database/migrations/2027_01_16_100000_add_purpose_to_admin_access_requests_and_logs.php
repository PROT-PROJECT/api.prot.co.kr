<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 열람 사유 분류(AdminAccessPurpose). 예전 신청과 기록은 null
    public function up(): void
    {
        Schema::table('admin_access_requests', fn (Blueprint $table) => $table->string('purpose', 30)->nullable());
        Schema::table('admin_access_logs', fn (Blueprint $table) => $table->string('purpose', 30)->nullable());
    }

    public function down(): void
    {
        Schema::table('admin_access_requests', fn (Blueprint $table) => $table->dropColumn('purpose'));
        Schema::table('admin_access_logs', fn (Blueprint $table) => $table->dropColumn('purpose'));
    }
};
