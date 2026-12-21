<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_toss_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->string('client_key', 100);
            $table->text('secret_key');
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['center_id', 'client_key']);
        });

        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->foreignId('center_toss_key_id')->nullable()->after('center_id')->constrained('center_toss_keys');
        });
    }

    public function down(): void
    {
        Schema::table('pt_booking_orders', function (Blueprint $table) {
            $table->dropForeign(['center_toss_key_id']);
            $table->dropColumn('center_toss_key_id');
        });

        Schema::dropIfExists('center_toss_keys');
    }
};
