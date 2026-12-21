<?php

namespace Tests\Feature;

use App\Enums\CheckInMethod;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use Carbon\Carbon;
use Tests\BaseTestCase;

class CheckInRewardTest extends BaseTestCase
{
    private Center $gangnam;

    private CenterUser $centerUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-04 09:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
    }

    private function attend(string $date): ?CheckIn
    {
        $this->travelTo(Carbon::parse("{$date} 19:42:00"));

        return $this->centerUser->refresh()->checkIn(CheckInMethod::QR);
    }

    private function attendDays(array $dates): void
    {
        foreach ($dates as $date) {
            $this->attend($date);
        }
    }

    private function weekDates(string $monday, int $count = 3): array
    {
        return collect(range(0, $count - 1))->map(fn (int $day) => Carbon::parse($monday)->addDays($day)->toDateString())->all();
    }

    private function getReward()
    {
        $this->user->refresh();

        return $this->json('get', '/api/check-ins/reward');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 첫_출석_전에는_받은_상이_없고_다음_보너스는_2주_연속이다()
    {
        $this->getReward()
            ->assertStatus(200)
            ->assertJsonPath('data.xp', 0)
            ->assertJsonPath('data.this_week_attendance_count', 0)
            ->assertJsonPath('data.is_this_week_achieved', 0)
            ->assertJsonPath('data.streak_weeks', 0)
            ->assertJsonPath('data.today_reward', null)
            ->assertJsonPath('data.this_week_bonus', null)
            ->assertJsonPath('data.next_bonus_weeks', 2)
            ->assertJsonPath('data.next_bonus_progress_weeks', 0)
            ->assertJsonPath('data.next_bonus_xp', 20)
            ->assertJsonPath('data.next_bonus_point', 0)
            ->assertJsonPath('data.is_point_enabled', 0)
            ->assertJsonPath('data.point_balance', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 포인트를_켠_센터에서_2주차_세_번째_출석은_오늘_상과_이번_주_보너스를_주고_다음은_4주_보너스다()
    {
        $this->gangnam->update(['is_point_enabled' => 1]);

        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11')]);

        $this->getReward()
            ->assertStatus(200)
            ->assertJsonPath('data.xp', 80)
            ->assertJsonPath('data.this_week_attendance_count', 3)
            ->assertJsonPath('data.is_this_week_achieved', 1)
            ->assertJsonPath('data.streak_weeks', 2)
            ->assertJsonPath('data.today_reward', ['check_in_xp' => 10, 'check_in_point' => 100, 'bonus_weeks' => 2, 'bonus_xp' => 20, 'bonus_point' => 200])
            ->assertJsonPath('data.this_week_bonus', ['weeks' => 2, 'xp' => 20, 'point' => 200])
            ->assertJsonPath('data.next_bonus_weeks', 4)
            ->assertJsonPath('data.next_bonus_progress_weeks', 2)
            ->assertJsonPath('data.next_bonus_xp', 50)
            ->assertJsonPath('data.next_bonus_point', 500)
            ->assertJsonPath('data.is_point_enabled', 1)
            ->assertJsonPath('data.point_balance', 800);

        $this->travelTo(Carbon::parse('2026-05-14 10:00:00'));

        $this->getReward()
            ->assertStatus(200)
            ->assertJsonPath('data.today_reward', null)
            ->assertJsonPath('data.this_week_bonus', ['weeks' => 2, 'xp' => 20, 'point' => 200])
            ->assertJsonPath('data.next_bonus_weeks', 4)
            ->assertJsonPath('data.next_bonus_progress_weeks', 2);

        $this->travelTo(Carbon::parse('2026-05-18 10:00:00'));

        $this->getReward()
            ->assertStatus(200)
            ->assertJsonPath('data.this_week_attendance_count', 0)
            ->assertJsonPath('data.is_this_week_achieved', 0)
            ->assertJsonPath('data.this_week_bonus', null)
            ->assertJsonPath('data.next_bonus_weeks', 4)
            ->assertJsonPath('data.next_bonus_progress_weeks', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지난주를_달성하고_이번_주는_아직이면_이번_주에_받을_2주_보너스가_다음이고_꺼진_센터는_포인트가_0_이다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04'), '2026-05-11']);

        $this->getReward()
            ->assertStatus(200)
            ->assertJsonPath('data.xp', 40)
            ->assertJsonPath('data.this_week_attendance_count', 1)
            ->assertJsonPath('data.is_this_week_achieved', 0)
            ->assertJsonPath('data.streak_weeks', 1)
            ->assertJsonPath('data.today_reward', ['check_in_xp' => 10, 'check_in_point' => 0, 'bonus_weeks' => null, 'bonus_xp' => 0, 'bonus_point' => 0])
            ->assertJsonPath('data.this_week_bonus', null)
            ->assertJsonPath('data.next_bonus_weeks', 2)
            ->assertJsonPath('data.next_bonus_progress_weeks', 1)
            ->assertJsonPath('data.next_bonus_xp', 20)
            ->assertJsonPath('data.next_bonus_point', 0)
            ->assertJsonPath('data.point_balance', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 네_주를_채운_주에는_4주_보너스를_받고_다음은_새_회차의_2주_보너스다()
    {
        $this->gangnam->update(['is_point_enabled' => 1]);

        $this->attendDays([
            ...$this->weekDates('2026-05-04'),
            ...$this->weekDates('2026-05-11'),
            ...$this->weekDates('2026-05-18'),
            ...$this->weekDates('2026-05-25'),
        ]);

        $this->getReward()
            ->assertStatus(200)
            ->assertJsonPath('data.xp', 190)
            ->assertJsonPath('data.streak_weeks', 4)
            ->assertJsonPath('data.today_reward', ['check_in_xp' => 10, 'check_in_point' => 100, 'bonus_weeks' => 4, 'bonus_xp' => 50, 'bonus_point' => 500])
            ->assertJsonPath('data.this_week_bonus', ['weeks' => 4, 'xp' => 50, 'point' => 500])
            ->assertJsonPath('data.next_bonus_weeks', 2)
            ->assertJsonPath('data.next_bonus_progress_weeks', 0)
            ->assertJsonPath('data.next_bonus_point', 200)
            ->assertJsonPath('data.point_balance', 1900);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 헬스장을_고르지_않은_회원은_볼_수_없다()
    {
        $this->user->update(['center_id' => null]);

        $this->getReward()
            ->assertStatus(403)
            ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
    }
}
