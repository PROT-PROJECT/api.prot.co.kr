<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    public function up(): void
    {
        User::withTrashed()
            ->whereHas('centerUsers', fn ($centerUserQuery) => $centerUserQuery->withTrashed()->has('checkIns'))
            ->lazyById()
            ->each(fn (User $user) => $user->refreshGrowth());
    }

    public function down(): void
    {
    }
};
