<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // 닉네임은 회원마다 다르다. 이미 겹친 닉네임은 계정 하나(탈퇴하지 않은 가장 먼저 가입한 계정)만 그대로 두고 나머지는 뒤에 숫자를 붙인 뒤 유일 색인을 건다
    public function up(): void
    {
        DB::table('users')->where('nickname', '')->update(['nickname' => null]);

        $duplicated = DB::table('users')->whereNotNull('nickname')->groupByRaw('lower(nickname)')->havingRaw('count(*) > 1')->selectRaw('lower(nickname) as lowered')->pluck('lowered');

        foreach ($duplicated as $lowered) {
            $users = DB::table('users')->whereRaw('lower(nickname) = ?', [$lowered])->orderByRaw('deleted_at is not null')->orderBy('id')->get(['id', 'nickname']);

            foreach ($users->skip(1) as $user) {
                $number = 1;

                do {
                    $number++;
                    $candidate = mb_substr(rtrim($user->nickname), 0, 20 - strlen((string) $number)) . $number;
                } while (DB::table('users')->whereRaw('lower(nickname) = ?', [mb_strtolower($candidate)])->exists());

                // 읽은 뒤에 회원이 닉네임을 바꿨으면 그 값을 덮어쓰지 않는다
                DB::table('users')->where('id', $user->id)->where('nickname', $user->nickname)->update(['nickname' => $candidate]);
            }
        }

        // 색인을 만든 뒤 완료 기록 전에 끊겼으면 다시 실행할 때 색인이 이미 있다
        if (!Schema::hasIndex('users', 'users_nickname_unique')) {
            Schema::table('users', function (Blueprint $table) {
                $table->unique('nickname');
            });
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['nickname']);
        });
    }
};
