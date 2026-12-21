<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('lesson_journal_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lesson_journal_id')->constrained('lesson_journals')->cascadeOnDelete();
            $table->json('content');
            $table->timestamps();

            $table->index(['lesson_journal_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lesson_journal_drafts');
    }
};
