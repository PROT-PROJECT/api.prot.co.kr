<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 대표가 명부의 연락처를 마지막으로 바꾼 때. 앱 계정과 이을 때 이름까지 확인하는 데 쓴다 (Spring)
        Schema::table('center_users', function (Blueprint $table) {
            $table->dateTime('contact_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('center_users', function (Blueprint $table) {
            $table->dropColumn('contact_changed_at');
        });
    }
};
