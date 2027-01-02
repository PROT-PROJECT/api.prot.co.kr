<?php

namespace Tests\Feature;

use App\Enums\InquiryStatus;
use App\Enums\InquiryType;
use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Inquiry;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\PushToken;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Database\Seeders\TestSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use App\Models\Admin;
use Tests\BaseTestCase;

/*
 * 14 문의: 회원 문의/건의(문의할 헬스장 목록, 접수하기)와 문의내역(건수, 목록), 대표 헬스장 문의 내역 패널(건수, 목록, 상세, 답변 전송), 관리자 문의 API.
 * 2026년 5월 20일(수) 10시를 지금으로 둔다 (대표 웹 대시보드 05.20)
 */
class InquiriesTest extends BaseTestCase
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

        $this->travelTo(Carbon::parse('2026-05-20 10:00:00'));

        // 대표 박지훈의 강남점(지금 센터)과 역삼점, 다른 대표의 짐무드 선릉점
        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점', 'address' => '서울 강남구 테헤란로 123, 5층']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $otherOwner = Owner::factory()->create();
        $this->seolleung = Center::factory()->create(['owner_id' => $otherOwner->id, 'name' => '짐무드 선릉점']);
        $otherOwner->update(['center_id' => $this->seolleung->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'joined_on' => '2025-09-01']);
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

    // 로그인한 회원 이지훈과 이어진 다른 센터 명부 행 (그 센터를 다닌 적이 있다)
    private function linkLeeJihoonTo(Center $center, string $joinedOn): CenterUser
    {
        return CenterUser::factory()->create(['center_id' => $center->id, 'user_id' => $this->user->id, 'joined_on' => $joinedOn]);
    }

    // 그 명부 행의 문의. 기본은 미응답이다
    private function createInquiry(CenterUser $centerUser, array $attributes = []): Inquiry
    {
        return Inquiry::factory()->create(['center_user_id' => $centerUser->id, ...$attributes]);
    }

    // 그 명부 행의 답변한 문의
    private function createAnsweredInquiry(CenterUser $centerUser, string $answeredAt, array $attributes = []): Inquiry
    {
        return Inquiry::factory()->answered(Carbon::parse($answeredAt))->create(['center_user_id' => $centerUser->id, ...$attributes]);
    }

    private function getCenters(array $location = [])
    {
        return $this->actingAs($this->user)->json('get', '/api/inquiries/centers', $location);
    }

    // 이지훈의 문의 접수. 기본은 강남점 FACILITY 문의다
    private function storeInquiry(array $data = [])
    {
        return $this->actingAs($this->user)->json('post', '/api/inquiries', [
            'center_id' => $this->gangnam->id,
            'type' => InquiryType::FACILITY,
            'title' => '3층 러닝머신 5번 소음이 심해요',
            'description' => '벨트 쪽에서 큰 소음이 나요. 점검 부탁드립니다.',
            ...$data,
        ]);
    }

    // 회원 문의내역의 문의 id 순서 ($user 의 문의내역, 기본 이지훈)
    private function getUserIds(?User $user = null): array
    {
        return collect($this->actingAs($user ?? $this->user)->json('get', '/api/inquiries')->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // 회원 문의내역의 그 문의 행
    private function getUserRow(Inquiry $inquiry): array
    {
        return collect($this->actingAs($this->user)->json('get', '/api/inquiries')->assertStatus(200)->json('data'))->firstWhere('id', $inquiry->id);
    }

    private function ownerJson(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->owner)->json($method, $uri, $data);
    }

    // 대표 목록의 문의 id 순서
    private function getOwnerIds(array $filters = []): array
    {
        return collect($this->ownerJson('get', '/api/owner/inquiries', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // 대표 목록의 그 문의 행
    private function getOwnerRow(Inquiry $inquiry): array
    {
        return collect($this->ownerJson('get', '/api/owner/inquiries')->assertStatus(200)->json('data'))->firstWhere('id', $inquiry->id);
    }

    private function answer(Inquiry $inquiry, ?string $answer = '확인 후 바로 점검했습니다. 불편 드려 죄송합니다.')
    {
        return $this->ownerJson('patch', "/api/owner/inquiries/{$inquiry->id}/answer", ['answer' => $answer]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_문의할_헬스장_목록을_조회할_수_있다()
    {
        // 지금 센터 강남점(2025-09-01 가입)이 가장 최근에 가입한 센터가 아니어도 첫 행이고, 나머지는 가입이 최근인 센터부터다
        $bodyfit = Center::factory()->create(['name' => '바디핏 역삼']);
        $this->linkLeeJihoonTo($this->seolleung, '2025-12-01');
        $this->linkLeeJihoonTo($bodyfit, '2025-06-01');
        $this->linkLeeJihoonTo($this->yeoksam, '2025-03-01');
        // 관리자가 지운 센터는 빠진다
        $deletedCenter = Center::factory()->create();
        $this->linkLeeJihoonTo($deletedCenter, '2025-10-01');
        $deletedCenter->delete();

        $response = $this->getCenters()->assertStatus(200);
        $rows = collect($response->json('data'));

        $this->assertEquals([$this->gangnam->id, $this->seolleung->id, $bodyfit->id, $this->yeoksam->id], $rows->pluck('id')->all());
        // 회원이 다닌 센터 수만큼이라 페이지 없이 전부 내려준다
        $this->assertArrayNotHasKey('meta', $response->json());
        // 펼친 카드의 주소, 영업시간(요일 7줄과 공휴일 1줄), 지도 좌표
        $this->assertEquals(['서울 강남구 테헤란로 123, 5층', 8], [$rows[0]['address'], count($rows[0]['hours'])]);
        $this->assertArrayHasKey('latitude', $rows[0]);
        $this->assertArrayHasKey('longitude', $rows[0]);

        // 지금 센터가 없으면 가입이 최근인 센터부터다
        $this->user->update(['center_id' => null]);
        $this->assertEquals(
            [$this->seolleung->id, $this->gangnam->id, $bodyfit->id, $this->yeoksam->id],
            collect($this->getCenters()->assertStatus(200)->json('data'))->pluck('id')->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_이어지지_않은_명부_행의_센터를_목록에서_보지_않는다()
    {
        // 같은 휴대폰 번호지만 앱과 이어지지 않은 행(대표가 추가한 회원), 다른 회원의 행, 대표가 명부에서 지운 행의 센터
        CenterUser::factory()->unlinked()->create(['center_id' => $this->seolleung->id, 'name' => '이지훈', 'contact' => $this->user->contact]);
        $this->createCenterUser('김민지', $this->yeoksam);
        $deletedRowCenter = Center::factory()->create();
        $this->linkLeeJihoonTo($deletedRowCenter, '2025-12-01')->delete();

        $this->assertEquals([$this->gangnam->id], collect($this->getCenters()->assertStatus(200)->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_위치를_보내면_헬스장까지의_거리를_조회할_수_있다()
    {
        $this->user->update(['location_agreed_at' => '2026-05-01 10:00:00']);
        $this->gangnam->update(['latitude' => TestSeeder::GANGNAM_STATION_LATITUDE, 'longitude' => TestSeeder::NEARBY_CENTER_LONGITUDES['스트롱핏 강남점']]);
        $bodyfit = Center::factory()->create([
            'name' => '바디핏 역삼',
            'latitude' => TestSeeder::GANGNAM_STATION_LATITUDE,
            'longitude' => TestSeeder::NEARBY_CENTER_LONGITUDES['바디핏 역삼'],
        ]);
        $this->linkLeeJihoonTo($bodyfit, '2025-06-01');
        $this->linkLeeJihoonTo($this->seolleung, '2025-03-01');
        $location = ['latitude' => TestSeeder::GANGNAM_STATION_LATITUDE, 'longitude' => TestSeeder::GANGNAM_STATION_LONGITUDE];

        $rows = collect($this->getCenters($location)->assertStatus(200)->json('data'));

        // 거리순으로 다시 늘어놓지 않고 지금 센터, 가입 순서 그대로다
        $this->assertEquals([$this->gangnam->id, $bodyfit->id, $this->seolleung->id], $rows->pluck('id')->all());
        $this->assertEquals([0.4, 1.1, null], $rows->pluck('distance')->all());

        // 02 센터 목록과 같은 값이다
        $centerList = collect($this->forgetLogin()->json('get', '/api/centers', $location)->assertStatus(200)->json('data'))->pluck('distance', 'id');
        $this->assertEquals([$centerList[$this->gangnam->id], $centerList[$bodyfit->id]], [$rows[0]['distance'], $rows[1]['distance']]);

        // 위치를 보내지 않으면 거리가 없다. 위도, 경도는 같이 보낸다
        $this->assertEquals([null, null, null], collect($this->getCenters()->assertStatus(200)->json('data'))->pluck('distance')->all());
        $this->getCenters(['latitude' => TestSeeder::GANGNAM_STATION_LATITUDE])->assertStatus(422)->assertJsonValidationErrors('longitude');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_문의를_접수할_수_있다()
    {
        $response = $this->storeInquiry([
            'type' => InquiryType::HYGIENE,
            'title' => '샤워실 수압 문의',
            'description' => '남자 샤워실 끝자리 수압이 약해요.',
            'is_anonymous' => 1,
        ])->assertStatus(200);

        $response->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.center_user_id', $this->leeJihoon->id)
            ->assertJsonPath('data.type', InquiryType::HYGIENE)
            ->assertJsonPath('data.title', '샤워실 수압 문의')
            ->assertJsonPath('data.description', '남자 샤워실 끝자리 수압이 약해요.')
            ->assertJsonPath('data.is_anonymous', 1)
            ->assertJsonPath('data.status', InquiryStatus::PENDING)
            ->assertJsonPath('data.answer', null)
            ->assertJsonPath('data.answered_at', null)
            ->assertJsonPath('data.photo_imgs', [])
            // 문의 완료 모달의 센터 이름, 주소
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.center.address', '서울 강남구 테헤란로 123, 5층');
        $this->assertDatabaseHas('inquiries', [
            'id' => $response->json('data.id'),
            'center_id' => $this->gangnam->id,
            'center_user_id' => $this->leeJihoon->id,
            'is_anonymous' => 1,
            'answer' => null,
            'answered_at' => null,
        ]);
        // BaseFormRequest 가 넣는 user_id 는 컬럼이 없어 저장되지 않는다
        $this->assertFalse(Schema::hasColumn('inquiries', 'user_id'));
        // 접수하면 대표 웹 알림만 생긴다. 익명 문의는 이름을 싣지 않는다
        $this->assertSame([['owner', 'OWNER_INQUIRY_RECEIVED', '샤워실 수압 문의 문의가 도착했습니다.', '익명']], Notification::query()->get()->map(fn (Notification $notification) => [$notification->account_type, $notification->type, $notification->title, $notification->message])->all());

        // 익명 여부를 보내지 않으면 이름을 밝힌 문의다
        $this->storeInquiry()->assertStatus(200)->assertJsonPath('data.is_anonymous', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_요청에_보낸_명부_행과_답변과_상관없이_접수된다()
    {
        // 명부 행은 로그인한 회원과 고른 센터로 서버가 찾고, 답변과 답변 시각은 받지 않는다
        $kimMinji = $this->createCenterUser('김민지');

        $response = $this->storeInquiry([
            'center_user_id' => $kimMinji->id,
            'answer' => '이미 확인했어요',
            'answered_at' => '2026-05-19 10:00:00',
        ])->assertStatus(200);

        $this->assertDatabaseHas('inquiries', [
            'id' => $response->json('data.id'),
            'center_user_id' => $this->leeJihoon->id,
            'answer' => null,
            'answered_at' => null,
        ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지금_센터가_아닌_다닌_센터로도_문의할_수_있다()
    {
        $seolleungRow = $this->linkLeeJihoonTo($this->seolleung, '2025-03-01');

        $this->storeInquiry(['center_id' => $this->seolleung->id])
            ->assertStatus(200)
            ->assertJsonPath('data.center_id', $this->seolleung->id)
            ->assertJsonPath('data.center_user_id', $seolleungRow->id)
            ->assertJsonPath('data.center.name', '짐무드 선릉점');

        // 헬스장변경 시트는 문의 받을 센터만 고른다. 지금 센터는 그대로다 (정해야할것 14-A)
        $this->assertEquals($this->gangnam->id, $this->user->fresh()->center_id);

        // 지금 센터가 비어 있어도 이어진 명부 행이 있는 센터로 접수한다
        $this->user->update(['center_id' => null]);
        $this->storeInquiry()->assertStatus(200)->assertJsonPath('data.center_user_id', $this->leeJihoon->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_명부_행이_없는_센터로_문의할_수_없다()
    {
        // 명부 행이 없는 센터(역삼점), 같은 휴대폰 번호의 이어지지 않은 행만 있는 센터(선릉점), 다른 회원의 행만 있는 센터, 없는 센터
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->seolleung->id, 'name' => '이지훈', 'contact' => $this->user->contact]);
        $otherUserCenter = Center::factory()->create();
        $this->createCenterUser('김민지', $otherUserCenter);
        $centerUserCount = CenterUser::withTrashed()->count();

        foreach ([$this->yeoksam->id, $this->seolleung->id, $otherUserCenter->id, 999999] as $centerId) {
            $this->storeInquiry(['center_id' => $centerId])->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }

        $this->assertEquals(0, Inquiry::query()->count());
        // 명부 행을 새로 만들거나 이어지지 않은 행에 잇지 않는다
        $this->assertEquals($centerUserCount, CenterUser::withTrashed()->count());
        $this->assertNull($unlinked->fresh()->user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지워진_명부_행의_센터로_문의할_수_없다()
    {
        $this->leeJihoon->delete();

        $this->storeInquiry()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->assertEquals(0, Inquiry::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_지워진_센터로_문의할_수_없다()
    {
        // 지운 센터는 문의할 헬스장 목록에서도 빠진다
        $this->gangnam->delete();

        $this->storeInquiry()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->assertEquals(0, Inquiry::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_명부_행을_읽은_뒤_잠그기_전에_명부에서_지워지면_접수되지_않는다()
    {
        // 접수가 명부 행을 읽은 뒤 잠그기 전에 대표가 명부에서 지운 경우. 잠근 행을 다시 읽어 지운 것을 본다
        $this->changeAfterRead($this->leeJihoon, fn () => $this->leeJihoon->delete());

        $this->storeInquiry()->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        $this->assertEquals(0, Inquiry::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_문의를_접수할_때_명부_행을_잡고_문의를_넣는다()
    {
        // 잠그는 순서는 명부 행 다음 문의다. 문의를 넣을 때 외래 키 검사가 센터 행에 거는 공유 잠금도 명부 행 뒤라 체크인, 상담 신청(명부 행, 센터)과 같은 순서다.
        // 반대면 같은 회원의 동시 요청이 MySQL 에서 교착하는데 SQLite 테스트 DB 로는 재현되지 않아 잡는 순서만 본다
        $lockOrder = $this->recordLockOrder([$this->leeJihoon, $this->gangnam], [Inquiry::class]);

        $this->storeInquiry()->assertStatus(200);

        $this->assertEquals(['CenterUser', 'new Inquiry'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_사진을_3장까지만_첨부할_수_있다()
    {
        $photos = collect(range(1, 3))->map(fn (int $number) => UploadedFile::fake()->image("inquiry{$number}.jpg"))->all();

        $data = $this->storeInquiry(['photo_imgs' => $photos])->assertStatus(200)->json('data');

        $this->assertEquals(['inquiry1.jpg', 'inquiry2.jpg', 'inquiry3.jpg'], collect($data['photo_imgs'])->pluck('name')->all());
        $this->assertCount(3, Inquiry::query()->findOrFail($data['id'])->getMedia('photo_imgs'));

        $fourPhotos = collect(range(1, 4))->map(fn (int $number) => UploadedFile::fake()->image("inquiry{$number}.jpg"))->all();
        $this->storeInquiry(['photo_imgs' => $fourPhotos])->assertStatus(422)->assertJsonValidationErrors('photo_imgs');

        $this->assertEquals(1, Inquiry::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_유형_제목_내용_없이_접수할_수_없다()
    {
        // 공백만 쓴 글은 TrimStrings 미들웨어가 비운다
        foreach (['type', 'title', 'description'] as $field) {
            foreach ([null, '   '] as $value) {
                $this->storeInquiry([$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, Inquiry::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_형식이_틀린_값으로_문의를_접수할_수_없다()
    {
        $invalidValues = [
            'center_id' => [null, 'abc'],
            'type' => ['COMPLAINT'],
            'title' => [str_repeat('가', 51)],
            'description' => [str_repeat('가', 1001)],
            // FormData 의 true, false 글자는 받지 않는다 (1, 0 으로 보낸다)
            'is_anonymous' => ['true', 'yes'],
            // 사진은 새로 올리는 이미지 파일만 받는다
            'photo_imgs.0' => [
                UploadedFile::fake()->create('inquiry.pdf', 10, 'application/pdf'),
                UploadedFile::fake()->create('inquiry.php', 10, 'application/x-php'),
                ['id' => 1, 'name' => 'inquiry.jpg', 'url' => 'https://example.com/inquiry.jpg'],
            ],
        ];

        foreach ($invalidValues as $field => $values) {
            foreach ($values as $value) {
                $data = $field === 'photo_imgs.0' ? ['photo_imgs' => [$value]] : [$field => $value];

                $this->storeInquiry($data)->assertStatus(422)->assertJsonValidationErrors($field);
            }
        }

        $this->assertEquals(0, Inquiry::query()->count());

        // 제목은 50자, 내용은 1000자까지 받는다
        $this->storeInquiry(['title' => str_repeat('가', 50), 'description' => str_repeat('가', 1000)])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원_문의_API를_쓸_수_없다()
    {
        // 대표 토큰은 회원 경로의 api 가드에서 통하지 않아 401 이다 (UserMiddleware)
        $this->actingAs($this->owner)->json('get', '/api/inquiries')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($this->owner)->json('post', '/api/inquiries', [
            'center_id' => $this->gangnam->id,
            'type' => InquiryType::FACILITY,
            'title' => '러닝머신 7번이 매번 멈춰요',
            'description' => '점검 부탁드립니다.',
        ])->assertStatus(401);

        $this->assertEquals(0, Inquiry::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_문의_내역을_최신순으로_조회할_수_있다()
    {
        $seolleungRow = $this->linkLeeJihoonTo($this->seolleung, '2025-03-01');
        $oldest = $this->createInquiry($this->leeJihoon, ['created_at' => '2026-04-30 22:15:00']);
        $seolleungInquiry = $this->createInquiry($seolleungRow, ['created_at' => '2026-05-08 07:40:00']);
        $newest = $this->createInquiry($this->leeJihoon, ['created_at' => '2026-05-12 21:10:00']);

        $response = $this->actingAs($this->user)->json('get', '/api/inquiries')->assertStatus(200);

        // 지금 센터만이 아니라 이어진 모든 센터의 문의가 접수 시각 역순으로 온다
        $this->assertEquals([$newest->id, $seolleungInquiry->id, $oldest->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 10);
        $this->json('get', '/api/inquiries', ['per_page' => 1])->assertStatus(200)->assertJsonPath('meta.last_page', 3);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_회원의_문의를_내역에서_보지_않는다()
    {
        $mine = $this->createInquiry($this->leeJihoon);
        // 같은 센터 다른 회원의 문의, 같은 휴대폰 번호의 이어지지 않은 명부 행(대표가 다른 센터에 추가한 행)에 달린 문의
        $this->createInquiry($this->createCenterUser('김민지'));
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->seolleung->id, 'name' => '이지훈', 'contact' => $this->user->contact]);
        $this->createInquiry($unlinked);

        $this->assertEquals([$mine->id], $this->getUserIds());
        $this->json('get', '/api/inquiries/summary')->assertStatus(200)->assertJsonPath('data.total_count', 1);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_명부에서_지워진_센터의_문의도_내역에서_볼_수_있다()
    {
        $seolleungRow = $this->linkLeeJihoonTo($this->seolleung, '2025-03-01');
        $inquiry = $this->createInquiry($seolleungRow);
        $seolleungRow->delete();

        // centerUser 관계가 withTrashed 라 대표가 명부 행을 지워도 그 행에 달린 내 문의가 나오고 건수에도 든다
        $this->assertEquals([$inquiry->id], $this->getUserIds());
        $this->json('get', '/api/inquiries/summary')->assertStatus(200)->assertJsonPath('data.total_count', 1);

        // 그 센터로는 더 문의할 수 없어 문의할 헬스장 목록에서는 빠진다
        $this->assertEquals([$this->gangnam->id], collect($this->getCenters()->assertStatus(200)->json('data'))->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_문의_건수를_조회할_수_있다()
    {
        // 이지훈 시더 값 (전체 3, 답변완료 2, 확인중 1). 다른 센터 명부 행의 문의도 센다
        $seolleungRow = $this->linkLeeJihoonTo($this->seolleung, '2025-03-01');
        $this->createAnsweredInquiry($this->leeJihoon, '2026-05-13 11:20:00', ['created_at' => '2026-05-12 21:10:00']);
        $this->createInquiry($this->leeJihoon, ['is_anonymous' => 1, 'created_at' => '2026-05-08 07:40:00']);
        $this->createAnsweredInquiry($seolleungRow, '2026-05-02 14:00:00', ['created_at' => '2026-04-30 22:15:00']);
        // 다른 회원의 문의는 세지 않는다
        $this->createInquiry($this->createCenterUser('김민지'));

        $this->actingAs($this->user)->json('get', '/api/inquiries/summary')
            ->assertStatus(200)
            ->assertJsonPath('data', ['total_count' => 3, 'answered_count' => 2, 'pending_count' => 1]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지금_센터_문의_목록을_최신순으로_조회할_수_있다()
    {
        $older = $this->createInquiry($this->createCenterUser('정태우'), ['created_at' => '2026-05-19 20:41:00']);
        $newer = $this->createInquiry($this->createCenterUser('김민지'), ['created_at' => '2026-05-20 09:30:00']);
        // 명부에서 지운 회원의 문의도 이름과 함께 나온다
        $deletedCenterUser = $this->createCenterUser('최유진');
        $deletedRowInquiry = $this->createInquiry($deletedCenterUser, ['created_at' => '2026-05-19 15:30:00']);
        $deletedCenterUser->delete();

        $response = $this->ownerJson('get', '/api/owner/inquiries')->assertStatus(200);

        $this->assertEquals([$newer->id, $older->id, $deletedRowInquiry->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('data.0.center_user.name', '김민지')
            ->assertJsonPath('data.2.center_user.name', '최유진');
        // 대시보드 문의 카드(03)는 per_page 5 로 부른다
        $this->ownerJson('get', '/api/owner/inquiries', ['per_page' => 2])->assertStatus(200)->assertJsonPath('meta.last_page', 2);

        // 지금 센터가 비었거나 내 지점이 아니면 지금 센터가 없다
        foreach ([null, $this->seolleung->id] as $centerId) {
            $this->owner->update(['center_id' => $centerId]);

            $this->ownerJson('get', '/api/owner/inquiries')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_미응답_문의만_골라_조회할_수_있다()
    {
        $pending = $this->createInquiry($this->createCenterUser('김민지'), ['created_at' => '2026-05-20 09:30:00']);
        $answered = $this->createAnsweredInquiry($this->createCenterUser('정태우'), '2026-05-20 09:00:00', ['created_at' => '2026-05-19 20:41:00']);

        $this->assertEquals([$pending->id], $this->getOwnerIds(['status' => InquiryStatus::PENDING]));
        $this->assertEquals([$answered->id], $this->getOwnerIds(['status' => InquiryStatus::ANSWERED]));
        $this->assertEquals([$pending->id, $answered->id], $this->getOwnerIds());

        $this->ownerJson('get', '/api/owner/inquiries', ['status' => 'CLOSED'])->assertStatus(422)->assertJsonValidationErrors('status');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_문의를_목록에서_보지_않는다()
    {
        $mine = $this->createInquiry($this->createCenterUser('김민지'));
        // 같은 대표의 다른 지점(역삼점), 다른 대표의 센터
        $this->createInquiry($this->createCenterUser('서지안', $this->yeoksam));
        $this->createInquiry($this->createCenterUser('오하늘', $this->seolleung));

        $this->assertEquals([$mine->id], $this->getOwnerIds());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_문의_건수를_조회할_수_있다()
    {
        // 익명 문의, 명부에서 지운 회원의 문의도 센다
        $this->createInquiry($this->createCenterUser('김민지'));
        $this->createInquiry($this->createCenterUser('이도윤'), ['is_anonymous' => 1]);
        $this->createAnsweredInquiry($this->createCenterUser('정태우'), '2026-05-20 09:00:00');
        $deletedCenterUser = $this->createCenterUser('최유진');
        $this->createInquiry($deletedCenterUser);
        $deletedCenterUser->delete();
        // 다른 센터 문의는 세지 않는다
        $this->createInquiry($this->createCenterUser('서지안', $this->yeoksam));
        $this->createInquiry($this->createCenterUser('오하늘', $this->seolleung));

        $this->ownerJson('get', '/api/owner/inquiries/summary')
            ->assertStatus(200)
            ->assertJsonPath('data', ['total_count' => 4, 'pending_count' => 3]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 응답_대기_건수는_그_시각에_미응답이던_문의를_센다()
    {
        // 03 대시보드 KPI 응답 대기 요청 (14 응답 대기 건수 기준). 시각 T 는 비교 날 23:59:59 다
        $at = Carbon::parse('2026-04-20 23:59:59');
        $kimMinji = $this->createCenterUser('김민지');
        // T 에 미응답: T 전에 접수해 아직 미응답, T 전에 접수해 T 뒤에 답변
        $this->createInquiry($kimMinji, ['created_at' => '2026-04-10 10:00:00']);
        $this->createAnsweredInquiry($kimMinji, '2026-04-25 10:00:00', ['created_at' => '2026-04-15 10:00:00']);
        // T 에 미응답이 아니다: T 전에 답변, T 뒤에 접수 (지금은 미응답), 다른 센터 문의
        $this->createAnsweredInquiry($kimMinji, '2026-04-18 10:00:00', ['created_at' => '2026-04-12 10:00:00']);
        $this->createInquiry($kimMinji, ['created_at' => '2026-05-01 10:00:00']);
        $this->createInquiry($this->createCenterUser('서지안', $this->yeoksam), ['created_at' => '2026-04-10 10:00:00']);

        $this->assertEquals(2, Inquiry::countPendingOf($this->gangnam->id, $at));

        // 지금 값은 대표 문의 건수의 미응답과 같고, T 가 지금보다 뒤이면 지금 값과 같다
        $pendingCount = $this->ownerJson('get', '/api/owner/inquiries/summary')->assertStatus(200)->json('data.pending_count');
        $this->assertEquals([2, 2, 2], [Inquiry::countPendingOf($this->gangnam->id), $pendingCount, Inquiry::countPendingOf($this->gangnam->id, now()->addDay())]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_문의_상세를_조회할_수_있다()
    {
        $inquiry = $this->createInquiry($this->createCenterUser('정태우'), [
            'title' => '러닝머신 7번이 매번 멈춰요',
            'description' => '7번 러닝머신이 10분쯤 뛰면 갑자기 속도가 0으로 떨어지면서 멈춰요.',
        ]);
        $inquiry->photoImgs()->syncMedia([UploadedFile::fake()->image('treadmill.jpg')]);

        $data = $this->ownerJson('get', "/api/owner/inquiries/{$inquiry->id}")->assertStatus(200)->json('data');

        $this->assertEquals(
            [$inquiry->id, '러닝머신 7번이 매번 멈춰요', '7번 러닝머신이 10분쯤 뛰면 갑자기 속도가 0으로 떨어지면서 멈춰요.', '정태우', ['treadmill.jpg']],
            [$data['id'], $data['title'], $data['description'], $data['center_user']['name'], collect($data['photo_imgs'])->pluck('name')->all()]
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_문의_상세를_조회할_수_없다()
    {
        // 같은 대표의 다른 지점(역삼점)도 지금 센터가 아니다
        $inquiries = [
            $this->createInquiry($this->createCenterUser('서지안', $this->yeoksam)),
            $this->createInquiry($this->createCenterUser('오하늘', $this->seolleung)),
        ];

        foreach ($inquiries as $inquiry) {
            $this->ownerJson('get', "/api/owner/inquiries/{$inquiry->id}")->assertStatus(403)->assertJsonPath('message', '자기 센터 문의만 볼 수 있습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_문의에_답변할_수_있다()
    {
        $this->fakeFcm();
        $jungTaewoo = $this->createCenterUser('정태우');
        $pushToken = PushToken::factory()->for($jungTaewoo->user, 'account')->create();
        $inquiry = $this->createInquiry($jungTaewoo);
        $this->ownerJson('get', '/api/owner/inquiries/summary')->assertStatus(200)->assertJsonPath('data.pending_count', 1);

        $this->answer($inquiry, '7번 러닝머신은 오늘 오전 점검 완료했습니다.')
            ->assertStatus(200)
            ->assertJsonPath('data.status', InquiryStatus::ANSWERED)
            ->assertJsonPath('data.answer', '7번 러닝머신은 오늘 오전 점검 완료했습니다.')
            ->assertJsonPath('data.answered_at', '2026-05-20 10:00:00')
            ->assertJsonPath('data.center_user.name', '정태우');

        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'answer' => '7번 러닝머신은 오늘 오전 점검 완료했습니다.', 'answered_at' => '2026-05-20 10:00:00']);
        $this->ownerJson('get', '/api/owner/inquiries/summary')->assertStatus(200)->assertJsonPath('data', ['total_count' => 1, 'pending_count' => 0]);

        // 문의한 회원 계정에게 문의 답변 알림이 간다. 알림은 이 문의를 가리키고 푸시를 누르면 문의내역이 열린다 (정해야할것 확정된 것 연동-30)
        $notification = Notification::query()->where('type', NotificationType::INQUIRY_ANSWERED)->sole();
        $this->assertEquals(
            [$jungTaewoo->user->getMorphClass(), $jungTaewoo->user_id, '스트롱핏 강남점', '문의에 답변이 등록됐어요', 'inquiry', $inquiry->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );
        $push = $this->getSentMessages()[$pushToken->token];
        $this->assertEquals(['스트롱핏 강남점', '문의에 답변이 등록됐어요', '/mypage/inquiry/history'], [$push['notification']['title'], $push['notification']['body'], $push['data']['url']]);

        // 익명 문의도 문의한 회원에게 알림이 간다
        $anonymous = $this->createInquiry($jungTaewoo, ['is_anonymous' => 1]);
        $this->answer($anonymous)->assertStatus(200);
        $this->assertEquals(2, $jungTaewoo->user->notifications()->where('type', NotificationType::INQUIRY_ANSWERED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_탈퇴했거나_명부에서_지운_회원의_문의에도_답변할_수_있다()
    {
        // 답변은 막지 않는다. 대표가 명부에서 지운 회원에게는 알림을 보내지 않고, 탈퇴한 회원은 알림 잡이 뺀다 (14 다른 묶음 모델에 더할 것 15 알림)
        $withdrawn = $this->createCenterUser('정태우');
        $withdrawnInquiry = $this->createInquiry($withdrawn);
        $withdrawn->user->withdraw(null);
        $deleted = $this->createCenterUser('김민지');
        $deletedInquiry = $this->createInquiry($deleted);
        $deleted->delete();
        $linked = $this->createCenterUser('최유진');
        $linkedInquiry = $this->createInquiry($linked);

        foreach ([$withdrawnInquiry, $deletedInquiry, $linkedInquiry] as $inquiry) {
            $this->answer($inquiry)->assertStatus(200)->assertJsonPath('data.status', InquiryStatus::ANSWERED);
        }

        $this->assertEquals(
            [[$linked->user->getMorphClass(), $linked->user_id]],
            Notification::query()->where('type', NotificationType::INQUIRY_ANSWERED)->get()->map(fn (Notification $notification) => [$notification->account_type, $notification->account_id])->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_문의에_답변할_수_없다()
    {
        // 같은 대표의 다른 지점(역삼점)도 지금 센터가 아니다
        $inquiries = [
            $this->createInquiry($this->createCenterUser('서지안', $this->yeoksam)),
            $this->createInquiry($this->createCenterUser('오하늘', $this->seolleung)),
        ];

        foreach ($inquiries as $inquiry) {
            $this->answer($inquiry)->assertStatus(403)->assertJsonPath('message', '자기 센터 문의만 답변할 수 있습니다.');
            $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'answer' => null, 'answered_at' => null]);
        }

        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미_답변한_문의에_다시_답변할_수_없다()
    {
        $kimMinji = $this->createCenterUser('김민지');
        $answered = $this->createAnsweredInquiry($kimMinji, '2026-05-19 11:20:00');

        $this->answer($answered, '다시 보내는 답변')->assertStatus(403)->assertJsonPath('message', '이미 답변한 문의입니다.');
        $this->assertDatabaseHas('inquiries', ['id' => $answered->id, 'answer' => $answered->answer, 'answered_at' => '2026-05-19 11:20:00']);

        // 같은 문의에 두 번 보내면 뒤 요청은 막혀 답변과 알림이 하나다
        $pending = $this->createInquiry($kimMinji);
        $this->answer($pending, '처음 보낸 답변')->assertStatus(200);
        $this->answer($pending, '두 번째 답변')->assertStatus(403)->assertJsonPath('message', '이미 답변한 문의입니다.');

        $this->assertDatabaseHas('inquiries', ['id' => $pending->id, 'answer' => '처음 보낸 답변']);
        $this->assertEquals(1, Notification::query()->where('type', NotificationType::INQUIRY_ANSWERED)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_잠금을_기다리는_사이_답변된_문의에_다시_답변하지_않는다()
    {
        // 같은 문의에 답변 두 개가 겹친 경우. 뒤 요청은 잠근 행을 다시 읽어 앞 요청이 채운 답변 시각을 본다
        $inquiry = $this->createInquiry($this->createCenterUser('김민지'));
        $this->changeAfterRead($inquiry, fn () => Inquiry::query()->whereKey($inquiry->id)->update(['answer' => '먼저 보낸 답변', 'answered_at' => '2026-05-20 09:59:00']));

        $this->answer($inquiry, '뒤에 보낸 답변')->assertStatus(403)->assertJsonPath('message', '이미 답변한 문의입니다.');

        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'answer' => '먼저 보낸 답변', 'answered_at' => '2026-05-20 09:59:00']);
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_문의에_답변할_때_문의_행만_잡는다()
    {
        // 잠그는 순서에서 문의는 센터 다음이다. 답변은 문의 행만 잡고 지금 센터와 알림 받을 명부 행은 트랜잭션 밖에서 읽는다
        $centerUser = $this->createCenterUser('정태우');
        $inquiry = $this->createInquiry($centerUser);
        $lockOrder = $this->recordLockOrder([$inquiry, $centerUser, $this->gangnam]);

        $this->answer($inquiry)->assertStatus(200);

        $this->assertEquals(['Inquiry'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_답변을_비워서_보낼_수_없다()
    {
        $inquiry = $this->createInquiry($this->createCenterUser('김민지'));

        // 답변 전송 버튼이 쓰기 전에는 눌리지 않는 것과 같다. 공백만 쓴 답변은 TrimStrings 미들웨어가 비운다
        foreach ([null, '', '   ', str_repeat('가', 1001)] as $answer) {
            $this->answer($inquiry, $answer)->assertStatus(422)->assertJsonValidationErrors('answer');
        }

        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'answer' => null, 'answered_at' => null]);

        // 1000자까지 받는다
        $this->answer($inquiry, str_repeat('가', 1000))->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_익명_문의를_쓴_회원을_볼_수_없다()
    {
        $kimMinji = $this->createCenterUser('김민지');
        $anonymous = $this->createInquiry($kimMinji, [
            'is_anonymous' => 1,
            'type' => InquiryType::SUGGESTION,
            'title' => '아침 GX 시간대 추가 건의',
            'description' => '오전 7시 스피닝 클래스가 있으면 좋겠어요.',
        ]);
        $anonymous->photoImgs()->syncMedia([UploadedFile::fake()->image('gx.jpg')]);

        $row = $this->getOwnerRow($anonymous);
        $detail = $this->ownerJson('get', "/api/owner/inquiries/{$anonymous->id}")->assertStatus(200)->json('data');
        $answered = $this->answer($anonymous)->assertStatus(200)->json('data');

        // 목록, 상세, 답변 응답 모두 명부 행 id 와 회원이 null 이다. 유형, 제목, 내용, 접수 시각, 사진은 그대로 보인다
        foreach ([$row, $detail, $answered] as $data) {
            $this->assertArrayHasKey('center_user', $data);
            $this->assertEquals([null, null], [$data['center_user_id'], $data['center_user']]);
            $this->assertEquals(
                [InquiryType::SUGGESTION, '아침 GX 시간대 추가 건의', '오전 7시 스피닝 클래스가 있으면 좋겠어요.', 1, ['gx.jpg']],
                [$data['type'], $data['title'], $data['description'], $data['is_anonymous'], collect($data['photo_imgs'])->pluck('name')->all()]
            );
            $this->assertNotNull($data['created_at']);
        }

        // 이름을 밝힌 문의는 회원이 보인다
        $named = $this->createInquiry($kimMinji);
        $this->assertEquals([$kimMinji->id, '김민지'], [$this->getOwnerRow($named)['center_user_id'], $this->getOwnerRow($named)['center_user']['name']]);

        // 회원 본인과 관리자는 익명 문의의 회원을 본다 (정해야할것 14-B)
        $userRows = collect($this->actingAs($kimMinji->user)->json('get', '/api/inquiries')->assertStatus(200)->json('data'));
        $this->assertEquals($kimMinji->id, $userRows->firstWhere('id', $anonymous->id)['center_user_id']);
        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/inquiries/{$anonymous->id}")->assertStatus(200)->assertJsonPath('data.center_user.name', '김*지');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대표_문의_API를_쓸_수_없다()
    {
        // 회원 토큰은 대표 API 의 owner 가드에서 통하지 않아 401 이다 (OwnerMiddleware)
        $inquiry = $this->createInquiry($this->leeJihoon);

        $this->actingAs($this->user)->json('get', '/api/owner/inquiries')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->actingAs($this->user)->json('patch', "/api/owner/inquiries/{$inquiry->id}/answer", ['answer' => '제가 답변할게요'])->assertStatus(401);

        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'answer' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_문의_목록을_조건으로_조회할_수_있다()
    {
        $jungTaewoo = $this->createCenterUser('정태우');
        $answered = $this->createAnsweredInquiry($jungTaewoo, '2026-05-13 11:20:00', [
            'type' => InquiryType::FACILITY,
            'title' => '3층 러닝머신 5번 소음이 심해요',
            'description' => '벨트 쪽에서 큰 소음이 나요. 점검 부탁드립니다.',
            'created_at' => '2026-05-12 21:10:00',
        ]);
        $kimMinji = $this->createCenterUser('김민지');
        $anonymous = $this->createInquiry($kimMinji, [
            'is_anonymous' => 1,
            'type' => InquiryType::SUGGESTION,
            'title' => '아침 GX 시간대 추가 건의',
            'description' => '오전 7시 스피닝 클래스가 있으면 좋겠어요.',
            'created_at' => '2026-05-08 07:40:00',
        ]);
        $seolleungInquiry = $this->createInquiry($this->createCenterUser('오하늘', $this->seolleung), [
            'type' => InquiryType::HYGIENE,
            'title' => '샤워실 수압 문의',
            'description' => '남자 샤워실 끝자리 수압이 약해요.',
            'created_at' => '2026-04-30 22:15:00',
        ]);

        $this->actingAs($this->admin, 'admin');
        $idsOf = fn (array $filters) => collect($this->json('get', '/api/admin/inquiries', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 처음 값은 최근에 접수한 것부터다
        $this->assertEquals([$answered->id, $anonymous->id, $seolleungInquiry->id], $idsOf([]));
        $this->assertEquals([$seolleungInquiry->id], $idsOf(['center_id' => $this->seolleung->id]));
        $this->assertEquals([$anonymous->id], $idsOf(['type' => InquiryType::SUGGESTION]));
        $this->assertEquals([$anonymous->id, $seolleungInquiry->id], $idsOf(['status' => InquiryStatus::PENDING]));
        $this->assertEquals([$answered->id], $idsOf(['status' => InquiryStatus::ANSWERED]));
        $this->assertEquals([$anonymous->id], $idsOf(['is_anonymous' => 1]));
        $this->assertEquals([$answered->id, $seolleungInquiry->id], $idsOf(['is_anonymous' => 0]));
        $this->assertEquals([], $idsOf(['word' => '러닝머신']));
        $this->assertEquals([$answered->id], $idsOf(['word' => "Q-{$answered->id}"]));
        $this->assertEquals([$anonymous->id], $idsOf(['word' => (string) $anonymous->id]));
        $this->assertEquals([$anonymous->id], $idsOf(['started_at' => '2026-05-01', 'ended_at' => '2026-05-08']));
        $this->assertEquals([$answered->id, $anonymous->id, $seolleungInquiry->id], $idsOf(['order_by' => 'id', 'order_direction' => 'asc']));
        $this->assertEquals([$seolleungInquiry->id, $anonymous->id, $answered->id], $idsOf(['order_by' => 'created_at', 'order_direction' => 'asc']));
        $this->assertEquals($answered->id, $idsOf(['order_by' => 'answered_at', 'order_direction' => 'desc'])[0]);

        // 익명 문의도 문의한 회원을 내려준다
        $this->json('get', '/api/admin/inquiries', ['is_anonymous' => 1])
            ->assertJsonPath('data.0.center_user_id', $kimMinji->id)
            ->assertJsonPath('data.0.center_user.name', '김*지');
        $this->json('get', '/api/admin/inquiries', ['per_page' => 2])->assertStatus(200)->assertJsonPath('meta.last_page', 2);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_허용하지_않은_값으로_문의_목록을_정렬할_수_없다()
    {
        $this->actingAs($this->admin, 'admin');

        $this->json('get', '/api/admin/inquiries', ['order_by' => 'title'])->assertStatus(422)->assertJsonValidationErrors('order_by');
        $this->json('get', '/api/admin/inquiries', ['status' => 'CLOSED'])->assertStatus(422)->assertJsonValidationErrors('status');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_문의_상세를_조회할_수_있다()
    {
        $jungTaewoo = $this->createCenterUser('정태우');
        $inquiry = $this->createInquiry($jungTaewoo, ['is_anonymous' => 1, 'title' => '러닝머신 7번이 매번 멈춰요']);

        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/inquiries/{$inquiry->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $inquiry->id)
            ->assertJsonPath('data.title', '')
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.center_user_id', $jungTaewoo->id)
            ->assertJsonPath('data.center_user.name', '정*우');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_문의를_수정할_수_있다()
    {
        $centerUser = $this->createCenterUser('정태우');
        $other = $this->createCenterUser('김민지');
        $inquiry = $this->createInquiry($centerUser, ['assigned_admin_id' => $this->admin->id]);
        $this->actingAs($this->admin, 'admin');
        $update = fn (array $data) => $this->json('patch', "/api/admin/inquiries/{$inquiry->id}", [
            'type' => InquiryType::FACILITY,
            'title' => '러닝머신 7번이 매번 멈춰요',
            'description' => '7번 러닝머신이 10분쯤 뛰면 멈춰요.',
            ...$data,
        ]);

        // 답변이 비어 있다가 채워지면 답변 시각이 지금이다. 센터, 문의한 회원, 익명 여부는 바뀌지 않는다
        $update([
            'type' => InquiryType::HYGIENE,
            'title' => '바꾼 제목',
            'description' => '바꾼 내용',
            'answer' => '관리자가 남긴 답변',
            'center_id' => $this->seolleung->id,
            'center_user_id' => $other->id,
            'is_anonymous' => 1,
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.type', InquiryType::HYGIENE)
            ->assertJsonPath('data.title', '')
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.status', InquiryStatus::ANSWERED)
            ->assertJsonPath('data.answered_at', '2026-05-20 10:00:00')
            ->assertJsonPath('data.center_user.name', '정*우');
        $this->assertDatabaseHas('inquiries', [
            'id' => $inquiry->id,
            'center_id' => $this->gangnam->id,
            'center_user_id' => $centerUser->id,
            'is_anonymous' => 0,
            'answer' => '관리자가 남긴 답변',
            'answered_at' => '2026-05-20 10:00:00',
        ]);

        // 답변으로 끝난 건은 내용과 답변을 더 고치지 못하고 유형, 제목만 고친다
        $update(['answer' => '고친 답변'])->assertStatus(403);
        $this->json('patch', "/api/admin/inquiries/{$inquiry->id}", ['type' => InquiryType::FACILITY, 'title' => '끝난 뒤 제목'])
            ->assertStatus(200)
            ->assertJsonPath('data.answered_at', '2026-05-20 10:00:00');
        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'title' => '끝난 뒤 제목', 'description' => '바꾼 내용', 'answer' => '관리자가 남긴 답변']);
        $this->assertEquals(0, Notification::query()->count());

        foreach (['type' => 'COMPLAINT', 'title' => str_repeat('가', 51), 'description' => null, 'answer' => str_repeat('가', 1001)] as $field => $value) {
            $update([$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_문의를_고칠_때_문의_행을_잡고_다시_읽은_답변_시각을_남긴다()
    {
        // 관리자 수정이 문의를 읽은 뒤 잠그기 전에 대표가 답변한 경우. 잠근 행을 다시 읽어 대표가 남긴 답변 시각을 그대로 둔다
        $centerUser = $this->createCenterUser('정태우');
        $inquiry = $this->createInquiry($centerUser, ['assigned_admin_id' => $this->admin->id]);
        $this->changeAfterRead($inquiry, fn () => Inquiry::query()->whereKey($inquiry->id)->update(['answer' => '대표 답변', 'answered_at' => '2026-05-20 09:59:00']));
        $lockOrder = $this->recordLockOrder([$inquiry, $centerUser, $this->gangnam]);

        $this->actingAs($this->admin, 'admin')->json('patch', "/api/admin/inquiries/{$inquiry->id}", [
            'type' => InquiryType::FACILITY,
            'title' => '러닝머신 7번이 매번 멈춰요',
            'description' => '7번 러닝머신이 10분쯤 뛰면 멈춰요.',
            'answer' => '관리자가 고친 답변',
        ])->assertStatus(200)->assertJsonPath('data.answered_at', '2026-05-20 09:59:00');

        $this->assertEquals(['Inquiry'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_문의를_여러_개_삭제할_수_있다()
    {
        $centerUser = $this->createCenterUser('정태우');
        $withPhoto = $this->createInquiry($centerUser);
        $withPhoto->photoImgs()->syncMedia([UploadedFile::fake()->image('treadmill.jpg')]);
        $media = $withPhoto->getMedia('photo_imgs')->sole();
        $answered = $this->createAnsweredInquiry($centerUser, '2026-05-20 09:00:00');
        $other = $this->createInquiry($centerUser);

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/inquiries', ['ids' => [$withPhoto->id, $answered->id]])->assertStatus(200);

        $this->assertDatabaseMissing('inquiries', ['id' => $withPhoto->id]);
        $this->assertDatabaseMissing('inquiries', ['id' => $answered->id]);
        $this->assertDatabaseHas('inquiries', ['id' => $other->id]);
        // 첨부 사진도 지워진다
        $this->assertDatabaseMissing('media', ['id' => $media->id]);
        Storage::disk($media->disk)->assertMissing($media->getPathRelativeToRoot());

        // 형식이 틀린 id 가 하나라도 있으면 같이 보낸 문의도 지우지 않는다
        $this->json('delete', '/api/admin/inquiries', ['ids' => ['abc']])->assertStatus(422)->assertJsonValidationErrors('ids.0');
        $this->json('delete', '/api/admin/inquiries', ['ids' => [$other->id, 'abc']])->assertStatus(422)->assertJsonValidationErrors('ids.1');

        $this->assertEquals(1, Inquiry::query()->count());
        $this->assertDatabaseHas('inquiries', ['id' => $other->id, 'title' => $other->title, 'answer' => null, 'answered_at' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_문의를_바꿀_수_없다()
    {
        // 목록 토글 칸이 없어 답변은 문의 수정 API 로 바꾸고, 익명 여부는 회원이 고른 값이라 바꾸지 않는다 (정해야할것 00-20)
        $inquiry = $this->createInquiry($this->createCenterUser('정태우'));
        $this->actingAs($this->admin, 'admin');

        foreach ([['answer' => '공용 수정으로 남긴 답변'], ['is_anonymous' => 1]] as $fields) {
            $this->json('patch', '/api/admin/update', ['model_url' => "/api/admin/inquiries/{$inquiry->id}", ...$fields])
                ->assertStatus(403)
                ->assertJsonPath('message', '문의는 문의 수정에서 바꿔 주세요.');
        }

        $this->assertDatabaseHas('inquiries', ['id' => $inquiry->id, 'answer' => null, 'answered_at' => null, 'is_anonymous' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_문의_API를_쓸_수_없다()
    {
        // 대표 토큰은 관리자 API 의 admin 가드에서 통하지 않아 401 이다 (AdminMiddleware)
        $this->actingAs($this->owner)->json('get', '/api/admin/inquiries')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_문의_유형을_조회할_수_있다()
    {
        $inquiry = $this->createInquiry($this->createCenterUser('김민지'), ['type' => InquiryType::HYGIENE]);

        $this->assertSame(InquiryType::HYGIENE, $this->getOwnerRow($inquiry)['type']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_제목을_조회할_수_있다()
    {
        $inquiry = $this->createInquiry($this->createCenterUser('김민지'), ['title' => '5층 샤워실 온수가 미지근해요']);

        $this->assertSame('5층 샤워실 온수가 미지근해요', $this->getOwnerRow($inquiry)['title']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_내용을_조회할_수_있다()
    {
        $inquiry = $this->createInquiry($this->createCenterUser('김민지'), ['description' => '5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.']);

        $this->assertSame('5층 샤워실 온수가 미지근해요. 어제도 같은 문제였어요.', $this->getOwnerRow($inquiry)['description']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_익명_여부를_조회할_수_있다()
    {
        $anonymous = $this->createInquiry($this->leeJihoon, ['is_anonymous' => 1]);
        $named = $this->createInquiry($this->leeJihoon);

        $this->assertSame(1, $this->getUserRow($anonymous)['is_anonymous']);
        $this->assertSame(0, $this->getUserRow($named)['is_anonymous']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_답변을_조회할_수_있다()
    {
        $inquiry = $this->createInquiry($this->leeJihoon);
        $this->assertNull($this->getUserRow($inquiry)['answer']);

        $this->answer($inquiry, '배관 점검 후 정상화되었습니다. 알려주셔서 감사합니다!')->assertStatus(200);

        $this->assertSame('배관 점검 후 정상화되었습니다. 알려주셔서 감사합니다!', $this->getUserRow($inquiry)['answer']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_답변_시각을_조회할_수_있다()
    {
        // 회원 문의내역 답변 카드의 답변 날짜(운영팀 답변 5월 13일)는 답변 시각으로 프론트가 만든다
        $inquiry = $this->createInquiry($this->leeJihoon);
        $this->assertNull($this->getUserRow($inquiry)['answered_at']);

        $this->travelTo(Carbon::parse('2026-05-20 10:20:00'));
        $this->answer($inquiry)->assertStatus(200);

        $this->assertSame('2026-05-20 10:20:00', $this->getUserRow($inquiry)['answered_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_접수_시각을_조회할_수_있다()
    {
        // 회원 문의내역 날짜, 대표 패널 "30분 전", 상세 "5월 19일 20:41 접수" 는 접수 시각으로 프론트가 만든다. created_at 은 UTC ISO 글자로 내려간다
        $inquiry = $this->createInquiry($this->createCenterUser('정태우'), ['created_at' => '2026-05-19 20:41:00']);

        $this->assertTrue(Carbon::parse($this->getOwnerRow($inquiry)['created_at'])->equalTo(Carbon::parse('2026-05-19 20:41:00')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_답변_상태를_조회할_수_있다()
    {
        // 회원 문의내역의 답변 카드와 확인중 줄, 대표 패널의 미응답 점을 status 로 나눈다
        $pending = $this->createInquiry($this->leeJihoon);
        $answered = $this->createAnsweredInquiry($this->leeJihoon, '2026-05-20 09:00:00');

        $this->assertSame(InquiryStatus::PENDING, $this->getUserRow($pending)['status']);
        $this->assertSame(InquiryStatus::ANSWERED, $this->getUserRow($answered)['status']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_첨부_사진을_조회할_수_있다()
    {
        $withPhoto = $this->createInquiry($this->createCenterUser('정태우'));
        $withPhoto->photoImgs()->syncMedia([UploadedFile::fake()->image('treadmill.jpg')]);
        $withoutPhoto = $this->createInquiry($this->createCenterUser('김민지'));

        $photoImgs = $this->getOwnerRow($withPhoto)['photo_imgs'];

        $this->assertCount(1, $photoImgs);
        $this->assertEquals(['id', 'name', 'url'], array_keys($photoImgs[0]));
        $this->assertEquals('treadmill.jpg', $photoImgs[0]['name']);
        $this->assertSame([], $this->getOwnerRow($withoutPhoto)['photo_imgs']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_센터를_조회할_수_있다()
    {
        // 회원 접수 응답에만 싣는다 (문의 완료 모달의 센터 이름, 주소). 회원 API 라 가입 코드와 사업자 등록번호는 없다
        $center = $this->storeInquiry()->assertStatus(200)->json('data.center');

        $this->assertEquals([$this->gangnam->id, '스트롱핏 강남점', '서울 강남구 테헤란로 123, 5층'], [$center['id'], $center['name'], $center['address']]);
        $this->assertArrayNotHasKey('code', $center);
        $this->assertArrayNotHasKey('business_number', $center);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_문의한_회원을_조회할_수_있다()
    {
        // 대표가 명부에서 지운 회원, 앱에서 탈퇴한 회원도 이름이 보인다. 대표 경로는 이어진 회원 계정을 같이 실어 탈퇴를 구분한다 (16)
        $deleted = $this->createCenterUser('정태우');
        $deletedInquiry = $this->createInquiry($deleted);
        $deleted->delete();
        $withdrawn = $this->createCenterUser('김민지');
        $withdrawnInquiry = $this->createInquiry($withdrawn);
        $withdrawn->user->withdraw(null);

        $deletedDetail = $this->ownerJson('get', "/api/owner/inquiries/{$deletedInquiry->id}")->assertStatus(200)->json('data');
        $this->assertEquals([$deleted->id, $deleted->id, '정태우'], [$deletedDetail['center_user_id'], $deletedDetail['center_user']['id'], $deletedDetail['center_user']['name']]);

        $withdrawnDetail = $this->ownerJson('get', "/api/owner/inquiries/{$withdrawnInquiry->id}")->assertStatus(200)->json('data');
        $this->assertEquals('김민지', $withdrawnDetail['center_user']['name']);
        $this->assertNotNull($withdrawnDetail['center_user']['user']['deleted_at']);
    }


    #[\PHPUnit\Framework\Attributes\Test]
    public function 문의는_배정된_담당자나_최고_관리자만_삭제할_수_있다()
    {
        [$general, $another] = Admin::factory()->general()->count(2)->create()->all();
        $centerUser = $this->createCenterUser('정태우');
        [$mine, $others, $unassigned] = [$this->createInquiry($centerUser), $this->createInquiry($centerUser), $this->createInquiry($centerUser)];
        $mine->update(['assigned_admin_id' => $general->id]);
        $others->update(['assigned_admin_id' => $another->id]);
        $destroy = fn (Inquiry ...$inquiries) => $this->json('delete', '/api/admin/inquiries', ['ids' => array_map(fn (Inquiry $inquiry) => $inquiry->id, $inquiries)]);

        $this->actingAs($general, 'admin');

        // 하나라도 삭제할 수 없으면 모두 남긴다
        foreach ([[$unassigned], [$mine, $others]] as $inquiries) {
            $destroy(...$inquiries)
                ->assertStatus(403)
                ->assertJsonPath('message', '배정된 담당자나 최고 관리자만 문의를 삭제할 수 있습니다.');
        }
        $this->assertEquals(3, Inquiry::query()->count());

        $destroy($mine)->assertStatus(200);
        $this->actingAs($this->admin, 'admin');
        $destroy($others, $unassigned)->assertStatus(200);
        $this->assertEquals(0, Inquiry::query()->count());
    }
}
