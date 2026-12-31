<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /*
     * 트레이너 초대(헬스장 코드로 소속 요청)는 7일 동안만 받는다. 코드 글자(centers.code)는 대표 로그인에도 써서 바꾸지 않고 만료 시각만 둔다.
     * 비어 있으면 센터를 만든 날부터 7일로 본다. 이미 있는 센터는 코드가 바로 막히지 않게 이 마이그레이션부터 7일을 준다
     */
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dateTime('trainer_invite_expires_at')->nullable();
        });

        DB::table('centers')->update(['trainer_invite_expires_at' => now()->addDays(7)]);
    }

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropColumn('trainer_invite_expires_at');
        });
    }
};
