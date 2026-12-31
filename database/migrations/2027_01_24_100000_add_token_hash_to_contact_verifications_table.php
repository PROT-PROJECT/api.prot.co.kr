<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 인증 확인값의 SHA-256
    public function up(): void
    {
        Schema::table('contact_verifications', function (Blueprint $table) {
            $table->char('token_hash', 64)->nullable()->after('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('contact_verifications', function (Blueprint $table) {
            $table->dropColumn('token_hash');
        });
    }
};
