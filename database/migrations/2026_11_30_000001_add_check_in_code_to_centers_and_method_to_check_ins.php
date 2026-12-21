<?php

use App\Enums\CheckInMethod;
use App\Models\Center;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->string('check_in_code', Center::CHECK_IN_CODE_LENGTH)->nullable()->unique()->after('beacon_major');
        });

        DB::table('centers')->whereNull('check_in_code')->orderBy('id')->pluck('id')->each(function (int $centerId) {
            DB::table('centers')->where('id', $centerId)->update(['check_in_code' => Center::generateCheckInCode()]);
        });

        Schema::table('check_ins', function (Blueprint $table) {
            $table->string('method')->default(CheckInMethod::BEACON)->after('center_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn('method');
        });

        Schema::table('centers', function (Blueprint $table) {
            $table->dropUnique(['check_in_code']);
            $table->dropColumn('check_in_code');
        });
    }
};
