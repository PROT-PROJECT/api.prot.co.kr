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
}
