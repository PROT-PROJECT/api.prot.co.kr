<?php

namespace Tests\Feature;

use App\Enums\BodyPart;
use App\Enums\CenterTrainerStatus;
use App\Enums\ConsultationStatus;
use App\Enums\LessonStatus;
use App\Enums\PtProductType;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\Consultation;
use App\Models\Exercise;
use App\Models\Inquiry;
use App\Models\Lesson;
use App\Models\LessonJournal;
use App\Models\LessonJournalDraft;
use App\Models\LessonJournalExercise;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

class DashboardTest extends BaseTestCase
{
    use CreatesTrainers;

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    private Trainer $kimMinsu;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-20 15:00:00'));

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['name' => '스트롱핏 강남점', 'owner_id' => $this->owner->id]);
        $this->yeoksam = Center::factory()->create(['name' => '스트롱핏 역삼점', 'owner_id' => $this->owner->id]);
        $this->owner->update(['center_id' => $this->gangnam->id]);
        $this->seolleung = Center::factory()->create(['name' => '짐무드 선릉점']);

        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE, $this->yeoksam->id => CenterTrainerStatus::ACTIVE]);
    }

    private function getDashboard(array $data = [])
    {
        return $this->actingAs($this->owner)->json('get', '/api/owner/dashboard', $data);
    }

    private function getLessonJournals(array $data = [])
    {
        return $this->actingAs($this->owner)->json('get', '/api/owner/dashboard/lesson-journals', $data);
    }

    private function createLinkedRow(string $linkedAt, ?Center $center = null): CenterUser
    {
        return CenterUser::factory()->create([
            'center_id' => ($center ?? $this->gangnam)->id,
            'joined_on' => Carbon::parse($linkedAt)->toDateString(),
            'linked_at' => $linkedAt,
        ]);
    }

    private function createPtTickets(int $count, string $createdAt, ?Center $center = null, array $attributes = []): void
    {
        $centerUser = $this->createLinkedRow('2026-01-01 10:00:00', $center);

        PtTicket::factory()->count($count)->for($centerUser)->create([
            'trainer_id' => $this->kimMinsu->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
            ...$attributes,
        ]);
    }

    private function createCheckIns(int $count, string $checkedInAt, ?Center $center = null): void
    {
        foreach (range(1, $count) as $index) {
            CheckIn::factory()->for($this->createLinkedRow('2026-01-01 10:00:00', $center))->at(Carbon::parse($checkedInAt))->create();
        }
    }

    private function createInquiry(string $createdAt, ?string $answeredAt = null, ?Center $center = null): Inquiry
    {
        return Inquiry::factory()->for($this->createLinkedRow('2026-01-01 10:00:00', $center))->create([
            'answer' => $answeredAt === null ? null : '확인 후 바로 점검했습니다.',
            'answered_at' => $answeredAt,
            'created_at' => $createdAt,
            'updated_at' => $answeredAt ?? $createdAt,
        ]);
    }

    private function createTodayLesson(Trainer $trainer, string $time, string $status = LessonStatus::SCHEDULED, ?Center $center = null): Lesson
    {
        return $this->createLessonAt($trainer, today()->setTimeFromTimeString($time), $status, $center);
    }

    private function createLessonAt(Trainer $trainer, Carbon $startedAt, string $status = LessonStatus::SCHEDULED, ?Center $center = null, ?CenterUser $centerUser = null): Lesson
    {
        $ptTicket = PtTicket::factory()->for($centerUser ?? $this->createLinkedRow('2026-01-01 10:00:00', $center))->create(['trainer_id' => $trainer->id]);
        $isStarted = in_array($status, [LessonStatus::IN_PROGRESS, LessonStatus::COMPLETED], true);

        return Lesson::factory()->for($ptTicket)->create([
            'scheduled_started_at' => $startedAt->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => $startedAt->copy()->addHour()->format('Y-m-d H:i:s'),
            'started_at' => $isStarted ? $startedAt->format('Y-m-d H:i:s') : null,
            'ended_at' => $status === LessonStatus::COMPLETED ? $startedAt->copy()->addMinutes(58)->format('Y-m-d H:i:s') : null,
            'status' => $status,
        ]);
    }

    private function createWrittenJournal(Trainer $trainer, string $writtenAt, array $attributes = [], array $exercises = [], ?Center $center = null, ?CenterUser $centerUser = null): LessonJournal
    {
        $lesson = $this->createLessonAt($trainer, today()->subDay()->setTime(10, 0), LessonStatus::COMPLETED, $center, $centerUser);

        $journal = LessonJournal::factory()->create([
            'lesson_id' => $lesson->id,
            'body_part' => BodyPart::LOWER,
            'review' => '오늘 60kg 8회 4세트. 폼 안정. 다음주 65kg 도전 예정.',
            'written_at' => $writtenAt,
            'created_at' => $lesson->started_at,
            ...$attributes,
        ]);

        foreach ($exercises as [$exerciseName, $order]) {
            LessonJournalExercise::factory()->create([
                'lesson_journal_id' => $journal->id,
                'exercise_id' => Exercise::factory()->create(['name' => $exerciseName])->id,
                'order' => $order,
            ]);
        }

        return $journal;
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_대시보드_KPI를_조회할_수_있다()
    {
        $this->createLinkedRow('2026-05-15 10:00:00');
        $this->createPtTickets(1, '2026-05-10 10:00:00');
        $this->createCheckIns(1, '2026-05-20 09:00:00');
        $this->createInquiry('2026-05-19 10:00:00');
        $gangnamRowCount = CenterUser::query()->where('center_id', $this->gangnam->id)->count();

        foreach ([$this->yeoksam, $this->seolleung] as $otherCenter) {
            $this->createLinkedRow('2026-03-01 10:00:00', $otherCenter);
            $this->createPtTickets(2, '2026-05-10 10:00:00', $otherCenter);
            $this->createCheckIns(2, '2026-05-20 09:00:00', $otherCenter);
            $this->createInquiry('2026-05-19 10:00:00', null, $otherCenter);
        }

        $this->getDashboard()
            ->assertStatus(200)
            ->assertJsonPath('data', [
                'started_at' => '2026-05-01',
                'ended_at' => '2026-05-20',
                'app_user_count' => $gangnamRowCount,
                'app_user_change' => 1,
                'pt_ticket_count' => 1,
                'pt_ticket_change_rate' => null,
                'check_in_count' => 1,
                'check_in_change_rate' => null,
                'pending_inquiry_count' => 1,
                'pending_inquiry_change' => 1,
            ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_기간을_정해서_대시보드_KPI를_조회할_수_있다()
    {
        $this->createPtTickets(1, '2026-05-01 00:00:00');
        $this->createPtTickets(1, '2026-05-20 23:59:59');
        $this->createPtTickets(1, '2026-04-30 23:59:59');
        $this->createPtTickets(1, '2026-04-21 00:00:00');
        $this->createPtTickets(1, '2026-04-01 00:00:00');
        $this->createPtTickets(1, '2026-04-20 23:59:59');
        $this->createPtTickets(2, '2026-03-31 23:59:59');

        $this->createCheckIns(1, '2026-04-20 21:00:00');
        $this->createCheckIns(1, '2026-04-19 21:00:00');

        $this->getDashboard(['started_at' => '2026-05-01', 'ended_at' => '2026-05-20'])
            ->assertStatus(200)
            ->assertJsonPath('data.started_at', '2026-05-01')
            ->assertJsonPath('data.ended_at', '2026-05-20')
            ->assertJsonPath('data.pt_ticket_count', 2)
            ->assertJsonPath('data.pt_ticket_change_rate', 0)
            ->assertJsonPath('data.check_in_count', 0)
            ->assertJsonPath('data.check_in_change_rate', -100);

        $this->createCheckIns(2, '2026-03-31 10:00:00');
        $this->createCheckIns(1, '2026-02-28 10:00:00');
        $this->createCheckIns(1, '2026-03-01 10:00:00');
        $this->createCheckIns(1, '2026-02-27 10:00:00');

        $this->getDashboard(['started_at' => '2026-03-31', 'ended_at' => '2026-03-31'])
            ->assertStatus(200)
            ->assertJsonPath('data.started_at', '2026-03-31')
            ->assertJsonPath('data.ended_at', '2026-03-31')
            ->assertJsonPath('data.pt_ticket_count', 2)
            ->assertJsonPath('data.check_in_count', 2)
            ->assertJsonPath('data.check_in_change_rate', 100);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_끝날이_시작일보다_앞선_기간으로_조회할_수_없다()
    {
        $this->getDashboard(['started_at' => '2026-05-20', 'ended_at' => '2026-05-01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ended_at']);

        $this->getDashboard(['started_at' => '2026-05-01'])->assertStatus(422)->assertJsonValidationErrors(['ended_at']);
        $this->getDashboard(['ended_at' => '2026-05-20'])->assertStatus(422)->assertJsonValidationErrors(['started_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_앱_이용중_회원_수와_증감을_조회할_수_있다()
    {
        foreach (range(1, 3) as $index) {
            $this->createLinkedRow('2026-03-01 10:00:00');
        }
        $this->createLinkedRow('2026-04-25 10:00:00');
        $this->createLinkedRow('2026-05-10 10:00:00');

        $withdrawnRow = $this->createLinkedRow('2026-03-01 10:00:00');
        $this->travelTo(Carbon::parse('2026-05-05 10:00:00'));
        User::query()->findOrFail($withdrawnRow->user_id)->withdraw(null);

        $this->travelTo(Carbon::parse('2026-04-10 10:00:00'));
        $this->createLinkedRow('2026-03-01 10:00:00')->delete();
        $this->travelTo(Carbon::parse('2026-05-20 15:00:00'));

        CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);
        $this->createLinkedRow('2026-03-01 10:00:00', $this->yeoksam);

        $movedRow = $this->createLinkedRow('2026-03-01 10:00:00');
        User::query()->findOrFail($movedRow->user_id)->update(['center_id' => $this->yeoksam->id]);

        $this->getDashboard()
            ->assertStatus(200)
            ->assertJsonPath('data.app_user_count', 6)
            ->assertJsonPath('data.app_user_change', 1);

        $this->travelTo(Carbon::parse('2026-05-01 10:00:00'));
        $this->createLinkedRow('2026-03-01 10:00:00')->delete();
        $this->travelTo(Carbon::parse('2026-05-20 15:00:00'));

        $this->getDashboard()
            ->assertStatus(200)
            ->assertJsonPath('data.app_user_count', 6)
            ->assertJsonPath('data.app_user_change', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_PT_등록_건수와_증감률을_조회할_수_있다()
    {
        $this->createPtTickets(165, '2026-04-10 10:00:00');
        $this->createPtTickets(185, '2026-05-10 10:00:00');
        $this->createPtTickets(1, '2026-05-11 10:00:00', null, ['type' => PtProductType::TRIAL, 'price' => 0, 'lesson_count' => 1]);

        $this->createPtTickets(1, '2026-05-12 10:00:00');
        PtTicket::query()->where('center_id', $this->gangnam->id)->where('created_at', '2026-05-12 10:00:00')->sole()->delete();
        $this->createPtTickets(3, '2026-05-12 10:00:00', $this->yeoksam);

        $this->getDashboard()
            ->assertStatus(200)
            ->assertJsonPath('data.pt_ticket_count', 186)
            ->assertJsonPath('data.pt_ticket_change_rate', 12.7);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_일일_앱_출석_회원_수와_증감률을_조회할_수_있다()
    {
        $this->createCheckIns(5, '2026-05-20 09:00:00');
        $this->createCheckIns(4, '2026-04-20 19:00:00');

        $this->createCheckIns(2, '2026-05-19 09:00:00');
        $this->createCheckIns(3, '2026-05-20 09:00:00', $this->yeoksam);

        $this->getDashboard()
            ->assertStatus(200)
            ->assertJsonPath('data.check_in_count', 5)
            ->assertJsonPath('data.check_in_change_rate', 25);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_응답_대기_문의_수와_증감을_조회할_수_있다()
    {
        $this->createInquiry('2026-04-10 10:00:00', '2026-05-02 10:00:00');
        $this->createInquiry('2026-04-11 10:00:00', '2026-05-03 10:00:00');
        $this->createInquiry('2026-04-20 23:59:59', '2026-05-04 10:00:00');
        $this->createInquiry('2026-04-12 10:00:00');
        $this->createInquiry('2026-04-13 10:00:00');
        $this->createInquiry('2026-04-01 10:00:00', '2026-04-02 10:00:00');

        $this->createInquiry('2026-04-10 10:00:00', null, $this->yeoksam);
        Consultation::factory()->for($this->createLinkedRow('2026-01-01 10:00:00'))->create(['status' => ConsultationStatus::PENDING, 'created_at' => '2026-05-19 10:00:00']);

        $this->getDashboard()
            ->assertStatus(200)
            ->assertJsonPath('data.pending_inquiry_count', 2)
            ->assertJsonPath('data.pending_inquiry_change', -3);

        $this->createInquiry('2026-05-12 10:00:00');
        $this->createInquiry('2026-05-09 10:00:00', '2026-05-12 10:00:00');

        $this->getDashboard(['started_at' => '2026-05-01', 'ended_at' => '2026-05-10'])
            ->assertStatus(200)
            ->assertJsonPath('data.pending_inquiry_count', 3)
            ->assertJsonPath('data.pending_inquiry_change', 2);

        $this->actingAs($this->owner)->json('get', '/api/owner/inquiries/summary')->assertStatus(200)->assertJsonPath('data.pending_count', 3);
        $this->getDashboard()->assertStatus(200)->assertJsonPath('data.pending_inquiry_count', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_비교_값이_0이면_증감률을_null로_받는다()
    {
        $this->createPtTickets(2, '2026-05-10 10:00:00');
        $this->createCheckIns(3, '2026-05-20 09:00:00');

        $this->getDashboard()
            ->assertStatus(200)
            ->assertJsonPath('data.pt_ticket_count', 2)
            ->assertJsonPath('data.pt_ticket_change_rate', null)
            ->assertJsonPath('data.check_in_count', 3)
            ->assertJsonPath('data.check_in_change_rate', null);

        $this->getDashboard(['started_at' => '2026-03-01', 'ended_at' => '2026-03-10'])
            ->assertStatus(200)
            ->assertJsonPath('data.pt_ticket_count', 0)
            ->assertJsonPath('data.pt_ticket_change_rate', null)
            ->assertJsonPath('data.check_in_count', 0)
            ->assertJsonPath('data.check_in_change_rate', null);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대표_대시보드를_조회할_수_없다()
    {
        foreach (['/api/owner/dashboard', '/api/owner/dashboard/trainer-timetable', '/api/owner/dashboard/lesson-journals'] as $uri) {
            $this->actingAs($this->kimMinsu)
                ->json('get', $uri)
                ->assertStatus(401)
                ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터가_내_지점이_아니면_대시보드를_조회할_수_없다()
    {
        $uris = ['/api/owner/dashboard', '/api/owner/dashboard/trainer-timetable', '/api/owner/dashboard/lesson-journals'];

        foreach ([$this->seolleung->id, null] as $centerId) {
            $this->owner->update(['center_id' => $centerId]);

            foreach ($uris as $uri) {
                $this->actingAs($this->owner)
                    ->json('get', $uri)
                    ->assertStatus(403)
                    ->assertJsonPath('message', Center::NOT_SELECTED_MESSAGE);
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터를_다른_지점으로_바꾸면_그_지점_값만_받는다()
    {
        $this->createPtTickets(2, '2026-05-10 10:00:00');
        $this->createTodayLesson($this->kimMinsu, '10:00');
        $this->createWrittenJournal($this->kimMinsu, '2026-05-20 14:00:00');

        $this->createPtTickets(3, '2026-05-10 10:00:00', $this->yeoksam);
        $yeoksamLesson = $this->createTodayLesson($this->kimMinsu, '12:00', LessonStatus::SCHEDULED, $this->yeoksam);
        $yeoksamJournal = $this->createWrittenJournal($this->kimMinsu, '2026-05-20 13:00:00', [], [], $this->yeoksam);

        $this->actingAs($this->owner)->json('patch', "/api/owner/centers/{$this->yeoksam->id}/select")->assertStatus(200);

        $this->getDashboard()->assertStatus(200)->assertJsonPath('data.pt_ticket_count', 5);
        $this->actingAs($this->owner)->json('get', '/api/owner/dashboard/trainer-timetable')
            ->assertStatus(200)
            ->assertJsonPath('data.lesson_count', 1)
            ->assertJsonPath('data.trainers.0.lessons.0.id', $yeoksamLesson->id);
        $this->getLessonJournals()
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $yeoksamJournal->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_방금_작성된_수업_일지를_조회할_수_있다()
    {
        $older = $this->createWrittenJournal($this->kimMinsu, '2026-05-20 12:00:00');
        $latest = $this->createWrittenJournal($this->kimMinsu, '2026-05-20 14:48:00');

        $unwrittenLesson = $this->createTodayLesson($this->kimMinsu, '14:00', LessonStatus::IN_PROGRESS);
        $unwritten = LessonJournal::factory()->create(['lesson_id' => $unwrittenLesson->id, 'created_at' => $unwrittenLesson->started_at]);
        LessonJournalDraft::factory()->create(['lesson_journal_id' => $unwritten->id]);
        $this->createWrittenJournal($this->kimMinsu, '2026-05-20 14:55:00', [], [], $this->yeoksam);
        $this->createWrittenJournal($this->kimMinsu, '2026-05-20 14:56:00', [], [], $this->seolleung);

        $this->getLessonJournals(['per_page' => 4])
            ->assertStatus(200)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.id', $latest->id)
            ->assertJsonPath('data.1.id', $older->id);

        $this->travel(5)->minutes();
        $this->actingAs($this->kimMinsu)
            ->json('patch', "/api/trainer/lessons/{$older->lesson_id}/journal", ['review' => '스쿼트 폼 수정 메모를 더했어요.'])
            ->assertStatus(200);

        $this->getLessonJournals(['per_page' => 4])
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $latest->id)
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('data.1.review', '스쿼트 폼 수정 메모를 더했어요.')
            ->assertJsonPath('data.1.written_at', '2026-05-20 12:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_일지의_트레이너와_회원을_조회할_수_있다()
    {
        $parkSeoyeon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'name' => '박서연']);
        $journal = $this->createWrittenJournal($this->kimMinsu, '2026-05-20 14:48:00', [], [], null, $parkSeoyeon);

        $withdrawn = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $hanJiwon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'name' => '한지원']);
        $this->createWrittenJournal($withdrawn, '2026-05-20 12:00:00', [], [], null, $hanJiwon);
        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/trainers', ['ids' => [$withdrawn->id]])->assertStatus(200);
        $this->actingAs($this->owner)->json('delete', "/api/owner/center-users/{$hanJiwon->id}")->assertStatus(200);
        $this->assertSoftDeleted($withdrawn);
        $this->assertSoftDeleted($hanJiwon);

        $rows = collect($this->getLessonJournals()->assertStatus(200)->json('data'));

        $this->assertEquals([['김민수', '박서연'], ['박정호', '한지원']], $rows->map(fn (array $row) => [$row['lesson']['trainer']['name'], $row['lesson']['center_user']['name']])->all());
        $this->assertEquals($journal->lesson_id, $rows[0]['lesson']['id']);
        $this->assertNotNull($rows[1]['lesson']['trainer']['deleted_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_일지의_총평과_작성_시각을_조회할_수_있다()
    {
        $this->createWrittenJournal($this->kimMinsu, '2026-05-20 14:48:00', ['review' => '풀업 보조 없이 5회 성공! 어깨 컨디션 양호.']);

        $this->getLessonJournals()
            ->assertStatus(200)
            ->assertJsonPath('data.0.review', '풀업 보조 없이 5회 성공! 어깨 컨디션 양호.')
            ->assertJsonPath('data.0.written_at', '2026-05-20 14:48:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_수업_일지의_부위와_첫_운동을_조회할_수_있다()
    {
        $this->createWrittenJournal($this->kimMinsu, '2026-05-20 14:48:00', ['body_part' => BodyPart::LOWER], [['레그 프레스 45°', 2], ['스쿼트', 1]]);
        $this->createWrittenJournal($this->kimMinsu, '2026-05-20 12:00:00', ['body_part' => null]);

        $rows = collect($this->getLessonJournals()->assertStatus(200)->assertJsonPath('meta.total', 2)->json('data'));

        $this->assertEquals([BodyPart::LOWER, ['스쿼트', '레그 프레스 45°']], [$rows[0]['body_part'], collect($rows[0]['exercises'])->pluck('exercise.name')->all()]);
        $this->assertEquals([null, []], [$rows[1]['body_part'], $rows[1]['exercises']]);
    }

    private function getTrainerTimetable()
    {
        return $this->actingAs($this->owner)->json('get', '/api/owner/dashboard/trainer-timetable');
    }

    private function createTodayAvailability(Trainer $trainer, string $startTime, string $endTime, ?Center $center = null): Availability
    {
        return Availability::factory()->at(Weekday::WED, $startTime, $endTime)->create([
            'trainer_id' => $trainer->id,
            'center_id' => ($center ?? $this->gangnam)->id,
            'started_on' => '2026-05-06',
            'ended_on' => '2026-06-30',
        ]);
    }

    private function timetableColumnsOf($response): array
    {
        return collect($response->json('data.trainers'))->map(fn (array $column) => [
            $column['name'],
            collect($column['work_hours'])->map(fn (array $workHour) => [$workHour['start_time'], $workHour['end_time']])->all(),
            collect($column['lessons'])->map(fn (array $lesson) => [$lesson['start_time'], $lesson['end_time'], $lesson['is_completed']])->all(),
        ])->all();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_트레이너_일일_PT_시간표를_조회할_수_있다()
    {
        $leeSeoyeon = $this->createTrainer('이서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $resigned = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);

        $this->createTodayAvailability($this->kimMinsu, '09:00', '13:00');
        $this->createTodayLesson($this->kimMinsu, '11:00');
        $this->createTodayLesson($this->kimMinsu, '09:00', LessonStatus::COMPLETED);
        $this->createTodayAvailability($leeSeoyeon, '10:00', '18:00');
        $this->createTodayLesson($parkJungho, '14:00');
        $this->createTodayAvailability($resigned, '06:00', '08:00');
        $this->createTodayLesson($resigned, '20:00');

        $this->createTodayAvailability($leeSeoyeon, '19:00', '21:00', $this->yeoksam);
        $this->createTodayLesson($leeSeoyeon, '08:00', LessonStatus::SCHEDULED, $this->yeoksam);
        Availability::factory()->at(Weekday::THU, '09:00', '12:00')->create(['trainer_id' => $parkJungho->id, 'center_id' => $this->gangnam->id]);
        $this->createTodayAvailability($parkJungho, '06:00', '07:00')->update(['ended_on' => '2026-05-19']);
        $this->createTodayLesson($leeSeoyeon, '07:00', LessonStatus::CANCELED);
        $this->createLessonAt($this->kimMinsu, today()->subDay()->setTime(10, 0), LessonStatus::COMPLETED);

        $response = $this->getTrainerTimetable()
            ->assertStatus(200)
            ->assertJsonPath('data.trainer_count', 4)
            ->assertJsonPath('data.lesson_count', 4)
            ->assertJsonPath('data.completed_count', 1);

        $this->assertEquals([
            ['김민수', [['09:00', '13:00']], [['09:00', '10:00', 1], ['11:00', '12:00', 0]]],
            ['이서연', [['10:00', '18:00']], []],
            ['박정호', [], [['14:00', '15:00', 0]]],
            ['조현우', [], [['20:00', '21:00', 0]]],
        ], $this->timetableColumnsOf($response));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_자정을_넘는_수업은_24시에_끝나고_격주_가능시간은_여는_주에만_나온다()
    {
        $leeSeoyeon = $this->createTrainer('이서연', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createTodayAvailability($this->kimMinsu, '22:00', '24:00');
        $this->createTodayLesson($this->kimMinsu, '23:30');
        foreach ([[$leeSeoyeon, '2026-05-13'], [$parkJungho, '2026-05-06']] as [$trainer, $startedOn]) {
            Availability::factory()->at(Weekday::WED, '09:00', '12:00')->biweekly()->create([
                'trainer_id' => $trainer->id,
                'center_id' => $this->gangnam->id,
                'started_on' => $startedOn,
                'ended_on' => '2026-06-30',
            ]);
        }

        $this->assertEquals(
            [['박정호', [['09:00', '12:00']], []], ['김민수', [['22:00', '24:00']], [['23:30', '24:00', 0]]]],
            $this->timetableColumnsOf($this->getTrainerTimetable()->assertStatus(200))
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_휴직하거나_탈퇴한_트레이너의_근무_구간은_빠지고_수업은_나온다()
    {
        $onLeave = $this->createTrainer('최유리', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $withdrawn = $this->createTrainer('정도윤', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->createTodayAvailability($onLeave, '08:00', '12:00');
        $this->createTodayAvailability($withdrawn, '13:00', '18:00');
        $this->createTodayLesson($withdrawn, '15:00');
        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/trainers', ['ids' => [$withdrawn->id]])->assertStatus(200);
        $this->assertSoftDeleted($withdrawn);

        $this->assertEquals([['정도윤', [], [['15:00', '16:00', 0]]]], $this->timetableColumnsOf($this->getTrainerTimetable()->assertStatus(200)));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_오늘_근무나_수업이_없으면_빈_시간표를_받는다()
    {
        $this->getTrainerTimetable()
            ->assertStatus(200)
            ->assertJsonPath('data.trainers', [])
            ->assertJsonPath('data.trainer_count', 1)
            ->assertJsonPath('data.lesson_count', 0)
            ->assertJsonPath('data.completed_count', 0);
    }
}
