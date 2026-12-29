<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 같은 사업자 안의 지점 대표 이관 (Spring 전용 기능). 요청 시각(created_at)과 상대의 처리 시각(responded_at)을 남긴다
    public function up(): void
    {
        Schema::create('center_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained();
            $table->foreignId('from_owner_id')->constrained('owners');
            $table->foreignId('to_owner_id')->constrained('owners');
            $table->string('status', 20)->default('REQUESTED');
            $table->dateTime('responded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_transfers');
    }
};
