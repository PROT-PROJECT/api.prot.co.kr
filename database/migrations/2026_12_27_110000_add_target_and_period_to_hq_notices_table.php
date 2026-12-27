<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('hq_notices', function (Blueprint $table) {
            $table->json('center_ids')->nullable()->comment('비우면 모든 지점');
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->timestamp('notified_at')->nullable();
        });

        // 이미 올린 공지는 알림이 나갔다
        DB::table('hq_notices')->update(['notified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('hq_notices', function (Blueprint $table) {
            $table->dropColumn(['center_ids', 'starts_on', 'ends_on', 'notified_at']);
        });
    }
};
