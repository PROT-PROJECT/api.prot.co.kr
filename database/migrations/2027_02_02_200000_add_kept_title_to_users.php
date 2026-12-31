<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->string('kept_title', 20)->nullable());

        // 칭호를 누적 출석일 기준으로 바꾸기 전에 경험치로 얻은 칭호는 회수하지 않는다. 낮은 것부터 덮어 가장 높은 칭호가 남는다
        foreach (['STARTER' => 10, 'HELLINI' => 30, 'NOVICE' => 70, 'INTERMEDIATE' => 200, 'ADVANCED' => 500, 'MASTER' => 1000, 'HELLCHANG' => 2000] as $title => $xp) {
            DB::table('users')->where('xp', '>=', $xp)->update(['kept_title' => $title]);
        }
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('kept_title'));
    }
};
