<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('centers', function (Blueprint $table) {
            $table->id();
            // 센터를 가진 대표
            $table->foreignId('owner_id')->constrained('owners');
            $table->string('name', 50);
            // 헬스장 가입 코드 (Center::generateCode)
            $table->string('code', 5)->unique();
            $table->string('business_number', 10);
            $table->string('contact', 20)->nullable();
            $table->string('address');
            // 체크인 비콘 번호 (iBeacon major). 센터 비콘 UUID(beacon_uuid)와 겹침 확인은 2026_11_30_200001 에서 바꿨다
            $table->unsignedSmallInteger('beacon_major')->nullable()->unique();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->text('introduction')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('centers');
    }
};
