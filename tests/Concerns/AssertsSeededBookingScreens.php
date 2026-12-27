<?php

namespace Tests\Concerns;

use App\Enums\LessonStatus;
use App\Enums\UserStatus;
use App\Enums\PtBookingStatus;
use App\Enums\Weekday;
use App\Models\Availability;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\PtBooking;
use App\Models\Trainer;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;
use Illuminate\Support\Facades\DB;

/*
 * TestSeeder 가 만든 07 PT 예약 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(요일, 달의 처음과 끝, 새벽, 자정 직후, 밤)가 같이 쓴다.
 * Figma 날짜 5월 12일(월)의 주를 시더를 돌린 주로 옮겨서, 돌린 요일과 시각에 따라 지난 날, 오늘, 앞으로의 칸이 달라진다
 */
trait AssertsSeededBookingScreens
{
    private function getKimMinsu(): Trainer
    {
        return Trainer::query()->where('trainer_code', 'MS941')->firstOrFail();
    }

    private function getSeededTrainer(string $name): Trainer
    {
        return Trainer::query()->where('name', $name)->firstOrFail();
    }

    private function getLeeJihoonUser(): User
    {
        return User::query()->findOrFail(CenterUser::query()->where('name', '이지훈')->firstOrFail()->user_id);
    }

    // 가능시간 [요일, 시작, 끝] 목록을 이번 주 날짜 칸으로 펼친다 (날짜, 시작 순)
    // 트레이너 일정의 가능 칸은 수정에 쓰는 값이 더 있어 날짜와 시간만 견준다
    private function toTimes(array $cells): array
    {
        return array_map(fn (array $cell) => ['date' => $cell['date'], 'start_time' => $cell['start_time'], 'end_time' => $cell['end_time']], $cells);
    }

    private function toWeekCells(array $availabilities, int $weekOffset = 0): array
    {
        return collect($availabilities)
            ->map(fn (array $availability) => [
                'date' => Weekday::getDateInWeek($availability[0], today())->addWeeks($weekOffset)->toDateString(),
                'start_time' => $availability[1],
                'end_time' => $availability[2],
            ])
            ->sortBy(fn (array $cell) => $cell['date'] . $cell['start_time'])
            ->values()
            ->all();
    }

    // 같은 트레이너의 CANCELED 가 아닌 수업은 예정 시각이 겹치지 않는다 (센터와 상관없다. 트레이너는 같은 시각에 두 곳에 있을 수 없다)
    protected function assertNoTrainerLessonOverlaps(): void
    {
        $overlaps = DB::table('lessons as lesson')
            ->join('lessons as other', fn ($join) => $join->on('other.trainer_id', '=', 'lesson.trainer_id')->on('other.id', '>', 'lesson.id'))
            ->where('lesson.status', '!=', LessonStatus::CANCELED)
            ->where('other.status', '!=', LessonStatus::CANCELED)
            ->whereColumn('lesson.scheduled_started_at', '<', 'other.scheduled_ended_at')
            ->whereColumn('other.scheduled_started_at', '<', 'lesson.scheduled_ended_at')
            ->get(['lesson.trainer_id', 'lesson.id', 'lesson.scheduled_started_at', 'other.id as other_id', 'other.scheduled_started_at as other_scheduled_started_at']);

        $this->assertCount(0, $overlaps, $overlaps->toJson(JSON_UNESCAPED_UNICODE));
    }

    // 신청, 응답, 취소 시각은 시더를 돌린 시각보다 앞이고, 대기 신청은 분기 확인용 한 건만 빼고 지금 이후다. 취소한 시각은 다시 열려 있다
    protected function assertSeededBookingTimes(): void
    {
        $now = now()->format('Y-m-d H:i:s');

        $futureMarks = PtBooking::query()
            ->where(fn ($query) => $query->where('created_at', '>', $now)->orWhere('responded_at', '>', $now)->orWhere('canceled_at', '>', $now))
            ->count();
        $this->assertEquals(0, $futureMarks);
        $this->assertEquals(1, PtBooking::query()->where('status', PtBookingStatus::PENDING)->where('scheduled_started_at', '<=', $now)->count());

        $canceled = PtBooking::query()->where('status', PtBookingStatus::CANCELED)->sole();
        $canceledAt = Carbon::parse($canceled->scheduled_started_at);
        $gangnam = Center::query()->where('code', 'KS482')->firstOrFail();
        $this->assertContains($canceledAt->format('H:i'), Availability::getFreeSlots($this->getKimMinsu(), $gangnam, $canceledAt, 60));
    }

