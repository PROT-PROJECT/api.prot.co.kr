<?php

namespace Tests\Feature;

use App\Enums\UserStatus;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use Tests\BaseTestCase;

/*
 * UserStatus (00 구조.md, 11 계산 기준). EXPIRED, EXPIRING, DORMANT(대표), NEW(트레이너), ACTIVE 순으로 먼저 맞는 값이다.
 * 마지막 방문은 마지막 체크인 날(04 CheckIn checked_in_on)이고, 체크인이 없으면 가입일(joined_on)이다
 */
class UserStatusTest extends BaseTestCase
{
    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->trainer = Trainer::factory()->create();
    }

    private function createCenterUser(int $joinedDaysAgo = 0): CenterUser
    {
        return CenterUser::factory()->create(['joined_on' => today()->subDays($joinedDaysAgo)->toDateString()]);
    }

    private function connectTrainer(CenterUser $centerUser, int $connectedDaysAgo = 30): TrainerUser
    {
        return TrainerUser::factory()->create([
            'trainer_id' => $this->trainer->id,
            'center_user_id' => $centerUser->id,
            'created_at' => now()->subDays($connectedDaysAgo),
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준_살아_있는_회원권과_PT_이용권이_없으면_만료다()
    {
        $neverBought = $this->createCenterUser();

        $expired = $this->createCenterUser();
        Membership::factory()->for($expired)->expired()->create();

        $refunded = $this->createCenterUser();
        Membership::factory()->for($refunded)->refunded()->create();
        PtTicket::factory()->for($refunded)->refunded()->create();

        // 12회를 모두 완료한 12회 이용권 (대표 회원 표 "12/12 완료")
        $exhausted = $this->createCenterUser();
        $ticket = PtTicket::factory()->for($exhausted)->create(['lesson_count' => 12]);
        Lesson::factory()->for($ticket)->completed()->count(12)->create();

        foreach ([$neverBought, $expired, $refunded, $exhausted] as $centerUser) {
            $this->assertEquals(UserStatus::EXPIRED, $centerUser->getUserStatus());
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준_끝나는_날까지_7일_이하면_만료_임박이다()
    {
        $endsInSevenDays = $this->createCenterUser();
        Membership::factory()->for($endsInSevenDays)->endingInDays(7)->create();

        $endsInEightDays = $this->createCenterUser();
        Membership::factory()->for($endsInEightDays)->endingInDays(8)->create();

        $ticketExpiresInSevenDays = $this->createCenterUser();
        PtTicket::factory()->for($ticketExpiresInSevenDays)->expiringInDays(7)->create();

        $this->assertEquals(UserStatus::EXPIRING, $endsInSevenDays->getUserStatus());
        $this->assertEquals(UserStatus::ACTIVE, $endsInEightDays->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRING, $ticketExpiresInSevenDays->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준_끝나는_회원권_뒤에_시작_전_재등록분이_있으면_만료_임박이_아니다()
    {
        $renewed = $this->createCenterUser();
        Membership::factory()->for($renewed)->endingInDays(3)->create();
        Membership::factory()->for($renewed)->notStarted()->create();

        // 환불한 재등록분은 넣지 않는다
        $refundedRenewal = $this->createCenterUser();
        Membership::factory()->for($refundedRenewal)->endingInDays(3)->create();
        Membership::factory()->for($refundedRenewal)->notStarted()->refunded()->create();

        $this->assertEquals(UserStatus::ACTIVE, $renewed->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRING, $refundedRenewal->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준_마지막_방문이_14일_이상_지나면_휴면이다()
    {
        $fourteenDays = $this->createCenterUser(14);
        Membership::factory()->for($fourteenDays)->create();

        $thirteenDays = $this->createCenterUser(13);
        Membership::factory()->for($thirteenDays)->create();

        $this->assertEquals(UserStatus::DORMANT, $fourteenDays->getUserStatus());
        $this->assertEquals(UserStatus::ACTIVE, $thirteenDays->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준_체크인이_있으면_가입일_대신_마지막_체크인_날로_휴면을_본다()
    {
        // 100일 전 가입. 마지막 체크인이 14일 전이면 휴면, 13일 전이면 이용중이다
        $checkedInFourteenDaysAgo = $this->createCenterUser(100);
        Membership::factory()->for($checkedInFourteenDaysAgo)->create();
        CheckIn::factory()->for($checkedInFourteenDaysAgo)->daysAgo(30)->create();
        CheckIn::factory()->for($checkedInFourteenDaysAgo)->daysAgo(14)->create();

        $checkedInThirteenDaysAgo = $this->createCenterUser(100);
        Membership::factory()->for($checkedInThirteenDaysAgo)->create();
        CheckIn::factory()->for($checkedInThirteenDaysAgo)->daysAgo(13)->create();

        // 오늘 체크인하고 퇴장하지 않았다
        $checkedInToday = $this->createCenterUser(100);
        PtTicket::factory()->for($checkedInToday)->create();
        CheckIn::factory()->for($checkedInToday)->create();

        $this->assertEquals(UserStatus::DORMANT, $checkedInFourteenDaysAgo->getUserStatus());
        $this->assertEquals(UserStatus::ACTIVE, $checkedInThirteenDaysAgo->getUserStatus());
        $this->assertEquals(UserStatus::ACTIVE, $checkedInToday->getUserStatus());

        // 목록 거르기와 같이 읽은 값도 같은 기준이다
        $this->assertEquals([$checkedInFourteenDaysAgo->id], CenterUser::query()->whereUserStatus(UserStatus::DORMANT)->pluck('id')->all());
        $this->assertEquals(
            [$checkedInThirteenDaysAgo->id, $checkedInToday->id],
            CenterUser::query()->whereUserStatus(UserStatus::ACTIVE)->orderBy('id')->pluck('id')->all()
        );

        $loaded = CenterUser::query()->withUserStatusValues()->orderBy('id')->get();
        $this->assertEquals(
            [UserStatus::DORMANT, UserStatus::ACTIVE, UserStatus::ACTIVE],
            $loaded->map(fn (CenterUser $centerUser) => $centerUser->getUserStatus())->all()
        );
        $this->assertEquals(today()->subDays(14)->toDateString(), $loaded->first()->last_checked_in_on);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준은_만료_임박을_휴면보다_먼저_본다()
    {
        $expiringAndDormant = $this->createCenterUser(30);
        Membership::factory()->for($expiringAndDormant)->endingInDays(3)->create();

        $this->assertEquals(UserStatus::EXPIRING, $expiringAndDormant->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준에는_신규가_나오지_않는다()
    {
        // 오늘 가입하고 트레이너와 오늘 이어져 완료 수업이 없어도 대표 기준은 이용중이다
        $centerUser = $this->createCenterUser();
        $ticket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $this->trainer->id]);
        Lesson::factory()->for($ticket)->create();
        $this->connectTrainer($centerUser, 0);

        $this->assertEquals(UserStatus::ACTIVE, $centerUser->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_기준_이어진_지_7일_이하이고_완료_수업이_없으면_신규다()
    {
        $scheduledOnly = $this->createCenterUser();
        $ticket = PtTicket::factory()->for($scheduledOnly)->create(['trainer_id' => $this->trainer->id]);
        Lesson::factory()->for($ticket)->create();
        $newConnection = $this->connectTrainer($scheduledOnly, 0);

        $completedOne = $this->createCenterUser();
        $ticket = PtTicket::factory()->for($completedOne)->create(['trainer_id' => $this->trainer->id]);
        Lesson::factory()->for($ticket)->completed()->create();
        $completedConnection = $this->connectTrainer($completedOne, 0);

        $sevenDays = $this->createCenterUser();
        PtTicket::factory()->for($sevenDays)->create(['trainer_id' => $this->trainer->id]);
        $sevenDaysConnection = $this->connectTrainer($sevenDays, 7);

        $eightDays = $this->createCenterUser();
        PtTicket::factory()->for($eightDays)->create(['trainer_id' => $this->trainer->id]);
        $eightDaysConnection = $this->connectTrainer($eightDays, 8);

        $this->assertEquals(UserStatus::NEW, $newConnection->getUserStatus());
        $this->assertEquals(UserStatus::ACTIVE, $completedConnection->getUserStatus());
        $this->assertEquals(UserStatus::NEW, $sevenDaysConnection->getUserStatus());
        $this->assertEquals(UserStatus::ACTIVE, $eightDaysConnection->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_기준_다른_트레이너와_완료한_수업은_신규_판단에_넣지_않는다()
    {
        $centerUser = $this->createCenterUser();
        $otherTrainerTicket = PtTicket::factory()->for($centerUser)->create();
        Lesson::factory()->for($otherTrainerTicket)->completed()->create();
        $connection = $this->connectTrainer($centerUser, 0);

        $this->assertEquals(UserStatus::NEW, $connection->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_기준에는_휴면이_나오지_않고_만료와_만료_임박은_대표_기준과_같다()
    {
        // 14일 넘게 방문하지 않아도 트레이너 기준은 이용중이다
        $dormant = $this->createCenterUser(30);
        Membership::factory()->for($dormant)->create();
        $dormantConnection = $this->connectTrainer($dormant);

        $expiring = $this->createCenterUser();
        Membership::factory()->for($expiring)->endingInDays(3)->create();
        // 신규 조건도 맞지만 만료 임박을 먼저 본다
        $expiringConnection = $this->connectTrainer($expiring, 0);

        $expired = $this->createCenterUser();
        $expiredConnection = $this->connectTrainer($expired, 0);

        $this->assertEquals(UserStatus::ACTIVE, $dormantConnection->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRING, $expiringConnection->getUserStatus());
        $this->assertEquals(UserStatus::EXPIRED, $expiredConnection->getUserStatus());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_기준_상태_거르기와_행의_상태가_같은_기준이다()
    {
        $expired = $this->createCenterUser();

        $expiring = $this->createCenterUser();
        Membership::factory()->for($expiring)->endingInDays(5)->create();

        $dormant = $this->createCenterUser(20);
        Membership::factory()->for($dormant)->create();

        $active = $this->createCenterUser(1);
        PtTicket::factory()->for($active)->create();

        $expected = [
            UserStatus::EXPIRED => $expired->id,
            UserStatus::EXPIRING => $expiring->id,
            UserStatus::DORMANT => $dormant->id,
            UserStatus::ACTIVE => $active->id,
        ];

        foreach ($expected as $status => $centerUserId) {
            $filtered = CenterUser::query()->whereUserStatus($status)->withUserStatusValues()->get();

            $this->assertEquals([$centerUserId], $filtered->pluck('id')->all(), $status);
            // 같이 읽은 값으로 계산해도, 따로 계산해도 거른 값과 같다
            $this->assertEquals($status, $filtered->first()->getUserStatus());
            $this->assertEquals($status, CenterUser::find($centerUserId)->getUserStatus());
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_기준_상태_거르기와_행의_상태가_같은_기준이다()
    {
        $expired = $this->connectTrainer($this->createCenterUser(), 0);

        $expiringCenterUser = $this->createCenterUser();
        PtTicket::factory()->for($expiringCenterUser)->expiringInDays(5)->create(['trainer_id' => $this->trainer->id]);
        $expiring = $this->connectTrainer($expiringCenterUser);

        $newCenterUser = $this->createCenterUser(20);
        PtTicket::factory()->for($newCenterUser)->create(['trainer_id' => $this->trainer->id]);
        $new = $this->connectTrainer($newCenterUser, 2);

        $activeCenterUser = $this->createCenterUser(20);
        $ticket = PtTicket::factory()->for($activeCenterUser)->create(['trainer_id' => $this->trainer->id]);
        Lesson::factory()->for($ticket)->completed()->create();
        $active = $this->connectTrainer($activeCenterUser, 2);

        $expected = [
            UserStatus::EXPIRED => $expired->id,
            UserStatus::EXPIRING => $expiring->id,
            UserStatus::NEW => $new->id,
            UserStatus::ACTIVE => $active->id,
        ];

        foreach ($expected as $status => $trainerUserId) {
            $filtered = TrainerUser::query()->whereUserStatus($status)->withUserStatusValues()->get();

            $this->assertEquals([$trainerUserId], $filtered->pluck('id')->all(), $status);
            $this->assertEquals($status, $filtered->first()->getUserStatus());
            $this->assertEquals($status, TrainerUser::find($trainerUserId)->getUserStatus());
        }
    }
}
