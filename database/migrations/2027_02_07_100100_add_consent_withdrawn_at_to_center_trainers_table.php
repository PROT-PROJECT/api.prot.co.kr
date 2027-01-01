<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('center_trainers', function (Blueprint $table) {
            $table->dateTime('consent_withdrawn_at')->nullable()->after('joined_on');
        });
    }

    public function down(): void
    {
        Schema::table('center_trainers', function (Blueprint $table) {
            $table->dropColumn('consent_withdrawn_at');
        });
    }
};
