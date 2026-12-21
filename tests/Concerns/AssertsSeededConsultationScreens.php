<?php

namespace Tests\Concerns;

use App\Enums\ConsultationPurpose;
use App\Enums\ConsultationStatus;
use App\Enums\Weekday;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Consultation;
use App\Models\Holiday;
use App\Models\Owner;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;

trait AssertsSeededConsultationScreens
{
    private function getConsultationOwner(): Owner
    {
        return Owner::query()->where('email', 'owner@naver.com')->firstOrFail();
    }

    private function getConsultationCenter(string $name): Center
    {
        return Center::query()->where('name', $name)->firstOrFail();
    }

    private function getConsultationUser(string $name): User
    {
        return User::query()->findOrFail(CenterUser::query()->where('name', $name)->firstOrFail()->user_id);
    }

    protected function assertGangnamConsultationCounts(): void
    {
        $data = $this->actingAs($this->getConsultationOwner())->json('get', '/api/owner/consultations/counts')->assertStatus(200)->json('data');

        $this->assertEquals([
            'total' => 12,
            'statuses' => [ConsultationStatus::PENDING => 2, ConsultationStatus::ACCEPTED => 8, ConsultationStatus::REJECTED => 2],
            'purposes' => [ConsultationPurpose::MEMBERSHIP => 4, ConsultationPurpose::PT => 8],
        ], $data);
    }

    protected function assertConsultationDashboardRows(): void
    {
        $response = $this->actingAs($this->getConsultationOwner())->json('get', '/api/owner/consultations', ['per_page' => 5])->assertStatus(200);
        $rows = collect($response->json('data'));

        $response->assertJsonPath('meta.total', 12);
        $this->assertEquals(
            collect(TestSeeder::CONSULTATION_DASHBOARD_ROWS)->map(fn (array $row) => [$row[0], $row[1], $row[2], $row[3]])->all(),
            $rows->map(fn (array $row) => [$row['center_user']['name'], $row['description'], $row['purpose'], $row['status']])->all()
        );
        $createdAts = $rows->map(fn (array $row) => Carbon::parse($row['created_at'])->timezone(config('app.timezone')));
        $this->assertEquals(
            collect(TestSeeder::getConsultationDashboardCreatedAts())->map(fn (Carbon $createdAt) => $createdAt->format('Y-m-d H:i:s'))->all(),
            $createdAts->map(fn (Carbon $createdAt) => $createdAt->format('Y-m-d H:i:s'))->all()
        );
        $this->assertEquals(today()->subDay()->toDateString(), $createdAts[4]->toDateString());
        $this->assertEquals(
            collect(TestSeeder::CONSULTATION_DASHBOARD_ROWS)->map(fn (array $row) => today()->addDays($row[4])->setTimeFromTimeString($row[5])->format('Y-m-d H:i:s'))->all(),
            $rows->pluck('visited_at')->all()
        );
    }

    protected function assertConsultationCalendarThisWeek(): void
    {
        $monday = Weekday::getMonday(today());
        $rows = collect($this->actingAs($this->getConsultationOwner())->json('get', '/api/owner/consultations/calendar', [
            'started_at' => $monday->toDateString(),
            'ended_at' => $monday->copy()->addDays(6)->toDateString(),
        ])->assertStatus(200)->json('data'));

        $figmaCells = collect(TestSeeder::JUNG_TAEWOO_CALENDAR_VISITS)
            ->map(fn (array $visit) => [Weekday::getDateInWeek($visit[0], today())->setTimeFromTimeString($visit[1])->format('Y-m-d H:i:s'), '정태우', ConsultationPurpose::MEMBERSHIP, ConsultationStatus::ACCEPTED, $visit[2]]);
        $dashboardCells = collect(TestSeeder::CONSULTATION_DASHBOARD_ROWS)
            ->map(fn (array $row) => [today()->addDays($row[4])->setTimeFromTimeString($row[5])->format('Y-m-d H:i:s'), $row[0], $row[2], $row[3], $row[1]])
            ->filter(fn (array $cell) => $cell[0] < $monday->copy()->addWeek()->format('Y-m-d H:i:s'));

        $this->assertEquals(
            $figmaCells->merge($dashboardCells)->sortBy(fn (array $cell) => $cell[0])->values()->all(),
            $rows->map(fn (array $row) => [$row['visited_at'], $row['center_user']['name'], $row['purpose'], $row['status'], $row['description']])->all()
        );
    }

