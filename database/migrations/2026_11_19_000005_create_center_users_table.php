<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            // 이어진 회원 앱 계정. 비어 있으면 대표 웹 연동필요
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 50);
            $table->string('contact', 20);
            $table->string('email')->nullable();
            $table->date('joined_on');
            // 앱 계정과 이어진 시각 (대시보드 앱 이용중 회원의 지난달 값)
            $table->dateTime('linked_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['center_id', 'user_id']);
            $table->index(['center_id', 'contact']);
            $table->index(['center_id', 'linked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_users');
    }
};
