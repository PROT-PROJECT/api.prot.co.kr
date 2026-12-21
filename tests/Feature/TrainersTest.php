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

class TrainersTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Center $seolleung;

    private CenterUser $leeJihoon;

    private Trainer $kimMinsu;

    private Trainer $leeJiwon;

    private Trainer $dohyun;

    private Trainer $parkJungho;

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

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터에서_활동중인_트레이너_목록을_조회할_수_있다()
    {
        $response = $this->getTrainers()->assertStatus(200);

        $this->assertEquals(['김민수', '이지원', '도현', '박정호'], collect($response->json('data'))->pluck('name')->all());
        $response->assertJsonPath('meta.total', 4);

        $row = $response->json('data.0');
        $this->assertArrayNotHasKey('contact', $row);
        $this->assertArrayNotHasKey('trainer_code', $row);
        $this->assertArrayNotHasKey('centers', $row);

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

        $this->assertEqualsCanonicalizing(['김민수', '도현'], $this->getTrainerNames(['specialties' => [TrainerSpecialty::REHAB, TrainerSpecialty::STRETCHING_YOGA]]));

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
        $this->createTrainer('김다은', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2024]);
        $this->createTrainer('김지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2026]);
        $this->createTrainer('김태성', [$this->gangnam->id => CenterTrainerStatus::ACTIVE], ['career_started_year' => 2020]);

        $this->assertEquals(['김다은', '김지원'], $this->getTrainerNames(['career_range' => 'one_to_three']));
        $this->assertEquals(['이지원', '도현', '김태성'], $this->getTrainerNames(['career_range' => 'four_to_seven']));
        $this->assertEquals(['김민수'], $this->getTrainerNames(['career_range' => 'eight_or_more']));

        $names = collect(array_keys(TrainerProfile::CAREER_RANGES))->flatMap(fn (string $careerRange) => $this->getTrainerNames(['career_range' => $careerRange]));
        $this->assertNotContains('박정호', $names);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약_가능_시간으로_트레이너를_거를_수_있다()
    {
        $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, Weekday::WED, '16:00', '20:00');
        $this->createScheduledLesson($this->kimMinsu, '2026-05-13 18:00:00', $this->seolleung);
        $this->createWeeklyAvailability($this->kimMinsu, $this->seolleung, Weekday::THU, '17:00', '20:00');
        $this->createWeeklyAvailability($this->leeJiwon, $this->gangnam, Weekday::THU, '08:00', '12:00');

        $rows = collect($this->getTrainers(['start_hour' => 17, 'end_hour' => 21])->assertStatus(200)->json('data'));

        $this->assertEquals(['김민수'], $rows->pluck('name')->all());
        $this->assertEquals(['2026-05-13 17:00:00', '2026-05-13 19:00:00'], $rows[0]['next_slots']);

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
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $this->createSatisfactions($this->leeJiwon, $this->leeJihoon, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->leeJiwon, $parkJiyoung, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->kimMinsu, $this->leeJihoon, 3, LessonSatisfaction::LIKE);
        $seolleungLeeJihoon = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->createSatisfactions($this->kimMinsu, $seolleungLeeJihoon, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->kimMinsu, $parkJiyoung, 2, LessonSatisfaction::DISLIKE);
        $this->createSatisfactions($this->kimMinsu, CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]), 2, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->parkJungho, $this->leeJihoon, 1, LessonSatisfaction::LIKE);

        $this->assertEquals(['이지원', '김민수', '박정호', '도현'], $this->getTrainerNames());
        $this->assertEquals(['이지원', '김민수', '박정호', '도현'], $this->getTrainerNames(['order_by' => 'satisfied_user_count']));
        $this->getTrainers(['order_by' => 'review_count'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_가까운_시간순으로_트레이너를_볼_수_있다()
    {
        $this->createWeeklyAvailability($this->dohyun, $this->gangnam, Weekday::WED, '10:30', '11:30');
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
        $this->link($this->kimMinsu);
        $this->link($this->noSumin);
        $this->link($this->joHyunwoo);
        $this->link($this->jungDoyun);
        $this->link($this->leeJiwon, $this->createCenterUser($this->gangnam->id, '박지영'));
        $seolleungLeeJihoon = CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->link($this->dohyun, $seolleungLeeJihoon);

        $this->assertEquals(['김민수', '노수민'], $this->getTrainerNames(['is_mine' => 1]));

        $this->assertEquals(['노수민'], $this->getTrainerNames(['is_mine' => 1, 'word' => '노']));
        $this->assertEquals(['김민수'], $this->getTrainerNames(['is_mine' => 1, 'career_range' => 'eight_or_more']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약할_수_없는_담당_트레이너의_예약_가능_시각을_볼_수_없다()
    {
        $this->link($this->noSumin);
        $this->link($this->kimMinsu);
        $this->createWeeklyAvailability($this->noSumin, $this->gangnam, Weekday::WED, '16:00', '20:00');
        $this->createWeeklyAvailability($this->kimMinsu, $this->gangnam, Weekday::THU, '17:00', '19:00');
        $this->actingAs($this->user)->json('get', "/api/trainers/{$this->noSumin->id}/booking-options")->assertStatus(403)->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');

        $rows = collect($this->getTrainers(['is_mine' => 1])->assertStatus(200)->json('data'))->keyBy('name');
        $this->assertEquals([], $rows['노수민']['next_slots']);
        $this->assertEquals(['2026-05-14 17:00:00', '2026-05-14 18:00:00'], $rows['김민수']['next_slots']);

        $this->assertEquals(['김민수'], $this->getTrainerNames(['is_mine' => 1, 'start_hour' => 16, 'end_hour' => 21]));
        $this->assertEquals(['김민수', '노수민'], $this->getTrainerNames(['is_mine' => 1, 'order_by' => 'next_slot']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_트레이너_목록을_조회할_수_없다()
    {
        $this->leeJihoon->delete();
        $this->getTrainers(['is_mine' => 1])->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->getTrainers()->assertStatus(200);

        $this->user->update(['center_id' => null]);
        $this->getTrainers()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_트레이너_목록_API를_쓸_수_없다()
    {
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainers')
            ->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_경력_년차를_조회할_수_있다()
    {
        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');

        $this->assertEquals([2019, 8], [$rows['김민수']['trainer_profile']['career_started_year'], $rows['김민수']['trainer_profile']['career_years']]);
        $this->assertNull($rows['박정호']['trainer_profile']['career_years']);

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
        $parkJiyoung = $this->createCenterUser($this->gangnam->id, '박지영');
        $this->createSatisfactions($this->dohyun, $this->leeJihoon, 2, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->dohyun, $parkJiyoung, 1, LessonSatisfaction::LIKE);
        $this->createSatisfactions($this->dohyun, $this->createCenterUser($this->gangnam->id, '최우진'), 1, LessonSatisfaction::DISLIKE);
        $this->createSatisfactions($this->leeJiwon, $this->leeJihoon, 1, LessonSatisfaction::DISLIKE);

        $rows = collect($this->getTrainers()->assertStatus(200)->json('data'))->keyBy('name');

        $this->assertEquals([2, 0, 0], [$rows['도현']['satisfied_user_count'], $rows['이지원']['satisfied_user_count'], $rows['박정호']['satisfied_user_count']]);
        $this->assertArrayNotHasKey('review_count', $rows['도현']);

        $this->getTrainer($this->dohyun)->assertStatus(200)->assertJsonPath('data.satisfied_user_count', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_예약_가능_시각을_조회할_수_있다()
    {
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

        $this->getTrainer($this->noSumin)->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');
        $this->link($this->noSumin);
        $this->getTrainer($this->noSumin)->assertStatus(200)->assertJsonPath('data.name', '노수민');

        $this->leeJihoon->delete();
        $this->getTrainer($this->kimMinsu)->assertStatus(200);
        $this->getTrainer($this->noSumin)->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_트레이너_프로필을_조회할_수_없다()
    {
        $this->link($this->joHyunwoo);

        foreach ([$this->jungDoyun, $this->noSumin, $this->joHyunwoo] as $trainer) {
            $this->getTrainer($trainer)->assertStatus(403)->assertJsonPath('message', '이 헬스장의 트레이너가 아닙니다.');
        }

        $this->actingAs($this->user)->json('get', '/api/trainers/' . (Trainer::withTrashed()->max('id') + 1))->assertStatus(404);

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

        $this->assertEquals([['NSCA-CSCS', 'NSCA', 2019, null], ['생활스포츠지도사 2급', '문화체육관광부', 2018, true]], collect($certificates)->map(fn (array $certificate) => [
            $certificate['name'], $certificate['issuer'], $certificate['acquired_year'], $certificate['verified_at'] === null ? null : true,
        ])->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_소속_센터를_조회할_수_있다()
    {
        $yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점']);
        CenterTrainer::factory()->resigned()->create(['center_id' => $yeoksam->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->kimMinsu->centerTrainers()->where('center_id', $this->gangnam->id)->update(['joined_on' => '2020-03-02']);

        $centers = collect($this->getTrainer($this->kimMinsu)->assertStatus(200)->json('data.centers'))->keyBy('center.name');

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

        $this->assertEquals(['first.jpg', 'second.jpg'], collect($photos)->pluck('name')->all());
        $this->getTrainer($this->dohyun)->assertStatus(200)->assertJsonPath('data.trainer_profile.photo_imgs', []);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_내_프로필을_조회할_수_있다()
    {
        $this->kimMinsu->update(['center_id' => $this->seolleung->id]);
        $this->createSatisfactions($this->kimMinsu, $this->leeJihoon, 2, LessonSatisfaction::LIKE);

        $response = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/profile')->assertStatus(200)
            ->assertJsonPath('data.id', $this->kimMinsu->id)
            ->assertJsonPath('data.trainer_profile.career_years', 8)
            ->assertJsonPath('data.satisfied_user_count', 1);

        $centers = collect($response->json('data.centers'))->keyBy('center.name');
        $this->assertEquals([0, 1], [$centers['스트롱핏 강남점']['is_current'], $centers['짐무드 선릉점']['is_current']]);

        $newTrainer = Trainer::factory()->create();
        $this->actingAs($newTrainer)->json('get', '/api/trainer/profile')->assertStatus(200)
            ->assertJsonPath('data.centers', [])
            ->assertJsonPath('data.trainer_profile.career_years', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_프로필_API를_쓸_수_없다()
    {
        $this->actingAs($this->user)->json('get', '/api/trainer/profile')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }
}
