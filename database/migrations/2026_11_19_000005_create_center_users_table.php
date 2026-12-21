<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 50);
            $table->string('contact', 20);
            $table->string('email')->nullable();
            $table->date('joined_on');
            $table->dateTime('linked_at')->nullable();
            $table->softDeletes();
            $table->timestamps();

            $table->index(['center_id', 'user_id']);
            $table->index(['center_id', 'contact']);
            $table->index(['center_id', 'linked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('center_users');
    }
};
