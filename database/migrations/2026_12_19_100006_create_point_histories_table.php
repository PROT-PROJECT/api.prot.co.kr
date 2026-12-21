<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('point_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users');
            $table->foreignId('center_id')->constrained('centers');
            $table->string('reason');
            $table->integer('point');
            $table->unsignedInteger('remaining_point')->default(0);
            $table->date('expires_on')->nullable();
            $table->dateTime('expire_notified_at')->nullable();
            $table->foreignId('check_in_id')->nullable()->constrained('check_ins')->nullOnDelete();
            $table->foreignId('user_coupon_id')->nullable()->constrained('user_coupons');
            $table->string('memo', 100)->nullable();
            $table->foreignId('owner_id')->nullable()->constrained('owners');
            $table->timestamps();

            $table->index(['user_id', 'center_id', 'expires_on']);
            $table->index(['center_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_histories');
    }
};
