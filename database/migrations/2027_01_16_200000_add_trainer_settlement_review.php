<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 트레이너가 마감 전에 확인한 정산표. amount 는 확인할 때의 세전 합계라 수업이나 지급률이 바뀌면 다시 미확인이 된다
        Schema::create('settlement_confirmations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('center_id');
            $table->unsignedBigInteger('trainer_id');
            $table->char('month', 7);
            $table->unsignedBigInteger('amount');
            $table->dateTime('confirmed_at');
            $table->unique(['center_id', 'trainer_id', 'month']);
        });

        // 트레이너 이의제기도 보류로 남긴다. trainer_id 가 있으면 트레이너 이의, 없으면 대표 보류
        Schema::table('settlement_holds', function (Blueprint $table) {
            $table->unsignedBigInteger('trainer_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // 트레이너 이의(owner_id 없음)가 남아 있으면 되돌릴 때 누가 냈는지 사라지므로, 아무것도 지우기 전에 멈춘다
        if (DB::table('settlement_holds')->whereNull('owner_id')->exists()) {
            throw new RuntimeException('트레이너 이의가 있는 동안에는 되돌릴 수 없습니다.');
        }
        Schema::dropIfExists('settlement_confirmations');
        Schema::table('settlement_holds', function (Blueprint $table) {
            $table->dropColumn('trainer_id');
            $table->unsignedBigInteger('owner_id')->nullable(false)->change();
        });
    }
};
