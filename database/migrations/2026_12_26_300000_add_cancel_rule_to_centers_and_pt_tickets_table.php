<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('centers', function (Blueprint $table) {
            $table->boolean('is_booking_restorable')->default(true);
            // 시행일이 앞날인 규정 {booking_cancel_policy, booking_cancel_hours, is_booking_restorable, effective_on}
            $table->json('scheduled_cancel_rule')->nullable();
        });

        // 이용권은 산 때의 취소 규정을 지킨다
        Schema::table('pt_tickets', function (Blueprint $table) {
            $table->string('cancel_policy')->nullable();
            $table->unsignedInteger('cancel_hours')->nullable();
            $table->boolean('is_restorable')->default(true);
        });

        foreach (DB::table('centers')->get(['id', 'booking_cancel_policy', 'booking_cancel_hours']) as $center) {
            DB::table('pt_tickets')->where('center_id', $center->id)->update([
                'cancel_policy' => $center->booking_cancel_policy,
                'cancel_hours' => $center->booking_cancel_hours,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('pt_tickets', function (Blueprint $table) {
            $table->dropColumn(['cancel_policy', 'cancel_hours', 'is_restorable']);
        });
        Schema::table('centers', function (Blueprint $table) {
            $table->dropColumn(['is_booking_restorable', 'scheduled_cancel_rule']);
        });
    }
};
