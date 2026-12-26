<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 현장 결제의 판매 담당자. trainer_id 는 담당 트레이너라 따로 둔다
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('seller_trainer_id')->nullable()->constrained('trainers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('seller_trainer_id');
        });
    }
};
