<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/*
 * 센터마다 체크인 비콘 UUID 를 넣는다 (사용자 지시 11-30 "센터마다 비콘 uuid 가 다를텐데", 정해야할것 04-G)
 * 그 전에는 모든 센터가 .env BEACON_UUID 하나를 쓰고 비콘 번호(major)로 센터를 갈랐다. 이제 비콘 UUID 가 없는 센터는 비콘으로 체크인하지 않는다
 * 비콘 번호가 있던 센터는 그때 쓰던 BEACON_UUID 를 그 센터 비콘 UUID 로 옮겨 이미 둔 비콘이 그대로 체크인되게 한다
 *   config/services.php 에서 beacon 을 뺐다. 배포 전 설정 캐시가 남아 있으면 .env 를 읽지 않아 env() 가 비므로, 캐시에 남은 예전 설정 값을 먼저 보고 없으면 .env 를 읽는다
 *   옮길 UUID 가 없으면(BEACON_UUID 를 넣지 않았던 서버) 번호만 남지 않게 번호를 비운다. 번호는 UUID 안에서 센터를 나누는 값이라 UUID 없이 둘 수 없다
 *   옮긴 뒤에는 .env 에서 BEACON_UUID 를 지워도 된다
 * UUID 가 센터마다 달라 비콘 번호만으로 걸던 unique 를 (UUID, 번호) unique 로 바꾼다. 번호를 비운 센터와의 겹침은 관리자 센터 수정(Center::isBeaconTaken)이 막는다
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->string('beacon_uuid', 36)->nullable()->after('code');
            $table->dropUnique(['beacon_major']);
        });

        $legacyBeaconUuid = config('services.beacon.uuid') ?? env('BEACON_UUID');

        if (!empty($legacyBeaconUuid)) {
            DB::table('centers')
                ->whereNotNull('beacon_major')
                ->update(['beacon_uuid' => Str::upper($legacyBeaconUuid)]);
        }

        DB::table('centers')
            ->whereNull('beacon_uuid')
            ->whereNotNull('beacon_major')
            ->update(['beacon_major' => null]);

        Schema::table('centers', function (Blueprint $table) {
            $table->unique(['beacon_uuid', 'beacon_major']);
        });
    }

    // 되돌리면 비콘 번호 unique 를 다시 건다. UUID 가 달라 번호가 같은 센터가 생겼으면 되돌릴 수 없다
    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropUnique(['beacon_uuid', 'beacon_major']);
            $table->dropColumn('beacon_uuid');
            $table->unique('beacon_major');
        });
    }
};
