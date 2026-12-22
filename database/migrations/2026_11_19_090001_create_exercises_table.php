<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // 운동 라이브러리. 센터마다 두지 않고 관리자가 전체 공용 목록 하나를 관리한다 (정해야할것 09-A)
        Schema::create('exercises', function (Blueprint $table) {
            $table->id();
            $table->string('name', 50);
            $table->string('equipment', 50)->nullable();
            // BodyPart
            $table->string('part');
            $table->unsignedBigInteger('order')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index('part');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exercises');
    }
};
