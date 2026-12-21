<?php

use App\Enums\AdminRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('admins', function (Blueprint $table) {
            $table->string('role', 20)->default(AdminRole::GENERAL)->after('name');
            $table->softDeletes();
        });

        DB::table('admins')->update(['role' => AdminRole::SUPER]);

        Schema::table('inquiries', function (Blueprint $table) {
            $table->foreignId('assigned_admin_id')->nullable()->after('center_user_id')->constrained('admins');
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignId('assigned_admin_id')->nullable()->after('trainer_id')->constrained('admins');
        });

        Schema::create('admin_access_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('admin_id')->constrained('admins');
            $table->string('target_type', 20);
            $table->unsignedBigInteger('target_id');
            $table->string('reason', 200);
            $table->timestamps();

            $table->index(['target_type', 'target_id']);
            $table->index(['admin_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_access_logs');

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_admin_id');
        });

        Schema::table('inquiries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_admin_id');
        });

        Schema::table('admins', function (Blueprint $table) {
            $table->dropSoftDeletes();
            $table->dropColumn('role');
        });
    }
};
