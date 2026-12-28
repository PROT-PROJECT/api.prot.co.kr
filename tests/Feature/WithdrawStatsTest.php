<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class WithdrawStatsTest extends TestCase
{
    use RefreshDatabase;

    public function test_erasure_keeps_only_an_anonymous_count(): void
    {
        $user = User::factory()->create(['withdraw_reason' => 'ETC', 'deleted_at' => now()->subDays(8)]);

        $user->erasePersonalInfo();
        $user->refresh()->erasePersonalInfo();

        $this->assertNull($user->refresh()->withdraw_reason);
        $rows = DB::table('withdraw_stats')->get();
        $this->assertCount(1, $rows);
        $this->assertSame(['user', 'ETC', 1], [$rows[0]->account_type, $rows[0]->reason, (int) $rows[0]->count]);
    }

    public function test_migration_moves_reasons_of_already_erased_accounts(): void
    {
        $user = User::factory()->create(['withdraw_reason' => 'ETC', 'deleted_at' => '2026-05-01 10:00:00', 'personal_info_erased_at' => '2026-05-09 04:00:00']);

        (require database_path('migrations/2027_01_07_100000_create_withdraw_stats_table.php'))->moveErasedReasons();

        $this->assertNull(User::withTrashed()->find($user->id)->withdraw_reason);
        $this->assertDatabaseHas('withdraw_stats', ['month' => '2026-05', 'account_type' => 'user', 'reason' => 'ETC', 'count' => 1]);
    }
}
