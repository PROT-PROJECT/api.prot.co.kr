<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers');
            $table->foreignId('owner_id')->constrained('owners');
            $table->string('type');
            $table->string('title');
            $table->longText('description')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->date('started_on')->nullable();
            $table->date('ended_on')->nullable();
            $table->boolean('is_banner')->default(false);
            $table->boolean('is_push')->default(false);
            $table->dateTime('pushed_at')->nullable();
            $table->json('audiences');
            $table->softDeletes();
            $table->timestamps();

            $table->index(['center_id', 'published_at']);
            $table->index(['center_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
    }
};