    /*
     * 일정_트레이너: 이번 주 가능 칸(매주, 이번 주만 목요일, 이번 주에 열리는 격주 일요일)과 마감 칸이 정확히 같다.
     * 마감 칸은 Figma 마감 칸 수업(오늘 것은 빼고), 트레이너 홈 오늘의 일정 행, 이지훈 사흘 뒤 12회차 예정 수업(이번 주 안일 때)뿐이다
     */
    protected function assertKimMinsuWeekSchedule(): void
    {
        $kimMinsu = $this->getKimMinsu();
        $monday = Weekday::getMonday(today());
        $data = $this->actingAs($kimMinsu)->json('get', '/api/trainer/availabilities')->assertStatus(200)->json('data');

        $this->assertEquals([$monday->toDateString(), $monday->copy()->addDays(6)->toDateString()], [$data['started_on'], $data['ended_on']]);
        $this->assertEquals($this->toWeekCells([...TestSeeder::KIM_MINSU_AVAILABILITIES, [Weekday::THU, '17:00', '21:00'], [Weekday::SUN, '10:00', '14:00']]), $this->toTimes($data['availabilities']));

        $expectedLessons = collect(TestSeeder::KIM_MINSU_WEEK_LESSONS)
            ->map(fn (array $lesson) => [Weekday::getDateInWeek($lesson[0], today())->setTimeFromTimeString($lesson[1]), $lesson[2]])
            ->reject(fn (array $lesson) => $lesson[0]->isToday())
            ->merge(collect(TestSeeder::KIM_MINSU_TODAY_LESSONS)->map(fn (string $userName, string $time) => [today()->setTimeFromTimeString($time), $userName])->values())
            ->push([today()->addDays(3)->setTime(19, 0), '이지훈'])
            ->filter(fn (array $lesson) => $lesson[0]->lt($monday->copy()->addWeek()))
            ->sortBy(fn (array $lesson) => $lesson[0]->timestamp)
            ->map(fn (array $lesson) => [$lesson[0]->format('Y-m-d H:i:s'), $lesson[1]])
            ->values()
            ->all();
        $this->assertEquals($expectedLessons, collect($data['lessons'])->map(fn (array $lesson) => [$lesson['scheduled_started_at'], $lesson['center_user']['name']])->all());

        // Figma 마감 칸 수업은 지난 날이면 완료, 오늘 뒤면 예정이다
        foreach (TestSeeder::KIM_MINSU_WEEK_LESSONS as [$day, $time, $userName]) {
            $startedAt = Weekday::getDateInWeek($day, today())->setTimeFromTimeString($time);

            if (!$startedAt->isToday()) {
                $status = collect($data['lessons'])->firstWhere('scheduled_started_at', $startedAt->format('Y-m-d H:i:s'))['status'];
                $this->assertEquals($startedAt->isPast() ? LessonStatus::COMPLETED : LessonStatus::SCHEDULED, $status, "{$day} {$time} {$userName}");
            }
        }

        // 다음 주에는 이번 주만 목요일, 격주 일요일이 열리지 않는다
        $nextWeek = $this->json('get', '/api/trainer/availabilities', ['date' => $monday->copy()->addWeek()->toDateString()])->assertStatus(200)->json('data.availabilities');
        $this->assertEquals($this->toWeekCells(TestSeeder::KIM_MINSU_AVAILABILITIES, 1), $this->toTimes($nextWeek));
    }

    // 시간표보기_회원: 이지원 이번 주 가능 칸과 마감 칸 (화요일은 모두 마감, 목 11:00 은 이지훈 무료 체험 수업)
    protected function assertLeeJiwonTimetable(): void
    {
        $leeJiwon = $this->getSeededTrainer('이지원');
        $data = $this->actingAs($this->getLeeJihoonUser())->json('get', "/api/trainers/{$leeJiwon->id}/availabilities")->assertStatus(200)->json('data');

        $this->assertEquals($this->toWeekCells(TestSeeder::LEE_JIWON_AVAILABILITIES), $data['availabilities']);

        $closedLessons = collect([...TestSeeder::LEE_JIWON_WEEK_LESSONS, [Weekday::THU, '11:00']])
            ->map(fn (array $lesson) => [$lesson[0], $lesson[1], Carbon::parse($lesson[1])->addHour()->format('H:i')])
            ->all();
        $this->assertEquals($this->toWeekCells($closedLessons), $data['closed']);
    }

    // 신청내역 Figma 카드 3장 (승인 이지원 무료 체험, 대기 김민수 PT 1회권, 반려 박서연 PT 상담). 선릉점 명부 행의 신청은 나오지 않는다
    protected function assertLeeJihoonRequestCards(): void
    {
        $rows = collect($this->actingAs($this->getLeeJihoonUser())->json('get', '/api/pt-bookings', ['per_page' => 50])->assertStatus(200)->json('data'));
        $cardOf = fn (string $status, string $productName) => $rows->where('status', $status)->where('product_name', $productName)->sole();

        $accepted = $cardOf(PtBookingStatus::ACCEPTED, 'PT 무료 체험');
        $this->assertEquals(['이지원', Weekday::getDateInWeek(Weekday::THU, today())->setTime(11, 0)->format('Y-m-d H:i:s')], [$accepted['trainer']['name'], $accepted['scheduled_started_at']]);

        $pending = $cardOf(PtBookingStatus::PENDING, 'PT 1회권');
        $this->assertEquals(['김민수', today()->addDays(2)->setTime(19, 0)->format('Y-m-d H:i:s')], [$pending['trainer']['name'], $pending['scheduled_started_at']]);

        $rejected = $cardOf(PtBookingStatus::REJECTED, 'PT 상담');
        $this->assertEquals(['박서연', Weekday::getMonday(today())->subDays(2)->setTime(10, 0)->format('Y-m-d H:i:s')], [$rejected['trainer']['name'], $rejected['scheduled_started_at']]);

        $this->assertFalse($rows->contains('product_name', '선릉점 PT 10회'));
        $this->assertEquals([Center::query()->where('code', 'KS482')->firstOrFail()->id], $rows->pluck('center_id')->unique()->values()->all());
    }

