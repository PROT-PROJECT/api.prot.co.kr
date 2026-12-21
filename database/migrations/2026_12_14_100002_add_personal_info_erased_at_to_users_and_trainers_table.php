<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    const TABLES = ['users', 'trainers'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('contact', 20)->nullable()->change();
                $table->dateTime('personal_info_erased_at')->nullable()->after('deleted_at');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            DB::table($tableName)->whereNull('contact')->update(['contact' => '']);
            Schema::table($tableName, function (Blueprint $table) {
                $table->string('contact', 20)->nullable(false)->change();
                $table->dropColumn('personal_info_erased_at');
            });
        }
    }
};
