<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Enums\TrainerUserSource;
use App\Enums\UserStatus;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalExercise;
use App\Models\LessonJournalSet;
use App\Models\Membership;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\Routine;
use App\Models\RoutineExercise;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 06 트레이너 프로필과 리뷰의 트레이너 등록_회원 (회원이 트레이너 코드를 넣어 트레이너를 등록).
 * 11 회원과 트레이너 관리의 트레이너 회원 목록, 회원 상세, 코칭 메모와 대표 웹 트레이너의 회원 리스트, 회원별 정보 패널, 작성된 루틴 패널
 */
class TrainerUsersTest extends BaseTestCase
{
    use CreatesTrainers;

    private Center $gangnam;

    private Center $seolleung;

    private CenterUser $leeJihoon;

    private Trainer $kimMinsu;

    private Owner $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점']);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);
        $this->owner = $this->gangnam->owner;
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->kimMinsu->update(['trainer_code' => 'MS941']);
    }

    private function storeTrainerUser($trainerCode)
    {
        return $this->actingAs($this->user)->json('post', '/api/trainer-users', ['trainer_code' => $trainerCode]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_코드를_등록할_때_트레이너를_명부_행보다_먼저_잡는다()
    {
        // 잠그는 순서는 트레이너, 명부 행이다 (07 예약 수락과 같다). 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $lockOrder = $this->recordLockOrder([$this->kimMinsu, $this->leeJihoon], [TrainerUser::class]);

        $this->storeTrainerUser('MS941')->assertStatus(200);

        $this->assertEquals(['Trainer', 'CenterUser', 'new TrainerUser'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_코드로_트레이너를_등록할_수_있다()
    {
        $this->storeTrainerUser('MS941')->assertStatus(200)->assertJsonPath('data.trainer_id', $this->kimMinsu->id);

        $trainerUser = TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $this->leeJihoon->id)->sole();
        $this->assertEquals(TrainerUserSource::CODE, $trainerUser->source);

        // 마이 트레이너(is_mine 1) 목록에 그 트레이너가 나온다
        $this->actingAs($this->user)->json('get', '/api/trainers', ['is_mine' => 1])->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.name', '김민수');

        // 두 번 눌러도 한 행이다 (명부 행 잠금과 unique). SQLite 테스트 DB 라 동시 요청은 MySQL 에서 확인한다
        $this->storeTrainerUser('MS941')->assertStatus(403)->assertJsonPath('message', '이미 등록한 트레이너입니다.');
        $this->assertEquals(1, TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_소문자로_넣은_트레이너_코드로도_등록할_수_있다()
    {
        $this->storeTrainerUser('ms941')->assertStatus(200)->assertJsonPath('data.trainer_id', $this->kimMinsu->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_트레이너를_등록할_수_없다()
    {
        $this->leeJihoon->delete();

        $this->storeTrainerUser('MS941')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->user->update(['center_id' => null]);
        $this->storeTrainerUser('MS941')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->assertEquals(0, TrainerUser::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_없는_트레이너_코드로_등록할_수_없다()
    {
        $this->storeTrainerUser('AB234')->assertStatus(403)->assertJsonPath('message', '트레이너 코드를 다시 확인해주세요.');

        // 트레이너 코드는 트레이너 표에서만 찾는다. 같은 글자의 헬스장 가입 코드는 트레이너로 잡히지 않는다
        Center::factory()->create(['code' => 'MB234']);
        $this->storeTrainerUser('MB234')->assertStatus(403)->assertJsonPath('message', '트레이너 코드를 다시 확인해주세요.');

        // 탈퇴한 트레이너의 코드
        $this->kimMinsu->delete();
        $this->storeTrainerUser('MS941')->assertStatus(403)->assertJsonPath('message', '트레이너 코드를 다시 확인해주세요.');

        // 다섯 글자가 아니면 검증에서 막는다
        $this->storeTrainerUser('MS94')->assertStatus(422)->assertJsonValidationErrors('trainer_code');

        $this->assertEquals(0, TrainerUser::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 코드를_연달아_넣어_보면_잠시_막는다()
    {
        foreach (range(1, 20) as $try) {
            $this->storeTrainerUser('AB234')->assertStatus(403)->assertJsonPath('message', '트레이너 코드를 다시 확인해주세요.');
        }

        $this->storeTrainerUser('MS941')->assertStatus(403)->assertJsonPath('message', '요청이 너무 많습니다. 잠시 후 다시 시도해주세요.');
        $this->assertEquals(0, TrainerUser::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_숫자로_보낸_트레이너_코드로_등록할_수_없다()
    {
        // MySQL 은 숫자로 시작하지 않는 코드를 0 과 같다고 봐서 숫자 0 이 남의 트레이너를 잡는다
        $this->storeTrainerUser(0)->assertStatus(422)->assertJsonValidationErrors('trainer_code');
        $this->storeTrainerUser(12345)->assertStatus(422)->assertJsonValidationErrors('trainer_code');

        $this->assertEquals(0, TrainerUser::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_트레이너를_코드로_등록할_수_없다()
    {
        // 다른 센터에만 소속된 트레이너, 강남점 휴직, 강남점 퇴사 트레이너
        $jungDoyun = $this->createTrainer('정도윤', [$this->seolleung->id => CenterTrainerStatus::ACTIVE]);
        $noSumin = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $joHyunwoo = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);

        foreach ([$noSumin, $joHyunwoo] as $trainer) {
            $this->storeTrainerUser($trainer->trainer_code)->assertStatus(403)->assertJsonPath('message', '이 헬스장에서 활동 중인 트레이너가 아닙니다.');
        }

        // 다른 센터 트레이너의 코드는 없는 코드와 같은 답이다
        $this->storeTrainerUser($jungDoyun->trainer_code)->assertStatus(403)->assertJsonPath('message', '트레이너 코드를 다시 확인해주세요.');

        $this->assertEquals(0, TrainerUser::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이미_등록한_트레이너를_다시_등록할_수_없다()
    {
        // 이용권으로 이어진 담당 트레이너(TICKET)도 이미 등록한 트레이너다
        TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $this->leeJihoon->id]);

        $this->storeTrainerUser('MS941')->assertStatus(403)->assertJsonPath('message', '이미 등록한 트레이너입니다.');

        $this->assertEquals(TrainerUserSource::TICKET, TrainerUser::query()->sole()->source);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_등록한_트레이너를_조회할_수_있다()
    {
        $data = $this->storeTrainerUser('MS941')->assertStatus(200)->json('data');

        $this->assertEquals([TrainerUserSource::CODE, $this->kimMinsu->id, '김민수', $this->leeJihoon->id], [$data['source'], $data['trainer']['id'], $data['trainer']['name'], $data['center_user_id']]);
        // 회원에게 트레이너 연락처, 트레이너 코드는 내려주지 않는다
        $this->assertArrayNotHasKey('contact', $data['trainer']);
        $this->assertArrayNotHasKey('trainer_code', $data['trainer']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_트레이너_등록_API를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드, 대표 경로의 owner 가드에서 통하지 않아 401 이다
        $this->actingAs($this->kimMinsu)->json('post', '/api/trainer-users', ['trainer_code' => 'MS941'])
            ->assertStatus(401);

        $this->assertEquals(0, TrainerUser::query()->count());
    }

    // 11 트레이너 회원 목록, 회원 상세, 코칭 메모

    private function getTrainerUsers(array $query = [])
    {
        return $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/users', $query);
    }

    // 그 센터 명부 행 (앱 계정과 이어진 회원). 가입일은 며칠 전인지로 준다
    private function createJoinedCenterUser(string $name, int $joinedDaysAgo = 30, ?Center $center = null): CenterUser
    {
        $centerUser = $this->createCenterUser(($center ?? $this->gangnam)->id, $name);
        $centerUser->update(['joined_on' => today()->subDays($joinedDaysAgo)->toDateString()]);

        return $centerUser;
    }

    // 트레이너와 회원을 며칠 전에 잇는다
    private function connect(CenterUser $centerUser, ?Trainer $trainer = null, int $connectedDaysAgo = 30, array $attributes = []): TrainerUser
    {
        $connectedAt = now()->subDays($connectedDaysAgo);

        // 코드로 등록한 연결이라 이용권이 없어도 담당이 이어진다
        return TrainerUser::factory()->byCode()->create([
            'trainer_id' => ($trainer ?? $this->kimMinsu)->id,
            'center_user_id' => $centerUser->id,
            'created_at' => $connectedAt,
            'updated_at' => $connectedAt,
            ...$attributes,
        ]);
    }

    // 그 트레이너의 살아 있는 PT 이용권 (만료일은 석 달 뒤)
    private function giveTicket(CenterUser $centerUser, ?Trainer $trainer = null, array $attributes = []): PtTicket
    {
        return PtTicket::factory()->for($centerUser)->create([
            'trainer_id' => ($trainer ?? $this->kimMinsu)->id,
            'started_on' => today()->subMonth()->toDateString(),
            'expired_on' => today()->addMonths(3)->toDateString(),
            ...$attributes,
        ]);
    }

    // 그 이용권의 수업 한 회 (예정 시작 시각 $startedAt, 60분)
    private function createLessonAt(PtTicket $ptTicket, Carbon $startedAt, string $status, int $round = 1): Lesson
    {
        $isFinished = $status === LessonStatus::COMPLETED;

        return Lesson::factory()->for($ptTicket)->create([
            'round' => $round,
            'scheduled_started_at' => $startedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $startedAt->copy()->addHour()->format('Y-m-d H:i:s'),
            'started_at' => $isFinished ? $startedAt->format('Y-m-d H:i:s') : null,
            'ended_at' => $isFinished ? $startedAt->copy()->addMinutes(58)->format('Y-m-d H:i:s') : null,
            'status' => $status,
        ]);
    }

    // 네 가지 트레이너 기준 상태의 연결 (만료, 만료 임박, 신규, 이용중)
    private function createStatusConnections(): array
    {
        $expired = $this->connect($this->createJoinedCenterUser('서나래'));

        $expiringCenterUser = $this->createJoinedCenterUser('박지영');
        $this->giveTicket($expiringCenterUser, null, ['expired_on' => today()->addDays(5)->toDateString()]);
        $expiring = $this->connect($expiringCenterUser);

        $newCenterUser = $this->createJoinedCenterUser('정태호', 2);
        $this->createLessonAt($this->giveTicket($newCenterUser), today()->addDay()->setTime(14, 0), LessonStatus::SCHEDULED);
        $new = $this->connect($newCenterUser, null, 2);

        $activeCenterUser = $this->createJoinedCenterUser('이수민');
        $this->createLessonAt($this->giveTicket($activeCenterUser), today()->subDay()->setTime(21, 0), LessonStatus::COMPLETED);
        $active = $this->connect($activeCenterUser);

        return [
            UserStatus::EXPIRED => $expired,
            UserStatus::EXPIRING => $expiring,
            UserStatus::NEW => $new,
            UserStatus::ACTIVE => $active,
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터의_담당_회원_목록을_조회할_수_있다()
    {
        $mine = $this->connect($this->leeJihoon);
        $second = $this->connect($this->createJoinedCenterUser('박지영'));
        // 이어지지 않은 회원, 다른 트레이너 회원은 오지 않는다
        $this->createJoinedCenterUser('김민지');
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->connect($this->createJoinedCenterUser('유다인'), $parkJungho);

        $response = $this->getTrainerUsers(['per_page' => 1])->assertStatus(200);

        // 수업이 없는 회원끼리는 연결 id 역순이다
        $response->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.0.center_user.name', '박지영')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('total_count', 2)
            ->assertJsonPath('status_counts', [UserStatus::ACTIVE => 0, UserStatus::EXPIRING => 0, UserStatus::EXPIRED => 2, UserStatus::NEW => 0]);

        $this->getTrainerUsers(['page' => 2, 'per_page' => 1])->assertStatus(200)->assertJsonPath('data.0.id', $mine->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_상태로_담당_회원_목록을_거를_수_있다()
    {
        $connections = $this->createStatusConnections();

        foreach ($connections as $status => $trainerUser) {
            $rows = $this->getTrainerUsers(['status' => $status])->assertStatus(200)->json('data');

            $this->assertEquals([$trainerUser->id], collect($rows)->pluck('id')->all(), $status);
        }

        // 트레이너 칩에는 휴면이 없다
        $this->getTrainerUsers(['status' => UserStatus::DORMANT])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이름으로_담당_회원을_검색할_수_있다()
    {
        $leeJihoon = $this->connect($this->leeJihoon);
        $this->connect($this->createJoinedCenterUser('박지영'));

        $rows = $this->getTrainerUsers(['word' => '지훈'])->assertStatus(200)->json('data');

        $this->assertEquals([$leeJihoon->id], collect($rows)->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_센터의_담당_회원을_목록에서_보지_않는다()
    {
        // 같은 트레이너가 짐무드 선릉점에서 이어진 회원은 지금 센터가 강남점이면 빠진다
        CenterTrainer::factory()->create(['center_id' => $this->seolleung->id, 'trainer_id' => $this->kimMinsu->id]);
        $gangnamConnection = $this->connect($this->leeJihoon);
        $this->connect($this->createJoinedCenterUser('오하늘', 30, $this->seolleung));

        $this->getTrainerUsers()
            ->assertStatus(200)
            ->assertJsonPath('total_count', 1)
            ->assertJsonPath('data.0.id', $gangnamConnection->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지운_명부의_회원을_목록에서_보지_않는다()
    {
        $kept = $this->connect($this->leeJihoon);
        $deletedCenterUser = $this->createJoinedCenterUser('박지영');
        $this->connect($deletedCenterUser);
        $deletedCenterUser->delete();

        $this->getTrainerUsers()
            ->assertStatus(200)
            ->assertJsonPath('total_count', 1)
            ->assertJsonPath('data.0.id', $kept->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_최근_활동순으로_담당_회원_목록을_받는다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 12:00:00'));

        // 오늘 19:00 예정 수업 회원 (아직 오지 않은 오늘 수업도 넣는다)
        $leeJihoon = $this->connect($this->leeJihoon);
        $this->createLessonAt($this->giveTicket($this->leeJihoon), today()->setTime(19, 0), LessonStatus::SCHEDULED);

        // 어제 21:00 완료 수업 회원. 내일 예정 수업과 취소한 오늘 수업은 최근 활동에 들어가지 않는다
        $leeSumin = $this->connect($this->createJoinedCenterUser('이수민'));
        $leeSuminTicket = $this->giveTicket($leeSumin->centerUser);
        $this->createLessonAt($leeSuminTicket, today()->subDay()->setTime(21, 0), LessonStatus::COMPLETED);
        $this->createLessonAt($leeSuminTicket, today()->addDay()->setTime(9, 0), LessonStatus::SCHEDULED, 2);
        $this->createLessonAt($leeSuminTicket, today()->setTime(22, 0), LessonStatus::CANCELED, 2);

        // 수업 없는 회원, 내일 예정 수업과 취소한 수업만 있는 회원은 맨 뒤에 연결 id 역순이다
        $noLesson = $this->connect($this->createJoinedCenterUser('김다은'));
        $futureOnly = $this->connect($this->createJoinedCenterUser('정태호'));
        $futureOnlyTicket = $this->giveTicket($futureOnly->centerUser);
        $this->createLessonAt($futureOnlyTicket, today()->addDay()->setTime(14, 0), LessonStatus::SCHEDULED);
        $this->createLessonAt($futureOnlyTicket, today()->subDay()->setTime(14, 0), LessonStatus::CANCELED);

        $rows = collect($this->getTrainerUsers()->assertStatus(200)->json('data'));

        $this->assertEquals([$leeJihoon->id, $leeSumin->id, $futureOnly->id, $noLesson->id], $rows->pluck('id')->all());
        $this->assertEquals(['2026-11-19 19:00:00', '2026-11-18 21:00:00', null, null], $rows->pluck('last_activity_at')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_일정순으로_다음_수업이_가까운_회원부터_받는다()
    {
        \Carbon\Carbon::setTestNow('2026-11-19 10:00:00');
        // 내일 수업, 오늘 저녁 수업, 지난 수업만, 취소한 수업만
        $tomorrow = $this->connect($this->createJoinedCenterUser('박내일'));
        $this->createLessonAt($this->giveTicket($tomorrow->centerUser), today()->addDay()->setTime(8, 0), LessonStatus::SCHEDULED);
        $tonight = $this->connect($this->leeJihoon);
        $this->createLessonAt($this->giveTicket($this->leeJihoon), today()->setTime(23, 0), LessonStatus::SCHEDULED);
        $past = $this->connect($this->createJoinedCenterUser('하지난'));
        $this->createLessonAt($this->giveTicket($past->centerUser), today()->subDay()->setTime(9, 0), LessonStatus::COMPLETED);
        $canceled = $this->connect($this->createJoinedCenterUser('가취소'));
        $this->createLessonAt($this->giveTicket($canceled->centerUser), today()->addDay()->setTime(7, 0), LessonStatus::CANCELED);

        $rows = collect($this->getTrainerUsers(['sort' => 'schedule'])->assertStatus(200)->json('data'));

        $this->assertEquals([$tonight->id, $tomorrow->id, $canceled->id, $past->id], $rows->pluck('id')->all());
        $this->assertEquals(['2026-11-19 23:00:00', '2026-11-20 08:00:00', null, null], $rows->pluck('next_lesson_at')->all());

        // 예정 종료 시각이 지나도 진행 중인 수업은 남는다
        $this->createLessonAt($this->giveTicket($past->centerUser), today()->setTime(8, 0), LessonStatus::IN_PROGRESS);
        $rows = collect($this->getTrainerUsers(['sort' => 'schedule'])->json('data'));
        $this->assertEquals([$past->id, '2026-11-19 08:00:00'], [$rows[0]['id'], $rows[0]['next_lesson_at']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_상태별_인원을_같이_받는다()
    {
        $this->createStatusConnections();

        $this->getTrainerUsers(['status' => UserStatus::NEW, 'word' => '정태'])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('total_count', 4)
            ->assertJsonPath('status_counts', [UserStatus::ACTIVE => 1, UserStatus::EXPIRING => 1, UserStatus::EXPIRED => 1, UserStatus::NEW => 1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_퇴사한_센터의_회원_목록을_볼_수_없다()
    {
        // 지금 센터의 소속이 퇴사(RESIGNED)면 지금 센터가 없는 것으로 본다 (Trainer::getCurrentCenter, 09, 10 과 같은 문구)
        $this->connect($this->leeJihoon);
        CenterTrainer::query()->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::RESIGNED]);

        $this->getTrainerUsers()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->json('get', "/api/trainer/users/{$this->leeJihoon->id}")->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => '메모'])->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        $this->json('get', '/api/trainer/lessons', ['center_user_id' => $this->leeJihoon->id, 'status' => LessonStatus::COMPLETED])->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_회원_목록을_볼_수_없다()
    {
        $this->actingAs($this->user)
            ->json('get', '/api/trainer/users')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->actingAs($this->owner)->json('get', "/api/trainer/users/{$this->leeJihoon->id}")->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당_회원_상세를_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 18:50:00'));

        $trainerUser = $this->connect($this->leeJihoon, null, 60, ['coaching_memo' => '단백질 1.6g/kg 목표', 'memo_updated_at' => '2026-11-09 20:10:00']);
        $ptTicket = $this->giveTicket($this->leeJihoon, null, ['lesson_count' => 30]);
        foreach (range(1, 10) as $round) {
            $this->createLessonAt($ptTicket, today()->subDays(30 - $round * 2)->setTime(19, 0), LessonStatus::COMPLETED, $round);
        }
        $todayLesson = $this->createLessonAt($ptTicket, today()->setTime(19, 0), LessonStatus::SCHEDULED, 11);

        $this->actingAs($this->kimMinsu)
            ->json('get', "/api/trainer/users/{$this->leeJihoon->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $trainerUser->id)
            ->assertJsonPath('data.center_user.name', '이지훈')
            ->assertJsonPath('data.status', UserStatus::ACTIVE)
            ->assertJsonPath('data.lesson_number', 11)
            ->assertJsonPath('data.last_activity_at', '2026-11-19 19:00:00')
            ->assertJsonPath('data.today_lesson.id', $todayLesson->id)
            ->assertJsonPath('data.coaching_memo', '단백질 1.6g/kg 목표')
            ->assertJsonPath('data.memo_updated_at', '2026-11-09 20:10:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원_상세를_볼_수_없다()
    {
        // 이어지지 않은 회원과 다른 트레이너의 담당 회원
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $parkJunghoCenterUser = $this->createJoinedCenterUser('유다인');
        $this->connect($parkJunghoCenterUser, $parkJungho);

        foreach ([$this->leeJihoon, $parkJunghoCenterUser] as $centerUser) {
            $this->actingAs($this->kimMinsu)
                ->json('get', "/api/trainer/users/{$centerUser->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '담당 회원이 아닙니다.');
        }

        // 지운 명부 행은 주소로 찾지 못한다 (경로 모델 바인딩)
        $deletedCenterUser = $this->createJoinedCenterUser('박지영');
        $this->connect($deletedCenterUser);
        $deletedCenterUser->delete();
        $this->json('get', "/api/trainer/users/{$deletedCenterUser->id}")->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_다른_센터에서_이어진_회원_상세를_볼_수_없다()
    {
        // 나와 이어진 짐무드 선릉점 명부 행을 지금 센터 강남점에서 연다
        CenterTrainer::factory()->create(['center_id' => $this->seolleung->id, 'trainer_id' => $this->kimMinsu->id]);
        $seolleungCenterUser = $this->createJoinedCenterUser('오하늘', 30, $this->seolleung);
        $this->connect($seolleungCenterUser);

        $this->actingAs($this->kimMinsu)
            ->json('get', "/api/trainer/users/{$seolleungCenterUser->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '담당 회원이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당_회원의_PT_내역을_조회할_수_있다()
    {
        /*
         * 회원 상세 PT 내역은 08 수업 목록(center_user_id, status COMPLETED)을 쓴다 (설계의 /api/trainer/users/{centerUser}/lessons 대신 지금 코드를 따른다).
         * 나와 이 회원의 완료 수업만 최근 수업부터 온다. 다른 트레이너와의 수업, 예정, 취소한 수업은 오지 않는다
         */
        $this->connect($this->leeJihoon);
        $ptTicket = $this->giveTicket($this->leeJihoon);
        $ninth = $this->createLessonAt($ptTicket, today()->subDays(5)->setTime(19, 0), LessonStatus::COMPLETED, 9);
        $tenth = $this->createLessonAt($ptTicket, today()->subDays(2)->setTime(19, 0), LessonStatus::COMPLETED, 10);
        $this->createLessonAt($ptTicket, today()->addDay()->setTime(19, 0), LessonStatus::SCHEDULED, 11);
        $this->createLessonAt($ptTicket, today()->subDay()->setTime(19, 0), LessonStatus::CANCELED, 11);
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createLessonAt($this->giveTicket($this->leeJihoon, $parkJungho), today()->subDays(3)->setTime(10, 0), LessonStatus::COMPLETED);

        $rows = $this->actingAs($this->kimMinsu)
            ->json('get', '/api/trainer/lessons', ['center_user_id' => $this->leeJihoon->id, 'status' => LessonStatus::COMPLETED])
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals([$tenth->id, $ninth->id], collect($rows)->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원의_PT_내역을_볼_수_없다()
    {
        $this->actingAs($this->kimMinsu)
            ->json('get', '/api/trainer/lessons', ['center_user_id' => $this->leeJihoon->id, 'status' => LessonStatus::COMPLETED])
            ->assertStatus(403)
            ->assertJsonPath('message', '담당 회원이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이용권도_수업도_없이_남은_이용권_담당_연결은_담당이_끝난_것이다()
    {
        TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $this->leeJihoon->id]);

        $this->actingAs($this->kimMinsu)->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => '메모'])->assertStatus(403);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_코칭_메모를_수정할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 20:10:00'));
        $trainerUser = $this->connect($this->leeJihoon);
        $memo = "• 무릎 인대 약함\n• 단백질 1.6g/kg 목표";

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => $memo])
            ->assertStatus(200)
            ->assertJsonPath('data.coaching_memo', $memo)
            ->assertJsonPath('data.memo_updated_at', '2026-11-19 20:10:00')
            ->assertJsonPath('data.lesson_number', 1);

        $this->assertEquals([$memo, '2026-11-19 20:10:00'], [$trainerUser->fresh()->coaching_memo, $trainerUser->fresh()->memo_updated_at]);

        // 비워서 보내면 지운다. 1000자를 넘으면 받지 않는다 (정해야할것 11-G)
        $this->travel(1)->hours();
        $this->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => ''])->assertStatus(200);
        $this->assertEquals([null, '2026-11-19 21:10:00'], [$trainerUser->fresh()->coaching_memo, $trainerUser->fresh()->memo_updated_at]);

        $this->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => str_repeat('가', 1001)])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 코칭_메모의_줄바꿈은_한_글자로_세고_LF_로_저장한다()
    {
        // 앱은 글을 multipart 로 보내서 브라우저가 줄바꿈(LF)을 CRLF 로 바꾼다. 화면은 줄바꿈을 한 글자로 세어 1000자까지 받는다
        // 9글자와 줄바꿈 100줄이라 끝 줄바꿈을 지우면 화면 기준 999자, CRLF 로 세면 1098자다
        $trainerUser = $this->connect($this->leeJihoon);
        $memo = str_repeat("가나다라마바사아자\r\n", 100);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => $memo])
            ->assertStatus(200);

        $savedMemo = $trainerUser->fresh()->coaching_memo;
        $this->assertEquals(rtrim(str_replace("\r\n", "\n", $memo)), $savedMemo);
        $this->assertEquals(999, mb_strlen($savedMemo));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function PT_가_끝난_회원의_코칭_메모는_보이지_않고_고칠_수_없다()
    {
        $this->connect($this->leeJihoon, null, 60, ['coaching_memo' => '지난 메모', 'memo_updated_at' => '2026-09-09 20:10:00']);
        $ticket = PtTicket::factory()->for($this->leeJihoon)->create([
            'trainer_id' => $this->kimMinsu->id,
            'started_on' => today()->subMonths(3)->toDateString(),
            'expired_on' => today()->subDay()->toDateString(),
        ]);

        $this->actingAs($this->kimMinsu)->json('get', "/api/trainer/users/{$this->leeJihoon->id}")
            ->assertStatus(200)->assertJsonPath('data.coaching_memo', null)->assertJsonPath('data.is_memo_locked', 1);
        $this->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => '새 메모'])
            ->assertStatus(403)->assertJsonPath('message', '담당이 끝난 회원의 메모는 고칠 수 없습니다.');
        // 대표는 담당이 끝난 회원의 메모도 본다
        $centerTrainer = \App\Models\CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->firstOrFail();
        $this->actingAs($this->gangnam->owner)->json('get', "/api/owner/center-trainers/{$centerTrainer->id}/users/{$this->leeJihoon->id}")
            ->assertStatus(200)->assertJsonPath('data.coaching_memo', '지난 메모');
        $this->actingAs($this->kimMinsu);

        // 다시 이어지면 지우지 않은 메모가 보인다
        $ticket->update(['expired_on' => today()->addMonth()->toDateString()]);
        $this->json('get', "/api/trainer/users/{$this->leeJihoon->id}")->assertJsonPath('data.coaching_memo', '지난 메모');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_담당이_아닌_회원의_코칭_메모를_수정할_수_없다()
    {
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $parkJunghoConnection = $this->connect($this->leeJihoon, $parkJungho, 30, ['coaching_memo' => '박정호 메모']);

        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/users/{$this->leeJihoon->id}/coaching-memo", ['coaching_memo' => '김민수 메모'])
            ->assertStatus(403)
            ->assertJsonPath('message', '담당 회원이 아닙니다.');

        $this->assertEquals('박정호 메모', $parkJunghoConnection->fresh()->coaching_memo);
        $this->assertFalse(TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_이어진_지_7일_이하이고_완료_수업이_없는_회원을_신규로_본다()
    {
        // 오늘 이어지고 예정 수업만 있는 회원
        $newCenterUser = $this->createJoinedCenterUser('정태호', 0);
        $this->createLessonAt($this->giveTicket($newCenterUser), today()->addDay()->setTime(14, 0), LessonStatus::SCHEDULED);
        $new = $this->connect($newCenterUser, null, 0);

        // 오늘 이어졌지만 완료 수업이 하나 있는 회원, 이어진 지 8일인 회원
        $completedCenterUser = $this->createJoinedCenterUser('김다은', 0);
        $this->createLessonAt($this->giveTicket($completedCenterUser), today()->subHours(3), LessonStatus::COMPLETED);
        $completed = $this->connect($completedCenterUser, null, 0);

        $eightDaysCenterUser = $this->createJoinedCenterUser('최우진', 8);
        $this->giveTicket($eightDaysCenterUser);
        $eightDays = $this->connect($eightDaysCenterUser, null, 8);

        // 14일 넘게 체크인이 없어도 트레이너 기준에는 휴면이 없다
        $noVisitCenterUser = $this->createJoinedCenterUser('이수민', 40);
        $this->giveTicket($noVisitCenterUser);
        CheckIn::factory()->for($noVisitCenterUser)->daysAgo(20)->create();
        $noVisit = $this->connect($noVisitCenterUser);

        // 만료, 만료 임박은 대표 기준과 같다
        $expiringCenterUser = $this->createJoinedCenterUser('박지영', 0);
        Membership::factory()->for($expiringCenterUser)->endingInDays(3)->create();
        $expiring = $this->connect($expiringCenterUser, null, 0);

        $statuses = collect($this->getTrainerUsers()->assertStatus(200)->json('data'))->pluck('status', 'id');

        $this->assertEquals(UserStatus::NEW, $statuses[$new->id]);
        $this->assertEquals(UserStatus::ACTIVE, $statuses[$completed->id]);
        $this->assertEquals(UserStatus::ACTIVE, $statuses[$eightDays->id]);
        $this->assertEquals(UserStatus::ACTIVE, $statuses[$noVisit->id]);
        $this->assertEquals(UserStatus::EXPIRING, $statuses[$expiring->id]);
        $this->assertNotContains(UserStatus::DORMANT, $statuses->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_상태_거르기와_같은_상태를_목록_데이터로_받는다()
    {
        $this->createStatusConnections();

        foreach (UserStatus::getTrainerValues() as $status) {
            $rows = collect($this->getTrainerUsers(['status' => $status])->assertStatus(200)->json('data'));

            $this->assertNotEmpty($rows, $status);
            $this->assertEquals([$status], $rows->pluck('status')->unique()->values()->all(), $status);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원_이름을_조회할_수_있다()
    {
        $this->leeJihoon->update(['email' => 'jihoon@gmail.com']);
        $this->connect($this->leeJihoon);

        $centerUser = $this->getTrainerUsers()->assertStatus(200)->json('data.0.center_user');

        // 트레이너에게 연락처, 이메일을 내려주지 않는다 (정해야할것 11-O)
        $this->assertEquals(['id' => $this->leeJihoon->id, 'name' => '이지훈'], $centerUser);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_최근_활동_시각을_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 12:00:00'));
        $this->connect($this->leeJihoon);
        $ptTicket = $this->giveTicket($this->leeJihoon);
        $this->createLessonAt($ptTicket, today()->subDays(3)->setTime(19, 0), LessonStatus::COMPLETED);
        $this->createLessonAt($ptTicket, today()->setTime(8, 0), LessonStatus::COMPLETED, 2);

        $this->getTrainerUsers()->assertStatus(200)->assertJsonPath('data.0.last_activity_at', '2026-11-19 08:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_몇_번째_수업인지를_조회할_수_있다()
    {
        // 나와 완료 수업 10회, 다른 트레이너와 완료 3회, 취소 1회면 11번째다 (정해야할것 11-E)
        $this->connect($this->leeJihoon);
        $ptTicket = $this->giveTicket($this->leeJihoon, null, ['lesson_count' => 30]);
        foreach (range(1, 10) as $round) {
            $this->createLessonAt($ptTicket, today()->subDays($round)->setTime(19, 0), LessonStatus::COMPLETED, $round);
        }
        $this->createLessonAt($ptTicket, today()->subDays(11)->setTime(10, 0), LessonStatus::CANCELED, 11);

        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $parkJunghoTicket = $this->giveTicket($this->leeJihoon, $parkJungho);
        foreach (range(1, 3) as $round) {
            $this->createLessonAt($parkJunghoTicket, today()->subDays($round)->setTime(10, 0), LessonStatus::COMPLETED, $round);
        }

        $this->getTrainerUsers()->assertStatus(200)->assertJsonPath('data.0.lesson_number', 11);
        $this->json('get', "/api/trainer/users/{$this->leeJihoon->id}")->assertStatus(200)->assertJsonPath('data.lesson_number', 11);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_오늘의_PT를_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 18:50:00'));
        $this->connect($this->leeJihoon);
        $ptTicket = $this->giveTicket($this->leeJihoon);
        $this->createLessonAt($ptTicket, today()->subDay()->setTime(19, 0), LessonStatus::COMPLETED);
        // 예약 시간(10:00 ~ 11:00)이 끝나도록 시작하지 않은 오늘 수업은 지난 수업 기록에서 다뤄서 오늘의 PT 가 아니다
        $this->createLessonAt($ptTicket, today()->setTime(10, 0), LessonStatus::SCHEDULED);
        $todayLesson = $this->createLessonAt($ptTicket, today()->setTime(19, 0), LessonStatus::SCHEDULED, 2);
        $this->createLessonAt($ptTicket, today()->addDay()->setTime(19, 0), LessonStatus::SCHEDULED, 3);

        $this->actingAs($this->kimMinsu)
            ->json('get', "/api/trainer/users/{$this->leeJihoon->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.today_lesson.id', $todayLesson->id)
            ->assertJsonPath('data.today_lesson.round', 2)
            ->assertJsonPath('data.today_lesson.scheduled_started_at', '2026-11-19 19:00:00')
            ->assertJsonPath('data.today_lesson.scheduled_ended_at', '2026-11-19 20:00:00')
            ->assertJsonPath('data.today_lesson.status', LessonStatus::SCHEDULED);

        // 오늘 수업이 취소됐거나 다른 트레이너 수업뿐이면 null
        $todayLesson->update(['status' => LessonStatus::CANCELED]);
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createLessonAt($this->giveTicket($this->leeJihoon, $parkJungho), today()->setTime(20, 0), LessonStatus::SCHEDULED);

        $this->actingAs($this->kimMinsu)
            ->json('get', "/api/trainer/users/{$this->leeJihoon->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.today_lesson', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_코칭_메모와_마지막_수정_시각을_조회할_수_있다()
    {
        $this->connect($this->leeJihoon, null, 30, ['coaching_memo' => "• 무릎 인대 약함\n• 단백질 1.6g/kg 목표", 'memo_updated_at' => '2026-05-09 20:10:00']);

        $this->getTrainerUsers()
            ->assertStatus(200)
            ->assertJsonPath('data.0.coaching_memo', "• 무릎 인대 약함\n• 단백질 1.6g/kg 목표")
            ->assertJsonPath('data.0.memo_updated_at', '2026-05-09 20:10:00');

        // 메모가 없는 회원은 둘 다 null 이다
        $this->connect($this->createJoinedCenterUser('박지영'));
        $this->getTrainerUsers()->assertStatus(200)->assertJsonPath('data.0.coaching_memo', null)->assertJsonPath('data.0.memo_updated_at', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_PT_내역의_회차와_일지를_조회할_수_있다()
    {
        // PT 내역 카드의 회차("11회차"), 날짜("5월 12일"), 부위("하체"), 총 볼륨("총 6,840 kg") (08 수업일지)
        $this->connect($this->leeJihoon);
        $lesson = $this->createLessonAt($this->giveTicket($this->leeJihoon), today()->subDay()->setTime(19, 0), LessonStatus::COMPLETED, 11);
        $journal = LessonJournal::factory()->written()->create(['lesson_id' => $lesson->id, 'body_part' => BodyPart::LOWER]);
        $exercise = LessonJournalExercise::factory()->create(['lesson_journal_id' => $journal->id]);
        LessonJournalSet::factory()->count(2)->create(['lesson_journal_exercise_id' => $exercise->id, 'weight' => 80, 'reps' => 8]);

        $this->actingAs($this->kimMinsu)
            ->json('get', '/api/trainer/lessons', ['center_user_id' => $this->leeJihoon->id, 'status' => LessonStatus::COMPLETED])
            ->assertStatus(200)
            ->assertJsonPath('data.0.round', 11)
            ->assertJsonPath('data.0.started_at', $lesson->started_at)
            ->assertJsonPath('data.0.journal.body_part', BodyPart::LOWER)
            ->assertJsonPath('data.0.journal.total_volume', 1280);
    }

    // 11 대표 웹 트레이너의 회원 리스트, 회원별 정보 패널

    private function getOwnerTrainerUsers(CenterTrainer $centerTrainer, array $query = [])
    {
        return $this->actingAs($this->owner)->json('get', "/api/owner/center-trainers/{$centerTrainer->id}/users", $query);
    }

    private function getKimMinsuCenterTrainer(): CenterTrainer
    {
        return CenterTrainer::query()->where('center_id', $this->gangnam->id)->where('trainer_id', $this->kimMinsu->id)->sole();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너의_회원_리스트를_조회할_수_있다()
    {
        // 트레이너앱 회원 목록과 같은 조회, 정렬, 칩 인원이다. 퇴사한 트레이너의 회원도 본다
        $connections = $this->createStatusConnections();
        $centerTrainer = $this->getKimMinsuCenterTrainer();
        $centerTrainer->update(['status' => CenterTrainerStatus::RESIGNED]);

        $response = $this->getOwnerTrainerUsers($centerTrainer, ['per_page' => 10])->assertStatus(200);

        $response->assertJsonPath('total_count', 4)
            ->assertJsonPath('status_counts', [UserStatus::ACTIVE => 1, UserStatus::EXPIRING => 1, UserStatus::EXPIRED => 1, UserStatus::NEW => 1]);
        $this->assertEquals([$connections[UserStatus::ACTIVE]->id, $connections[UserStatus::NEW]->id, $connections[UserStatus::EXPIRING]->id, $connections[UserStatus::EXPIRED]->id], collect($response->json('data'))->pluck('id')->all());

        $this->getOwnerTrainerUsers($centerTrainer, ['status' => UserStatus::NEW])->assertStatus(200)->assertJsonPath('data.0.id', $connections[UserStatus::NEW]->id)->assertJsonPath('meta.total', 1);
        $this->getOwnerTrainerUsers($centerTrainer, ['word' => '서나'])->assertStatus(200)->assertJsonPath('data.0.id', $connections[UserStatus::EXPIRED]->id)->assertJsonPath('meta.total', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_트레이너의_회원_리스트를_볼_수_없다()
    {
        $seolleungTrainer = CenterTrainer::factory()->create(['center_id' => $this->seolleung->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->getOwnerTrainerUsers($seolleungTrainer)
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 센터 트레이너만 관리할 수 있습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너의_회원별_정보를_조회할_수_있다()
    {
        $trainerUser = $this->connect($this->leeJihoon, null, 30, ['coaching_memo' => '단백질 1.6g/kg 목표', 'memo_updated_at' => '2026-05-09 20:10:00']);
        $ptTicket = $this->giveTicket($this->leeJihoon);
        $this->createLessonAt($ptTicket, today()->subDay()->setTime(19, 0), LessonStatus::COMPLETED);
        $this->createLessonAt($ptTicket, now()->addHour()->startOfHour(), LessonStatus::SCHEDULED, 2);
        $centerTrainer = $this->getKimMinsuCenterTrainer();

        $data = $this->actingAs($this->owner)
            ->json('get', "/api/owner/center-trainers/{$centerTrainer->id}/users/{$this->leeJihoon->id}")
            ->assertStatus(200)
            ->json('data');

        $this->assertEquals(
            [$trainerUser->id, UserStatus::ACTIVE, 2, ['id' => $this->leeJihoon->id, 'name' => '이지훈'], '단백질 1.6g/kg 목표', '2026-05-09 20:10:00'],
            [$data['id'], $data['status'], $data['lesson_number'], $data['center_user'], $data['coaching_memo'], $data['memo_updated_at']]
        );
        // 오늘의 PT 카드는 트레이너 회원 상세에만 있다
        $this->assertArrayNotHasKey('today_lesson', $data);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너와_이어지지_않은_회원의_정보를_볼_수_없다()
    {
        $centerTrainer = $this->getKimMinsuCenterTrainer();
        // 이어지지 않은 회원, 다른 센터 명부 행 (그 트레이너와 이어졌어도 지금 센터가 아니다)
        $seolleungCenterUser = $this->createJoinedCenterUser('오하늘', 30, $this->seolleung);
        $this->connect($seolleungCenterUser);

        foreach ([$this->leeJihoon, $seolleungCenterUser] as $centerUser) {
            $this->actingAs($this->owner)
                ->json('get', "/api/owner/center-trainers/{$centerTrainer->id}/users/{$centerUser->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '이 트레이너의 담당 회원이 아닙니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너의_회원별_PT_내역을_조회할_수_있다()
    {
        $this->connect($this->leeJihoon);
        $ptTicket = $this->giveTicket($this->leeJihoon);
        $older = $this->createLessonAt($ptTicket, today()->subDays(5)->setTime(19, 0), LessonStatus::COMPLETED, 1);
        $newer = $this->createLessonAt($ptTicket, today()->subDays(2)->setTime(19, 0), LessonStatus::COMPLETED, 2);
        $this->createLessonAt($ptTicket, today()->addDay()->setTime(19, 0), LessonStatus::SCHEDULED, 3);
        $journal = LessonJournal::factory()->written()->create(['lesson_id' => $newer->id, 'body_part' => BodyPart::UPPER]);
        LessonJournalSet::factory()->create(['lesson_journal_exercise_id' => LessonJournalExercise::factory()->create(['lesson_journal_id' => $journal->id])->id, 'weight' => 60, 'reps' => 10]);

        $response = $this->actingAs($this->owner)
            ->json('get', "/api/owner/center-trainers/{$this->getKimMinsuCenterTrainer()->id}/users/{$this->leeJihoon->id}/lessons")
            ->assertStatus(200);

        $this->assertEquals([$newer->id, $older->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('data.0.round', 2)
            ->assertJsonPath('data.0.journal.body_part', BodyPart::UPPER)
            ->assertJsonPath('data.0.journal.total_volume', 600)
            ->assertJsonPath('data.1.journal', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너와_이어지지_않은_회원의_PT_내역을_볼_수_없다()
    {
        $this->actingAs($this->owner)
            ->json('get', "/api/owner/center-trainers/{$this->getKimMinsuCenterTrainer()->id}/users/{$this->leeJihoon->id}/lessons")
            ->assertStatus(403)
            ->assertJsonPath('message', '이 트레이너의 담당 회원이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너가_회원에게_작성한_루틴을_조회할_수_있다()
    {
        // 이 트레이너가 이 회원에게 쓴 저장한 루틴만 최근 작성순으로 온다. 임시저장, 다른 트레이너가 쓴 루틴, 다른 회원 루틴은 빠진다
        $this->connect($this->leeJihoon);
        $older = Routine::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'title' => '상체 루틴', 'created_at' => now()->subDays(3)]);
        $newer = Routine::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id, 'created_at' => now()->subDay()]);
        RoutineExercise::factory()->create(['routine_id' => $newer->id, 'exercise_id' => Exercise::factory()->create(['name' => '백 스쿼트'])->id, 'order' => 1]);
        RoutineExercise::factory()->create(['routine_id' => $newer->id, 'order' => 2]);
        Routine::factory()->draft()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        $parkJiho = $this->createTrainer('박지호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->connect($this->leeJihoon, $parkJiho);
        Routine::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $parkJiho->id]);
        $otherCenterUser = $this->createJoinedCenterUser('오하늘');
        $this->connect($otherCenterUser);
        Routine::factory()->create(['center_user_id' => $otherCenterUser->id, 'trainer_id' => $this->kimMinsu->id]);

        $response = $this->actingAs($this->owner)
            ->json('get', "/api/owner/center-trainers/{$this->getKimMinsuCenterTrainer()->id}/users/{$this->leeJihoon->id}/routines")
            ->assertStatus(200);

        $this->assertEquals([$newer->id, $older->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.title', '하체 집중 루틴')
            ->assertJsonPath('data.0.routine_exercises_count', 2)
            ->assertJsonPath('data.0.routine_exercises.0.exercise.name', '백 스쿼트')
            ->assertJsonPath('data.1.title', '상체 루틴')
            ->assertJsonPath('data.1.routine_exercises_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너와_이어지지_않은_회원의_루틴을_볼_수_없다()
    {
        Routine::factory()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->actingAs($this->owner)
            ->json('get', "/api/owner/center-trainers/{$this->getKimMinsuCenterTrainer()->id}/users/{$this->leeJihoon->id}/routines")
            ->assertStatus(403)
            ->assertJsonPath('message', '이 트레이너의 담당 회원이 아닙니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_목록을_이름순으로_받을_수_있다()
    {
        foreach (['하늘', '가람', '나래'] as $name) {
            $user = \App\Models\User::factory()->create(['name' => $name, 'center_id' => $this->gangnam->id]);
            $centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $user->id, 'name' => $name]);
            TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id]);
        }

        $this->actingAs($this->kimMinsu, 'trainer')->json('get', '/api/trainer/users', ['sort' => 'name'])
            ->assertStatus(200)
            ->assertJsonPath('data.0.center_user.name', '가람')
            ->assertJsonPath('data.1.center_user.name', '나래')
            ->assertJsonPath('data.2.center_user.name', '하늘');
    }
}
