<?php

namespace Tests\Feature;

use App\Enums\CenterHourType;
use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Enums\NotificationType;
use App\Enums\Weekday;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Consultation;
use App\Models\Holiday;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\BaseTestCase;

/*
 * 05 상담 신청: 회원 상담신청(신청할 수 있는 시, 문의하기), 대표 회원 상담 신청 내역(목록, 분류 탭 건수, 캘린더, 수락, 반려), 관리자 상담 신청 API.
 * 대표 상담 시간 설정 모달(center-hours type CONSULTATION) 테스트는 02 의 CenterHoursTest 에 있다.
 * 2026년 5월 13일(수) 10시를 지금으로 둔다. 상담 시간은 센터를 만들 때 들어간 처음 값(월 ~ 금 06:00 ~ 23:00, 토 08:00 ~ 20:00, 일 09:00 ~ 18:00, 공휴일 휴무)이다
 */
class ConsultationsTest extends BaseTestCase
{
    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    // 로그인한 회원 이지훈(user)의 강남점 명부 행
    private CenterUser $leeJihoon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-13 10:00:00'));

        // 대표 박지훈의 강남점(지금 센터)과 역삼점, 다른 대표의 짐무드 선릉점
        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $otherOwner = Owner::factory()->create();
        $this->seolleung = Center::factory()->create(['owner_id' => $otherOwner->id, 'name' => '짐무드 선릉점']);
        $otherOwner->update(['center_id' => $this->seolleung->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
    }

    // 그 센터(기본 강남점)의 앱과 이어진 명부 행
    private function createCenterUser(string $name, ?Center $center = null): CenterUser
    {
        $center ??= $this->gangnam;

        return CenterUser::factory()->create([
            'center_id' => $center->id,
            'user_id' => User::factory()->create(['name' => $name, 'center_id' => $center->id])->id,
        ]);
    }

    // 그 명부 행의 상담 신청. 기본은 PT 등록 미응답이다
    private function createConsultation(CenterUser $centerUser, string $visitedAt, array $attributes = []): Consultation
    {
        return Consultation::factory()->visitingAt(Carbon::parse($visitedAt))->create(['center_user_id' => $centerUser->id, ...$attributes]);
    }

    private function updateConsultationHour(string $day, array $attributes): void
    {
        $this->gangnam->hours()->where('type', CenterHourType::CONSULTATION)->where('day', $day)->update($attributes);
    }

    // 'HH:00' 시 목록 ($from 시부터 $to 시까지)
    private static function hours(int $from, int $to): array
    {
        return collect(range($from, $to))->map(fn (int $hour) => sprintf('%02d:00', $hour))->all();
    }

    private function getAvailableTimes()
    {
        return $this->actingAs($this->user)->json('get', '/api/consultations/available-times');
    }

    // 회원 이지훈이 그날 신청할 수 있는 시
    private function getHoursOf(string $date): array
    {
        return collect($this->getAvailableTimes()->assertStatus(200)->json('data'))->firstWhere('date', $date)['hours'];
    }

    // 이지훈의 상담 신청. 기본은 내일(목) 10:00 PT 등록이다
    private function storeConsultation(array $data = [])
    {
        return $this->actingAs($this->user)->json('post', '/api/consultations', [
            'purpose' => ConsultationPurpose::PT,
            'visit_date' => '2026-05-14',
            'visit_time' => '10:00',
            ...$data,
        ]);
    }

    private function ownerJson(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->owner)->json($method, $uri, $data);
    }

