<?php

namespace Tests\Feature;

use App\Enums\AvailabilityRepeat;
use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PtBookingStatus;
use App\Enums\PtCancelPolicy;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CenterTrainer;
use App\Models\Lesson;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 07 PT 예약의 가능시간: 트레이너 주간 일정, 가능시간 등록, 회원 트레이너 시간표, 예약 일정 시간 칸 (빈 시간 계산).
 * 2026년 5월 13일(수) 10시를 지금으로 둔다. 이번 주는 5월 11일(월) ~ 17일(일)이다
 */
class AvailabilitiesTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    private CenterUser $leeJihoon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점', 'address' => '서울 강남구 테헤란로 123, 5층']);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);

        // 김민수는 강남점과 짐무드 선릉점에서 일하고 지금 센터는 강남점이다
        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->seolleung->id => CenterTrainerStatus::ACTIVE]);

        // 회원 이지훈(로그인한 user)은 강남점을 다닌다
        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
    }

    private function createAvailability(string $day, string $startTime, string $endTime, array $attributes = []): Availability
    {
        return Availability::factory()->at($day, $startTime, $endTime)->create([
            'trainer_id' => $this->kimMinsu->id,
            'center_id' => $this->gangnam->id,
            'started_on' => $this->thisWeek($day)->toDateString(),
            'ended_on' => today()->addWeeks(8)->toDateString(),
            ...$attributes,
        ]);
    }

    // 이번 주(5월 11일 ~ 17일)의 그 요일
    private function thisWeek(string $day): Carbon
    {
        return Weekday::getDateInWeek($day, today());
    }

    // 김민수 강남점 수업. 회원을 주지 않으면 강남점 회원을 새로 만든다
    private function createLesson(string $scheduledStartedAt, array $attributes = [], ?Center $center = null, ?Trainer $trainer = null): Lesson
    {
        $centerUser = CenterUser::factory()->create(['center_id' => ($center ?? $this->gangnam)->id]);
        $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => ($trainer ?? $this->kimMinsu)->id]);

        return Lesson::factory()->for($ptTicket)->create([
            'scheduled_started_at' => $scheduledStartedAt,
            'scheduled_ended_at' => Carbon::parse($scheduledStartedAt)->addHour()->format('Y-m-d H:i:s'),
            ...$attributes,
        ]);
    }

    // 다른 강남점 회원의 김민수 신청
    private function createBooking(string $scheduledStartedAt, array $attributes = []): PtBooking
    {
        return PtBooking::factory()->startingAt(Carbon::parse($scheduledStartedAt))->create([
            'center_user_id' => CenterUser::factory()->create(['center_id' => $this->gangnam->id])->id,
            'trainer_id' => $this->kimMinsu->id,
            ...$attributes,
        ]);
    }

    private function storeAvailability(array $data = [])
    {
        return $this->actingAs($this->kimMinsu)->json('post', '/api/trainer/availabilities', [
            'day' => Weekday::MON,
            'start_time' => '06:00',
            'end_time' => '23:00',
            'repeat_type' => AvailabilityRepeat::WEEKLY,
            'slot_minutes' => 60,
            'ended_on' => '2026-06-30',
            'notify_users' => 0,
            ...$data,
        ]);
    }

    private function getSlots(array $data, ?Trainer $trainer = null)
    {
        return $this->actingAs($this->user)->json('get', '/api/trainers/' . ($trainer ?? $this->kimMinsu)->id . '/availabilities/slots', $data);
    }

    // 김민수 강남점 상품 (1회 60분)
    private function createProduct(array $attributes = []): PtProduct
    {
        return PtProduct::factory()->create([
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->kimMinsu->id,
            'name' => '1회 PT권',
            'lesson_count' => 1,
            'lesson_minutes' => 60,
            'price' => 60000,
            ...$attributes,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_가능시간을_등록할_수_있다()
    {
        // 수요일에 매주 월요일을 등록하면 첫 날짜는 다음 월요일이다. 센터는 지금 센터, 첫 날짜는 서버가 정하고 종료일은 보낸 값이다
        $response = $this->storeAvailability(['center_id' => $this->seolleung->id, 'started_on' => '2026-05-11'])->assertStatus(200);

        $response->assertJsonPath('data.trainer_id', $this->kimMinsu->id)
            ->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.day', Weekday::MON)
            ->assertJsonPath('data.start_time', '06:00')
            ->assertJsonPath('data.end_time', '23:00')
            ->assertJsonPath('data.repeat_type', AvailabilityRepeat::WEEKLY)
            ->assertJsonPath('data.slot_minutes', 60)
            ->assertJsonPath('data.started_on', '2026-05-18')
            ->assertJsonPath('data.ended_on', '2026-06-30');
        $this->assertDatabaseHas('availabilities', ['id' => $response->json('data.id'), 'trainer_id' => $this->kimMinsu->id, 'center_id' => $this->gangnam->id, 'started_on' => '2026-05-18']);

        // 오늘 요일을 매주로 등록하면 첫 날짜는 오늘이다. 끝 시간은 24:00 까지 받는다
        $this->storeAvailability(['day' => Weekday::WED, 'start_time' => '20:00', 'end_time' => '24:00'])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-05-13')
            ->assertJsonPath('data.end_time', '24:00');

        // 격주도 첫 날짜는 오늘 또는 오늘 뒤 첫 그 요일이다
        $this->storeAvailability(['day' => Weekday::SAT, 'repeat_type' => AvailabilityRepeat::BIWEEKLY])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-05-16');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이번_주만_등록하면_그_요일_하루만_열린다()
    {
        // 수요일에 금요일을 이번 주만으로 등록한다. 종료일을 보내지 않아도 되고, 보내도 버린다
        $this->storeAvailability(['day' => Weekday::FRI, 'start_time' => '17:00', 'end_time' => '21:00', 'repeat_type' => AvailabilityRepeat::THIS_WEEK, 'ended_on' => null])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-05-15')
            ->assertJsonPath('data.ended_on', '2026-05-15');

        $this->storeAvailability(['day' => Weekday::THU, 'repeat_type' => AvailabilityRepeat::THIS_WEEK, 'ended_on' => '2026-06-30'])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-05-14')
            ->assertJsonPath('data.ended_on', '2026-05-14');

        // 오늘 요일은 이번 주만으로 등록할 수 있다
        $this->storeAvailability(['day' => Weekday::WED, 'start_time' => '20:00', 'end_time' => '22:00', 'repeat_type' => AvailabilityRepeat::THIS_WEEK])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-05-13');

        $thisWeekCells = $this->toTimes($this->json('get', '/api/trainer/availabilities')->assertStatus(200)->json('data.availabilities'));
        $this->assertContains(['date' => '2026-05-15', 'start_time' => '17:00', 'end_time' => '21:00'], $thisWeekCells);
        $this->assertContains(['date' => '2026-05-14', 'start_time' => '06:00', 'end_time' => '23:00'], $thisWeekCells);
        $this->assertEquals([], $this->json('get', '/api/trainer/availabilities', ['date' => '2026-05-20'])->assertStatus(200)->json('data.availabilities'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이번_주에_지난_요일을_이번_주만으로_등록할_수_없다()
    {
        foreach ([Weekday::MON, Weekday::TUE] as $day) {
            $this->storeAvailability(['day' => $day, 'repeat_type' => AvailabilityRepeat::THIS_WEEK])
                ->assertStatus(403)
                ->assertJsonPath('message', '이번 주에 이미 지난 요일입니다.');
        }

        $this->assertEquals(0, Availability::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_끝_시간이_시작_시간보다_이르면_등록할_수_없다()
    {
        foreach ([['10:00', '10:00'], ['10:00', '09:00'], ['23:30', '00:30']] as [$startTime, $endTime]) {
            $this->storeAvailability(['start_time' => $startTime, 'end_time' => $endTime])
                ->assertStatus(403)
                ->assertJsonPath('message', '끝 시간은 시작 시간보다 늦어야 합니다.');
        }

        $this->assertEquals(0, Availability::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_예약_단위보다_짧은_가능시간을_등록할_수_없다()
    {
        $this->storeAvailability(['start_time' => '10:00', 'end_time' => '10:30', 'slot_minutes' => 60])
            ->assertStatus(403)
            ->assertJsonPath('message', '가능시간이 예약 단위보다 짧습니다.');

        // 예약 단위와 길이가 같으면 등록된다
        $this->storeAvailability(['start_time' => '10:00', 'end_time' => '11:00', 'slot_minutes' => 60])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_종료일이_첫_날짜보다_이르면_등록할_수_없다()
    {
        // 다음 월요일(5월 18일)이 첫 날짜라 그 전날을 종료일로 둘 수 없다
        foreach ([AvailabilityRepeat::WEEKLY, AvailabilityRepeat::BIWEEKLY] as $repeatType) {
            $this->storeAvailability(['repeat_type' => $repeatType, 'ended_on' => '2026-05-17'])
                ->assertStatus(403)
                ->assertJsonPath('message', '종료일은 첫 날짜보다 빠를 수 없습니다.');
        }

        // 첫 날짜와 같은 날은 된다
        $this->storeAvailability(['ended_on' => '2026-05-18'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이미_등록한_가능시간과_겹치게_등록할_수_없다()
    {
        $this->createAvailability(Weekday::MON, '08:00', '10:00');
        // 다른 센터(짐무드 선릉점) 가능시간과 겹쳐도 막힌다
        $this->createAvailability(Weekday::MON, '13:00', '15:00', ['center_id' => $this->seolleung->id]);
        // 끝난 가능시간과 다른 트레이너 가능시간은 막지 않는다
        $this->createAvailability(Weekday::MON, '18:00', '20:00', ['started_on' => '2026-04-06', 'ended_on' => '2026-05-11']);
        Availability::factory()->at(Weekday::MON, '20:00', '22:00')->create(['center_id' => $this->gangnam->id]);

        foreach ([['09:00', '11:00'], ['07:00', '09:00'], ['07:00', '11:00'], ['14:00', '16:00']] as [$startTime, $endTime]) {
            $this->storeAvailability(['start_time' => $startTime, 'end_time' => $endTime])
                ->assertStatus(403)
                ->assertJsonPath('message', '이미 등록한 가능시간과 겹칩니다.');
        }

        // 이번 주만 가능시간과도 겹친다
        $this->createAvailability(Weekday::FRI, '17:00', '21:00', ['repeat_type' => AvailabilityRepeat::THIS_WEEK, 'started_on' => '2026-05-15', 'ended_on' => '2026-05-15']);
        $this->storeAvailability(['day' => Weekday::FRI, 'start_time' => '20:00', 'end_time' => '22:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 등록한 가능시간과 겹칩니다.');

        // 끝과 시작이 맞닿은 시간, 끝난 가능시간, 다른 트레이너 가능시간, 다른 요일은 겹치지 않는다
        $this->storeAvailability(['start_time' => '10:00', 'end_time' => '13:00'])->assertStatus(200);
        $this->storeAvailability(['start_time' => '18:00', 'end_time' => '22:00'])->assertStatus(200);
        $this->storeAvailability(['day' => Weekday::TUE, 'start_time' => '08:00', 'end_time' => '10:00'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_격주_가능시간이_쉬는_주에는_같은_시간을_격주로_등록할_수_있다()
    {
        // 이번 주 월요일(5월 11일)부터 격주로 여는 가능시간이 있으면 5월 18일은 쉬는 주다
        $this->createAvailability(Weekday::MON, '10:00', '12:00', ['repeat_type' => AvailabilityRepeat::BIWEEKLY]);

        // 다음 주 월요일에 시작하는 격주는 함께 열리는 날이 없다
        $this->storeAvailability(['start_time' => '10:00', 'end_time' => '12:00', 'repeat_type' => AvailabilityRepeat::BIWEEKLY])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-05-18');

        // 같은 주에 시작하는 격주와 매주는 막힌다
        foreach ([AvailabilityRepeat::BIWEEKLY, AvailabilityRepeat::WEEKLY] as $repeatType) {
            $this->storeAvailability(['start_time' => '11:00', 'end_time' => '13:00', 'repeat_type' => $repeatType])
                ->assertStatus(403)
                ->assertJsonPath('message', '이미 등록한 가능시간과 겹칩니다.');
        }

        $cellsOf = fn (string $date) => $this->toTimes($this->json('get', '/api/trainer/availabilities', ['date' => $date])->assertStatus(200)->json('data.availabilities'));
        $this->assertEquals([['date' => '2026-05-11', 'start_time' => '10:00', 'end_time' => '12:00']], $cellsOf('2026-05-11'));
        $this->assertEquals([['date' => '2026-05-18', 'start_time' => '10:00', 'end_time' => '12:00']], $cellsOf('2026-05-18'));
        $this->assertEquals([['date' => '2026-05-25', 'start_time' => '10:00', 'end_time' => '12:00']], $cellsOf('2026-05-25'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_없으면_가능시간을_등록할_수_없다()
    {
        $centerTrainer = CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->firstOrFail();

        // 휴직 중인 센터, 퇴사 처리된 센터, 지금 센터 없음
        foreach ([CenterTrainerStatus::ON_LEAVE, CenterTrainerStatus::RESIGNED] as $status) {
            $centerTrainer->update(['status' => $status]);

            $this->storeAvailability()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }

        $centerTrainer->update(['status' => CenterTrainerStatus::ACTIVE]);
        $this->kimMinsu->update(['center_id' => null]);
        $this->storeAvailability()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->assertEquals(0, Availability::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_가능시간을_등록하며_내_회원에게_알림을_보낼_수_있다()
    {
        $this->fakeFcm();

        // 지금 센터의 내 회원 두 명이 받는다. 앱과 이어지지 않은 회원, 다른 트레이너 회원, 다른 센터의 내 회원은 받지 않는다
        $parkJiyoung = CenterUser::factory()->create(['center_id' => $this->gangnam->id]);
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);
        $otherTrainerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id]);
        $seolleungCenterUser = CenterUser::factory()->create(['center_id' => $this->seolleung->id]);

        foreach ([$this->leeJihoon, $parkJiyoung, $unlinked, $seolleungCenterUser] as $centerUser) {
            TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id]);
        }
        TrainerUser::factory()->create(['center_user_id' => $otherTrainerUser->id]);

        $availabilityId = $this->storeAvailability(['notify_users' => 1])->assertStatus(200)->json('data.id');

        $notifications = Notification::query()->where('type', NotificationType::AVAILABILITY_CHANGED)->orderBy('account_id')->get();
        $this->assertEquals([$this->user->id, $parkJiyoung->user_id], $notifications->pluck('account_id')->all());
        // 받는 사람은 회원 계정이다. 이지훈과 id 가 같은 트레이너 김민수는 받지 않는다
        $this->assertEquals([$this->user->getMorphClass()], $notifications->pluck('account_type')->unique()->values()->all());
        $this->assertEquals($this->user->id, $this->kimMinsu->id);
        $this->assertEquals(0, $this->kimMinsu->notifications()->count());
        $this->assertEquals('김민수 트레이너', $notifications->first()->title);
        $this->assertEquals('PT 가능시간이 바뀌었어요', $notifications->first()->message);
        $this->assertEquals((new Availability())->getMorphClass(), $notifications->first()->notifiable_type);
        $this->assertEquals($availabilityId, $notifications->first()->notifiable_id);

        // 스위치를 끄면 보내지 않는다
        $this->storeAvailability(['day' => Weekday::TUE, 'notify_users' => 0])->assertStatus(200);
        $this->assertEquals(2, Notification::query()->where('type', NotificationType::AVAILABILITY_CHANGED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_가능시간의_센터를_조회할_수_있다()
    {
        // 등록 완료 모달의 센터 카드
        $this->storeAvailability()
            ->assertStatus(200)
            ->assertJsonPath('data.center.id', $this->gangnam->id)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.center.address', '서울 강남구 테헤란로 123, 5층');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_공휴일이나_범위를_벗어난_값으로_가능시간을_등록할_수_없다()
    {
        $invalidValues = [
            ['day' => Weekday::HOLIDAY],
            ['slot_minutes' => 5],
            ['slot_minutes' => 300],
            ['start_time' => '9:00'],
            ['start_time' => '24:00'],
            ['end_time' => '24:30'],
            ['repeat_type' => 'MONTHLY'],
            ['ended_on' => null],
            ['ended_on' => '2026/06/30'],
            ['notify_users' => null],
        ];

        foreach ($invalidValues as $data) {
            $this->storeAvailability($data)->assertStatus(422);
        }

        $this->assertEquals(0, Availability::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_내_주간_일정을_조회할_수_있다()
    {
        $this->createAvailability(Weekday::MON, '08:00', '10:00');
        $this->createAvailability(Weekday::THU, '17:00', '21:00', ['repeat_type' => AvailabilityRepeat::THIS_WEEK, 'started_on' => '2026-05-14', 'ended_on' => '2026-05-14']);
        // 지난주 화요일에 시작한 격주는 이번 주에 쉬고 다음 주에 열린다
        $this->createAvailability(Weekday::TUE, '13:00', '15:00', ['repeat_type' => AvailabilityRepeat::BIWEEKLY, 'started_on' => '2026-05-05']);
        // 나오지 않는 가능시간: 지난주에 끝난 것, 다른 센터, 다른 트레이너
        $this->createAvailability(Weekday::WED, '18:00', '20:00', ['started_on' => '2026-04-08', 'ended_on' => '2026-05-06']);
        $this->createAvailability(Weekday::SUN, '15:00', '18:00', ['center_id' => $this->seolleung->id]);
        Availability::factory()->at(Weekday::FRI, '08:00', '12:00')->create(['center_id' => $this->gangnam->id, 'started_on' => '2026-05-15']);

        // 이번 주 지금 센터의 내 수업 (지난 날은 완료). 취소 수업, 다른 트레이너 수업, 다른 센터 수업, 다음 주 수업은 나오지 않는다
        $completed = $this->createLesson('2026-05-12 09:00:00', ['status' => LessonStatus::COMPLETED]);
        $scheduled = $this->createLesson('2026-05-15 15:00:00');
        $this->createLesson('2026-05-15 10:00:00', ['status' => LessonStatus::CANCELED]);
        $this->createLesson('2026-05-14 09:00:00', [], null, $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]));
        $this->createLesson('2026-05-17 15:00:00', [], $this->seolleung);
        $this->createLesson('2026-05-18 09:00:00');

        $response = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/availabilities')->assertStatus(200);

        $response->assertJsonPath('data.started_on', '2026-05-11')->assertJsonPath('data.ended_on', '2026-05-17');
        $this->assertEquals([
            ['date' => '2026-05-11', 'start_time' => '08:00', 'end_time' => '10:00'],
            ['date' => '2026-05-14', 'start_time' => '17:00', 'end_time' => '21:00'],
        ], $this->toTimes($response->json('data.availabilities')));
        $this->assertEquals([$completed->id, $scheduled->id], collect($response->json('data.lessons'))->pluck('id')->all());

        // 날짜를 보내면 그 날짜가 든 주다. 다음 주에는 격주 화요일이 열린다
        $nextWeek = $this->json('get', '/api/trainer/availabilities', ['date' => '2026-05-21'])->assertStatus(200);
        $nextWeek->assertJsonPath('data.started_on', '2026-05-18')->assertJsonPath('data.ended_on', '2026-05-24');
        $this->assertEquals([
            ['date' => '2026-05-18', 'start_time' => '08:00', 'end_time' => '10:00'],
            ['date' => '2026-05-19', 'start_time' => '13:00', 'end_time' => '15:00'],
        ], $this->toTimes($nextWeek->json('data.availabilities')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_마감_칸의_회원_이름을_조회할_수_있다()
    {
        $lesson = $this->createLesson('2026-05-11 09:00:00', ['status' => LessonStatus::COMPLETED]);
        $lesson->centerUser->update(['name' => '지은경']);
        // 명부에서 지운 회원도 이름이 보인다
        $deletedLesson = $this->createLesson('2026-05-11 13:00:00', ['status' => LessonStatus::COMPLETED]);
        $deletedLesson->centerUser->update(['name' => '이승재']);
        $deletedLesson->centerUser->delete();

        $lessons = $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/availabilities')->assertStatus(200)->json('data.lessons');

        $this->assertEquals(['지은경', '이승재'], collect($lessons)->pluck('center_user.name')->all());
        // 트레이너에게는 회원 이름만 내려준다
        $this->assertArrayNotHasKey('contact', $lessons[0]['center_user']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터가_없으면_주간_일정을_조회할_수_없다()
    {
        $this->kimMinsu->update(['center_id' => null]);

        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/availabilities')
            ->assertStatus(403)
            ->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_시간표를_조회할_수_있다()
    {
        $this->createAvailability(Weekday::MON, '08:00', '10:00');
        $this->createAvailability(Weekday::FRI, '08:00', '12:00');
        // 다른 센터 가능시간은 나오지 않는다
        $this->createAvailability(Weekday::SUN, '15:00', '18:00', ['center_id' => $this->seolleung->id]);

        // 마감 칸: 이번 주의 CANCELED 가 아닌 수업과 대기 신청 (다른 센터 수업 포함)
        $this->createLesson('2026-05-11 09:00:00', ['status' => LessonStatus::COMPLETED]);
        $this->createBooking('2026-05-15 10:00:00');
        $this->createLesson('2026-05-17 15:00:00', [], $this->seolleung);
        // 마감이 아닌 것: 취소 수업, 반려와 취소 신청, 다음 주 수업
        $this->createLesson('2026-05-15 08:00:00', ['status' => LessonStatus::CANCELED]);
        $this->createBooking('2026-05-15 09:00:00', ['status' => PtBookingStatus::REJECTED]);
        $this->createBooking('2026-05-15 11:00:00', ['status' => PtBookingStatus::CANCELED]);
        $this->createLesson('2026-05-18 09:00:00');

        $response = $this->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities")->assertStatus(200);

        $response->assertJsonPath('data.started_on', '2026-05-11')->assertJsonPath('data.ended_on', '2026-05-17');
        $this->assertEquals([
            ['date' => '2026-05-11', 'start_time' => '08:00', 'end_time' => '10:00'],
            ['date' => '2026-05-15', 'start_time' => '08:00', 'end_time' => '12:00'],
        ], $this->toTimes($response->json('data.availabilities')));
        $this->assertEquals([
            ['date' => '2026-05-11', 'start_time' => '09:00', 'end_time' => '10:00'],
            ['date' => '2026-05-15', 'start_time' => '10:00', 'end_time' => '11:00'],
            ['date' => '2026-05-17', 'start_time' => '15:00', 'end_time' => '16:00'],
        ], $response->json('data.closed'));

        // 날짜를 보내면 그 날짜가 든 주다
        $this->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities", ['date' => '2026-05-24'])
            ->assertStatus(200)
            ->assertJsonPath('data.started_on', '2026-05-18')
            ->assertJsonPath('data.closed', [['date' => '2026-05-18', 'start_time' => '09:00', 'end_time' => '10:00']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터_트레이너가_아니면_시간표를_조회할_수_없다()
    {
        // 다른 센터 트레이너, 휴직, 퇴사 트레이너
        $otherCenterTrainer = $this->createTrainer('박정호', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $onLeaveTrainer = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $resignedTrainer = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);

        foreach ([$otherCenterTrainer, $onLeaveTrainer, $resignedTrainer] as $trainer) {
            $this->json('get', "/api/trainers/{$trainer->id}/availabilities")
                ->assertStatus(403)
                ->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');
        }

        // 경로의 id 는 트레이너 id 로만 찾는다 (회원 계정은 trainers 에 없다). 없는 트레이너 id 는 404 다
        $missingTrainerId = Trainer::withTrashed()->max('id') + 1;

        $this->json('get', "/api/trainers/{$missingTrainerId}/availabilities")->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_헬스장을_고르지_않았으면_트레이너_시간표를_조회할_수_없다()
    {
        // 지금 센터가 없을 때와 지금 센터에 이어진 명부 행이 없을 때
        $this->user->update(['center_id' => null]);
        $this->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities")->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->user->update(['center_id' => $this->seolleung->id]);
        $this->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities")->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘부터_14일_동안_예약할_수_있는_시작_시각을_조회할_수_있다()
    {
        $this->createAvailability(Weekday::THU, '08:00', '10:00');
        $product = $this->createProduct();
        $longProduct = $this->createProduct(['name' => 'PT 90분', 'lesson_minutes' => 90]);

        $days = $this->getSlots(['pt_product_id' => $product->id])->assertStatus(200)->json('data');

        $this->assertEquals(['2026-05-13', '2026-05-14', '2026-05-15', '2026-05-16', '2026-05-17', '2026-05-18', '2026-05-19', '2026-05-20', '2026-05-21', '2026-05-22', '2026-05-23', '2026-05-24', '2026-05-25', '2026-05-26'], collect($days)->pluck('date')->all());
        // 매주 목요일이라 이번 주 14일과 다음 주 21일에 칸이 있다
        $this->assertEquals(['08:00', '09:00'], $days[1]['slots']);
        $this->assertEquals(['08:00', '09:00'], $days[8]['slots']);
        $this->assertEquals(array_fill(0, 12, []), collect($days)->except([1, 8])->pluck('slots')->values()->all());

        // 90분 수업은 08:00 에 시작해야 10:00 안에 끝난다
        $this->assertEquals(['08:00'], $this->getSlots(['pt_product_id' => $longProduct->id])->assertStatus(200)->json('data.1.slots'));

        // 이용권은 그 이용권의 1회 시간으로 만든다
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'lesson_minutes' => 90]);
        $this->assertEquals(['08:00'], $this->getSlots(['pt_ticket_id' => $ptTicket->id])->assertStatus(200)->json('data.1.slots'));

        // 상품과 이용권은 하나만 보낸다
        $this->getSlots([])->assertStatus(422);
        $this->getSlots(['pt_product_id' => $product->id, 'pt_ticket_id' => $ptTicket->id])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_예약_단위_간격의_시작_시각만_고를_수_있다()
    {
        // 예약 단위 30분이면 60분 수업도 30분마다 시작한다. 겹치는 가능시간이 없어 같은 시각이 두 번 나오지 않는다
        $this->createAvailability(Weekday::THU, '08:00', '10:00', ['slot_minutes' => 30]);
        $this->createAvailability(Weekday::THU, '20:00', '24:00', ['slot_minutes' => 120]);

        $this->assertEquals(['08:00', '08:30', '09:00', '20:00', '22:00'], $this->getSlots(['pt_product_id' => $this->createProduct()->id])->assertStatus(200)->json('data.1.slots'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_수업이나_대기_신청이_있는_시각을_고를_수_없다()
    {
        $this->createAvailability(Weekday::FRI, '08:00', '14:00');

        // 빠지는 시각: 예정 수업(08:00), 다른 회원 대기 신청(10:00), 다른 센터 수업(12:00). 30분 걸치는 대기 신청(13:30)은 13:00 을 막는다
        $this->createLesson('2026-05-15 08:00:00');
        $this->createBooking('2026-05-15 10:00:00');
        $this->createLesson('2026-05-15 12:00:00', [], $this->seolleung);
        $this->createBooking('2026-05-15 13:30:00', ['lesson_minutes' => 30]);
        // 남는 시각: 취소 수업(09:00), 반려 신청(11:00), 취소 신청(11:00)
        $this->createLesson('2026-05-15 09:00:00', ['status' => LessonStatus::CANCELED]);
        $this->createBooking('2026-05-15 11:00:00', ['status' => PtBookingStatus::REJECTED]);
        $this->createBooking('2026-05-15 11:00:00', ['status' => PtBookingStatus::CANCELED]);

        $this->assertEquals(['09:00', '11:00'], $this->getSlots(['pt_product_id' => $this->createProduct()->id])->assertStatus(200)->json('data.2.slots'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_이전에_시작하는_시각을_고를_수_없다()
    {
        $this->travelTo(Carbon::parse('2026-05-13 10:30:00'));
        $this->createAvailability(Weekday::WED, '08:00', '13:00');

        $days = $this->getSlots(['pt_product_id' => $this->createProduct()->id])->assertStatus(200)->json('data');

        // 오늘은 10:30 뒤에 시작하는 시각만, 다음 주 수요일은 날짜 칸(7일) 밖이다
        $this->assertEquals('2026-05-13', $days[0]['date']);
        $this->assertEquals(['12:00'], $days[0]['slots']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_30분_안에_시작하는_시각을_고를_수_없다()
    {
        // 시작 시각이 지금과 같으면 지난 시각이다. 신청과 수락이 정각을 거절하므로 시간 칸도 내주지 않는다 (HasScheduledTime::isStartPassed)
        $this->createAvailability(Weekday::WED, '08:00', '13:00');
        $product = $this->createProduct();

        $this->travelTo(Carbon::parse('2026-05-13 09:29:59'));
        $this->assertEquals(['10:00', '11:00', '12:00'], $this->getSlots(['pt_product_id' => $product->id])->assertStatus(200)->json('data.0.slots'));

        $this->travelTo(Carbon::parse('2026-05-13 09:30:00'));
        $this->assertEquals(['11:00', '12:00'], $this->getSlots(['pt_product_id' => $product->id])->assertStatus(200)->json('data.0.slots'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다회권_기간_밖의_날짜에는_시작_시각을_받지_않는다()
    {
        // 다회권으로 받는 시간 칸은 이용권 기간(started_on ~ expired_on) 밖의 날을 칸 없이 준다 (예약 변경 시간 칸과 같다). 신청은 그 날을 '이용권 기간 밖의 날짜입니다.' 로 거절한다
        foreach ([Weekday::WED, Weekday::THU, Weekday::FRI] as $day) {
            $this->createAvailability($day, '08:00', '13:00');
        }
        $product = $this->createProduct();
        $ptTicket = PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $this->kimMinsu->id, 'started_on' => '2026-05-14', 'expired_on' => '2026-05-14']);

        $slotsByDate = collect($this->getSlots(['pt_ticket_id' => $ptTicket->id])->assertStatus(200)->json('data'))->pluck('slots', 'date');

        $this->assertCount(14, $slotsByDate);
        $this->assertEquals([], $slotsByDate['2026-05-13']);
        $this->assertEquals(['08:00', '09:00', '10:00', '11:00', '12:00'], $slotsByDate['2026-05-14']);
        $this->assertEquals([], $slotsByDate['2026-05-15']);

        // 상품으로 받는 칸은 이용권 기간과 상관없다
        $this->assertEquals(['08:00', '09:00', '10:00', '11:00', '12:00'], $this->getSlots(['pt_product_id' => $product->id])->assertStatus(200)->json('data.2.slots'));

        $this->actingAs($this->user)->json('post', '/api/pt-bookings', ['trainer_id' => $this->kimMinsu->id, 'pt_ticket_id' => $ptTicket->id, 'date' => '2026-05-15', 'start_time' => '08:00', 'cancel_policy' => PtCancelPolicy::PREVIOUS_DAY])
            ->assertStatus(403)
            ->assertJsonPath('message', '이용권 기간 밖의 날짜입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_고를_수_없는_상품으로_시작_시각을_조회할_수_없다()
    {
        $this->createAvailability(Weekday::THU, '08:00', '10:00');
        $otherTrainer = $this->createTrainer('이지원', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $products = [
            '다른 트레이너 상품' => $this->createProduct(['trainer_id' => $otherTrainer->id]),
            '숨긴 상품' => $this->createProduct(['is_visible' => 0]),
            '다른 센터 상품' => $this->createProduct(['center_id' => $this->seolleung->id]),
            '지운 상품' => tap($this->createProduct())->delete(),
        ];

        foreach ($products as $label => $product) {
            $this->getSlots(['pt_product_id' => $product->id])->assertStatus(403)->assertJsonPath('message', '예약할 수 없는 상품입니다.');
        }

        $ptTickets = [
            '남의 이용권' => PtTicket::factory()->create(['center_user_id' => CenterUser::factory()->create(['center_id' => $this->gangnam->id])->id, 'trainer_id' => $this->kimMinsu->id]),
            '다른 트레이너 이용권' => PtTicket::factory()->for($this->leeJihoon)->create(['trainer_id' => $otherTrainer->id]),
        ];

        foreach ($ptTickets as $label => $ptTicket) {
            $this->getSlots(['pt_ticket_id' => $ptTicket->id])->assertStatus(403)->assertJsonPath('message', '예약할 수 없는 상품입니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터_트레이너가_아니면_시작_시각을_조회할_수_없다()
    {
        $onLeaveTrainer = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $product = $this->createProduct(['trainer_id' => $onLeaveTrainer->id]);

        $this->getSlots(['pt_product_id' => $product->id], $onLeaveTrainer)
            ->assertStatus(403)
            ->assertJsonPath('message', '이 헬스장에서 예약할 수 없는 트레이너입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_시간표_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 API 의 api 가드에서 통하지 않아 401 이다
        $this->actingAs($this->kimMinsu)->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities")
            ->assertStatus(401);

        // 대표 토큰도 owner 가드라 401 이다
        $this->actingAs(Owner::factory()->create())->json('get', "/api/trainers/{$this->kimMinsu->id}/availabilities")
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    private function toTimes(array $cells): array
    {
        return array_map(fn (array $cell) => ['date' => $cell['date'], 'start_time' => $cell['start_time'], 'end_time' => $cell['end_time']], $cells);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_가능시간을_수정하고_삭제하며_이미_잡힌_수업은_남는다()
    {
        $availability = $this->createAvailability(Weekday::MON, '08:00', '10:00');
        $other = $this->createAvailability(Weekday::MON, '14:00', '16:00');
        $lesson = $this->createLesson('2026-05-18 09:00:00');
        $data = ['day' => Weekday::MON, 'start_time' => '09:00', 'end_time' => '11:00', 'repeat_type' => AvailabilityRepeat::WEEKLY, 'slot_minutes' => 60, 'ended_on' => '2026-06-30', 'notify_users' => 0];
        $this->actingAs($this->kimMinsu);

        // 자기 자신과는 겹침으로 보지 않고, 요일과 반복이 같으면 첫 날짜를 지킨다
        $this->json('patch', "/api/trainer/availabilities/{$availability->id}", $data)->assertStatus(200)
            ->assertJsonPath('data.start_time', '09:00')->assertJsonPath('data.started_on', $availability->started_on);
        $this->json('patch', "/api/trainer/availabilities/{$availability->id}", [...$data, 'start_time' => '15:00', 'end_time' => '17:00'])
            ->assertJsonPath('message', Availability::OVERLAPPED_MESSAGE);
        $this->assertEquals('09:00', $availability->fresh()->start_time);

        $this->actingAs($this->createTrainer('장인범', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]));
        $this->json('delete', "/api/trainer/availabilities/{$availability->id}")->assertJsonPath('message', '지금 센터의 내 가능시간이 아닙니다.');
        $this->json('patch', "/api/trainer/availabilities/{$availability->id}", [...$data, 'start_time' => '07:00']);
        $this->assertEquals('09:00', $availability->fresh()->start_time);

        // 지금 센터가 아닌 내 가능시간은 지우지 않는다
        $elsewhere = $this->createAvailability(Weekday::TUE, '08:00', '10:00', ['center_id' => $this->seolleung->id]);
        $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/availabilities/{$elsewhere->id}")->assertJsonPath('message', '지금 센터의 내 가능시간이 아닙니다.');
        $this->assertNotNull($elsewhere->fresh());
        $elsewhere->delete();

        $this->actingAs($this->kimMinsu)->json('delete', "/api/trainer/availabilities/{$availability->id}")->assertStatus(200);
        $this->assertEquals([$other->id], Availability::query()->pluck('id')->all());
        $this->assertNotNull($lesson->fresh());
    }
}
