<?php

namespace Tests\Feature;

use App\Enums\CheckInMethod;
use App\Enums\MemberTitle;
use App\Enums\PointReason;
use App\Enums\XpReason;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\PointHistory;
use App\Models\User;
use App\Models\XpHistory;
use App\Services\MemberGrowth;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\BaseTestCase;

/*
 * 회원 성장: 출석으로 쌓는 경험치(XP)와 칭호 (Figma 수정본 경험치와 칭호 안내 1030:3255, 출석, 포인트, 칭호 운영안 477:2582, MemberGrowth)
 * 2026년 5월 20일(수) 22:00 을 지금으로 둔다. 이번 주는 5월 18일(월)부터다
 */
class GrowthTest extends BaseTestCase
{
    private Center $gangnam;

    private Center $yeoksam;

    // 로그인한 회원 이지훈의 강남점 명부 행
    private CenterUser $centerUser;

    // 이지훈의 역삼점 명부 행 (헬스장을 바꾸기 전 다니던 센터)
    private CenterUser $yeoksamCenterUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-04 09:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점']);
        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
        $this->yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id]);
    }

    private function attend(string $date, ?CenterUser $centerUser = null): ?CheckIn
    {
        $this->travelTo(Carbon::parse("{$date} 19:42:00"));

        return ($centerUser ?? $this->centerUser)->refresh()->checkIn(CheckInMethod::QR);
    }

    private function attendDays(array $dates, ?CenterUser $centerUser = null): void
    {
        foreach ($dates as $date) {
            $this->attend($date, $centerUser);
        }
    }

    // 그 주(월요일 날짜)의 월, 화, 수 세 날 (한 주 달성)
    private function weekDates(string $monday, int $count = 3): array
    {
        return collect(range(0, $count - 1))->map(fn (int $day) => Carbon::parse($monday)->addDays($day)->toDateString())->all();
    }

    private function giveMigratedXp(int $xp): void
    {
        XpHistory::query()->create(['user_id' => $this->user->id, 'reason' => XpReason::MIGRATION, 'xp' => $xp, 'earned_on' => '2026-01-01']);
        $this->user->refreshGrowth();
    }

    private function getGrowth()
    {
        $this->user->refresh();

        return $this->json('get', '/api/growth');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 첫_출석_전에는_칭호가_없고_헬린이_탈출까지_일곱_번이_남는다()
    {
        $this->getGrowth()
            ->assertStatus(200)
            ->assertJsonPath('data.xp', 0)
            ->assertJsonPath('data.attendance_count', 0)
            ->assertJsonPath('data.this_week_attendance_count', 0)
            ->assertJsonPath('data.streak_weeks', 0)
            ->assertJsonPath('data.today_xp', null)
            ->assertJsonPath('data.xp_title', null)
            ->assertJsonPath('data.next_xp_title', MemberTitle::STARTER)
            ->assertJsonPath('data.next_xp_title_xp', 10)
            ->assertJsonPath('data.goal_title', MemberTitle::NOVICE)
            ->assertJsonPath('data.remaining_check_ins', 7)
            ->assertJsonPath('data.earned_title_count', 0)
            ->assertJsonPath('data.title_count', 7)
            ->assertJsonPath('data.representative_title', null)
            ->assertJsonPath('data.representative_title_user_count', null)
            ->assertJsonPath('data.xp_titles', [
                ['title' => MemberTitle::STARTER, 'threshold' => 10, 'is_earned' => 0],
                ['title' => MemberTitle::HELLINI, 'threshold' => 30, 'is_earned' => 0],
                ['title' => MemberTitle::NOVICE, 'threshold' => 70, 'is_earned' => 0],
                ['title' => MemberTitle::INTERMEDIATE, 'threshold' => 200, 'is_earned' => 0],
                ['title' => MemberTitle::ADVANCED, 'threshold' => 500, 'is_earned' => 0],
                ['title' => MemberTitle::MASTER, 'threshold' => 1000, 'is_earned' => 0],
                ['title' => MemberTitle::HELLCHANG, 'threshold' => 2000, 'is_earned' => 0],
            ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 첫_출석은_10XP_와_헬스_입문자이고_같은_날_다시_인증해도_더_쌓지_않는다()
    {
        $firstCheckIn = $this->attend('2026-05-04');
        $this->assertTrue($firstCheckIn->reward->isRewarded());
        $this->assertTrue($firstCheckIn->reward->isFirstCheckIn);

        $secondCheckIn = $this->attend('2026-05-04', $this->yeoksamCenterUser);
        $this->assertNotNull($secondCheckIn);
        $this->assertFalse($secondCheckIn->reward->isRewarded());
        $this->assertEquals(10, $secondCheckIn->reward->xp);

        $this->assertEquals([[XpReason::CHECK_IN, 10, $firstCheckIn->id, '2026-05-04']], XpHistory::query()->get()
            ->map(fn (XpHistory $history) => [$history->reason, $history->xp, $history->check_in_id, $history->earned_on])->all());

        $this->getGrowth()
            ->assertStatus(200)
            ->assertJsonPath('data.xp', 10)
            ->assertJsonPath('data.attendance_count', 1)
            ->assertJsonPath('data.today_xp', 10)
            ->assertJsonPath('data.xp_title', MemberTitle::STARTER)
            ->assertJsonPath('data.new_xp_title', MemberTitle::STARTER)
            ->assertJsonPath('data.earned_title_count', 1)
            ->assertJsonPath('data.goal_title', MemberTitle::NOVICE)
            ->assertJsonPath('data.remaining_check_ins', 6)
            ->assertJsonPath('data.representative_title', MemberTitle::STARTER)
            ->assertJsonPath('data.xp_titles.0.is_earned', 1)
            ->assertJsonPath('data.xp_titles.1.is_earned', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 주_2일_회원은_3번째_출석에_헬린이_7번째_출석에_헬스_초보자를_얻는다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04', 2), '2026-05-11']);

        $this->getGrowth()
            ->assertJsonPath('data.xp', 30)
            ->assertJsonPath('data.xp_title', MemberTitle::HELLINI)
            ->assertJsonPath('data.new_xp_title', MemberTitle::HELLINI)
            ->assertJsonPath('data.earned_title_count', 2)
            ->assertJsonPath('data.remaining_check_ins', 4);

        $this->attendDays(['2026-05-12', ...$this->weekDates('2026-05-18', 2), '2026-05-25']);

        $this->getGrowth()
            ->assertJsonPath('data.attendance_count', 7)
            ->assertJsonPath('data.xp', 70)
            ->assertJsonPath('data.streak_weeks', 0)
            ->assertJsonPath('data.xp_title', MemberTitle::NOVICE)
            ->assertJsonPath('data.new_xp_title', MemberTitle::NOVICE)
            ->assertJsonPath('data.earned_title_count', 3)
            ->assertJsonPath('data.goal_title', MemberTitle::INTERMEDIATE)
            ->assertJsonPath('data.remaining_check_ins', 13);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 주_3일_회원은_2주차_세_번째_출석에_20XP_를_더_받아_헬스_초보자를_얻는다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11', 2)]);
        $this->assertEquals(50, $this->user->refresh()->xp);

        $checkIn = $this->attend('2026-05-13');
        $this->assertEquals(2, $checkIn->reward->bonusWeeks);
        $this->assertEquals(20, $checkIn->reward->bonusXp);
        $this->assertEquals(MemberTitle::NOVICE, $checkIn->reward->getNewTitle());

        $this->assertEquals([[XpReason::CHECK_IN, 10], [XpReason::STREAK_TWO_WEEKS, 20]], XpHistory::query()->where('earned_on', '2026-05-13')->orderBy('id')->get()
            ->map(fn (XpHistory $history) => [$history->reason, $history->xp])->all());

        $this->getGrowth()
            ->assertJsonPath('data.xp', 80)
            ->assertJsonPath('data.today_xp', 30)
            ->assertJsonPath('data.streak_weeks', 2)
            ->assertJsonPath('data.this_week_attendance_count', 3)
            ->assertJsonPath('data.new_xp_title', MemberTitle::NOVICE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 매주_3일씩_4주를_채우면_190XP_이고_다음_출석에_헬스_중급자를_얻으며_새_회차를_센다()
    {
        foreach (['2026-05-04', '2026-05-11', '2026-05-18', '2026-05-25'] as $monday) {
            $this->attendDays($this->weekDates($monday));
        }

        // 12일 × 10 + 2주 20 + 4주 50. 오늘 얻은 XP 는 출석 10 과 4주 보너스 50 이다
        $this->getGrowth()
            ->assertJsonPath('data.attendance_count', 12)
            ->assertJsonPath('data.xp', 190)
            ->assertJsonPath('data.today_xp', 60)
            ->assertJsonPath('data.streak_weeks', 4)
            ->assertJsonPath('data.xp_title', MemberTitle::NOVICE)
            ->assertJsonPath('data.earned_title_count', 3)
            ->assertJsonPath('data.remaining_check_ins', 1);

        $checkIn = $this->attend('2026-06-01');
        $this->assertEquals(MemberTitle::INTERMEDIATE, $checkIn->reward->getNewTitle());

        $this->getGrowth()
            ->assertJsonPath('data.xp', 200)
            ->assertJsonPath('data.streak_weeks', 0)
            ->assertJsonPath('data.xp_title', MemberTitle::INTERMEDIATE)
            ->assertJsonPath('data.new_xp_title', MemberTitle::INTERMEDIATE)
            ->assertJsonPath('data.earned_title_count', 4);

        $this->attendDays([...$this->weekDates('2026-06-01'), ...$this->weekDates('2026-06-08')]);
        $this->assertEquals(200 + 50 + 20, $this->user->refresh()->xp);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function XP_180_에서_2주_보너스_날_출석하면_210XP_이고_헬스_중급자를_한_번_알린다()
    {
        $this->giveMigratedXp(130);
        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11', 2)]);
        $this->assertEquals(180, $this->user->refresh()->xp);

        $checkIn = $this->attend('2026-05-13');
        $this->assertEquals(210, $checkIn->reward->xp);
        $this->assertEquals(MemberTitle::INTERMEDIATE, $checkIn->reward->getNewTitle());
        $this->getGrowth()->assertJsonPath('data.new_xp_title', MemberTitle::INTERMEDIATE);

        $nextCheckIn = $this->attend('2026-05-14');
        $this->assertNull($nextCheckIn->reward->getNewTitle());
        $this->getGrowth()->assertJsonPath('data.xp', 220)->assertJsonPath('data.new_xp_title', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 두_번째_주에_2일만_출석하고_주가_끝나면_연속_주와_보너스_회차를_처음부터_센다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11', 2)]);

        $this->travelTo(Carbon::parse('2026-05-18 09:00:00'));
        $this->getGrowth()->assertJsonPath('data.xp', 50)->assertJsonPath('data.streak_weeks', 0)->assertJsonPath('data.xp_title', MemberTitle::HELLINI);

        $this->attendDays($this->weekDates('2026-05-18'));
        $this->getGrowth()->assertJsonPath('data.xp', 80)->assertJsonPath('data.streak_weeks', 1)->assertJsonPath('data.today_xp', 10);

        $this->attendDays($this->weekDates('2026-05-25'));
        $this->getGrowth()->assertJsonPath('data.xp', 130)->assertJsonPath('data.streak_weeks', 2)->assertJsonPath('data.today_xp', 30);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이번_주는_끝나기_전까지_이어진_주를_끊지_않는다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11'), '2026-05-18']);

        $this->getGrowth()
            ->assertJsonPath('data.xp', 70 + 20)
            ->assertJsonPath('data.streak_weeks', 2)
            ->assertJsonPath('data.this_week_attendance_count', 1)
            ->assertJsonPath('data.today_xp', 10);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 출석하지_않은_날이_14일_이상이면_복귀_출석이고_XP_는_같은_10XP_다()
    {
        $this->attend('2026-05-04');

        $returnCheckIn = $this->attend('2026-05-19');
        $this->assertTrue($returnCheckIn->reward->isReturn);
        $this->assertEquals(10, $returnCheckIn->reward->checkInXp);
        $this->assertEquals(20, $returnCheckIn->reward->xp);

        $this->assertFalse($this->attend('2026-06-02')->reward->isReturn);

        $this->user->forceFill(['xp' => 0])->save();
        XpHistory::query()->delete();
        CheckIn::query()->delete();
        $this->assertFalse($this->attend('2026-06-03')->reward->isReturn);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function XP_1990_에서_출석하면_헬창으로_모든_칭호를_얻고_그_뒤에도_XP_는_쌓인다()
    {
        $this->giveMigratedXp(1990);
        $this->attend('2026-05-04');

        $this->getGrowth()
            ->assertJsonPath('data.xp', 2000)
            ->assertJsonPath('data.xp_title', MemberTitle::HELLCHANG)
            ->assertJsonPath('data.new_xp_title', MemberTitle::HELLCHANG)
            ->assertJsonPath('data.next_xp_title', null)
            ->assertJsonPath('data.goal_title', null)
            ->assertJsonPath('data.remaining_check_ins', null)
            ->assertJsonPath('data.earned_title_count', 7);

        $this->attend('2026-05-05');
        $this->getGrowth()->assertJsonPath('data.xp', 2010)->assertJsonPath('data.new_xp_title', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_지점의_출석과_오늘보다_뒤_날짜의_출석은_출석일에_넣지_않고_경험치는_합친다()
    {
        $this->attend('2026-05-04', $this->yeoksamCenterUser);
        $this->yeoksamCenterUser->delete();
        $this->attend('2026-05-05');

        CheckIn::factory()->for($this->centerUser)->at(Carbon::parse('2026-05-08 19:42:00'), Carbon::parse('2026-05-08 21:08:00'))->create();

        $this->getGrowth()
            ->assertJsonPath('data.xp', 20)
            ->assertJsonPath('data.attendance_count', 1)
            ->assertJsonPath('data.this_week_attendance_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_출석을_지워도_받은_XP_는_줄지_않고_출석일만_다시_센다()
    {
        $this->attendDays($this->weekDates('2026-05-04'));
        $this->assertEquals(30, $this->user->refresh()->xp);
        $this->assertEquals(3, $this->user->attendance_count);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/check-ins', ['ids' => [CheckIn::query()->orderBy('id')->first()->id]])
            ->assertStatus(200);

        $this->assertEquals(30, $this->user->refresh()->xp);
        $this->assertEquals(2, $this->user->attendance_count);
        $this->assertEquals(3, XpHistory::query()->count());
        $this->assertEquals(1, XpHistory::query()->whereNull('check_in_id')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자가_그_주_출석을_지워_다음_출석이_다시_세_번째_출석이_되어도_연속_보너스는_한_주에_한_번이다()
    {
        $this->gangnam->update(['is_point_enabled' => 1]);
        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11')]);
        $this->assertEquals(80, $this->user->refresh()->xp);

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/check-ins', ['ids' => [CheckIn::query()->where('checked_in_on', '2026-05-12')->sole()->id]])
            ->assertStatus(200);
        $checkIn = $this->attend('2026-05-14');

        $this->assertEquals([10, null, 0, 0], [$checkIn->reward->checkInXp, $checkIn->reward->bonusWeeks, $checkIn->reward->bonusXp, $checkIn->reward->bonusPoint]);
        $this->assertEquals(90, $this->user->refresh()->xp);
        $this->assertEquals(['2026-05-13'], XpHistory::query()->where('reason', XpReason::STREAK_TWO_WEEKS)->pluck('earned_on')->map(fn ($date) => Carbon::parse($date)->toDateString())->all());
        $this->assertEquals(1, PointHistory::query()->where('reason', PointReason::STREAK_TWO_WEEKS)->count());
        $this->actingAs($this->user);
        $this->getGrowth()->assertStatus(200)->assertJsonPath('data.today_xp', 10);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 기본_대표_칭호는_헬스_입문자이고_고른_대표_칭호는_승급한_뒤에도_그대로다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11')]);
        $this->getGrowth()->assertJsonPath('data.xp_title', MemberTitle::NOVICE)->assertJsonPath('data.representative_title', MemberTitle::STARTER);

        $this->json('patch', '/api/growth/representative-title', ['representative_title' => MemberTitle::HELLINI])
            ->assertStatus(200)
            ->assertJsonPath('data.representative_title', MemberTitle::HELLINI);
        $this->assertEquals(MemberTitle::HELLINI, $this->user->refresh()->representative_title);

        $this->giveMigratedXp(150);
        $this->getGrowth()->assertJsonPath('data.xp_title', MemberTitle::INTERMEDIATE)->assertJsonPath('data.representative_title', MemberTitle::HELLINI);

        $this->json('patch', '/api/growth/representative-title', ['representative_title' => MemberTitle::ADVANCED])
            ->assertStatus(403)
            ->assertJsonPath('message', '아직 얻지 않은 칭호입니다.');
        $this->assertEquals(MemberTitle::HELLINI, $this->user->refresh()->representative_title);

        $this->json('patch', '/api/growth/representative-title', [])->assertStatus(422)->assertJsonValidationErrors('representative_title');
        $this->json('patch', '/api/growth/representative-title', ['representative_title' => 'RHYTHM_MAKER'])->assertStatus(422)->assertJsonValidationErrors('representative_title');
        $this->json('patch', '/api/growth/representative-title', ['representative_title' => 0])->assertStatus(422)->assertJsonValidationErrors('representative_title');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_칭호를_얻은_회원_수를_센다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04', 2), ...$this->weekDates('2026-05-11', 2), ...$this->weekDates('2026-05-18', 2), '2026-05-25']);
        $this->user->refresh();
        $this->json('patch', '/api/growth/representative-title', ['representative_title' => MemberTitle::NOVICE])->assertStatus(200);

        User::factory()->create(['xp' => 70]);
        User::factory()->create(['xp' => 1200]);
        User::factory()->create(['xp' => 60]);
        User::factory()->create(['xp' => 300])->delete();

        $this->getGrowth()
            ->assertJsonPath('data.representative_title', MemberTitle::NOVICE)
            ->assertJsonPath('data.representative_title_user_count', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 기존_회원은_저장된_XP_나_출석일_x_10_을_기존_경험치로_옮기고_새_목록에_없는_대표_칭호는_지금_칭호로_바꾼다()
    {
        Schema::drop('xp_histories');
        $this->user->forceFill(['xp' => 190, 'attendance_count' => 12, 'representative_title' => 'RHYTHM_MAKER'])->save();
        $savedXpUser = User::factory()->create(['xp' => 0, 'attendance_count' => 5, 'representative_title' => 'FIRST_STEP']);
        $keptTitleUser = User::factory()->create(['xp' => 40, 'attendance_count' => 4, 'representative_title' => MemberTitle::HELLINI]);
        $noTitleUser = User::factory()->create(['xp' => 0, 'attendance_count' => 0, 'representative_title' => 'FIRST_STEP']);

        (require database_path('migrations/2026_12_19_100001_create_xp_histories_table.php'))->up();
        (require database_path('migrations/2026_12_19_100002_convert_old_representative_titles.php'))->up();

        $this->assertEquals([
            [$this->user->id, XpReason::MIGRATION, 190],
            [$savedXpUser->id, XpReason::MIGRATION, 50],
            [$keptTitleUser->id, XpReason::MIGRATION, 40],
        ], XpHistory::query()->orderBy('user_id')->get()->map(fn (XpHistory $history) => [$history->user_id, $history->reason, $history->xp])->all());

        $this->assertEquals([190, MemberTitle::NOVICE], [$this->user->refresh()->xp, $this->user->representative_title]);
        $this->assertEquals([50, MemberTitle::HELLINI], [$savedXpUser->refresh()->xp, $savedXpUser->representative_title]);
        $this->assertEquals([40, MemberTitle::HELLINI], [$keptTitleUser->refresh()->xp, $keptTitleUser->representative_title]);
        $this->assertEquals([0, null], [$noTitleUser->refresh()->xp, $noTitleUser->representative_title]);

        $this->attend('2026-05-04');
        $this->getGrowth()->assertJsonPath('data.xp', 200)->assertJsonPath('data.today_xp', 10)->assertJsonPath('data.new_xp_title', MemberTitle::INTERMEDIATE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 배포한_주의_출석은_출석_인증_때와_같은_내역으로_옮겨_배포한_날_다른_센터에서_다시_인증해도_XP_를_다시_주지_않는다()
    {
        Schema::drop('xp_histories');
        foreach ([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11')] as $date) {
            CheckIn::factory()->for($this->centerUser)->at(Carbon::parse("{$date} 07:00:00"), Carbon::parse("{$date} 08:00:00"))->create();
        }
        $this->user->forceFill(['xp' => 80, 'attendance_count' => 6])->save();
        $this->travelTo(Carbon::parse('2026-05-13 12:00:00'));

        (require database_path('migrations/2026_12_19_100001_create_xp_histories_table.php'))->up();

        $this->assertEquals([
            [XpReason::MIGRATION, 30, '2026-05-13'],
            [XpReason::CHECK_IN, 10, '2026-05-11'],
            [XpReason::CHECK_IN, 10, '2026-05-12'],
            [XpReason::CHECK_IN, 10, '2026-05-13'],
            [XpReason::STREAK_TWO_WEEKS, 20, '2026-05-13'],
        ], XpHistory::query()->orderBy('id')->get()->map(fn (XpHistory $history) => [$history->reason, $history->xp, Carbon::parse($history->earned_on)->toDateString()])->all());

        $checkIn = $this->attend('2026-05-13', $this->yeoksamCenterUser);
        $this->assertFalse($checkIn->reward->isRewarded());
        $this->getGrowth()->assertJsonPath('data.xp', 80)->assertJsonPath('data.today_xp', 30);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점을_옮기면_출석은_처음부터_세고_경험치와_칭호는_유지하며_홈과_마이가_같다()
    {
        $this->attendDays($this->weekDates('2026-05-04'));
        $this->travelTo(Carbon::parse('2026-05-11 09:00:00'));
        $this->user->update(['center_id' => $this->yeoksam->id]);

        $this->getGrowth()
            ->assertJsonPath('data.attendance_count', 0)
            ->assertJsonPath('data.this_week_attendance_count', 0)
            ->assertJsonPath('data.streak_weeks', 0)
            ->assertJsonPath('data.xp', 30)
            ->assertJsonPath('data.xp_title', MemberTitle::HELLINI);
        $this->json('get', '/api/mypage')->assertJsonPath('data.check_in_count', 0);

        $this->attend('2026-05-11', $this->yeoksamCenterUser);

        $this->getGrowth()->assertJsonPath('data.attendance_count', 1)->assertJsonPath('data.xp', 40);
        $this->json('get', '/api/mypage')->assertJsonPath('data.check_in_count', 1);

        // 다시 등록해도 같은 지점의 예전 출석은 이어서 센다
        $this->user->update(['center_id' => $this->gangnam->id]);
        $this->centerUser->delete();
        CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        $this->getGrowth()->assertJsonPath('data.attendance_count', 3);
        $this->json('get', '/api/mypage')->assertJsonPath('data.check_in_count', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_날_다른_지점에_먼저_출석해도_그_지점의_연속_보너스는_받는다()
    {
        $this->attendDays([...$this->weekDates('2026-05-04'), ...$this->weekDates('2026-05-11', 2)], $this->yeoksamCenterUser);
        $this->attend('2026-05-13');

        $checkIn = $this->attend('2026-05-13', $this->yeoksamCenterUser);

        $this->assertEquals(0, $checkIn->reward->checkInXp);
        $this->assertEquals(2, $checkIn->reward->bonusWeeks);
        // 출석 6일 + 2주 보너스
        $this->getGrowth()->assertJsonPath('data.xp', 60 + MemberGrowth::STREAK_BONUS_XP[2]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 복귀_출석은_모든_지점의_출석으로_판단한다()
    {
        $this->attend('2026-05-04', $this->yeoksamCenterUser);
        $this->attend('2026-05-18');

        $this->assertFalse($this->attend('2026-05-19', $this->yeoksamCenterUser)->reward->isReturn);
    }
}