    protected function assertSeededConsultationTimes(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $gangnam = $this->getConsultationCenter('스트롱핏 강남점');
        $consultations = Consultation::query()->with('centerUser')->get();

        $this->assertEquals(12, $consultations->where('center_id', $gangnam->id)->count());
        $this->assertEquals(2, $consultations->where('center_id', $this->getConsultationCenter('스트롱핏 역삼점')->id)->count());

        $invalid = $consultations->reject(function (Consultation $consultation) use ($now) {
            $createdAt = Carbon::parse($consultation->created_at)->format('Y-m-d H:i:s');
            $isAnswered = $consultation->status !== ConsultationStatus::PENDING;
            $isAnsweredInOrder = $isAnswered
                ? $consultation->answered_at !== null && $createdAt <= $consultation->answered_at && $consultation->answered_at <= $now
                : $consultation->answered_at === null;
            $isAcceptedBeforeVisit = $consultation->status !== ConsultationStatus::ACCEPTED || $consultation->answered_at <= $consultation->visited_at;
            $isWithinApplyDays = Carbon::parse($consultation->visited_at)->startOfDay()->lt(Carbon::parse($createdAt)->startOfDay()->addDays(Consultation::APPLY_DAYS));

            return $createdAt <= $now
                && $createdAt <= $consultation->visited_at
                && $consultation->centerUser->linked_at <= $createdAt
                && $isWithinApplyDays
                && $isAnsweredInOrder
                && $isAcceptedBeforeVisit;
        });
        $this->assertCount(0, $invalid, $invalid->toJson(JSON_UNESCAPED_UNICODE));

        $gangnamPendings = $consultations->where('center_id', $gangnam->id)->where('status', ConsultationStatus::PENDING);
        $this->assertCount(2, $gangnamPendings);
        $this->assertTrue($gangnamPendings->every(fn (Consultation $consultation) => $consultation->visited_at > $now));

        $occupiedSlots = $consultations->whereIn('status', Consultation::OCCUPYING_STATUSES)->map(fn (Consultation $consultation) => "{$consultation->center_id} {$consultation->visited_at}");
        $this->assertEquals($occupiedSlots->count(), $occupiedSlots->unique()->count());
    }

    protected function assertLeeJihoonConsultationTimes(): void
    {
        $leeJihoon = $this->getConsultationUser('이지훈');
        $this->assertEquals(0, Consultation::query()->whereHas('centerUser', fn ($query) => $query->where('user_id', $leeJihoon->id))->count());

        $days = collect($this->actingAs($leeJihoon)->json('get', '/api/consultations/available-times')->assertStatus(200)->json('data'));
        $this->assertEquals(collect(range(0, Consultation::APPLY_DAYS - 1))->map(fn (int $offset) => today()->addDays($offset)->toDateString())->all(), $days->pluck('date')->all());

        $tomorrowHours = $days[1]['hours'];
        $pendingTimes = collect(TestSeeder::CONSULTATION_DASHBOARD_ROWS)->where(3, ConsultationStatus::PENDING)->where(4, 1)->pluck(5)->all();
        $this->assertEquals(['11:00', '14:00'], $pendingTimes);

        if (Holiday::getWeekdayOf(today()->addDay()) === Weekday::HOLIDAY) {
            $this->assertEquals([], $tomorrowHours);
        } else {
            $this->assertEquals([], array_values(array_intersect($pendingTimes, $tomorrowHours)));
            $this->assertContains(TestSeeder::REJECTED_CONSULTATION_TIME, $tomorrowHours);
        }

        $firstOpenDay = $days->first(fn (array $day) => $day['hours'] !== []);
        $this->json('post', '/api/consultations', [
            'purpose' => ConsultationPurpose::MEMBERSHIP,
            'visit_date' => $firstOpenDay['date'],
            'visit_time' => $firstOpenDay['hours'][0],
        ])->assertStatus(200)->assertJsonPath('data.status', ConsultationStatus::PENDING);
    }

    protected function assertOwnerRespondsToSeededConsultations(): void
    {
        $this->actingAs($this->getConsultationOwner());
        $pendingOf = fn (string $userName) => Consultation::query()
            ->where('center_user_id', CenterUser::query()->where('name', $userName)->firstOrFail()->id)
            ->where('status', ConsultationStatus::PENDING)
            ->sole();

        $kimMinjiPending = $pendingOf('김민지');
        $leeDoyoonPending = $pendingOf('이도윤');

        $this->json('patch', "/api/owner/consultations/{$kimMinjiPending->id}/accept")->assertStatus(200)->assertJsonPath('data.status', ConsultationStatus::ACCEPTED);
        $this->json('patch', "/api/owner/consultations/{$leeDoyoonPending->id}/reject", ['reject_reason' => '다른 시간으로 다시 신청해 주세요.'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', ConsultationStatus::REJECTED);

        $yeoksam = $this->getConsultationCenter('스트롱핏 역삼점');
        $this->json('patch', "/api/owner/centers/{$yeoksam->id}/select")->assertStatus(200);
        $rows = collect($this->json('get', '/api/owner/consultations')->assertStatus(200)->json('data'));

        $this->assertEquals([ConsultationStatus::PENDING, ConsultationStatus::PENDING], $rows->pluck('status')->all());
        $this->assertTrue($rows->every(fn (array $row) => $row['visited_at'] < now()->format('Y-m-d H:i:s')));

        $withdrawnUser = User::onlyTrashed()->where('contact', '01000000010')->firstOrFail();
        $withdrawnRow = $rows->firstWhere('center_user.user_id', $withdrawnUser->id);
        $this->assertEquals($withdrawnUser->name, $withdrawnRow['center_user']['name']);
        $this->assertNotNull($withdrawnRow['center_user']['user']['deleted_at']);
        $this->assertEquals('서지안', $rows->firstWhere('center_user.user_id', '!=', $withdrawnUser->id)['center_user']['name']);

        foreach ($rows as $row) {
            $this->json('patch', "/api/owner/consultations/{$row['id']}/accept")
                ->assertStatus(403)
                ->assertJsonPath('message', '방문 시간이 지난 상담 신청은 수락할 수 없습니다.');
        }

        $this->json('patch', "/api/owner/consultations/{$withdrawnRow['id']}/reject", ['reject_reason' => '탈퇴한 회원의 신청입니다.'])->assertStatus(200);
    }
}
