<?php

namespace Tests\Feature;

use App\Enums\LessonStatus;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Lesson;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;

/*
 * 16 마이와 탈퇴: 회원앱 마이의 숫자 칸 (총 출석, 총 PT). 지금 센터 명부 행만 센다 (정해야할것 16-3).
 * Figma 수정본(12-04) 마이는 연속 출석일 대신 회원 성장의 주 단위 연속('2주 연속')을 쓴다 (GrowthTest).
 * 마이 화면 "총 출석 68", "총 PT 42" 를 예시 값으로 쓰고 2026년 5월 20일 22:00 을 지금으로 둔다 (오늘 출석 19:42 이 지난 뒤).
 * 트레이너 마이는 새 API 가 없어 06 TrainersTest(내 프로필, 회원 거부), ReviewsTest(리뷰 요약)가 화면 값을 확인한다
 */
class MypageTest extends BaseTestCase
{
    private Center $gangnam;

    private Center $yeoksam;

    // 로그인한 회원 이지훈의 지금 센터(강남점) 명부 행
    private CenterUser $centerUser;

    // 헬스장을 바꾸기 전 다니던 역삼점 명부 행
    private CenterUser $yeoksamCenterUser;

    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-20 22:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점']);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id, 'joined_on' => '2025-01-02']);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'joined_on' => '2025-09-01']);
        $this->trainer = Trainer::factory()->create(['name' => '김민수']);
    }

    private function getMypage()
    {
        return $this->json('get', '/api/mypage');
    }

    // 그 명부 행이 며칠 전(0 은 오늘) 19:42 에 입장해 21:08 에 퇴장한 출석
    private function createCheckIns(CenterUser $centerUser, array $daysAgoList): void
    {
        foreach ($daysAgoList as $daysAgo) {
            CheckIn::factory()->for($centerUser)->daysAgo($daysAgo)->create();
        }
    }

    // 이용권 시작 다음 날부터 하루에 한 번 19:00 에 시작해 58분 뒤에 끝낸 완료 수업
    private function createCompletedLessons(PtTicket $ptTicket, int $count): void
    {
        foreach (range(1, $count) as $round) {
            $startedAt = Carbon::parse($ptTicket->started_on)->addDays($round)->setTime(19, 0);

            Lesson::factory()->for($ptTicket)->create([
                'round' => $round,
                'scheduled_started_at' => $startedAt->format('Y-m-d H:i:s'),
                'scheduled_ended_at' => $startedAt->copy()->addHour()->format('Y-m-d H:i:s'),
                'started_at' => $startedAt->format('Y-m-d H:i:s'),
                'ended_at' => $startedAt->copy()->addMinutes(58)->format('Y-m-d H:i:s'),
                'status' => LessonStatus::COMPLETED,
            ]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_마이에서_지금_센터의_총_출석_수를_조회할_수_있다()
    {
        // 강남점 68회
        $this->createCheckIns($this->centerUser, [...range(1, 12), ...range(14, 69)]);
        // 헬스장을 바꾸기 전 역삼점 출석은 세지 않는다
        $this->createCheckIns($this->yeoksamCenterUser, [13, 200]);

        $this->getMypage()
            ->assertStatus(200)
            ->assertJsonPath('data.check_in_count', 68)
            ->assertJsonMissingPath('data.consecutive_check_in_days')
            ->assertJsonPath('data.completed_lesson_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_마이에서_완료한_PT_수를_조회할_수_있다()
    {
        // 지난 이용권 30회 (만료, 모두 완료)
        $pastTicket = PtTicket::factory()->for($this->centerUser)->expired()->create(['trainer_id' => $this->trainer->id, 'name' => 'PT 30회', 'lesson_count' => 30]);
        $this->createCompletedLessons($pastTicket, 30);

        // 지금 이용권 완료 12회. 예정, 진행 중, 취소 수업은 세지 않는다
        $currentTicket = PtTicket::factory()->for($this->centerUser)->create([
            'trainer_id' => $this->trainer->id,
            'name' => '여름맞이 특가 PT 30회권',
            'lesson_count' => 30,
            'started_on' => today()->subMonths(2)->toDateString(),
            'expired_on' => today()->addMonths(2)->toDateString(),
        ]);
        $this->createCompletedLessons($currentTicket, 12);
        Lesson::factory()->for($currentTicket)->create(['round' => 13]);
        Lesson::factory()->for($currentTicket)->inProgress()->create(['round' => 13]);
        Lesson::factory()->for($currentTicket)->canceled()->create(['round' => 14]);

        // 다른 센터 명부 행의 수업은 세지 않는다
        $yeoksamTicket = PtTicket::factory()->for($this->yeoksamCenterUser)->expired()->create(['trainer_id' => $this->trainer->id]);
        $this->createCompletedLessons($yeoksamTicket, 5);

        $this->getMypage()->assertStatus(200)->assertJsonPath('data.completed_lesson_count', 42);

        // 이용권을 지우거나 환불해도 완료한 수업은 그대로 센다
        $pastTicket->delete();
        $currentTicket->update(['refunded_at' => now()->format('Y-m-d H:i:s')]);

        $this->getMypage()->assertStatus(200)->assertJsonPath('data.completed_lesson_count', 42);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 출석이_없으면_마이의_총_출석은_0이다()
    {
        $this->createCheckIns($this->centerUser, [2, 3, 4]);

        $this->getMypage()->assertStatus(200)->assertJsonPath('data.check_in_count', 3);

        CheckIn::query()->delete();

        $this->getMypage()->assertStatus(200)->assertJsonPath('data.check_in_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터를_고르지_않은_회원은_마이를_조회할_수_없다()
    {
        $this->user->update(['center_id' => null]);

        $this->getMypage()->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);

        // 지금 센터에 이어진 명부 행이 없어도 같다
        $this->user->update(['center_id' => Center::factory()->create()->id]);

        $this->getMypage()->assertStatus(403)->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_마이를_조회할_수_없다()
    {
        $this->actingAs($this->trainer)
            ->getMypage()
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }
}
