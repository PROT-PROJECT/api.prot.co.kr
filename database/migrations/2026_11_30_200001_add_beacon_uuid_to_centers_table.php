<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

    public function down(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->dropUnique(['beacon_uuid', 'beacon_major']);
            $table->dropColumn('beacon_uuid');
            $table->unique('beacon_major');
        });
    }
};
