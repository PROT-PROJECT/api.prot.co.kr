<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // PT 건강정보. 회원이 이용권마다 동의해야 생기고 지정 트레이너만 본다. 내용은 암호화해서 넣는다
        Schema::create('pt_health_records', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pt_ticket_id')->unique();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('trainer_id');
            $table->text('pain_parts')->nullable();
            $table->text('avoid_moves')->nullable();
            $table->text('intensity_notes')->nullable();
            $table->dateTime('consented_at');
            $table->timestamps();
        });

        Schema::create('pt_health_access_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('pt_ticket_id')->index();
            $table->string('account_type');
            $table->unsignedBigInteger('account_id');
            $table->string('action');
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_health_access_logs');
        Schema::dropIfExists('pt_health_records');
    }
};
