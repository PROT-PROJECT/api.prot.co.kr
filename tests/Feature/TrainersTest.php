<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonSatisfaction;
use App\Enums\PtBookingStatus;
use App\Enums\TrainerSpecialty;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerCertificate;
use App\Models\TrainerProfile;
use App\Models\TrainerUser;
use App\Utils\Constants;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 06 트레이너 프로필과 리뷰의 회원 트레이너 전체 탐색, 검색, 검색필터, 등록한 트레이너, 트레이너 프로필과 트레이너 내 프로필.
 * 2026년 5월 13일(수) 10시를 지금으로 둔다. 회원 이지훈(로그인한 user)은 강남점을 다닌다
 */
class TrainersTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Center $seolleung;

    private CenterUser $leeJihoon;

    // 강남점 ACTIVE 와 짐무드 선릉점 ACTIVE, 8년차 재활
    private Trainer $kimMinsu;

    // 강남점 ACTIVE, 5년차 다이어트
    private Trainer $leeJiwon;

    // 강남점 ACTIVE, 4년차 스트레칭/요가, 대표 사진 없음
    private Trainer $dohyun;

    // 강남점 ACTIVE, 가입하고 아직 고치지 않은 프로필
    private Trainer $parkJungho;

    // 강남점 휴직, 강남점 퇴사, 짐무드 선릉점만 ACTIVE, 강남점 ACTIVE 인데 탈퇴한 트레이너
    private Trainer $noSumin;

    private Trainer $joHyunwoo;

    private Trainer $jungDoyun;

    private Trainer $withdrawnTrainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE], [
            'career_started_year' => 2019,
            'specialties' => [TrainerSpecialty::REHAB],
            'introduction' => '8년차 트레이너 김민수입니다. 하체 재활과 통증 케어를 전문으로 합니다.',
            'one_line_introduction' => '튼튼한 하체를 만들어드릴게요',
        ]);
        $this->leeJiwon = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2022, 'specialties' => [TrainerSpecialty::DIET]]);
        $this->dohyun = $this->createTrainer('도현', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2023, 'specialties' => [TrainerSpecialty::STRETCHING_YOGA]]);
        $this->parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $this->noSumin = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE], ['career_started_year' => 2020]);
        $this->joHyunwoo = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED], ['career_started_year' => 2020]);
        $this->jungDoyun = $this->createTrainer('정도윤', [$this->seolleung->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2020]);
        $this->withdrawnTrainer = $this->createTrainer('장인범', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2020]);
        $this->withdrawnTrainer->delete();
    }

    private function getTrainers(array $data = [])
    {
        return $this->actingAs($this->user)->json('get', '/api/trainers', $data);
    }

    private function getTrainerNames(array $data = []): array
    {
        return collect($this->getTrainers(['per_page' => 50, ...$data])->assertStatus(200)->json('data'))->pluck('name')->all();
    }

    private function getTrainer(Trainer $trainer)
    {
        return $this->actingAs($this->user)->json('get', "/api/trainers/{$trainer->id}");
    }


    // 그 트레이너의 그 시각 예정 수업 (센터와 상관없이 바쁜 시간이다)
    private function createScheduledLesson(Trainer $trainer, string $scheduledStartedAt, ?Center $center = null): Lesson
    {
        $centerUser = $this->createCenterUser(($center ?? $this->gangnam)->id, '정태우');
        $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $trainer->id]);

        return Lesson::factory()->for($ptTicket)->create([
            'scheduled_started_at' => $scheduledStartedAt,
            'scheduled_ended_at' => Carbon::parse($scheduledStartedAt)->addHour()->format('Y-m-d H:i:s'),
        ]);
    }

    private function link(Trainer $trainer, ?CenterUser $centerUser = null): TrainerUser
    {
        return TrainerUser::factory()->byCode()->create(['trainer_id' => $trainer->id, 'center_user_id' => ($centerUser ?? $this->leeJihoon)->id]);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 전체 탐색, 검색, 검색필터, 등록한 트레이너
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터에서_활동중인_트레이너_목록을_조회할_수_있다()
    {
        // 휴직, 퇴사, 다른 센터 트레이너, 탈퇴한 트레이너는 나오지 않는다. 리뷰가 모두 없어 id 순이다
        $response = $this->getTrainers()->assertStatus(200);

        $this->assertEquals(['김민수', '이지원', '도현', '박정호'], collect($response->json('data'))->pluck('name')->all());
        $response->assertJsonPath('meta.total', 4);

        // 트레이너에게도 연락처, 트레이너 코드는 내려주지 않는다 (정해야할것 00-19)
        $row = $response->json('data.0');
        $this->assertArrayNotHasKey('contact', $row);
        $this->assertArrayNotHasKey('trainer_code', $row);
        $this->assertArrayNotHasKey('centers', $row);

        // 페이지를 나눈다 (검색필터 "N명 결과 보기" 는 per_page 1 의 meta.total)
        $this->getTrainers(['per_page' => 3, 'page' => 2])->assertStatus(200)->assertJsonPath('data.0.name', '박정호')->assertJsonPath('meta.total', 4);
        $this->getTrainers(['per_page' => 1])->assertStatus(200)->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 4);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이름으로_트레이너를_검색할_수_있다()
    {
        foreach (['김다은', '김태성', '김지원'] as $name) {
            $this->createTrainer($name, [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        }

        $this->assertEqualsCanonicalizing(['김민수', '김다은', '김태성', '김지원'], $this->getTrainerNames(['word' => '김']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_전문분야로_트레이너를_거를_수_있다()
    {
        $this->assertEquals(['김민수'], $this->getTrainerNames(['specialties' => [TrainerSpecialty::REHAB]]));

        // 분야를 여러 개 고르면 그중 하나라도 가진 트레이너가 나온다 (분야 칩, 검색필터 전문분야)
        $this->assertEqualsCanonicalizing(['김민수', '도현'], $this->getTrainerNames(['specialties' => [TrainerSpecialty::REHAB, TrainerSpecialty::STRETCHING_YOGA]]));

        // 여러 분야를 가진 트레이너도 그 분야로 나오고, 고른 분야를 여러 개 가져도 한 번만 나온다. 전문분야가 빈 트레이너(박정호)는 어느 분야에도 나오지 않는다
        $this->leeJiwon->trainerProfile->update(['specialties' => [TrainerSpecialty::DIET, TrainerSpecialty::REHAB]]);
        $this->assertEquals(['김민수', '이지원'], $this->getTrainerNames(['specialties' => [TrainerSpecialty::REHAB]]));
        $this->assertEqualsCanonicalizing(['김민수', '이지원'], $this->getTrainerNames(['specialties' => [TrainerSpecialty::DIET, TrainerSpecialty::REHAB]]));
        $this->assertEquals([], $this->getTrainerNames(['specialties' => [TrainerSpecialty::CROSSFIT]]));

        $this->getTrainers(['specialties' => ['WRONG']])->assertStatus(422)->assertJsonValidationErrors('specialties.0');
        $this->getTrainers(['specialties' => [TrainerSpecialty::REHAB, TrainerSpecialty::REHAB]])->assertStatus(422)->assertJsonValidationErrors('specialties.0');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_경력_구간으로_트레이너를_거를_수_있다()
    {
        // 2026년 기준 1년차 2026, 3년차 2024, 7년차 2020 (김민수 8년차 2019, 이지원 5년차, 도현 4년차)
        $this->createTrainer('김다은', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2024]);
        $this->createTrainer('김지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2026]);
        $this->createTrainer('김태성', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2020]);

        $this->assertEquals(['김다은', '김지원'], $this->getTrainerNames(['career_range' => 'one_to_three']));
        $this->assertEquals(['이지원', '도현', '김태성'], $this->getTrainerNames(['career_range' => 'four_to_seven']));
        $this->assertEquals(['김민수'], $this->getTrainerNames(['career_range' => 'eight_or_more']));

        // 경력이 빈 트레이너(박정호)는 어느 구간에도 나오지 않는다
        $names = collect(array_keys(TrainerProfile::CAREER_RANGES))->flatMap(fn (string $careerRange) => $this->getTrainerNames(['career_range' => $careerRange]));
        $this->assertNotContains('박정호', $names);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약_가능_시간으로_트레이너를_거를_수_있다()
    {
        // 김민수 강남점 수 16:00 ~ 20:00. 오늘 18:00 은 선릉점 수업이 있어 바쁘다 (트레이너는 같은 시각에 두 센터에 있을 수 없다)
        $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, Weekday::WED, '16:00', '20:00');
        $this->createScheduledLesson($this->kimMinsu, '2026-05-13 18:00:00', $this->seolleung);
        // 선릉점 가능시간은 강남점 목록에 들지 않는다
        $this->createWeeklyAvailability($this->kimMinsu, $this->seolleung, Weekday::THU, '17:00', '20:00');
        // 이지원은 오전 칸만 있다. 도현, 박정호는 가능시간이 없다
        $this->createWeeklyAvailability($this->leeJiwon, $this->gangnam, Weekday::THU, '08:00', '12:00');

        $rows = collect($this->getTrainers(['start_hour' => 17, 'end_hour' => 21])->assertStatus(200)->json('data'));

        $this->assertEquals(['김민수'], $rows->pluck('name')->all());
        // 17:00 이상 21:00 미만에 시작하는 칸만 있다. 오늘부터 14일이라 다음 주 수요일(5월 20일) 17:00 까지 앞 3개가 나온다
        $this->assertEquals(['2026-05-13 17:00:00', '2026-05-13 19:00:00', '2026-05-20 17:00:00'], $rows[0]['next_slots']);

        // 끝 시각 24 는 그날 마지막 칸까지 받는다. 이지원 오전 칸은 6 ~ 12 시 조건에 나온다
        $this->assertEquals(['김민수'], $this->getTrainerNames(['start_hour' => 19, 'end_hour' => 24]));
        $this->assertEquals(['이지원'], $this->getTrainerNames(['start_hour' => 6, 'end_hour' => 12]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약_가능_시간의_시작만_보내면_목록을_조회할_수_없다()
    {
        $this->getTrainers(['start_hour' => 17])->assertStatus(422)->assertJsonValidationErrors('end_hour');
        $this->getTrainers(['end_hour' => 21])->assertStatus(422)->assertJsonValidationErrors('start_hour');
        $this->getTrainers(['start_hour' => 17, 'end_hour' => 17])->assertStatus(422)->assertJsonValidationErrors('end_hour');
        $this->getTrainers(['start_hour' => 18, 'end_hour' => 17])->assertStatus(422)->assertJsonValidationErrors('end_hour');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_만족_회원_많은순으로_트레이너를_볼_수_있다()
    {
        // 이지원은 두 회원이 좋아요. 김민수는 같은 회원(이지훈)이 강남점, 선릉점 명부로 여러 번 좋아요라 한 명이고, 아쉬워요와 앱과 이어지지 않은 명부의 좋아요는 세지 않는다
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $this->createSatisfactions($this->leeJiwon, $this->leeJihoon, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->leeJiwon, $parkJiyoung, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->kimMinsu, $this->leeJihoon, 3, LessonSatisfaction::LIKE);
        $seolleungLeeJihoon = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->createSatisfactions($this->kimMinsu, $seolleungLeeJihoon, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->kimMinsu, $parkJiyoung, 2, LessonSatisfaction::DISLIKE);
        $this->createSatisfactions($this->kimMinsu, CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]), 2, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->parkJungho, $this->leeJihoon, 1, LessonSatisfaction::LIKE);

        // 김민수와 박정호는 한 명으로 같아 먼저 가입한 김민수가 앞이다
        $this->assertEquals(['이지원', '김민수', '박정호', '도현'], $this->getTrainerNames());
        $this->assertEquals(['이지원', '김민수', '박정호', '도현'], $this->getTrainerNames(['order_by' => 'satisfied_user_count']));
        $this->getTrainers(['order_by' => 'review_count'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_가까운_시간순으로_트레이너를_볼_수_있다()
    {
        // 도현 오늘 10:40, 이지원 오늘 11:00, 김민수 내일 08:00. 박정호는 예약 가능 칸이 없어 맨 뒤다 (시간 조건이 없으면 칸이 없어도 나온다)
        // 지금(10:00)부터 30분 안에 시작하는 칸은 마감이라 도현 칸은 10:40 에 연다 (PtBooking::isApprovalDeadlinePassed)
        $this->createWeeklyAvailability($this->dohyun, $this->gangnam, Weekday::WED, '10:40', '11:40');
        $this->createWeeklyAvailability($this->leeJiwon, $this->gangnam, Weekday::WED, '11:00', '12:00');
        $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, Weekday::THU, '08:00', '10:00');

        $this->assertEquals(['도현', '이지원', '김민수', '박정호'], $this->getTrainerNames(['order_by' => 'next_slot']));
        $this->getTrainers(['order_by' => 'next_slot', 'per_page' => 1, 'page' => 4])->assertStatus(200)
            ->assertJsonPath('data.0.name', '박정호')
            ->assertJsonPath('data.0.next_slots', []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_등록한_트레이너만_조회할_수_있다()
    {
        // 김민수(ACTIVE), 노수민(ON_LEAVE)은 나오고 조현우(RESIGNED), 강남점 소속이 없는 정도윤은 나오지 않는다
        $this->link($this->kimMinsu);
        $this->link($this->noSumin);
        $this->link($this->joHyunwoo);
        $this->link($this->jungDoyun);
        // 다른 회원과만 이어진 트레이너, 선릉점 명부 행과 이어진 트레이너는 나오지 않는다
        $this->link($this->leeJiwon, $this->createCenterUser($this->gangnam->id, '박지영'));
        $seolleungLeeJihoon = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->link($this->dohyun, $seolleungLeeJihoon);

        $this->assertEquals(['김민수', '노수민'], $this->getTrainerNames(['is_mine' => 1]));

        // 검색과 필터를 같이 건다 (등록한 트레이너 화면의 검색 시트, 검색필터 시트)
        $this->assertEquals(['노수민'], $this->getTrainerNames(['is_mine' => 1, 'word' => '노']));
        $this->assertEquals(['김민수'], $this->getTrainerNames(['is_mine' => 1, 'career_range' => 'eight_or_more']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약할_수_없는_담당_트레이너의_예약_가능_시각을_볼_수_없다()
    {
        // 휴직 중인 담당 트레이너 노수민은 등록한 트레이너에 나오지만 예약 옵션이 막혀 있어 예약 가능 시각이 비어 있다 (휴직 전에 등록한 가능시간이 남아 있다)
        $this->link($this->noSumin);
        $this->link($this->kimMinsu);
        $this->createWeeklyAvailability($this->noSumin, $this->gangnam, Weekday::WED, '16:00', '20:00');
        $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, Weekday::THU, '17:00', '19:00');
        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->noSumin->id}/booking-options")->assertStatus(403)->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');

        $rows = collect($this->getTrainers(['is_mine' => 1])->assertStatus(200)->json('data'))->keyBy('name');
        $this->assertEquals([], $rows['노수민']['next_slots']);
        $this->assertEquals(['2026-05-14 17:00:00', '2026-05-14 18:00:00', '2026-05-21 17:00:00'], $rows['김민수']['next_slots']);

        // 시간 조건을 걸면 빠지고, 가까운 시간순이면 칸이 없는 트레이너처럼 맨 뒤다
        $this->assertEquals(['김민수'], $this->getTrainerNames(['is_mine' => 1, 'start_hour' => 16, 'end_hour' => 21]));
        $this->assertEquals(['김민수', '노수민'], $this->getTrainerNames(['is_mine' => 1, 'order_by' => 'next_slot']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_둘째_주에_수업이_있는_시각은_예약_가능_시각에서_볼_수_없다()
    {
        $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, Weekday::THU, '17:00', '19:00');
        $this->createScheduledLesson($this->kimMinsu, '2026-05-21 17:00:00');

        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');
        $this->assertEquals(['2026-05-14 17:00:00', '2026-05-14 18:00:00', '2026-05-21 18:00:00'], $rows['김민수']['next_slots']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_트레이너_목록을_조회할_수_없다()
    {
        // 지금 센터 명부 행이 없으면 등록한 트레이너도 전체 목록도 볼 수 없다
        $this->leeJihoon->delete();
        $this->getTrainers(['is_mine' => 1])->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->getTrainers()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->user->update(['center_id' => null]);
        $this->getTrainers()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_트레이너_목록_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드, 대표 경로의 owner 가드에서 통하지 않아 401 이다
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainers')
            ->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_경력_년차를_조회할_수_있다()
    {
        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');

        // 2026년에 시작한 해 2019 는 8년차 (카드 "8년차"). 경력이 비면 null
        $this->assertEquals([2019, 8], [$rows['김민수']['trainer_profile']['career_started_year'], $rows['김민수']['trainer_profile']['career_years']]);
        $this->assertNull($rows['박정호']['trainer_profile']['career_years']);

        // 해가 바뀌면 1 는다
        $this->travelTo(Carbon::parse('2027-01-01 09:00:00'));
        $this->getTrainer($this->kimMinsu)->assertStatus(200)->assertJsonPath('data.trainer_profile.career_years', 9);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_전문분야를_조회할_수_있다()
    {
        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');

        $this->assertEquals([TrainerSpecialty::STRETCHING_YOGA], $rows['도현']['trainer_profile']['specialties']);
        $this->assertNull($rows['박정호']['trainer_profile']['specialties']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_만족한_회원_수를_조회할_수_있다()
    {
        // 도현: 이지훈이 두 번, 박지영이 한 번 좋아요, 최우진이 아쉬워요. 만족한 회원 2명
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $this->createSatisfactions($this->dohyun, $this->leeJihoon, 2, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->dohyun, $parkJiyoung, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->dohyun, $this->createCenterUser($this->gangnam->id, '최우진'), 1, LessonSatisfaction::DISLIKE);
        // 이지원: 아쉬워요만 있다
        $this->createSatisfactions($this->leeJiwon, $this->leeJihoon, 1, LessonSatisfaction::DISLIKE);

        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');

        $this->assertEquals([2, 0, 0], [$rows['도현']['satisfied_user_count'], $rows['이지원']['satisfied_user_count'], $rows['박정호']['satisfied_user_count']]);
        $this->assertArrayNotHasKey('review_count', $rows['도현']);

        // 상세도 같은 값이다
        $this->getTrainer($this->dohyun)->assertStatus(200)->assertJsonPath('data.satisfied_user_count', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_예약_가능_시각을_조회할_수_있다()
    {
        // 김민수 강남점 수 ~ 금 08:00 ~ 12:00. 오늘 08:00, 09:00 은 지났고 10:00 은 지금 정각이라 지난 시각이다. 내일 08:00 은 다른 회원 대기 신청이 막는다
        foreach ([Weekday::WED, Weekday::THU, Weekday::FRI] as $day) {
            $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, $day, '08:00', '12:00');
        }
        PtBooking::factory()->startingAt(Carbon::parse('2026-05-14 08:00:00'))->create([
            'center_user_id' => $this->createCenterUser($this->gangnam->id, '박지영')->id,
            'trainer_id' => $this->kimMinsu->id,
            'status' => PtBookingStatus::PENDING,
        ]);

        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');

        $this->assertEquals(['2026-05-13 11:00:00', '2026-05-14 09:00:00', '2026-05-14 10:00:00'], $rows['김민수']['next_slots']);
        $this->assertEquals([], $rows['이지원']['next_slots']);

        // 상세에는 예약 가능 시각이 없다 (07 시간표보기가 따로 있다)
        $this->assertArrayNotHasKey('next_slots', $this->getTrainer($this->kimMinsu)->assertStatus(200)->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_대표_사진을_조회할_수_있다()
    {
        $this->kimMinsu->img()->syncMedia(UploadedFile::fake()->image('trainer_photo_1.png'));

        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');

        $this->assertEquals('trainer_photo_1.png', $rows['김민수']['img']['name']);
        $this->assertNotEmpty($rows['김민수']['img']['url']);
        $this->assertEquals(['id', 'name', 'url'], array_keys($rows['김민수']['img']));
        $this->assertNull($rows['도현']['img']);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 프로필
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_프로필을_조회할_수_있다()
    {
        $this->getTrainer($this->kimMinsu)->assertStatus(200)
            ->assertJsonPath('data.id', $this->kimMinsu->id)
            ->assertJsonPath('data.name', '김민수')
            ->assertJsonPath('data.trainer_profile.career_years', 8)
            ->assertJsonPath('data.trainer_profile.certificates', [])
            ->assertJsonCount(2, 'data.centers')
            ->assertJsonMissingPath('data.contact');

        // 휴직 중이어도 내 명부 행과 이어진 담당 트레이너는 볼 수 있다
        $this->getTrainer($this->noSumin)->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');
        $this->link($this->noSumin);
        $this->getTrainer($this->noSumin)->assertStatus(200)->assertJsonPath('data.name', '노수민');

        // 명부 행이 없으면 지금 센터 트레이너도 볼 수 없다 (트레이너 목록과 같은 기준)
        $this->leeJihoon->delete();
        foreach ([$this->kimMinsu, $this->noSumin] as $trainer) {
            $this->getTrainer($trainer)->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_트레이너_프로필을_조회할_수_없다()
    {
        // 다른 센터 트레이너, 이어지지 않은 휴직 트레이너, 이어졌지만 퇴사한 트레이너
        $this->link($this->joHyunwoo);

        foreach ([$this->jungDoyun, $this->noSumin, $this->joHyunwoo] as $trainer) {
            $this->getTrainer($trainer)->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');
        }

        // 경로의 id 는 트레이너 표의 id 라 트레이너가 아닌 계정(회원)은 찾지 못한다
        $this->actingAs($this->user)->json('get', '/api/trainers/' . (Trainer::withTrashed()->max('id') + 1))->assertStatus(404);

        // 지금 센터가 없으면 먼저 막는다
        $this->user->update(['center_id' => null]);
        $this->getTrainer($this->kimMinsu)->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_자격증을_조회할_수_있다()
    {
        $trainerProfile = $this->kimMinsu->trainerProfile;
        TrainerCertificate::factory()->verified()->create(['trainer_profile_id' => $trainerProfile->id, 'name' => '생활스포츠지도사 2급', 'issuer' => '문화체육관광부', 'acquired_year' => 2018]);
        TrainerCertificate::factory()->create(['trainer_profile_id' => $trainerProfile->id, 'name' => 'NSCA-CSCS', 'issuer' => 'NSCA', 'acquired_year' => 2019]);

        $certificates = $this->getTrainer($this->kimMinsu)->assertStatus(200)->json('data.trainer_profile.certificates');

        // 취득연도 내림차순
        $this->assertEquals([['NSCA-CSCS', 'NSCA', 2019, null], ['생활스포츠지도사 2급', '문화체육관광부', 2018, true]], collect($certificates)->map(fn (array $certificate) => [
            $certificate['name'], $certificate['issuer'], $certificate['acquired_year'], $certificate['verified_at'] === null ? null : true,
        ])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_소속_센터를_조회할_수_있다()
    {
        // 김민수가 퇴사한 센터는 나오지 않는다
        $yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점']);
        CenterTrainer::factory()->resigned()->create(['center_id' => $yeoksam->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->kimMinsu->centerTrainers()->where('center_id', $this->gangnam->id)->update(['joined_on' => '2020-03-02']);

        $centers = collect($this->getTrainer($this->kimMinsu)->assertStatus(200)->json('data.centers'))->keyBy('center.name');

        // 회원이 보면 회원의 지금 센터 행만 is_current 1 이다
        $this->assertEquals(['스트롱핏 강남점', '짐무드 선릉점'], $centers->keys()->sort()->values()->all());
        $this->assertEquals([1, '2020-03-02'], [$centers['스트롱핏 강남점']['is_current'], $centers['스트롱핏 강남점']['joined_on']]);
        $this->assertEquals(0, $centers['짐무드 선릉점']['is_current']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_소개를_조회할_수_있다()
    {
        $this->getTrainer($this->kimMinsu)->assertStatus(200)
            ->assertJsonPath('data.trainer_profile.introduction', '8년차 트레이너 김민수입니다. 하체 재활과 통증 케어를 전문으로 합니다.')
            ->assertJsonPath('data.trainer_profile.one_line_introduction', '튼튼한 하체를 만들어드릴게요');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_사진을_조회할_수_있다()
    {
        $this->kimMinsu->trainerProfile->photoImgs()->syncMedia([UploadedFile::fake()->image('first.jpg'), UploadedFile::fake()->image('second.jpg')]);

        $photos = $this->getTrainer($this->kimMinsu)->assertStatus(200)->json('data.trainer_profile.photo_imgs');

        // 올린 순서 (사진 카드 "1 / 2")
        $this->assertEquals(['first.jpg', 'second.jpg'], collect($photos)->pluck('name')->all());
        $this->getTrainer($this->dohyun)->assertStatus(200)->assertJsonPath('data.trainer_profile.photo_imgs', []);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 내 프로필
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_내_프로필을_조회할_수_있다()
    {
        // 지금 센터를 선릉점으로 둔 김민수. centers 의 is_current 는 트레이너의 지금 센터 기준이다
        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);
        $this->createSatisfactions($this->kimMinsu, $this->leeJihoon, 2, LessonSatisfaction::LIKE);

        $response = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/profile')->assertStatus(200)
            ->assertJsonPath('data.id', $this->kimMinsu->id)
            ->assertJsonPath('data.trainer_profile.career_years', 8)
            ->assertJsonPath('data.satisfied_user_count', 1);

        $centers = collect($response->json('data.centers'))->keyBy('center.name');
        $this->assertEquals([0, 1], [$centers['스트롱핏 강남점']['is_current'], $centers['짐무드 선릉점']['is_current']]);

        // 근무 센터가 없는 트레이너(가입 직후)도 연다
        $newTrainer = Trainer::factory()->create();
        $this->actingAs($newTrainer)->json('get', '/api/trainer/profile')->assertStatus(200)
            ->assertJsonPath('data.centers', [])
            ->assertJsonPath('data.trainer_profile.career_years', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_프로필_API를_쓸_수_없다()
    {
        // 회원, 대표 토큰은 trainer 가드에서 통하지 않아 401 이다 (TrainerMiddleware)
        $this->actingAs($this->user)->json('get', '/api/trainer/profile')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 명부에서_지워진_회원은_그_헬스장의_트레이너_목록과_프로필과_리뷰를_볼_수_없다()
    {
        $uris = ['/api/trainers', "/api/trainers/{$this->kimMinsu->id}", "/api/trainers/{$this->kimMinsu->id}/reviews"];

        foreach ($uris as $uri) {
            $this->actingAs($this->user)->json('get', $uri)->assertStatus(200);
        }

        $this->leeJihoon->delete();

        foreach ($uris as $uri) {
            $this->actingAs($this->user)->json('get', $uri)
                ->assertStatus(403)
                ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
        }
    }
}
