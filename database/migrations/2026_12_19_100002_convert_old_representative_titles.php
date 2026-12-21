<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    const TITLES = ['STARTER' => 10, 'HELLINI' => 30, 'NOVICE' => 70, 'INTERMEDIATE' => 200, 'ADVANCED' => 500, 'MASTER' => 1000, 'HELLCHANG' => 2000];

    public function up(): void
    {
        $currentTitle = collect(self::TITLES)
            ->reverse()
            ->map(fn (int $threshold, string $title) => "when xp >= {$threshold} then '{$title}'")
            ->implode(' ');

        DB::table('users')
            ->whereNotNull('representative_title')
            ->whereNotIn('representative_title', array_keys(self::TITLES))
            ->update(['representative_title' => DB::raw("case {$currentTitle} else null end")]);
    }

    public function down(): void
    {
    }
};
