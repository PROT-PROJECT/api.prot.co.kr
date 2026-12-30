<?php

namespace Tests\Feature;

use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\CheckInRetention;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesConversations;

/*
 * 탈퇴한 회원의 출석 분리 보관 (사용자 지시 12-31): 탈퇴하고 7일 뒤 개인정보를 지울 때 지점마다 이름과 입장, 퇴장 시각만 옮기고 원본은 지운다.
 * 보관 기간(config retention.check_in_days)이 지나면 check-ins:purge-retained 가 지운다. 지금은 2026-05-12 15:00 이다 (CreatesConversations)
 */
class CheckInRetentionTest extends BaseTestCase
{
    use CreatesConversations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpConversationPeople();
    }

    private function withdraw(User $user, int $daysAgo): void
    {
        $user->delete();
        $user->newQueryWithoutScopes()->whereKey($user->id)->update(['deleted_at' => now()->subDays($daysAgo)]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴하고_7일이_지나면_지점마다_이름과_시각만_옮기고_원본을_지운다()
    {
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id, 'name' => '이지훈 선릉']);
        CheckIn::factory()->for($this->leeJihoon)->at(Carbon::parse('2026-05-10 09:00:00'), Carbon::parse('2026-05-10 10:30:00'))->create();
        CheckIn::factory()->for($this->leeJihoon)->at(Carbon::parse('2026-05-11 09:00:00'))->create();
        CheckIn::factory()->for($seolleungCenterUser)->at(Carbon::parse('2026-05-09 18:00:00'), Carbon::parse('2026-05-10 00:00:00'))->autoCheckedOut()->create();
        $otherCenterUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->other->id]);
        $otherCheckIn = CheckIn::factory()->for($otherCenterUser)->at(Carbon::parse('2026-05-10 09:00:00'), Carbon::parse('2026-05-10 10:00:00'))->create();
        $this->withdraw($this->user, 8);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $this->assertEquals(0, CheckIn::query()->whereIn('center_user_id', [$this->leeJihoon->id, $seolleungCenterUser->id])->count());
        $this->assertModelExists($otherCheckIn);
        $kept = CheckInRetention::query()->orderBy('checked_in_at')->get()
            ->map(fn (CheckInRetention $row) => [$row->center_id, $row->name, $row->checked_in_at, $row->checked_out_at])->all();
        $this->assertEquals([
            [$this->seolleung->id, '이지훈 선릉', '2026-05-09 18:00:00', null],
            [$this->gangnam->id, $this->leeJihoon->name, '2026-05-10 09:00:00', '2026-05-10 10:30:00'],
            [$this->gangnam->id, $this->leeJihoon->name, '2026-05-11 09:00:00', null],
        ], $kept);
        $this->assertFalse(Schema::hasColumn('check_in_retentions', 'user_id'));
        $this->assertFalse(Schema::hasColumn('check_in_retentions', 'center_user_id'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 복구_기간_안의_탈퇴는_출석을_그대로_둔다()
    {
        $checkIn = CheckIn::factory()->for($this->leeJihoon)->create();
        $this->withdraw($this->user, 6);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $this->assertModelExists($checkIn);
        $this->assertEquals(0, CheckInRetention::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_개인정보를_지운_회원의_남은_출석도_분리_보관한다()
    {
        $checkIn = CheckIn::factory()->for($this->leeJihoon)->at(Carbon::parse('2026-05-10 09:00:00'), Carbon::parse('2026-05-10 10:00:00'))->create();
        $this->withdraw($this->user, 30);
        $this->user->newQueryWithoutScopes()->whereKey($this->user->id)->update(['name' => '알 수 없음', 'personal_info_erased_at' => now()->subDays(20)->format('Y-m-d H:i:s')]);

        $this->artisan('accounts:erase-withdrawn')->assertExitCode(0);

        $this->assertModelMissing($checkIn);
        $this->assertEquals([[$this->gangnam->id, $this->leeJihoon->name, '2026-05-10 09:00:00', '2026-05-10 10:00:00']], CheckInRetention::query()->get()
            ->map(fn (CheckInRetention $row) => [$row->center_id, $row->name, $row->checked_in_at, $row->checked_out_at])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다시_옮겨도_두_번_쌓이지_않는다()
    {
        CheckIn::factory()->for($this->leeJihoon)->create();

        CheckInRetention::separate([$this->leeJihoon->id]);
        CheckInRetention::separate([$this->leeJihoon->id]);

        $this->assertEquals(1, CheckInRetention::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 보관_기간이_지난_것만_매일_지운다()
    {
        config(['retention.check_in_days' => 30]);
        $row = fn (string $archivedAt) => CheckInRetention::query()->create([
            'center_id' => $this->gangnam->id, 'name' => '이지훈', 'checked_in_at' => '2026-01-01 09:00:00', 'archived_at' => $archivedAt,
        ]);
        $expired = $row(now()->subDays(31)->format('Y-m-d H:i:s'));
        $kept = $row(now()->subDays(29)->format('Y-m-d H:i:s'));

        $this->artisan('check-ins:purge-retained')->assertExitCode(0);

        $this->assertModelMissing($expired);
        $this->assertModelExists($kept);
        $this->assertSame(365, (int) (require base_path('config/retention.php'))['check_in_days']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 분리해도_마지막_방문일은_명부에_남아_휴면으로_바뀌지_않는다()
    {
        $this->leeJihoon->update(['joined_on' => now()->subMonths(2)->toDateString()]);
        CheckIn::factory()->for($this->leeJihoon)->at(now()->subDays(9), null)->create();
        CheckIn::factory()->for($this->leeJihoon)->at(now()->subDays(3), null)->create();
        $dormantDate = CenterUser::getDormantDate()->toDateString();
        $this->assertFalse($this->leeJihoon->fresh()->getLastVisitedOn()->lte($dormantDate));
        $before = $this->leeJihoon->fresh()->getLastVisitedOn()->toDateString();

        CheckInRetention::separate([$this->leeJihoon->id]);

        $fresh = $this->leeJihoon->fresh();
        $this->assertSame(now()->subDays(3)->toDateString(), Carbon::parse($fresh->last_visited_on)->toDateString());
        $this->assertSame($before, $fresh->getLastVisitedOn()->toDateString());
        $this->assertSame(0, CenterUser::query()->whereKey($fresh->id)->whereLastVisitedOnOrBefore($dormantDate)->count());
        $this->assertSame(1, CenterUser::query()->whereKey($fresh->id)->whereLastVisitedOnOrBefore(now()->toDateString())->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 오래전에_마지막으로_방문한_회원은_분리_뒤에도_휴면이다()
    {
        $this->leeJihoon->update(['joined_on' => now()->subMonths(6)->toDateString()]);
        CheckIn::factory()->for($this->leeJihoon)->at(now()->subDays(40), null)->create();

        CheckInRetention::separate([$this->leeJihoon->id]);

        $this->assertSame(1, CenterUser::query()->whereKey($this->leeJihoon->id)->whereLastVisitedOnOrBefore(CenterUser::getDormantDate()->toDateString())->count());
        $this->assertTrue($this->leeJihoon->fresh()->getLastVisitedOn()->lte(CenterUser::getDormantDate()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 마지막_방문일은_보관_기간이_지나면_지운다()
    {
        config(['retention.check_in_days' => 30]);
        $this->leeJihoon->update(['last_visited_on' => now()->subDays(31)->toDateString()]);
        $other = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'last_visited_on' => now()->subDays(29)->toDateString()]);

        $this->artisan('check-ins:purge-retained')->assertExitCode(0);

        $this->assertNull($this->leeJihoon->fresh()->last_visited_on);
        $this->assertNotNull($other->fresh()->last_visited_on);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 보관_일수가_잘못되면_지우지_않고_실패한다()
    {
        $row = CheckInRetention::query()->create(['center_id' => $this->gangnam->id, 'name' => '이지훈', 'checked_in_at' => '2026-01-01 09:00:00', 'archived_at' => now()->format('Y-m-d H:i:s')]);

        foreach (['abc', '0', '-5', '1.5'] as $bad) {
            config(['retention.check_in_days' => $bad]);
            $this->artisan('check-ins:purge-retained')->assertExitCode(1);
            $this->assertModelExists($row);
        }

        // 비어 있거나 없으면 기본 365일이라 방금 보관한 것은 지우지 않는다
        foreach (['', null] as $unset) {
            config(['retention.check_in_days' => $unset]);
            $this->artisan('check-ins:purge-retained')->assertExitCode(0);
            $this->assertModelExists($row);
        }
    }
}
