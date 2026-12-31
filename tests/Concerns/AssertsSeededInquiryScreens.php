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

/*
 * TestSeeder 가 만든 14 문의 화면 값. SeedersTest(시더를 돌리는 날)와 TestSeederDatesTest(달의 처음과 끝, 새벽, 자정 직후, 밤)가 같이 쓴다.
 * 문의 시각은 시더를 돌린 시각 기준이라 자정 직후에는 대표 패널의 "30분 전" 문의도 어제가 된다. 그래도 패널 순서와 회원 문의내역 값이 같은지 본다
 */
trait AssertsSeededInquiryScreens
{
    private function getInquiryOwner(): Owner
    {
        return Owner::query()->where('email', 'owner@naver.com')->firstOrFail();
    }

    // 시더의 문의는 모두 강남점이다: 이지훈 문의내역 3건, 대표 문의 패널 5건 (14), 대시보드 응답 대기 지난달 대비를 맞추는 답변한 문의 (03)
    private static function getSeededGangnamInquiryCount(): int
    {
        return count(TestSeeder::LEE_JIHOON_INQUIRIES) + count(TestSeeder::INQUIRY_PANEL_ROWS) + count(TestSeeder::DASHBOARD_ANSWERED_INQUIRIES);
    }

    // 강남점 명부 행과 이어진 회원 계정
    private function getInquiryUser(string $name): User
    {
        $gangnam = Center::query()->where('code', 'KS482')->firstOrFail();

        return User::query()->findOrFail(CenterUser::query()->where('center_id', $gangnam->id)->where('name', $name)->sole()->user_id);
    }

    // created_at 은 UTC ISO 글자로 내려가서 앱 시간대 글자로 바꿔 견준다
    private static function toLocalTime(string $createdAt): string
    {
        return Carbon::parse($createdAt)->timezone(config('app.timezone'))->format('Y-m-d H:i:s');
    }

    // 회원 이지훈 문의내역: 숫자 칸 전체 3, 답변완료 2, 확인중 1 과 카드 3장 (최신순, 화면 문구 그대로)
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

    /*
     * 헬스장변경 시트 최근 이용 헬스장: 지금 센터 강남점이 먼저이고 나머지는 가입이 최근인 센터부터다.
     * 07 시더의 짐무드 선릉점(30일 전 가입) 다음에 14 시더의 바디핏 역삼, 코어짐 선릉, PT스튜디오 25 가 Figma 순서로 온다.
     * 강남역 위치로 부르면 거리는 0.4km, 1.1km, 1.8km, 2.3km 이고 좌표가 없는 짐무드 선릉점은 거리가 없다
     */
    protected function assertLeeJihoonInquiryCenters(): void
    {
        // 화면은 위치서비스에 동의한 회원만 위치를 보낸다. 동의하지 않은 계정이 보낸 위치는 서버가 쓰지 않는다
        $user = $this->getInquiryUser('이지훈');
        $user->update(['location_agreed_at' => now()]);

        $rows = collect($this->actingAs($user)->json('get', '/api/inquiries/centers', [
            'latitude' => TestSeeder::GANGNAM_STATION_LATITUDE,
            'longitude' => TestSeeder::GANGNAM_STATION_LONGITUDE,
        ])->assertStatus(200)->json('data'));

        $this->assertEquals(['스트롱핏 강남점', '짐무드 선릉점', '바디핏 역삼', '코어짐 선릉', 'PT스튜디오 25'], $rows->pluck('name')->all());
        $this->assertEquals([0.4, null, 1.1, 1.8, 2.3], $rows->pluck('distance')->all());
        // 펼친 카드의 영업시간. 회원 API 라 가입 코드(PT스튜디오 25 카드의 D5520)는 내려가지 않는다 (정해야할것 00-4)
        $this->assertCount(8, $rows[0]['hours']);
        $this->assertFalse($rows->contains(fn (array $row) => array_key_exists('code', $row)));
    }

    /*
     * 강남점 대표 문의 패널과 대시보드 문의 카드: 칩 숫자 전체 17, 미응답 6. 최신순 첫 5행은 Figma 패널 행 그대로이고 모두 미응답이며 정태우 문의에 사진 1장이 있다.
     * 미응답 칩의 여섯째 행은 이지훈의 익명 문의라 문의한 회원이 내려가지 않는다. 전체에는 03 대시보드 응답 대기 지난달 대비를 맞추는 답변한 문의 9건이 든다
     */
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

        // 정태우 문의 상세 "5월 19일 20:41 접수" 는 어제 20:41 이고 첨부 사진이 1장이다
        $detail = $this->json('get', '/api/owner/inquiries/' . $rows->firstWhere('center_user.name', TestSeeder::INQUIRY_PHOTO_USER)['id'])->assertStatus(200)->json('data');
        $this->assertEquals(today()->subDay()->setTime(20, 41)->format('Y-m-d H:i:s'), self::toLocalTime($detail['created_at']));
        $this->assertCount(1, $detail['photo_imgs']);

        $pendingRows = collect($this->json('get', '/api/owner/inquiries', ['status' => InquiryStatus::PENDING])->assertStatus(200)->json('data'));
        $anonymousRow = $pendingRows->last();
        $this->assertCount(6, $pendingRows);
        $this->assertEquals(['아침 GX 시간대 추가 건의', 1, null, null], [$anonymousRow['title'], $anonymousRow['is_anonymous'], $anonymousRow['center_user_id'], $anonymousRow['center_user']]);
    }

    /*
     * 문의 시각: 접수는 시더를 돌린 시각보다 앞이고 문의한 명부 행의 가입일(joined_on) 이후, 앱과 이어진(linked_at) 뒤다.
     * 답변은 접수 뒤이고 시더를 돌린 시각보다 앞이다. 문의의 센터는 문의한 명부 행의 센터다
     */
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

    // 대표 박지훈이 김민지 문의에 답변하면 미응답이 5건이 되고 김민지에게 문의 답변 알림이 간다. 다시 보내면 막힌다 (데이터를 바꿔 마지막에 본다)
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
