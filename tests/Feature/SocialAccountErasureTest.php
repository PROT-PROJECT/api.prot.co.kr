<?php

namespace Tests\Feature;

use App\Models\Trainer;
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

    public function test_erasing_trainer_removes_only_that_trainers_social_link_unless_suspended(): void
    {
        $link = function (Trainer $trainer) {
            DB::table('trainer_social_accounts')->insert(['trainer_id' => $trainer->id, 'provider' => 'APPLE', 'provider_user_id' => 'sub-' . $trainer->id]);

            return $trainer;
        };

        $withdrawn = $link(Trainer::factory()->withdrawn(8)->create());
        $suspended = $link(Trainer::factory()->withdrawn(8)->create(['suspended_at' => now()]));
        $active = $link(Trainer::factory()->create());
        $member = User::factory()->withdrawn(8)->create(['contact' => null]);
        DB::table('user_social_accounts')->insert(['user_id' => $member->id, 'provider' => 'APPLE', 'provider_user_id' => 'sub-' . $withdrawn->id]);

        $withdrawn->erasePersonalInfo();
        $suspended->erasePersonalInfo();

        $this->assertDatabaseMissing('trainer_social_accounts', ['trainer_id' => $withdrawn->id]);
        $this->assertDatabaseHas('trainer_social_accounts', ['trainer_id' => $suspended->id]);
        $this->assertDatabaseHas('trainer_social_accounts', ['trainer_id' => $active->id]);
        // 같은 사람의 회원 연결은 건드리지 않는다 (표가 따로다)
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $member->id]);
    }

    public function test_suspending_account_without_contact_changes_only_that_account(): void
    {
        [$target, $other] = User::factory()->count(2)->create(['contact' => null]);

        $this->assertNull($target->changeSuspension(true));

        $this->assertTrue($target->fresh()->isSuspended());
        $this->assertFalse($other->fresh()->isSuspended());

        $this->assertNull($target->changeSuspension(false));
        $this->assertFalse($target->fresh()->isSuspended());
    }

    public function test_lifting_suspension_on_erased_account_removes_the_social_link_that_was_kept(): void
    {
        $member = User::factory()->withdrawn(8)->create(['contact' => null, 'suspended_at' => now()]);
        DB::table('user_social_accounts')->insert(['user_id' => $member->id, 'provider' => 'KAKAO', 'provider_user_id' => 'k-' . $member->id, 'email' => 'kept@example.com']);
        $trainer = Trainer::factory()->withdrawn(8)->create(['suspended_at' => now()]);
        DB::table('trainer_social_accounts')->insert(['trainer_id' => $trainer->id, 'provider' => 'APPLE', 'provider_user_id' => 'a-' . $trainer->id]);
        $member->erasePersonalInfo();
        $trainer->erasePersonalInfo();
        $member = User::withTrashed()->find($member->id);
        $trainer = Trainer::withTrashed()->find($trainer->id);
        $this->assertNotNull($member->personal_info_erased_at);

        $this->assertNotNull($member->changeSuspension(true));
        $this->assertDatabaseHas('user_social_accounts', ['user_id' => $member->id]);
        $this->assertNull($member->changeSuspension(false));
        $this->assertNull($trainer->changeSuspension(false));

        $this->assertDatabaseMissing('user_social_accounts', ['user_id' => $member->id]);
        $this->assertDatabaseMissing('trainer_social_accounts', ['trainer_id' => $trainer->id]);
        $this->assertFalse($member->fresh()->isSuspended());
    }
}
