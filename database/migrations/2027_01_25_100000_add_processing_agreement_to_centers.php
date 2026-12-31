<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 새 지점만 합의 전까지 회원 등록을 막는다. 이미 있는 지점은 false 라 그대로다
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->boolean('processing_agreement_required')->default(false);
            $table->timestamp('processing_agreed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropColumn(['processing_agreement_required', 'processing_agreed_at']);
        });
    }
};
