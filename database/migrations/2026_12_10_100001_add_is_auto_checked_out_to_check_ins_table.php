<?php

use App\Models\CheckIn;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const AUTO_CHECK_OUT_RELEASED_AT = '2026-12-09 00:00:00';

    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->boolean('is_auto_checked_out')->default(false)->after('checked_out_at');
        });

        DB::table('check_ins')
            ->whereNotNull('checked_out_at')
            ->where('updated_at', '>=', self::AUTO_CHECK_OUT_RELEASED_AT)
            ->select(['id', 'checked_in_at', 'checked_out_at'])
            ->chunkById(1000, function (Collection $checkIns) {
                $autoCheckedOutIds = $checkIns
                    ->filter(fn (object $checkIn) => Carbon::parse($checkIn->checked_in_at)->addHours(CheckIn::AUTO_CHECK_OUT_HOURS)->equalTo(Carbon::parse($checkIn->checked_out_at)))
                    ->pluck('id');

                if ($autoCheckedOutIds->isNotEmpty()) {
                    DB::table('check_ins')->whereIn('id', $autoCheckedOutIds)->update(['is_auto_checked_out' => 1]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn('is_auto_checked_out');
        });
    }
};
