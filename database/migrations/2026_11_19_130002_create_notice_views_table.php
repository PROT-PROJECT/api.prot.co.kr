<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notice_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notice_id')->constrained('notices');
            $table->string('account_type');
            $table->unsignedBigInteger('account_id');
            $table->date('viewed_on');

            $table->unique(['notice_id', 'account_type', 'account_id', 'viewed_on']);
            $table->index('viewed_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notice_views');
    }
};
