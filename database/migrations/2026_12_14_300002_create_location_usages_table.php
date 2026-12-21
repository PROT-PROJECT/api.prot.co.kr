<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('location_usages', function (Blueprint $table) {
            $table->id();
            $table->morphs('account');
            $table->string('type')->comment('LocationUsageType');
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('location_usages');
    }
};
