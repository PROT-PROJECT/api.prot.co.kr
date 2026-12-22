<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            // 받는 계정 (회원 user, 트레이너 trainer). 여러 계정 표를 가리켜 외래 키 제약을 걸지 않는다 (AppServiceProvider 의 morph 값)
            $table->string('account_type');
            $table->unsignedBigInteger('account_id');
            $table->string('type');
            $table->string('title', 100);
            $table->string('message', 500);
            // 알림이 가리키는 행 (Lesson, PtBooking, Notice 등). 같은 알림을 두 번 만들지 않는 확인과 푸시 주소에 쓴다
            $table->string('notifiable_type')->nullable();
            $table->unsignedBigInteger('notifiable_id')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->timestamps();

            $table->index(['account_type', 'account_id', 'created_at']);
            $table->index(['notifiable_type', 'notifiable_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