    // 예약(옵션) 김민수: 무료 체험을 받아(이지원) 트레이너 등록 상품이 비고, 다회권 보유 첫 칸은 "기존 PT 잔여 18회 사용"
    protected function assertLeeJihoonBookingOptions(): void
    {
        $data = $this->actingAs($this->getLeeJihoonUser())->json('get', "/api/trainers/{$this->getKimMinsu()->id}/booking-options")->assertStatus(200)->json('data');

        $this->assertEquals([], $data['trial_products']);
        $this->assertEquals(['1회 PT권', 'PT 15회', 'PT 30회'], collect($data['products'])->pluck('name')->all());
        $this->assertEquals(['여름맞이 특가 PT 30회권', 18], [$data['pt_tickets'][0]['name'], $data['pt_tickets'][0]['remaining_count']]);
    }

    /*
     * PT 예약 신청 목록 김민수: 응답 대기는 오늘 신청한 이지훈 두 건(PT 1회권, 여름맞이 특가 PT 30회권) 다음에 분기 확인용 박지영, 응답 완료는 오늘 반려한 이지훈 한 건.
     * 요청 상세 값 (모레 19:00 - 20:00, PT 1회권 60분, 스트롱핏 강남점, 다이어트, 운동 방법 학습, 요청 사항, 이용중)
     */
    protected function assertKimMinsuBookingRequests(): void
    {
        $pending = collect($this->actingAs($this->getKimMinsu())->json('get', '/api/trainer/pt-bookings', ['is_responded' => 0])->assertStatus(200)->json('data'));

        $this->assertEquals(['이지훈', '이지훈', '박지영'], $pending->pluck('center_user.name')->all());
        $this->assertEquals(['PT 1회권', '여름맞이 특가 PT 30회권'], $pending->take(2)->pluck('product_name')->all());
        $this->assertEquals([today()->toDateString(), today()->toDateString()], $pending->take(2)->map(fn (array $row) => Carbon::parse($row['created_at'])->timezone(config('app.timezone'))->toDateString())->all());

        $first = $pending[0];
        $this->assertEquals(
            [today()->addDays(2)->setTime(19, 0)->format('Y-m-d H:i:s'), today()->addDays(2)->setTime(20, 0)->format('Y-m-d H:i:s'), 60, '스트롱핏 강남점', ['DIET', 'EXERCISE_LEARNING'], '오늘 무릎이 조금 아파요. 하체 강도 조절 부탁드립니다.', 1, UserStatus::ACTIVE],
            [$first['scheduled_started_at'], $first['scheduled_ended_at'], $first['lesson_minutes'], $first['center']['name'], $first['purposes'], $first['description'], $first['round'], $first['center_user']['status']]
        );
        // 다회권 신청 회차: 완료 10회, 오늘 19:00, 사흘 뒤 예정 수업 다음이다
        $this->assertEquals(13, $pending[1]['round']);

        $responded = $this->json('get', '/api/trainer/pt-bookings', ['is_responded' => 1])->assertStatus(200)->json('data');
        $this->assertCount(1, $responded);
        $this->assertEquals(['이지훈', PtBookingStatus::REJECTED, today()->toDateString()], [$responded[0]['center_user']['name'], $responded[0]['status'], Carbon::parse($responded[0]['responded_at'])->toDateString()]);
    }

    // 응답 대기 두 건은 수락되고, 시각이 지난 대기 신청은 수락이 막히고 반려된다 (신청을 바꿔 마지막에 본다)
    protected function assertKimMinsuRespondsToSeededRequests(): void
    {
        $this->actingAs($this->getKimMinsu());
        $pending = $this->json('get', '/api/trainer/pt-bookings', ['is_responded' => 0])->assertStatus(200)->json('data');

        foreach ([$pending[0], $pending[1]] as $row) {
            $this->json('patch', "/api/trainer/pt-bookings/{$row['id']}/accept")->assertStatus(200)->assertJsonPath('data.status', PtBookingStatus::ACCEPTED);
        }

        $past = PtBooking::query()->where('status', PtBookingStatus::PENDING)->where('scheduled_started_at', '<=', now()->format('Y-m-d H:i:s'))->sole();
        $this->json('patch', "/api/trainer/pt-bookings/{$past->id}/accept")->assertStatus(403)->assertJsonPath('message', \App\Models\PtBooking::APPROVAL_DEADLINE_PASSED_MESSAGE);
        $this->json('patch', "/api/trainer/pt-bookings/{$past->id}/reject")->assertStatus(200);
    }
}