    // 대표 목록(또는 캘린더 $uri)의 상담 id 순서
    private function getOwnerIds(array $filters = [], string $uri = '/api/owner/consultations'): array
    {
        return collect($this->ownerJson('get', $uri, $filters)->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // 대표 목록의 그 상담 행
    private function getOwnerRow(Consultation $consultation): array
    {
        return collect($this->ownerJson('get', '/api/owner/consultations')->assertStatus(200)->json('data'))->firstWhere('id', $consultation->id);
    }

    private function accept(Consultation $consultation)
    {
        return $this->ownerJson('patch', "/api/owner/consultations/{$consultation->id}/accept");
    }

    private function reject(Consultation $consultation, ?string $rejectReason = '해당 시간에는 상담할 수 있는 직원이 없어요.')
    {
        return $this->ownerJson('patch', "/api/owner/consultations/{$consultation->id}/reject", ['reject_reason' => $rejectReason]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘부터_14일_동안_날짜별로_신청할_수_있는_시를_조회할_수_있다()
    {
        $days = $this->getAvailableTimes()->assertStatus(200)->json('data');

        $this->assertSame([
            ['date' => '2026-05-13', 'hours' => self::hours(10, 22)],
            ['date' => '2026-05-14', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-15', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-16', 'hours' => self::hours(8, 19)],
            ['date' => '2026-05-17', 'hours' => self::hours(9, 17)],
            ['date' => '2026-05-18', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-19', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-20', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-21', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-22', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-23', 'hours' => self::hours(8, 19)],
            ['date' => '2026-05-24', 'hours' => self::hours(9, 17)],
            ['date' => '2026-05-25', 'hours' => self::hours(6, 22)],
            ['date' => '2026-05-26', 'hours' => self::hours(6, 22)],
        ], $days);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_상담_휴무인_날에는_신청할_수_있는_시가_없다()
    {
        $this->updateConsultationHour(Weekday::THU, ['is_closed' => 1]);
        // 운영 시간 휴무는 상담 시간과 상관없다
        $this->gangnam->hours()->where('type', CenterHourType::OPERATION)->where('day', Weekday::FRI)->update(['is_closed' => 1]);

        $hours = collect($this->getAvailableTimes()->assertStatus(200)->json('data'))->pluck('hours', 'date');

        $this->assertEquals([], $hours['2026-05-14']);
        $this->assertEquals(self::hours(6, 22), $hours['2026-05-15']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_공휴일에는_공휴일_상담_시간을_따른다()
    {
        Holiday::factory()->create(['date' => '2026-05-15', 'name' => '임시공휴일']);

        // 공휴일 줄 처음 값은 휴무다
        $this->assertEquals([], $this->getHoursOf('2026-05-15'));

        // 휴무를 끄면 금요일 줄(06:00 ~ 23:00)이 아니라 공휴일 줄 시간대로 나온다
        $this->updateConsultationHour(Weekday::HOLIDAY, ['is_closed' => 0, 'start_time' => '10:00', 'end_time' => '16:00']);
        $this->assertEquals(self::hours(10, 15), $this->getHoursOf('2026-05-15'));
        $this->assertEquals(self::hours(6, 22), $this->getHoursOf('2026-05-14'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_상담_시간_안에_한_시간이_다_들어가는_시만_고를_수_있다()
    {
        $this->updateConsultationHour(Weekday::THU, ['start_time' => '06:30', 'end_time' => '22:30']);
        $this->assertEquals(self::hours(7, 21), $this->getHoursOf('2026-05-14'));

        $this->updateConsultationHour(Weekday::THU, ['end_time' => '24:00']);
        $this->assertEquals(self::hours(7, 23), $this->getHoursOf('2026-05-14'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대기나_수락된_상담이_있는_시를_고를_수_없다()
    {
        $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 10:00:00');
        $this->createConsultation($this->createCenterUser('이도윤'), '2026-05-14 11:00:00', ['status' => ConsultationStatus::ACCEPTED]);
        $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 12:00:00', ['status' => ConsultationStatus::REJECTED]);
        // 다른 센터 상담은 영향을 주지 않는다
        $this->createConsultation($this->createCenterUser('오하늘', $this->seolleung), '2026-05-14 13:00:00');

        $this->assertEquals(array_values(array_diff(self::hours(6, 22), ['10:00', '11:00'])), $this->getHoursOf('2026-05-14'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_이전에_시작하는_시를_고를_수_없다()
    {
        $this->travelTo(Carbon::parse('2026-05-13 10:30:00'));
        $this->assertEquals(self::hours(11, 22), $this->getHoursOf('2026-05-13'));

        // 정각에는 그 시부터 고를 수 있다
        $this->travelTo(Carbon::parse('2026-05-13 21:00:00'));
        $this->assertEquals(['21:00', '22:00'], $this->getHoursOf('2026-05-13'));

        $this->travelTo(Carbon::parse('2026-05-13 22:00:01'));
        $this->assertEquals([], $this->getHoursOf('2026-05-13'));
        $this->assertEquals(self::hours(6, 22), $this->getHoursOf('2026-05-14'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_헬스장을_고르지_않았으면_신청할_수_있는_시를_조회할_수_없다()
    {
        // 지금 센터가 없거나, 지금 센터(역삼점)에 명부 행이 없다
        foreach ([null, $this->yeoksam->id] as $centerId) {
            $this->user->update(['center_id' => $centerId]);

            $this->getAvailableTimes()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_상담을_신청할_수_있다()
    {
        $response = $this->storeConsultation([
            'purpose' => ConsultationPurpose::MEMBERSHIP,
            'description' => '오전에 방문해서 회원권 상담 받고 싶어요.',
        ])->assertStatus(200);

        $response->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center_user_id', $this->leeJihoon->id)
            ->assertJsonPath('data.purpose', ConsultationPurpose::MEMBERSHIP)
            ->assertJsonPath('data.visited_at', '2026-05-14 10:00:00')
            ->assertJsonPath('data.description', '오전에 방문해서 회원권 상담 받고 싶어요.')
            ->assertJsonPath('data.status', ConsultationStatus::PENDING)
            ->assertJsonPath('data.reject_reason', null)
            ->assertJsonPath('data.answered_at', null);
        $this->assertDatabaseHas('consultations', [
            'id' => $response->json('data.id'),
            'center_id' => $this->gangnam->id,
            'center_user_id' => $this->leeJihoon->id,
            'visited_at' => '2026-05-14 10:00:00',
            'status' => ConsultationStatus::PENDING,
        ]);
        // BaseFormRequest 가 넣는 user_id 는 컬럼이 없어 저장되지 않는다
        $this->assertFalse(Schema::hasColumn('consultations', 'user_id'));
        $this->assertSame(['OWNER_CONSULTATION_REQUESTED'], Notification::query()->pluck('type')->all());

        // 그 시가 신청할 수 있는 시에서 빠진다
        $this->assertEquals(array_values(array_diff(self::hours(6, 22), ['10:00'])), $this->getHoursOf('2026-05-14'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_요청에_보낸_센터와_상관없이_지금_센터로_신청된다()
    {
        $seolleungCenterUser = $this->createCenterUser('오하늘', $this->seolleung);

        $response = $this->storeConsultation([
            'center_id' => $this->seolleung->id,
            'center_user_id' => $seolleungCenterUser->id,
            'status' => ConsultationStatus::ACCEPTED,
            'answered_at' => '2026-05-13 09:00:00',
        ])->assertStatus(200);

        $this->assertDatabaseHas('consultations', [
            'id' => $response->json('data.id'),
            'center_id' => $this->gangnam->id,
            'center_user_id' => $this->leeJihoon->id,
            'status' => ConsultationStatus::PENDING,
            'answered_at' => null,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지난_시간에_상담을_신청할_수_없다()
    {
        foreach ([['visit_date' => '2026-05-13', 'visit_time' => '09:00'], ['visit_date' => '2026-05-12', 'visit_time' => '15:00']] as $data) {
            $this->storeConsultation($data)->assertStatus(403)->assertJsonPath('message', '지난 시간은 신청할 수 없습니다.');
        }

        $this->assertEquals(0, Consultation::query()->count());

        // 지금 시작하는 시는 된다
        $this->storeConsultation(['visit_date' => '2026-05-13', 'visit_time' => '10:00'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_오늘부터_14일_밖의_시간에_상담을_신청할_수_없다()
    {
        $this->storeConsultation(['visit_date' => '2026-05-27'])
            ->assertStatus(403)
            ->assertJsonPath('message', '오늘부터 14일 안의 시간만 신청할 수 있습니다.');
        $this->assertEquals(0, Consultation::query()->count());

        $this->storeConsultation(['visit_date' => '2026-05-26'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_상담_시간이_아닌_시간에_상담을_신청할_수_없다()
    {
        $this->updateConsultationHour(Weekday::FRI, ['is_closed' => 1]);
        Holiday::factory()->create(['date' => '2026-05-18', 'name' => '임시공휴일']);

        $cases = [
            '시작 전' => ['visit_date' => '2026-05-14', 'visit_time' => '05:00'],
            '끝까지 한 시간이 남지 않은 시' => ['visit_date' => '2026-05-14', 'visit_time' => '23:00'],
            '일요일 끝 시' => ['visit_date' => '2026-05-17', 'visit_time' => '18:00'],
            '상담 휴무인 요일' => ['visit_date' => '2026-05-15', 'visit_time' => '10:00'],
            '공휴일 (공휴일 줄 처음 값 휴무)' => ['visit_date' => '2026-05-18', 'visit_time' => '10:00'],
        ];

        foreach ($cases as $label => $data) {
            $this->storeConsultation($data)->assertStatus(403)->assertJsonPath('message', '상담 시간이 아닙니다.');
        }

        $this->assertEquals(0, Consultation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이미_신청된_시간에_상담을_신청할_수_없다()
    {
        $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 10:00:00');
        $this->createConsultation($this->createCenterUser('이도윤'), '2026-05-14 11:00:00', ['status' => ConsultationStatus::ACCEPTED]);
        $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 12:00:00', ['status' => ConsultationStatus::REJECTED]);

        foreach (['10:00', '11:00'] as $time) {
            $this->storeConsultation(['visit_time' => $time])
                ->assertStatus(403)
                ->assertJsonPath('message', '이미 신청된 시간입니다. 다른 시간을 골라 주세요.');
        }

        $this->assertEquals(0, $this->leeJihoon->consultations()->count());

        // 반려된 상담만 있는 시는 다시 신청할 수 있다
        $this->storeConsultation(['visit_time' => '12:00'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_신청이_잠금을_기다리는_사이_먼저_들어온_신청이_있으면_신청되지_않는다()
    {
        // 센터 잠금을 기다리는 사이 다른 회원이 같은 시를, 또는 같은 회원이 다른 시를 먼저 신청한 경우
        $cases = [
            '다른 회원의 같은 시' => [fn () => $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 10:00:00'), '이미 신청된 시간입니다. 다른 시간을 골라 주세요.'],
            '같은 회원의 다른 시' => [fn () => $this->createConsultation($this->leeJihoon, '2026-05-15 10:00:00'), '이미 신청한 상담이 있습니다.'],
        ];

        foreach ($cases as $label => [$applyFirst, $message]) {
            Consultation::query()->delete();
            $this->changeWhenLocked($this->gangnam, $applyFirst);

            $this->storeConsultation()->assertStatus(403)->assertJsonPath('message', $message);

            $this->assertEquals(1, Consultation::query()->count(), $label);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_상담을_신청할_때_명부_행을_센터_행보다_먼저_잡는다()
    {
        // 잠그는 순서는 명부 행, 센터다 (체크인, PT 예약 신청, 운동 시작과 같다). 반대면 같은 회원의 동시 요청이 MySQL 에서 교착하는데 SQLite 테스트 DB 로는 재현되지 않아 잡는 순서만 본다
        $lockOrder = $this->recordLockOrder([$this->leeJihoon, $this->gangnam], [Consultation::class]);

        $this->storeConsultation()->assertStatus(200);

        $this->assertEquals(['CenterUser', 'Center', 'new Consultation'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_방문_전인_대기나_수락_상담이_있으면_새로_신청할_수_없다()
    {
        $upcoming = $this->createConsultation($this->leeJihoon, '2026-05-15 10:00:00');

        foreach ([ConsultationStatus::PENDING, ConsultationStatus::ACCEPTED] as $status) {
            $upcoming->update(['status' => $status]);

            $this->storeConsultation()->assertStatus(403)->assertJsonPath('message', '이미 신청한 상담이 있습니다.');
        }

        // 방문이 지났거나 반려된 상담만 있으면 신청할 수 있다. 다른 센터 명부 행의 상담은 세지 않는다
        $upcoming->update(['status' => ConsultationStatus::REJECTED]);
        $this->createConsultation($this->leeJihoon, '2026-05-13 09:00:00');
        $this->createConsultation($this->leeJihoon, '2026-05-12 15:00:00', ['status' => ConsultationStatus::ACCEPTED]);
        $this->createConsultation(CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]), '2026-05-16 10:00:00');

        $this->storeConsultation()->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_헬스장을_고르지_않았으면_상담을_신청할_수_없다()
    {
        foreach ([null, $this->yeoksam->id] as $centerId) {
            $this->user->update(['center_id' => $centerId]);

            $this->storeConsultation()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }

        $this->assertEquals(0, Consultation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_형식이_틀린_값으로_상담을_신청할_수_없다()
    {
        $invalidValues = [
            'purpose' => [null, 'YOGA'],
            'visit_date' => [null, '2026/05/14', '2026-05-32'],
            // 정각에 시작하는 1시간 칸만 받는다
            'visit_time' => [null, '10:30', '9:00', '24:00', 1000],
            'description' => [str_repeat('가', 201)],
        ];

        foreach ($invalidValues as $field => $values) {
            foreach ($values as $value) {
                $this->storeConsultation([$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, Consultation::query()->count());

        // 요청 사항은 비워도 되고 200자까지 받는다
        $this->storeConsultation(['description' => str_repeat('가', 200)])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_상담을_신청할_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드에서 통하지 않아 401 이다 (UserMiddleware)
        $trainer = Trainer::factory()->create(['center_id' => $this->gangnam->id]);

        $this->actingAs($trainer)->json('post', '/api/consultations', [
            'purpose' => ConsultationPurpose::PT,
            'visit_date' => '2026-05-14',
            'visit_time' => '10:00',
        ])->assertStatus(401)->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($trainer)->json('get', '/api/consultations/available-times')->assertStatus(401);

        $this->assertEquals(0, Consultation::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_상담_신청_목록을_조회할_수_있다()
    {
        $older = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00', ['created_at' => '2026-05-12 09:00:00']);
        $newer = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 11:00:00', ['created_at' => '2026-05-13 09:30:00']);
        // 나오지 않는 상담: 내 다른 지점(역삼점), 다른 대표의 센터
        $this->createConsultation($this->createCenterUser('서지안', $this->yeoksam), '2026-05-14 10:00:00');
        $this->createConsultation($this->createCenterUser('오하늘', $this->seolleung), '2026-05-14 10:00:00');

        $response = $this->ownerJson('get', '/api/owner/consultations')->assertStatus(200);

        // 최신순 (정렬 버튼 "최신순"), 한 페이지 10건
        $this->assertEquals([$newer->id, $older->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.center_user.name', '김민지');
        $this->ownerJson('get', '/api/owner/consultations', ['per_page' => 1])->assertStatus(200)->assertJsonPath('meta.last_page', 2);

        // 지금 센터가 비었거나 내 지점이 아니면 지금 센터가 없다
        foreach ([null, $this->seolleung->id] as $centerId) {
            $this->owner->update(['center_id' => $centerId]);

            $this->ownerJson('get', '/api/owner/consultations')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_미응답_상담_신청만_조회할_수_있다()
    {
        $pending = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 10:00:00');
        $this->createConsultation($this->createCenterUser('이도윤'), '2026-05-14 11:00:00', ['status' => ConsultationStatus::ACCEPTED]);
        $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 12:00:00', ['status' => ConsultationStatus::REJECTED]);

        $this->assertEquals([$pending->id], $this->getOwnerIds(['status' => ConsultationStatus::PENDING]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_방문_목적별로_상담_신청을_조회할_수_있다()
    {
        $membership = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00', ['purpose' => ConsultationPurpose::MEMBERSHIP]);
        $pt = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 11:00:00', ['purpose' => ConsultationPurpose::PT]);

        $this->assertEquals([$membership->id], $this->getOwnerIds(['purpose' => ConsultationPurpose::MEMBERSHIP]));
        $this->assertEquals([$pt->id], $this->getOwnerIds(['purpose' => ConsultationPurpose::PT]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원_이름으로_상담_신청을_검색할_수_있다()
    {
        $jungTaewoo = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00', ['created_at' => '2026-05-13 09:00:00']);
        // 명부에서 지운 회원 이름도 찾는다
        $deletedCenterUser = $this->createCenterUser('김태우');
        $deletedCenterUserConsultation = $this->createConsultation($deletedCenterUser, '2026-05-14 11:00:00', ['created_at' => '2026-05-13 08:00:00']);
        $deletedCenterUser->delete();
        $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 12:00:00');

        $this->assertEquals([$jungTaewoo->id, $deletedCenterUserConsultation->id], $this->getOwnerIds(['word' => '태우']));
        $this->assertEquals([], $this->getOwnerIds(['word' => '박서연']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_신청일_기간으로_상담_신청을_조회할_수_있다()
    {
        $centerUser = $this->createCenterUser('정태우');
        // 방문 일시는 기간 안이어도 신청일이 기간 밖이면 빠진다
        $this->createConsultation($centerUser, '2026-05-11 10:00:00', ['created_at' => '2026-05-10 23:59:59']);
        $first = $this->createConsultation($centerUser, '2026-05-14 10:00:00', ['created_at' => '2026-05-11 00:00:00']);
        $last = $this->createConsultation($centerUser, '2026-05-14 11:00:00', ['created_at' => '2026-05-12 23:59:59']);
        $after = $this->createConsultation($centerUser, '2026-05-12 10:00:00', ['created_at' => '2026-05-13 00:00:00']);

        // 끝 날짜는 그날 23:59:59 까지다
        $this->assertEquals([$last->id, $first->id], $this->getOwnerIds(['started_at' => '2026-05-11', 'ended_at' => '2026-05-12']));
        $this->assertEquals([$after->id, $last->id], $this->getOwnerIds(['started_at' => '2026-05-12']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_분류별_상담_신청_건수를_조회할_수_있다()
    {
        $jungTaewoo = $this->createCenterUser('정태우');
        $kimMinji = $this->createCenterUser('김민지');
        $this->createConsultation($jungTaewoo, '2026-05-14 10:00:00', ['purpose' => ConsultationPurpose::MEMBERSHIP, 'created_at' => '2026-05-12 09:00:00']);
        $this->createConsultation($jungTaewoo, '2026-05-14 11:00:00', ['purpose' => ConsultationPurpose::MEMBERSHIP, 'status' => ConsultationStatus::ACCEPTED, 'created_at' => '2026-05-12 10:00:00']);
        $this->createConsultation($kimMinji, '2026-05-14 12:00:00', ['purpose' => ConsultationPurpose::PT, 'status' => ConsultationStatus::ACCEPTED, 'created_at' => '2026-05-12 11:00:00']);
        $this->createConsultation($kimMinji, '2026-05-14 13:00:00', ['purpose' => ConsultationPurpose::PT, 'created_at' => '2026-05-10 11:00:00']);
        // 다른 센터 상담은 세지 않는다
        $this->createConsultation($this->createCenterUser('서지안', $this->yeoksam), '2026-05-14 10:00:00');

        // 키는 enum 값이고 없는 값도 0 으로 내려준다
        $this->ownerJson('get', '/api/owner/consultations/counts')->assertStatus(200)->assertJsonPath('data', [
            'total' => 4,
            'statuses' => [ConsultationStatus::PENDING => 2, ConsultationStatus::ACCEPTED => 2, ConsultationStatus::REJECTED => 0],
            'purposes' => [ConsultationPurpose::MEMBERSHIP => 2, ConsultationPurpose::PT => 2],
        ]);

        // 목록과 같은 검색어, 기간으로 센다. 분류 탭 조건(status, purpose)은 보내도 걸지 않는다
        $this->ownerJson('get', '/api/owner/consultations/counts', [
            'word' => '태우',
            'started_at' => '2026-05-11',
            'ended_at' => '2026-05-12',
            'status' => ConsultationStatus::ACCEPTED,
            'purpose' => ConsultationPurpose::PT,
        ])->assertStatus(200)->assertJsonPath('data', [
            'total' => 2,
            'statuses' => [ConsultationStatus::PENDING => 1, ConsultationStatus::ACCEPTED => 1, ConsultationStatus::REJECTED => 0],
            'purposes' => [ConsultationPurpose::MEMBERSHIP => 2, ConsultationPurpose::PT => 0],
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_기간_안의_상담_신청을_캘린더로_조회할_수_있다()
    {
        $jungTaewoo = $this->createCenterUser('정태우');
        $kimMinji = $this->createCenterUser('김민지');
        $monday = $this->createConsultation($jungTaewoo, '2026-05-11 06:00:00', ['status' => ConsultationStatus::ACCEPTED, 'purpose' => ConsultationPurpose::MEMBERSHIP]);
        $sunday = $this->createConsultation($kimMinji, '2026-05-17 17:00:00');
        $thursday = $this->createConsultation($jungTaewoo, '2026-05-14 10:00:00', ['status' => ConsultationStatus::ACCEPTED, 'purpose' => ConsultationPurpose::MEMBERSHIP]);
        // 나오지 않는 상담: 반려(시간 칸을 차지하지 않는다), 기간 밖(지난 일요일, 다음 월요일), 다른 센터
        $this->createConsultation($kimMinji, '2026-05-12 10:00:00', ['status' => ConsultationStatus::REJECTED]);
        $this->createConsultation($kimMinji, '2026-05-10 17:00:00');
        $this->createConsultation($kimMinji, '2026-05-18 06:00:00');
        $this->createConsultation($this->createCenterUser('서지안', $this->yeoksam), '2026-05-12 10:00:00');

        $week = ['started_at' => '2026-05-11', 'ended_at' => '2026-05-17'];
        $response = $this->ownerJson('get', '/api/owner/consultations/calendar', $week)->assertStatus(200);

        // 방문 순서이고 페이지가 없다
        $this->assertEquals([$monday->id, $thursday->id, $sunday->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertArrayNotHasKey('meta', $response->json());
        $response->assertJsonPath('data.0.center_user.name', '정태우');

        // status, purpose, word 를 보내면 그 상담만. 반려를 보내도 시간 칸을 차지하는 상태만 내려준다
        $calendarUri = '/api/owner/consultations/calendar';
        $this->assertEquals([$sunday->id], $this->getOwnerIds([...$week, 'status' => ConsultationStatus::PENDING], $calendarUri));
        $this->assertEquals([], $this->getOwnerIds([...$week, 'status' => ConsultationStatus::REJECTED], $calendarUri));
        $this->assertEquals([$monday->id, $thursday->id], $this->getOwnerIds([...$week, 'purpose' => ConsultationPurpose::MEMBERSHIP], $calendarUri));
        $this->assertEquals([$sunday->id], $this->getOwnerIds([...$week, 'word' => '민지'], $calendarUri));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_형식이_틀린_값으로_상담_신청을_조회할_수_없다()
    {
        $cases = [
            ['/api/owner/consultations', ['status' => 'CANCELED'], 'status'],
            ['/api/owner/consultations', ['purpose' => 'YOGA'], 'purpose'],
            ['/api/owner/consultations', ['started_at' => '2026-05-12', 'ended_at' => '2026-05-11'], 'ended_at'],
            ['/api/owner/consultations/counts', ['started_at' => 'abc'], 'started_at'],
            // 캘린더는 기간을 꼭 보낸다
            ['/api/owner/consultations/calendar', ['ended_at' => '2026-05-17'], 'started_at'],
            ['/api/owner/consultations/calendar', ['started_at' => '2026-05-11'], 'ended_at'],
        ];

        foreach ($cases as [$uri, $data, $field]) {
            $this->ownerJson('get', $uri, $data)->assertStatus(422)->assertJsonValidationErrors($field);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상담_신청을_수락할_수_있다()
    {
        $this->fakeFcm();
        $jungTaewoo = $this->createCenterUser('정태우');
        $consultation = $this->createConsultation($jungTaewoo, '2026-05-14 10:00:00');

        $this->accept($consultation)
            ->assertStatus(200)
            ->assertJsonPath('data.status', ConsultationStatus::ACCEPTED)
            ->assertJsonPath('data.answered_at', '2026-05-13 10:00:00')
            ->assertJsonPath('data.center_user.name', '정태우');

        $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => ConsultationStatus::ACCEPTED, 'answered_at' => '2026-05-13 10:00:00']);

        // 명부 행의 회원 계정에게 상담 수락 알림이 간다. 알림은 이 상담을 가리킨다
        $notification = Notification::query()->where('type', NotificationType::CONSULTATION_ACCEPTED)->sole();
        $this->assertEquals(
            [$jungTaewoo->user->getMorphClass(), $jungTaewoo->user_id, '스트롱핏 강남점', '상담 신청이 수락됐어요', 'consultation', $consultation->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_탈퇴했거나_명부에서_지운_회원의_미응답_상담도_수락할_수_있다()
    {
        // 수락은 막지 않는다 (정해야할것 05-8). 탈퇴한 계정에는 수락 알림이 가지 않는다 (SendNotification 이 탈퇴한 계정을 뺀다).
        // 명부에서만 지운 회원은 계정이 살아 있어 알림이 간다 (07 예약 반려 알림과 같다)
        $this->fakeFcm();
        $withdrawn = $this->createCenterUser('정태우');
        $withdrawnConsultation = $this->createConsultation($withdrawn, '2026-05-14 10:00:00');
        $withdrawn->user->withdraw(null);
        $deleted = $this->createCenterUser('김민지');
        $deletedConsultation = $this->createConsultation($deleted, '2026-05-14 11:00:00');
        $deleted->delete();

        foreach ([$withdrawnConsultation, $deletedConsultation] as $consultation) {
            $this->accept($consultation)->assertStatus(200)->assertJsonPath('data.status', ConsultationStatus::ACCEPTED);
            $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => ConsultationStatus::ACCEPTED, 'answered_at' => '2026-05-13 10:00:00']);
        }

        $this->assertEquals(
            [[$deleted->user->getMorphClass(), $deleted->user_id]],
            Notification::query()->where('type', NotificationType::CONSULTATION_ACCEPTED)->get()->map(fn (Notification $notification) => [$notification->account_type, $notification->account_id])->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_상담_신청을_수락할_수_없다()
    {
        // 다른 대표의 센터, 대표가 가진 다른 지점(역삼점) 모두 지금 센터가 아니다
        $consultations = [
            $this->createConsultation($this->createCenterUser('오하늘', $this->seolleung), '2026-05-14 10:00:00'),
            $this->createConsultation($this->createCenterUser('서지안', $this->yeoksam), '2026-05-14 10:00:00'),
        ];

        foreach ($consultations as $consultation) {
            $this->accept($consultation)->assertStatus(403)->assertJsonPath('message', '자기 센터 상담 신청만 처리할 수 있습니다.');
            $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => ConsultationStatus::PENDING, 'answered_at' => null]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미_처리한_상담_신청을_수락할_수_없다()
    {
        $centerUser = $this->createCenterUser('정태우');

        foreach ([ConsultationStatus::ACCEPTED, ConsultationStatus::REJECTED] as $index => $status) {
            $consultation = $this->createConsultation($centerUser, '2026-05-14 1' . $index . ':00:00', ['status' => $status, 'answered_at' => '2026-05-12 10:00:00']);

            $this->accept($consultation)->assertStatus(403)->assertJsonPath('message', '이미 처리한 상담 신청입니다.');
            $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => $status, 'answered_at' => '2026-05-12 10:00:00']);
        }

        // 같은 신청을 두 번 수락하면 뒤 요청은 막힌다
        $consultation = $this->createConsultation($centerUser, '2026-05-14 12:00:00');
        $this->accept($consultation)->assertStatus(200);
        $this->accept($consultation)->assertStatus(403)->assertJsonPath('message', '이미 처리한 상담 신청입니다.');

        $this->assertEquals(1, Notification::query()->where('type', NotificationType::CONSULTATION_ACCEPTED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_방문_시간이_지난_상담_신청을_수락할_수_없다()
    {
        $centerUser = $this->createCenterUser('정태우');
        $past = $this->createConsultation($centerUser, '2026-05-13 09:00:00');

        $this->accept($past)->assertStatus(403)->assertJsonPath('message', '방문 시간이 지난 상담 신청은 수락할 수 없습니다.');
        $this->assertDatabaseHas('consultations', ['id' => $past->id, 'status' => ConsultationStatus::PENDING, 'answered_at' => null]);

        // 지금 시작하는 상담은 수락한다
        $this->accept($this->createConsultation($centerUser, '2026-05-13 10:00:00'))->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_반려_사유를_적어_상담_신청을_반려할_수_있다()
    {
        $this->fakeFcm();
        $kimMinji = $this->createCenterUser('김민지');
        $consultation = $this->createConsultation($kimMinji, '2026-05-14 10:00:00');
        $this->assertNotContains('10:00', $this->getHoursOf('2026-05-14'));

        $this->reject($consultation, '해당 시간에는 상담할 수 있는 직원이 없어요.')
            ->assertStatus(200)
            ->assertJsonPath('data.status', ConsultationStatus::REJECTED)
            ->assertJsonPath('data.reject_reason', '해당 시간에는 상담할 수 있는 직원이 없어요.')
            ->assertJsonPath('data.answered_at', '2026-05-13 10:00:00')
            ->assertJsonPath('data.center_user.name', '김민지');

        $this->assertDatabaseHas('consultations', [
            'id' => $consultation->id,
            'status' => ConsultationStatus::REJECTED,
            'reject_reason' => '해당 시간에는 상담할 수 있는 직원이 없어요.',
            'answered_at' => '2026-05-13 10:00:00',
        ]);

        // 반려 사유와 함께 상담 반려 알림이 간다
        $notification = Notification::query()->where('type', NotificationType::CONSULTATION_REJECTED)->sole();
        $this->assertEquals(
            [$kimMinji->user->getMorphClass(), $kimMinji->user_id, '스트롱핏 강남점', '상담 신청이 반려됐어요. 해당 시간에는 상담할 수 있는 직원이 없어요.', 'consultation', $consultation->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );

        // 그 시가 회원 신청할 수 있는 시에 다시 나온다
        $this->assertContains('10:00', $this->getHoursOf('2026-05-14'));

        // 방문 시간이 지난 상담도 반려한다
        $past = $this->createConsultation($kimMinji, '2026-05-13 09:00:00');
        $this->reject($past)->assertStatus(200)->assertJsonPath('data.status', ConsultationStatus::REJECTED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_반려_사유를_적지_않으면_상담_신청을_반려할_수_없다()
    {
        $consultation = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 10:00:00');

        // 공백만 쓴 사유는 TrimStrings 미들웨어가 비운다
        foreach ([null, '', '   ', str_repeat('가', 201)] as $rejectReason) {
            $this->reject($consultation, $rejectReason)->assertStatus(422)->assertJsonValidationErrors('reject_reason');
        }

        $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => ConsultationStatus::PENDING, 'reject_reason' => null]);

        // 200자까지 받는다
        $this->reject($consultation, str_repeat('가', 200))->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 반려_사유의_줄바꿈은_한_글자로_세고_LF_로_저장한다()
    {
        // 대표 웹은 글을 multipart 로 보내서 브라우저가 줄바꿈(LF)을 CRLF 로 바꾼다. 화면은 줄바꿈을 한 글자로 세어 200자까지 받는다
        // 9글자와 줄바꿈 20줄이라 끝 줄바꿈을 지우면 화면 기준 199자, CRLF 로 세면 218자다
        $consultation = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 10:00:00');
        $rejectReason = str_repeat("가나다라마바사아자\r\n", 20);

        $this->reject($consultation, $rejectReason)->assertStatus(200);

        $savedRejectReason = $consultation->fresh()->reject_reason;
        $this->assertEquals(rtrim(str_replace("\r\n", "\n", $rejectReason)), $savedRejectReason);
        $this->assertEquals(199, mb_strlen($savedRejectReason));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_상담_신청을_반려할_수_없다()
    {
        $consultations = [
            $this->createConsultation($this->createCenterUser('오하늘', $this->seolleung), '2026-05-14 10:00:00'),
            $this->createConsultation($this->createCenterUser('서지안', $this->yeoksam), '2026-05-14 10:00:00'),
        ];

        foreach ($consultations as $consultation) {
            $this->reject($consultation)->assertStatus(403)->assertJsonPath('message', '자기 센터 상담 신청만 처리할 수 있습니다.');
            $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => ConsultationStatus::PENDING, 'reject_reason' => null]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미_처리한_상담_신청을_반려할_수_없다()
    {
        $centerUser = $this->createCenterUser('정태우');

        foreach ([ConsultationStatus::ACCEPTED, ConsultationStatus::REJECTED] as $index => $status) {
            $consultation = $this->createConsultation($centerUser, '2026-05-14 1' . $index . ':00:00', ['status' => $status, 'reject_reason' => null, 'answered_at' => '2026-05-12 10:00:00']);

            $this->reject($consultation)->assertStatus(403)->assertJsonPath('message', '이미 처리한 상담 신청입니다.');
            $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => $status, 'reject_reason' => null, 'answered_at' => '2026-05-12 10:00:00']);
        }

        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_잠금을_기다리는_사이_처리된_상담_신청을_다시_처리하지_않는다()
    {
        // 같은 신청의 수락과 반려가 겹친 경우. 뒤 요청은 잠근 행을 다시 읽어 바뀐 상태를 본다
        $cases = [
            '수락이 기다리는 사이 반려됐다' => [fn (Consultation $consultation) => $this->accept($consultation), ConsultationStatus::REJECTED],
            '반려가 기다리는 사이 수락됐다' => [fn (Consultation $consultation) => $this->reject($consultation), ConsultationStatus::ACCEPTED],
        ];
        $centerUser = $this->createCenterUser('정태우');

        foreach (array_values($cases) as $index => [$respond, $otherStatus]) {
            $consultation = $this->createConsultation($centerUser, '2026-05-14 1' . $index . ':00:00');
            $this->changeAfterRead($consultation, fn () => Consultation::query()->whereKey($consultation->id)->update(['status' => $otherStatus, 'answered_at' => '2026-05-13 09:59:00']));

            $respond($consultation)->assertStatus(403)->assertJsonPath('message', '이미 처리한 상담 신청입니다.');
            $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => $otherStatus, 'answered_at' => '2026-05-13 09:59:00', 'reject_reason' => null]);
        }

        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대표_상담_신청_목록을_조회할_수_없다()
    {
        // 회원 토큰은 대표 API 의 owner 가드에서 통하지 않아 401 이다 (OwnerMiddleware)
        $this->actingAs($this->user)->json('get', '/api/owner/consultations')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_상담_신청_목록을_센터와_상태로_조회할_수_있다()
    {
        $jungTaewoo = $this->createCenterUser('정태우');
        $accepted = $this->createConsultation($jungTaewoo, '2026-05-14 10:00:00', [
            'purpose' => ConsultationPurpose::MEMBERSHIP,
            'status' => ConsultationStatus::ACCEPTED,
            'answered_at' => '2026-05-12 11:00:00',
            'created_at' => '2026-05-12 10:00:00',
        ]);
        $pending = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-15 10:00:00', ['created_at' => '2026-05-13 09:00:00']);
        $deletedCenterUser = $this->createCenterUser('김태우');
        $deletedCenterUserConsultation = $this->createConsultation($deletedCenterUser, '2026-05-14 11:00:00', ['created_at' => '2026-05-11 10:00:00']);
        $deletedCenterUser->delete();
        $seolleungConsultation = $this->createConsultation($this->createCenterUser('오하늘', $this->seolleung), '2026-05-14 12:00:00', ['created_at' => '2026-05-10 10:00:00']);

        $this->actingAs($this->admin, 'admin');
        $idsOf = fn (array $filters) => collect($this->json('get', '/api/admin/consultations', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 처음 값은 최근에 신청한 것부터다
        $this->assertEquals([$pending->id, $accepted->id, $deletedCenterUserConsultation->id, $seolleungConsultation->id], $idsOf([]));
        $this->assertEquals([$seolleungConsultation->id], $idsOf(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$accepted->id], $idsOf(['status' => ConsultationStatus::ACCEPTED]));
        $this->assertEquals([$accepted->id], $idsOf(['purpose' => ConsultationPurpose::MEMBERSHIP]));
        $this->assertEquals([$accepted->id], $idsOf(['word' => '정태우']));
        $this->assertEquals([$deletedCenterUserConsultation->id], $idsOf(['word' => '김태우']));
        $this->assertEquals([$accepted->id, $deletedCenterUserConsultation->id], $idsOf(['started_at' => '2026-05-11', 'ended_at' => '2026-05-12']));
        $this->assertEquals([$accepted->id, $deletedCenterUserConsultation->id, $seolleungConsultation->id, $pending->id], $idsOf(['order_by' => 'visited_at', 'order_direction' => 'asc']));
        $this->assertEquals($accepted->id, $idsOf(['order_by' => 'answered_at', 'order_direction' => 'desc'])[0]);

        // 관리자에게는 회원 연락처까지 내려간다
        $this->json('get', '/api/admin/consultations', ['center_id' => $this->gangnam->id, 'status' => ConsultationStatus::ACCEPTED])
            ->assertJsonPath('data.0.center_user.name', '정*우')
            ->assertJsonPath('data.0.center_user.contact', StringUtils::maskContact($jungTaewoo->contact));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_허용하지_않은_값으로_상담_신청_목록을_정렬할_수_없다()
    {
        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/consultations', ['order_by' => 'status'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_상담_신청_상세를_조회할_수_있다()
    {
        $consultation = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00', ['description' => '동네 할인 되나요?']);

        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/consultations/{$consultation->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $consultation->id)
            ->assertJsonPath('data.description', '동네 할인 되나요?')
            ->assertJsonPath('data.center_user.id', $consultation->center_user_id)
            ->assertJsonPath('data.center_user.name', '정*우');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_상담_신청을_수정할_수_있다()
    {
        $other = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-15 05:00:00');
        $consultation = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00');
        $this->actingAs($this->admin, 'admin');

        // 시간 겹침과 상담 시간은 보지 않는다 (다른 회원 미응답 상담이 있는 상담 시간 밖의 시로 바꾼다). 센터와 신청한 회원은 바뀌지 않는다
        $this->json('patch', "/api/admin/consultations/{$consultation->id}", [
            'purpose' => ConsultationPurpose::MEMBERSHIP,
            'visited_at' => '2026-05-15 05:00:00',
            'description' => '동네 할인 되나요?',
            'status' => ConsultationStatus::ACCEPTED,
            'reject_reason' => null,
            'center_id' => $this->seolleung->id,
            'center_user_id' => $other->center_user_id,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.purpose', ConsultationPurpose::MEMBERSHIP)
            ->assertJsonPath('data.visited_at', '2026-05-15 05:00:00')
            ->assertJsonPath('data.description', '동네 할인 되나요?')
            ->assertJsonPath('data.status', ConsultationStatus::ACCEPTED)
            ->assertJsonPath('data.center_user.name', '정*우');

        // 상태를 바꿔도 처리 시각은 그대로 두고 알림을 보내지 않는다 (정해야할것 05-9)
        $this->assertDatabaseHas('consultations', [
            'id' => $consultation->id,
            'center_id' => $this->gangnam->id,
            'center_user_id' => $consultation->center_user_id,
            'purpose' => ConsultationPurpose::MEMBERSHIP,
            'visited_at' => '2026-05-15 05:00:00',
            'status' => ConsultationStatus::ACCEPTED,
            'answered_at' => null,
        ]);

        $this->json('patch', "/api/admin/consultations/{$consultation->id}", [
            'purpose' => ConsultationPurpose::PT,
            'visited_at' => '2026-05-14 10:00:00',
            'description' => null,
            'status' => ConsultationStatus::REJECTED,
            'reject_reason' => '회원 요청으로 반려했어요.',
        ])->assertStatus(200);

        $this->assertDatabaseHas('consultations', [
            'id' => $consultation->id,
            'purpose' => ConsultationPurpose::PT,
            'visited_at' => '2026-05-14 10:00:00',
            'description' => null,
            'status' => ConsultationStatus::REJECTED,
            'reject_reason' => '회원 요청으로 반려했어요.',
            'answered_at' => null,
        ]);

        // 처리한 상담을 미응답으로 되돌려도 처리 시각은 그대로다
        $accepted = $this->createConsultation($this->createCenterUser('박서연'), '2026-05-15 10:00:00', ['status' => ConsultationStatus::ACCEPTED, 'answered_at' => '2026-05-12 11:00:00']);
        $this->json('patch', "/api/admin/consultations/{$accepted->id}", [
            'purpose' => ConsultationPurpose::PT,
            'visited_at' => '2026-05-15 10:00:00',
            'status' => ConsultationStatus::PENDING,
        ])->assertStatus(200)->assertJsonPath('data.answered_at', '2026-05-12 11:00:00');

        $this->assertEquals(0, Notification::query()->count());

        // 반려는 대표 반려와 같이 사유가 있어야 한다. 사유가 없으면 대표 상담 패널에 빈 반려 사유 줄이 보인다
        $response = $this->json('patch', "/api/admin/consultations/{$accepted->id}", [
            'purpose' => ConsultationPurpose::PT,
            'visited_at' => '2026-05-15 10:00:00',
            'status' => ConsultationStatus::REJECTED,
            'reject_reason' => null,
        ])->assertStatus(422)->assertJsonValidationErrors('reject_reason');
        // 패널 칸 아래와 알림에 영어 칸 이름(reject reason) 대신 화면의 칸 이름이 나온다
        $this->assertStringContainsString('반려 사유', $response->json('errors.reject_reason.0'));
        $this->assertEquals(ConsultationStatus::PENDING, $accepted->fresh()->status);

        foreach (['purpose' => 'YOGA', 'status' => 'CANCELED', 'visited_at' => 'abc', 'reject_reason' => str_repeat('가', 201)] as $field => $value) {
            $this->json('patch', "/api/admin/consultations/{$consultation->id}", [
                'purpose' => ConsultationPurpose::PT,
                'visited_at' => '2026-05-14 10:00:00',
                'status' => ConsultationStatus::REJECTED,
                $field => $value,
            ])->assertStatus(422)->assertJsonValidationErrors($field);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_상담_신청을_여러_개_삭제할_수_있다()
    {
        $centerUser = $this->createCenterUser('정태우');
        $pending = $this->createConsultation($centerUser, '2026-05-14 10:00:00');
        $rejected = $this->createConsultation($centerUser, '2026-05-14 11:00:00', ['status' => ConsultationStatus::REJECTED]);
        $other = $this->createConsultation($centerUser, '2026-05-14 12:00:00', ['status' => ConsultationStatus::ACCEPTED]);

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/consultations', ['ids' => [$pending->id, $rejected->id]])->assertStatus(200);

        $this->assertDatabaseMissing('consultations', ['id' => $pending->id]);
        $this->assertDatabaseMissing('consultations', ['id' => $rejected->id]);
        $this->assertDatabaseHas('consultations', ['id' => $other->id]);

        $this->json('delete', '/api/admin/consultations', ['ids' => ['abc']])->assertStatus(422)->assertJsonValidationErrors('ids.0');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_상담_신청을_바꿀_수_없다()
    {
        // 목록 토글 칸이 없어 상태를 포함한 칸은 상담 신청 수정 API 로 바꾼다 (정해야할것 00-20)
        $consultation = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00');

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/update', ['model_url' => "/api/admin/consultations/{$consultation->id}", 'status' => ConsultationStatus::ACCEPTED])
            ->assertStatus(403)
            ->assertJsonPath('message', '상담 신청은 상담 신청 수정에서 바꿔 주세요.');

        $this->assertDatabaseHas('consultations', ['id' => $consultation->id, 'status' => ConsultationStatus::PENDING]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_상담_신청_목록을_조회할_수_없다()
    {
        // 대표 토큰은 관리자 API 의 admin 가드에서 통하지 않아 401 이다 (AdminMiddleware)
        $this->actingAs($this->owner)->json('get', '/api/admin/consultations')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_방문_목적을_조회할_수_있다()
    {
        $consultation = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00', ['purpose' => ConsultationPurpose::MEMBERSHIP]);

        $this->assertSame(ConsultationPurpose::MEMBERSHIP, $this->getOwnerRow($consultation)['purpose']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_상태를_조회할_수_있다()
    {
        // 목록의 확인과 미응답 점은 PENDING, 완료는 나머지 상태로 프론트가 그린다
        $pending = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 10:00:00');
        $accepted = $this->createConsultation($this->createCenterUser('박서연'), '2026-05-14 11:00:00', ['status' => ConsultationStatus::ACCEPTED]);

        $this->assertSame(ConsultationStatus::PENDING, $this->getOwnerRow($pending)['status']);
        $this->assertSame(ConsultationStatus::ACCEPTED, $this->getOwnerRow($accepted)['status']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_방문_일시를_조회할_수_있다()
    {
        // 패널 "5월 14일 (목)", "19:00 - 20:00" 은 방문 일시와 그 1시간 뒤로 프론트가 만든다
        $consultation = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 19:00:00');

        $this->assertSame('2026-05-14 19:00:00', $this->getOwnerRow($consultation)['visited_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_요청_사항을_조회할_수_있다()
    {
        $written = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00', ['description' => '동네 할인 되나요?']);
        $empty = $this->createConsultation($this->createCenterUser('김민지'), '2026-05-14 11:00:00', ['description' => null]);

        $this->assertSame('동네 할인 되나요?', $this->getOwnerRow($written)['description']);
        $this->assertNull($this->getOwnerRow($empty)['description']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_반려_사유를_조회할_수_있다()
    {
        $consultation = $this->createConsultation($this->createCenterUser('최유진'), '2026-05-14 16:00:00');
        $this->assertNull($this->getOwnerRow($consultation)['reject_reason']);

        $this->reject($consultation, '해당 시간에는 상담할 수 있는 직원이 없어요.')->assertStatus(200);

        $this->assertSame('해당 시간에는 상담할 수 있는 직원이 없어요.', $this->getOwnerRow($consultation)['reject_reason']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_처리_시각을_조회할_수_있다()
    {
        $consultation = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00');
        $this->assertNull($this->getOwnerRow($consultation)['answered_at']);

        $this->travelTo(Carbon::parse('2026-05-13 10:20:00'));
        $this->accept($consultation)->assertStatus(200);

        $this->assertSame('2026-05-13 10:20:00', $this->getOwnerRow($consultation)['answered_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_신청_시각을_조회할_수_있다()
    {
        // 목록과 패널의 "어제", "3시간 전" 은 신청 시각으로 프론트가 만든다. created_at 은 UTC ISO 글자로 내려간다
        $consultation = $this->createConsultation($this->createCenterUser('박서연'), '2026-05-14 10:00:00', ['created_at' => '2026-05-13 07:00:00']);

        $this->assertTrue(Carbon::parse($this->getOwnerRow($consultation)['created_at'])->equalTo(Carbon::parse('2026-05-13 07:00:00')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_센터를_조회할_수_있다()
    {
        $consultation = $this->createConsultation($this->createCenterUser('정태우'), '2026-05-14 10:00:00');

        $this->assertSame($this->gangnam->id, $this->getOwnerRow($consultation)['center_id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_신청한_회원을_조회할_수_있다()
    {
        // 앱에서 탈퇴한 회원, 대표가 명부에서 지운 회원도 이름이 보인다
        $withdrawn = $this->createCenterUser('정태우');
        $withdrawnConsultation = $this->createConsultation($withdrawn, '2026-05-14 10:00:00');
        $withdrawn->user->withdraw(null);
        $deleted = $this->createCenterUser('김민지');
        $deletedConsultation = $this->createConsultation($deleted, '2026-05-14 11:00:00');
        $deleted->delete();

        $listRow = $this->getOwnerRow($withdrawnConsultation);
        $this->assertSame($withdrawn->id, $listRow['center_user_id']);
        $this->assertEquals([$withdrawn->id, '정태우', $withdrawn->contact], [$listRow['center_user']['id'], $listRow['center_user']['name'], $listRow['center_user']['contact']]);
        // 대표 경로는 이어진 회원 계정을 같이 실어 탈퇴를 구분한다
        $this->assertNotNull($listRow['center_user']['user']['deleted_at']);
        $this->assertSame('김민지', $this->getOwnerRow($deletedConsultation)['center_user']['name']);

        $calendarRows = collect($this->ownerJson('get', '/api/owner/consultations/calendar', ['started_at' => '2026-05-14', 'ended_at' => '2026-05-14'])->assertStatus(200)->json('data'));
        $this->assertEquals(['정태우', '김민지'], $calendarRows->pluck('center_user.name')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_상담_신청_내역과_한_건을_본다()
    {
        $centerUser = CenterUser::query()->where('user_id', $this->user->id)->where('center_id', $this->user->center_id)->sole();
        $older = Consultation::factory()->create(['center_id' => $centerUser->center_id, 'center_user_id' => $centerUser->id, 'status' => ConsultationStatus::REJECTED, 'reject_reason' => '시간 중복']);
        $newer = Consultation::factory()->create(['center_id' => $centerUser->center_id, 'center_user_id' => $centerUser->id]);
        $others = Consultation::factory()->create();

        $this->actingAs($this->user);

        $this->json('get', '/api/consultations')
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.reject_reason', '시간 중복')
            ->assertJsonPath('data.0.center.id', $centerUser->center_id);
        $this->json('get', "/api/consultations/{$older->id}")->assertStatus(200)->assertJsonPath('data.status', ConsultationStatus::REJECTED);
        $this->json('get', "/api/consultations/{$others->id}")->assertJsonPath('message', '본인 상담 신청이 아닙니다.');
    }
}
