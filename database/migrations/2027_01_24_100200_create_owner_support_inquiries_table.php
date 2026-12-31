<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 대표가 본사(관리자 웹)에 보내는 고객센터 문의. 회원 문의(inquiries)와 따로 둔다
    public function up(): void
    {
        Schema::create('owner_support_inquiries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('center_id');
            $table->string('type', 30);
            $table->string('title', 100);
            $table->text('content');
            $table->text('answer')->nullable();
            $table->dateTime('answered_at')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->timestamps();
            $table->index(['center_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_support_inquiries');
    }
};
