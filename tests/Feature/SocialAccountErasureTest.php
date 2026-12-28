<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SocialAccountErasureTest extends TestCase
{
    use RefreshDatabase;

    public function test_erasing_personal_info_removes_social_link_unless_suspended(): void
    {
        $link = function (User $user) {
            DB::table('user_social_accounts')->insert(['user_id' => $user->id, 'provider' => 'KAKAO', 'provider_user_id' => (string) $user->id]);

            return $user;
        };

        $withdrawn = $link(User::factory()->withdrawn(8)->create(['contact' => null]));
        $suspended = $link(User::factory()->withdrawn(8)->create(['contact' => null, 'suspended_at' => now()]));

        $withdrawn->erasePersonalInfo();
        $suspended->erasePersonalInfo();

        $this->assertDatabaseMissing('user_social_accounts', ['user_id' => $withdrawn->id]);
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $suspended->id]);
    }
}
