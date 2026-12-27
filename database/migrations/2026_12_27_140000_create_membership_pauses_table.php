<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_pauses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('center_id')->index();
            $table->unsignedBigInteger('center_user_id')->index();
            $table->string('status', 20);
            $table->date('started_on');
            $table->date('ended_on');
            // 승인 때 늘린 이용권과 늘리기 전후 만료일
            $table->json('items')->nullable();
            $table->string('reject_reason', 200)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('membership_pauses');
    }
};
