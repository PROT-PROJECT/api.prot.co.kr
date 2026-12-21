<?php

namespace Tests\Concerns;

use App\Enums\InquiryStatus;
use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Inquiry;
use App\Models\Owner;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;

trait AssertsSeededInquiryScreens
{
    private function getInquiryOwner(): Owner
    {
        return Owner::query()->where('email', 'owner@naver.com')->firstOrFail();
    }

    private static function getSeededGangnamInquiryCount(): int
    {
        return count(TestSeeder::LEE_JIHOON_INQUIRIES) + count(TestSeeder::INQUIRY_PANEL_ROWS) + count(TestSeeder::DASHBOARD_ANSWERED_INQUIRIES);
    }

    private function getInquiryUser(string $name): User
    {
        $gangnam = Center::query()->where('code', 'KS482')->firstOrFail();

        return User::query()->findOrFail(CenterUser::query()->where('center_id', $gangnam->id)->where('name', $name)->sole()->user_id);
    }

    private static function toLocalTime(string $createdAt): string
    {
        return Carbon::parse($createdAt)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    protected function assertLeeJihoonInquiryHistory(): void
    {
        $this->actingAs($this->getInquiryUser('이지훈'));

        $this->json('get', '/api/inquiries/summary')->assertStatus(200)->assertJsonPath('data', ['total_count' => 3, 'answered_count' => 2, 'pending_count' => 1]);

        $rows = collect($this->json('get', '/api/inquiries')->assertStatus(200)->json('data'));
        $this->assertEquals(
            collect(TestSeeder::LEE_JIHOON_INQUIRIES)->map(fn (array $inquiry) => [
                $inquiry[0],
                $inquiry[1],
                $inquiry[2],
                $inquiry[5],
                $inquiry[6],
                $inquiry[6] === null ? InquiryStatus::PENDING : InquiryStatus::ANSWERED,
                today()->subDays($inquiry[3])->setTimeFromTimeString($inquiry[4])->format('Y-m-d H:i:s'),
                $inquiry[6] === null ? null : today()->subDays($inquiry[7])->setTimeFromTimeString($inquiry[8])->format('Y-m-d H:i:s'),
            ])->all(),
            $rows->map(fn (array $row) => [
                $row['type'],
                $row['title'],
                $row['description'],
                $row['is_anonymous'],
                $row['answer'],
                $row['status'],
                self::toLocalTime($row['created_at']),
                $row['answered_at'],
            ])->all()
        );
    }

    protected function assertLeeJihoonInquiryCenters(): void
    {
        $rows = collect($this->actingAs($this->getInquiryUser('이지훈'))->json('get', '/api/inquiries/centers', [
            'latitude' => TestSeeder::GANGNAM_STATION_LATITUDE,
            'longitude' => TestSeeder::GANGNAM_STATION_LONGITUDE,
        ])->assertStatus(200)->json('data'));

        $this->assertEquals(['스트롱핏 강남점', '짐무드 선릉점', '바디핏 역삼', '코어짐 선릉', 'PT스튜디오 25'], $rows->pluck('name')->all());
        $this->assertEquals([0.4, null, 1.1, 1.8, 2.3], $rows->pluck('distance')->all());
        $this->assertCount(8, $rows[0]['hours']);
        $this->assertFalse($rows->contains(fn (array $row) => array_key_exists('code', $row)));
    }

    protected function assertGangnamInquiryPanel(): void
    {
        $this->actingAs($this->getInquiryOwner());
        $totalCount = self::getSeededGangnamInquiryCount();

        $this->json('get', '/api/owner/inquiries/summary')->assertStatus(200)->assertJsonPath('data', ['total_count' => $totalCount, 'pending_count' => 6]);

        $rows = collect($this->json('get', '/api/owner/inquiries', ['per_page' => 5])->assertStatus(200)->assertJsonPath('meta.total', $totalCount)->json('data'));
        $this->assertEquals(
            collect(TestSeeder::INQUIRY_PANEL_ROWS)->map(fn (array $row) => [...$row, InquiryStatus::PENDING, $row[0] === TestSeeder::INQUIRY_PHOTO_USER ? 1 : 0])->all(),
            $rows->map(fn (array $row) => [$row['center_user']['name'], $row['type'], $row['title'], $row['description'], $row['status'], count($row['photo_imgs'])])->all()
        );
        $this->assertEquals(
            collect(TestSeeder::getInquiryPanelCreatedAts())->map(fn (Carbon $createdAt) => $createdAt->format('Y-m-d H:i:s'))->all(),
            $rows->map(fn (array $row) => self::toLocalTime($row['created_at']))->all()
        );

        $detail = $this->json('get', '/api/owner/inquiries/' . $rows->firstWhere('center_user.name', TestSeeder::INQUIRY_PHOTO_USER)['id'])->assertStatus(200)->json('data');
        $this->assertEquals(today()->subDay()->setTime(20, 41)->format('Y-m-d H:i:s'), self::toLocalTime($detail['created_at']));
        $this->assertCount(1, $detail['photo_imgs']);

        $pendingRows = collect($this->json('get', '/api/owner/inquiries', ['status' => InquiryStatus::PENDING])->assertStatus(200)->json('data'));
        $anonymousRow = $pendingRows->last();
        $this->assertCount(6, $pendingRows);
        $this->assertEquals(['아침 GX 시간대 추가 건의', 1, null, null], [$anonymousRow['title'], $anonymousRow['is_anonymous'], $anonymousRow['center_user_id'], $anonymousRow['center_user']]);
    }

    protected function assertSeededInquiryTimes(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        $inquiries = Inquiry::query()->with('centerUser')->get();
        $this->assertCount(self::getSeededGangnamInquiryCount(), $inquiries);

        $invalid = $inquiries->reject(function (Inquiry $inquiry) use ($now) {
            $createdAt = Carbon::parse($inquiry->created_at)->format('Y-m-d H:i:s');
            $centerUser = $inquiry->centerUser;
            $isAnsweredInOrder = $inquiry->answered_at === null || ($createdAt <= $inquiry->answered_at && $inquiry->answered_at <= $now);

            return $createdAt <= $now
                && substr($createdAt, 0, 10) >= $centerUser->joined_on
                && $centerUser->linked_at !== null
                && Carbon::parse($centerUser->linked_at)->format('Y-m-d H:i:s') <= $createdAt
                && $inquiry->center_id === $centerUser->center_id
                && ($inquiry->answer === null) === ($inquiry->answered_at === null)
                && $isAnsweredInOrder;
        });
        $this->assertCount(0, $invalid, $invalid->toJson(JSON_UNESCAPED_UNICODE));
    }

    protected function assertOwnerAnswersSeededInquiry(): void
    {
        $kimMinji = $this->getInquiryUser('김민지');
        $inquiry = Inquiry::query()->whereWrittenBy($kimMinji)->sole();
        $this->actingAs($this->getInquiryOwner());

        $this->json('patch', "/api/owner/inquiries/{$inquiry->id}/answer", ['answer' => '확인 후 안내드릴게요'])->assertStatus(200)->assertJsonPath('data.status', InquiryStatus::ANSWERED);
        $this->json('patch', "/api/owner/inquiries/{$inquiry->id}/answer", ['answer' => '확인 후 안내드릴게요'])->assertStatus(403)->assertJsonPath('message', '이미 답변한 문의입니다.');
        $this->json('get', '/api/owner/inquiries/summary')->assertStatus(200)->assertJsonPath('data', ['total_count' => self::getSeededGangnamInquiryCount(), 'pending_count' => 5]);

        $notification = $kimMinji->notifications()->where('type', NotificationType::INQUIRY_ANSWERED)->sole();
        $this->assertEquals(['스트롱핏 강남점', $inquiry->getMorphClass(), $inquiry->id], [$notification->title, $notification->notifiable_type, $notification->notifiable_id]);
    }
}
