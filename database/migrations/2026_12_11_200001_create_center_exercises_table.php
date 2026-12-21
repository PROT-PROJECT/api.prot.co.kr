<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('center_exercises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('center_id')->constrained('centers')->cascadeOnDelete();
            $table->foreignId('exercise_id')->constrained('exercises')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['center_id', 'exercise_id']);
        });

        $now = now();
        $exerciseIds = DB::table('exercises')->whereNull('deleted_at')->orderBy('id')->pluck('id');

        DB::table('centers')->orderBy('id')->pluck('id')->each(
            fn ($centerId) => $exerciseIds->chunk(500)->each(fn ($exerciseIdChunk) => DB::table('center_exercises')->insert(
                $exerciseIdChunk->map(fn ($exerciseId) => [
                    'center_id' => $centerId,
                    'exercise_id' => $exerciseId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->values()->all()
            ))
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('center_exercises');
    }
};
