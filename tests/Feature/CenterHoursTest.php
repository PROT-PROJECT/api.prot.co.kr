<?php

namespace Tests\Feature;

use App\Enums\CenterHourType;
use App\Enums\ConsultationStatus;
use App\Enums\Weekday;
use App\Models\Center;
use App\Models\CenterHour;
use App\Models\CenterUser;
use App\Models\Consultation;
use App\Models\Owner;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;

/*
 * 02 센터와 소속: 대표 요일별 시간 (Api\Owner\CenterHourController). 운영 시간(OPERATION) 테스트와
 * 05 상담 신청의 상담 시간 설정 모달이 type CONSULTATION 으로 부르는 테스트(아래 상담 시간 단락)다
 */
class CenterHoursTest extends BaseTestCase
{
    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create();
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $this->actingAs($this->owner);
    }

    // 처음 값 8줄에 $changes(요일 => 바꿀 값)를 덮어쓴 저장 요청
    private function hoursForm(array $changes = [], string $type = CenterHourType::OPERATION): array
    {
        return [
            'type' => $type,
            'hours' => collect(CenterHour::DEFAULT_HOURS)
                ->map(fn (array $hour) => [...$hour, ...($changes[$hour['day']] ?? [])])
                ->all(),
        ];
    }

    private function saveHours(array $form)
    {
        return $this->json('patch', '/api/owner/center-hours', $form);
    }

    private function getStoredHour(Center $center, string $day, string $type = CenterHourType::OPERATION): CenterHour
    {
        return $center->hours()->where('type', $type)->where('day', $day)->firstOrFail();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터의_운영_시간을_조회할_수_있다()
    {
        // 줄을 거꾸로 다시 넣어 id 순서가 요일 순서와 다르게 한다
        $this->gangnam->operationHours()->delete();
        foreach (array_reverse(CenterHour::DEFAULT_HOURS) as $hour) {
            $this->gangnam->hours()->create([...$hour, 'type' => CenterHourType::OPERATION]);
        }

        $hours = $this->json('get', '/api/owner/center-hours', ['type' => CenterHourType::OPERATION])->assertStatus(200)->json('data');

        $this->assertCount(8, $hours);
        $this->assertEquals(Weekday::getValues(), collect($hours)->pluck('day')->all());
        $this->assertEquals([CenterHourType::OPERATION], collect($hours)->pluck('type')->unique()->values()->all());

        // 센터를 만들 때 들어간 처음 값 (월 ~ 금 06:00 ~ 23:00, 토 08:00 ~ 20:00, 일 09:00 ~ 18:00, 공휴일 09:00 ~ 18:00 휴무)
        $this->assertEquals(
            CenterHour::DEFAULT_HOURS,
            collect($hours)->map(fn (array $hour) => collect($hour)->only(['day', 'start_time', 'end_time', 'is_closed'])->all())->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터가_없으면_요일별_시간을_조회할_수_없다()
    {
        $this->owner->update(['center_id' => null]);

        $this->json('get', '/api/owner/center-hours', ['type' => CenterHourType::OPERATION])
            ->assertStatus(403)
            ->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->saveHours($this->hoursForm())
            ->assertStatus(403)
            ->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_종류를_보내지_않으면_요일별_시간을_조회할_수_없다()
    {
        $this->json('get', '/api/owner/center-hours')->assertStatus(422)->assertJsonValidationErrors('type');
        $this->json('get', '/api/owner/center-hours', ['type' => 'BREAK'])->assertStatus(422)->assertJsonValidationErrors('type');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_운영_시간을_한번에_저장할_수_있다()
    {
        // 센터를 만들 때 줄이 빠졌어도 저장하면 채워진다
        $this->getStoredHour($this->gangnam, Weekday::HOLIDAY)->delete();

        $hours = $this->saveHours($this->hoursForm([
            Weekday::SAT => ['start_time' => '07:00', 'end_time' => '22:00'],
            Weekday::SUN => ['is_closed' => 1],
        ]))->assertStatus(200)->json('data');

        $saturday = $this->getStoredHour($this->gangnam, Weekday::SAT);
        $this->assertEquals('07:00', $saturday->start_time);
        $this->assertEquals('22:00', $saturday->end_time);
        $this->assertEquals(0, $saturday->is_closed);
        $this->assertEquals(1, $this->getStoredHour($this->gangnam, Weekday::SUN)->is_closed);
        $this->assertEquals(8, $this->gangnam->operationHours()->count());

        // 조회와 같은 순서로 돌려준다
        $this->assertEquals(Weekday::getValues(), collect($hours)->pluck('day')->all());
        $this->assertEquals('07:00', $hours[5]['start_time']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_운영_시간을_저장해도_상담_시간은_그대로다()
    {
        $this->saveHours($this->hoursForm([Weekday::MON => ['start_time' => '05:00', 'end_time' => '23:30']]))->assertStatus(200);

        $consultationMonday = $this->getStoredHour($this->gangnam, Weekday::MON, CenterHourType::CONSULTATION);
        $this->assertEquals('06:00', $consultationMonday->start_time);
        $this->assertEquals('23:00', $consultationMonday->end_time);
        $this->assertEquals(8, $this->gangnam->consultationHours()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_운영_시간을_저장해도_다른_지점_시간은_그대로다()
    {
        $this->saveHours($this->hoursForm([Weekday::MON => ['start_time' => '05:00', 'end_time' => '23:30']]))->assertStatus(200);

        $this->assertEquals('05:00', $this->getStoredHour($this->gangnam, Weekday::MON)->start_time);
        $this->assertEquals('06:00', $this->getStoredHour($this->yeoksam, Weekday::MON)->start_time);
        $this->assertEquals(8, $this->yeoksam->operationHours()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_시작이_끝보다_늦은_운영_시간을_저장할_수_없다()
    {
        $this->saveHours($this->hoursForm([
            Weekday::MON => ['start_time' => '05:00'],
            Weekday::TUE => ['start_time' => '18:00', 'end_time' => '09:00'],
        ]))
            ->assertStatus(403)
            ->assertJsonPath('message', '화요일 시작 시간은 끝 시간보다 빨라야 합니다.');

        // 시작과 끝이 같아도 막는다 (자정을 넘기는 시간은 받지 않는다)
        $this->saveHours($this->hoursForm([Weekday::HOLIDAY => ['start_time' => '10:00', 'end_time' => '10:00', 'is_closed' => 0]]))
            ->assertStatus(403)
            ->assertJsonPath('message', '공휴일 시작 시간은 끝 시간보다 빨라야 합니다.');

        // 한 줄도 저장하지 않는다
        $this->assertEquals('06:00', $this->getStoredHour($this->gangnam, Weekday::MON)->start_time);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_휴무인_요일은_시간_순서와_상관없이_저장할_수_있다()
    {
        $this->saveHours($this->hoursForm([Weekday::SUN => ['start_time' => '18:00', 'end_time' => '09:00', 'is_closed' => true]]))
            ->assertStatus(200);

        $sunday = $this->getStoredHour($this->gangnam, Weekday::SUN);
        $this->assertEquals('18:00', $sunday->start_time);
        $this->assertEquals('09:00', $sunday->end_time);
        $this->assertEquals(1, $sunday->is_closed);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_24시까지_여는_운영_시간을_저장할_수_있다()
    {
        $this->saveHours($this->hoursForm([Weekday::FRI => ['start_time' => '00:00', 'end_time' => '24:00']]))->assertStatus(200);

        $friday = $this->getStoredHour($this->gangnam, Weekday::FRI);
        $this->assertEquals('00:00', $friday->start_time);
        $this->assertEquals('24:00', $friday->end_time);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_시간_모양이_틀리면_저장할_수_없다()
    {
        foreach (['25:00', '9:00', '24:00', '12:60', 900] as $startTime) {
            $this->saveHours($this->hoursForm([Weekday::MON => ['start_time' => $startTime]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('hours.0.start_time');
        }

        foreach (['24:30', '00:00', '25:00'] as $endTime) {
            $this->saveHours($this->hoursForm([Weekday::MON => ['end_time' => $endTime]]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('hours.0.end_time');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_요일이_빠지거나_겹치면_저장할_수_없다()
    {
        $form = $this->hoursForm();
        array_pop($form['hours']);

        $this->saveHours($form)->assertStatus(422)->assertJsonValidationErrors('hours');

        // 일요일 줄 대신 월요일을 한 번 더 보낸다
        $form = $this->hoursForm([Weekday::SUN => ['day' => Weekday::MON]]);

        $this->saveHours($form)->assertStatus(422)->assertJsonValidationErrors('hours.6.day');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_요일별_시간을_조회할_수_있다()
    {
        $hours = $this->json('get', '/api/owner/center-hours', ['type' => CenterHourType::OPERATION])->assertStatus(200)->json('data');

        $monday = $this->getStoredHour($this->gangnam, Weekday::MON);
        $this->assertEquals([
            'id' => $monday->id,
            'type' => CenterHourType::OPERATION,
            'day' => Weekday::MON,
            'start_time' => '06:00',
            'end_time' => '23:00',
            'is_closed' => 0,
        ], $hours[0]);
        $this->assertSame(1, $hours[7]['is_closed']);
    }

    // ─────────────────────────────────────────────────────────────
    // 상담 시간 (05 상담 시간 설정 모달)
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상담_시간_설정을_조회할_수_있다()
    {
        $hours = $this->json('get', '/api/owner/center-hours', ['type' => CenterHourType::CONSULTATION])->assertStatus(200)->json('data');

        $this->assertEquals(Weekday::getValues(), collect($hours)->pluck('day')->all());
        $this->assertEquals([CenterHourType::CONSULTATION], collect($hours)->pluck('type')->unique()->values()->all());
        // 지금 센터(강남점)의 상담 시간 줄이다
        $this->assertEquals($this->gangnam->consultationHours()->orderBy('id')->pluck('id')->all(), collect($hours)->pluck('id')->sort()->values()->all());

        // 센터를 만들 때 들어간 처음 값 (월 ~ 금 06:00 ~ 23:00, 토 08:00 ~ 20:00, 일 09:00 ~ 18:00, 공휴일 09:00 ~ 18:00 휴무)
        $this->assertEquals(
            CenterHour::DEFAULT_HOURS,
            collect($hours)->map(fn (array $hour) => collect($hour)->only(['day', 'start_time', 'end_time', 'is_closed'])->all())->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_요일별_상담_시간과_휴무를_저장할_수_있다()
    {
        // 2026년 5월 13일(수). 회원 이지훈(user)은 강남점을 다닌다
        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $this->user->update(['center_id' => $this->gangnam->id]);
        CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        $hours = $this->actingAs($this->owner)->saveHours($this->hoursForm([
            Weekday::THU => ['is_closed' => 1],
            Weekday::MON => ['start_time' => '10:00', 'end_time' => '20:00'],
        ], CenterHourType::CONSULTATION))->assertStatus(200)->json('data');

        // 휴무인 줄도 시간 칸 값을 저장한다 (모달은 휴무를 켜도 시간 칸 값을 남긴다)
        $thursday = $this->getStoredHour($this->gangnam, Weekday::THU, CenterHourType::CONSULTATION);
        $this->assertEquals(['06:00', '23:00', 1], [$thursday->start_time, $thursday->end_time, $thursday->is_closed]);
        $monday = $this->getStoredHour($this->gangnam, Weekday::MON, CenterHourType::CONSULTATION);
        $this->assertEquals(['10:00', '20:00', 0], [$monday->start_time, $monday->end_time, $monday->is_closed]);
        $this->assertEquals(8, $this->gangnam->consultationHours()->count());
        $this->assertEquals(Weekday::getValues(), collect($hours)->pluck('day')->all());

        // 회원이 신청할 수 있는 시도 바뀐다. 휴무로 바꾼 목요일은 빈 배열이다
        $availableHours = collect($this->actingAs($this->user)->json('get', '/api/consultations/available-times')->assertStatus(200)->json('data'))->pluck('hours', 'date');
        $this->assertEquals([], $availableHours['2026-05-14']);
        $this->assertEquals(collect(range(10, 19))->map(fn (int $hour) => sprintf('%02d:00', $hour))->all(), $availableHours['2026-05-18']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상담_시간을_저장해도_운영_시간은_그대로다()
    {
        $this->saveHours($this->hoursForm([Weekday::MON => ['start_time' => '10:00', 'end_time' => '20:00', 'is_closed' => 1]], CenterHourType::CONSULTATION))->assertStatus(200);

        $operationMonday = $this->getStoredHour($this->gangnam, Weekday::MON);
        $this->assertEquals(['06:00', '23:00', 0], [$operationMonday->start_time, $operationMonday->end_time, $operationMonday->is_closed]);
        $this->assertEquals(8, $this->gangnam->operationHours()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상담_시간을_바꿔도_이미_신청된_상담은_그대로다()
    {
        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));
        $centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id]);
        $pending = Consultation::factory()->visitingAt(Carbon::parse('2026-05-14 10:00:00'))->create(['center_user_id' => $centerUser->id]);
        $accepted = Consultation::factory()->accepted()->visitingAt(Carbon::parse('2026-05-14 11:00:00'))->create(['center_user_id' => $centerUser->id]);

        // 상담이 있는 목요일을 휴무로 바꾼다 (정해야할것 05-7)
        $this->saveHours($this->hoursForm([Weekday::THU => ['is_closed' => 1]], CenterHourType::CONSULTATION))->assertStatus(200);

        $this->assertDatabaseHas('consultations', ['id' => $pending->id, 'status' => ConsultationStatus::PENDING, 'visited_at' => '2026-05-14 10:00:00']);
        $this->assertDatabaseHas('consultations', ['id' => $accepted->id, 'status' => ConsultationStatus::ACCEPTED, 'visited_at' => '2026-05-14 11:00:00']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_지점_상담_시간을_바꾸지_않는다()
    {
        $this->saveHours($this->hoursForm([Weekday::MON => ['start_time' => '10:00', 'end_time' => '20:00']], CenterHourType::CONSULTATION))->assertStatus(200);

        $this->assertEquals('10:00', $this->getStoredHour($this->gangnam, Weekday::MON, CenterHourType::CONSULTATION)->start_time);
        $this->assertEquals('06:00', $this->getStoredHour($this->yeoksam, Weekday::MON, CenterHourType::CONSULTATION)->start_time);
        $this->assertEquals(8, $this->yeoksam->consultationHours()->count());

        // 지금 센터를 역삼점으로 바꾸면 역삼점 줄만 바뀐다
        $this->owner->update(['center_id' => $this->yeoksam->id]);
        $this->saveHours($this->hoursForm([Weekday::MON => ['start_time' => '07:00', 'end_time' => '21:00']], CenterHourType::CONSULTATION))->assertStatus(200);

        $this->assertEquals('07:00', $this->getStoredHour($this->yeoksam, Weekday::MON, CenterHourType::CONSULTATION)->start_time);
        $this->assertEquals('10:00', $this->getStoredHour($this->gangnam, Weekday::MON, CenterHourType::CONSULTATION)->start_time);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대표_요일별_시간_API_를_쓸_수_없다()
    {
        // 회원 토큰은 대표 API 의 owner 가드에서 통하지 않아 401 이다
        $this->actingAs($this->user)
            ->json('get', '/api/owner/center-hours', ['type' => CenterHourType::OPERATION])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }
}
