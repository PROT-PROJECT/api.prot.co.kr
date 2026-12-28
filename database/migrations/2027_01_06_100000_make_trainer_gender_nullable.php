<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trainers', function (Blueprint $table) {
            $table->string('gender')->nullable()->change();
        });
    }

    public function down(): void
    {
        // 비어 있는 성별이 생긴 뒤에는 되돌릴 수 없어 그대로 둔다
    }
};
