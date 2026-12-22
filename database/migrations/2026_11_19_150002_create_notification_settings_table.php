<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 행이 없는 항목은 켜짐으로 본다. 처음 바꿀 때 행을 만든다. 프로모션은 계정의 marketing_agreed_at 으로 정해 행을 두지 않는다
        Schema::create('notification_settings', function (Blueprint $table) {
            $table->id();
            // 설정한 계정 (회원 user, 트레이너 trainer). 여러 계정 표를 가리켜 외래 키 제약을 걸지 않는다
            $table->string('account_type');
            $table->unsignedBigInteger('account_id');
            $table->string('type');
            $table->boolean('is_enabled');
            $table->timestamps();

            $table->unique(['account_type', 'account_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_settings');
    }
};
