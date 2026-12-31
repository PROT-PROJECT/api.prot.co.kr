<?php

namespace Tests\Feature;

use App\Jobs\SendPush;
use App\Services\Fcm;
use App\Enums\CenterTrainerStatus;
use App\Enums\NoticeAudience;
use App\Enums\NoticeStatus;
use App\Enums\NoticeType;
use App\Enums\NotificationCategory;
use App\Enums\NotificationSettingType;
use App\Enums\NotificationType;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\Membership;
use App\Models\Notice;
use App\Models\NoticeView;
use App\Models\Notification;
use App\Models\NotificationSetting;
use App\Models\Owner;
use App\Models\PtTicket;
use App\Models\PushToken;
use App\Models\Trainer;
use App\Models\User;
use App\Providers\RouteServiceProvider;
use App\Utils\Constants;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\BaseTestCase;

/*
 * 13 소식: 회원앱 소식과 게시글, 트레이너앱 헬스장 소식과 게시글, 대표 공지 이벤트(숫자 카드, 목록, 작성, 수정, 삭제), 관리자 게시글 API,
 * 게시 알림과 예약 작업(notices:push). 2026년 5월 20일(수) 10시를 지금으로 둔다 (Figma 공지 이벤트01 의 오늘)
 */
class NoticesTest extends BaseTestCase
{
    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Center $seolleung;

    // 로그인한 회원 이지훈(user)의 강남점 명부 행
    private CenterUser $leeJihoon;

    // 강남점이 지금 센터인 트레이너 김민수. 회원 이지훈과 id 가 같다
    private Trainer $kimMinsu;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-20 10:00:00'));

        // 트레이너 김민수를 다른 계정보다 먼저 만들어 회원 이지훈(user)과 id 를 같게 둔다
        $this->kimMinsu = Trainer::factory()->create(['name' => '김민수']);

        // 대표 박지훈의 강남점(지금 센터)과 역삼점, 다른 대표의 짐무드 선릉점.
        // 박지훈의 id 가 회원, 트레이너, 관리자 계정의 id 와 겹치지 않게 다른 대표 계정을 먼저 만든다 (작성자 owner_id 에 다른 계정 id 가 들어가면 드러나게)
        Owner::factory()->count(2)->create();
        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        $otherOwner = Owner::factory()->create();
        $this->seolleung = Center::factory()->create(['owner_id' => $otherOwner->id, 'name' => '짐무드 선릉점']);
        $otherOwner->update(['center_id' => $this->seolleung->id]);

        $this->user->update(['name' => '이지훈', 'center_id' => $this->gangnam->id]);
        $this->leeJihoon = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);

        $this->kimMinsu->update(['center_id' => $this->gangnam->id]);
        CenterTrainer::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id]);
    }

    // 그 센터(기본 강남점)의 글. 기본은 어제 게시한 전체 회원 공지다
    private function createNotice(array $attributes = [], ?Center $center = null): Notice
    {
        return Notice::factory()->create(['center_id' => ($center ?? $this->gangnam)->id, ...$attributes]);
    }

    // 그 센터(기본 강남점)의 앱과 이어진 명부 행. 그 센터가 회원의 지금 센터다
    private function createCenterUser(string $name, ?Center $center = null): CenterUser
    {
        $center ??= $this->gangnam;

        return CenterUser::factory()->create([
            'center_id' => $center->id,
            'user_id' => User::factory()->create(['name' => $name, 'center_id' => $center->id])->id,
        ]);
    }

    // 그 센터(기본 강남점) 소속 트레이너. 그 센터가 트레이너의 지금 센터다
    private function createCenterTrainer(string $name, string $status = CenterTrainerStatus::ACTIVE, ?Center $center = null): Trainer
    {
        $center ??= $this->gangnam;
        $trainer = Trainer::factory()->create(['name' => $name, 'center_id' => $center->id]);
        CenterTrainer::factory()->create(['center_id' => $center->id, 'trainer_id' => $trainer->id, 'status' => $status]);

        return $trainer;
    }

    // 오늘 시작한 10회 이용권 (살아 있는 PT 이용권)
    private function giveAlivePtTicket(CenterUser $centerUser): PtTicket
    {
        return PtTicket::factory()->create(['center_user_id' => $centerUser->id, 'trainer_id' => $this->kimMinsu->id]);
    }

    private function userJson(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->user)->json($method, $uri, $data);
    }

    private function trainerJson(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->kimMinsu)->json($method, $uri, $data);
    }

    private function ownerJson(string $method, string $uri, array $data = [])
    {
        return $this->actingAs($this->owner)->json($method, $uri, $data);
    }

    // 회원 이지훈 소식 목록의 글 id 순서
    private function getUserIds(array $filters = []): array
    {
        return collect($this->userJson('get', '/api/notices', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // 트레이너 김민수 헬스장 소식 목록의 글 id 순서
    private function getTrainerIds(array $filters = []): array
    {
        return collect($this->trainerJson('get', '/api/trainer/notices', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // 대표 박지훈 공지 이벤트 목록의 글 id 순서
    private function getOwnerIds(array $filters = []): array
    {
        return collect($this->ownerJson('get', '/api/owner/notices', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();
    }

    // 대표 목록의 그 글 행
    private function getOwnerRow(Notice $notice): array
    {
        return collect($this->ownerJson('get', '/api/owner/notices', ['per_page' => 100])->assertStatus(200)->json('data'))->firstWhere('id', $notice->id);
    }

    private function getSummary(): array
    {
        return $this->ownerJson('get', '/api/owner/notices/summary')->assertStatus(200)->json('data');
    }

    // 대표 작성, 수정 폼 값. 기본은 푸시 없이 바로 게시하는 전체 회원 공지다
    private function noticeForm(array $data = []): array
    {
        return [
            'type' => NoticeType::NOTICE,
            'title' => '5월 휴무 안내 (어린이날)',
            'description' => '<p>안녕하세요, 스트롱핏 강남점입니다.</p>',
            'status' => NoticeStatus::PUBLISHED,
            'is_banner' => 0,
            'is_push' => 0,
            'audiences' => [NoticeAudience::ALL],
            ...$data,
        ];
    }

    private function storeNotice(array $data = [])
    {
        return $this->ownerJson('post', '/api/owner/notices', $this->noticeForm($data));
    }

    private function updateNotice(Notice $notice, array $data = [])
    {
        return $this->ownerJson('patch', "/api/owner/notices/{$notice->id}", $this->noticeForm($data));
    }

    // 그 글을 가리키는 게시 알림의 받는 계정 [계정 종류, id] (계정 종류, id 순)
    private function getNotifiedAccounts(int $noticeId): array
    {
        return Notification::query()
            ->where('notifiable_type', 'notice')
            ->where('notifiable_id', $noticeId)
            ->orderBy('account_type')
            ->orderBy('account_id')
            ->get()
            ->map(fn (Notification $notification) => [$notification->account_type, $notification->account_id])
            ->all();
    }

    // ─────────────────────────────────────────────────────────────
    // 회원 소식과 게시글
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_자기_센터의_게시중인_글_목록을_조회할_수_있다()
    {
        // 게시 시각 역순, 같으면 id 역순이다
        $older = $this->createNotice(['published_at' => '2026-05-01 09:00:00']);
        $newer = $this->createNotice(['published_at' => '2026-05-19 09:00:00']);
        $sameTimeFirst = $this->createNotice(['published_at' => '2026-05-10 09:00:00']);
        $sameTimeSecond = $this->createNotice(['published_at' => '2026-05-10 09:00:00']);

        $response = $this->userJson('get', '/api/notices')->assertStatus(200);

        $this->assertEquals([$newer->id, $sameTimeSecond->id, $sameTimeFirst->id, $older->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.per_page', 10)->assertJsonPath('meta.total', 4);

        // 공지사항, 이벤트 탭은 무한 스크롤로 다음 페이지를 받는다
        $this->assertEquals([$sameTimeFirst->id, $older->id], $this->getUserIds(['per_page' => 2, 'page' => 2]));

        // 지금 센터가 없으면 볼 수 없다
        $this->user->update(['center_id' => null]);
        $this->userJson('get', '/api/notices')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_선택한_헬스장이_없으면_소식을_볼_수_없다()
    {
        $this->createNotice();

        // 지금 센터가 없거나, 지금 센터(역삼점)에 명부 행이 없다
        foreach ([null, $this->yeoksam->id] as $centerId) {
            $this->user->update(['center_id' => $centerId]);

            $this->userJson('get', '/api/notices')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_분류와_개수로_목록을_조회할_수_있다()
    {
        // 공지 3개, 이벤트 2개 (03 회원앱 홈 공지 2행, 소식 전체 탭 공지 3개, 이벤트 2개)
        $notices = collect(['2026-05-17', '2026-05-18', '2026-05-19'])->map(fn (string $date) => $this->createNotice(['published_at' => "{$date} 09:00:00"]));
        $events = collect(['2026-05-18', '2026-05-19'])->map(fn (string $date) => Notice::factory()->event()->create([
            'center_id' => $this->gangnam->id,
            'published_at' => "{$date} 10:00:00",
        ]));

        $response = $this->userJson('get', '/api/notices', ['type' => NoticeType::NOTICE, 'per_page' => 2])->assertStatus(200);

        // 공지 가운데 게시 시각이 늦은 2개만 온다
        $this->assertEquals([$notices[2]->id, $notices[1]->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals([NoticeType::NOTICE, NoticeType::NOTICE], collect($response->json('data'))->pluck('type')->all());
        $response->assertJsonPath('meta.total', 3);

        $this->assertEquals($notices->reverse()->pluck('id')->values()->all(), $this->getUserIds(['type' => NoticeType::NOTICE, 'per_page' => 3]));
        $this->assertEquals([$events[1]->id, $events[0]->id], $this->getUserIds(['type' => NoticeType::EVENT, 'per_page' => 2]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_상단_배너_글만_조회할_수_있다()
    {
        $noticeBanner = $this->createNotice(['is_banner' => 1, 'published_at' => '2026-05-19 09:00:00']);
        $eventBanner = Notice::factory()->event()->banner()->create(['center_id' => $this->gangnam->id, 'published_at' => '2026-05-18 09:00:00']);
        $notice = $this->createNotice(['published_at' => '2026-05-19 12:00:00']);
        $event = Notice::factory()->event()->create(['center_id' => $this->gangnam->id, 'published_at' => '2026-05-19 13:00:00']);

        $this->assertEquals([$noticeBanner->id, $eventBanner->id], $this->getUserIds(['is_banner' => 1]));

        // type=EVENT 를 더하면 이벤트 배너만 온다 (이벤트 탭 배너)
        $this->assertEquals([$eventBanner->id], $this->getUserIds(['is_banner' => 1, 'type' => NoticeType::EVENT]));

        // 0 이면 배너가 아닌 글만 온다
        $this->assertEquals([$event->id, $notice->id], $this->getUserIds(['is_banner' => 0]));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_제목으로_검색할_수_있다()
    {
        $holiday = $this->createNotice(['title' => '5월 휴무 안내 (어린이날)']);
        $this->createNotice(['title' => '락커룸 정기 청소 일정']);

        $this->assertEquals([$holiday->id], $this->getUserIds(['word' => '휴무']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_임시저장_예약_종료된_글을_목록에서_볼_수_없다()
    {
        Notice::factory()->draft()->create(['center_id' => $this->gangnam->id]);
        Notice::factory()->scheduledAt(now()->addMinute())->create(['center_id' => $this->gangnam->id]);
        Notice::factory()->ended()->create(['center_id' => $this->gangnam->id]);
        // 기간 끝 당일과 지금 게시한 글은 게시중이다
        $endsToday = $this->createNotice(['ended_on' => '2026-05-20']);
        $publishedNow = $this->createNotice(['published_at' => '2026-05-20 10:00:00']);

        $this->assertEquals([$publishedNow->id, $endsToday->id], $this->getUserIds());

        // 기간 끝 당일은 23:59:59 까지 게시중이고 다음 날부터 종료다 (정해야할것 13-B)
        $this->travelTo(Carbon::parse('2026-05-20 23:59:59'));
        $this->assertContains($endsToday->id, $this->getUserIds());

        $this->travelTo(Carbon::parse('2026-05-21 00:00:00'));
        $this->assertNotContains($endsToday->id, $this->getUserIds());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_다른_센터_글을_목록에서_볼_수_없다()
    {
        $gangnamNotice = $this->createNotice();
        $this->createNotice([], $this->yeoksam);
        $seolleungNotice = $this->createNotice([], $this->seolleung);
        $deleted = $this->createNotice();
        $deleted->delete();

        // 다른 센터 글과 지운 글은 오지 않는다
        $this->assertEquals([$gangnamNotice->id], $this->getUserIds());

        // 선릉점 명부 행도 있는 회원이 헬스장을 선릉점으로 바꾸면 바꾸기 전 센터(강남점) 글은 오지 않는다 (users.center_id 기준)
        CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]);
        $this->user->update(['center_id' => $this->seolleung->id]);

        $this->assertEquals([$seolleungNotice->id], $this->getUserIds());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_노출_대상에_맞는_글만_볼_수_있다()
    {
        $all = $this->createNotice(['audiences' => [NoticeAudience::ALL]]);
        $pt = $this->createNotice(['audiences' => [NoticeAudience::PT]]);
        $membership = $this->createNotice(['audiences' => [NoticeAudience::MEMBERSHIP]]);
        $this->createNotice(['audiences' => [NoticeAudience::TRAINER]]);
        $ptOrMembership = $this->createNotice(['audiences' => [NoticeAudience::PT, NoticeAudience::MEMBERSHIP]]);

        // 이용권, 회원권이 없으면 ALL 글만 온다. TRAINER 만 고른 글은 회원에게 오지 않는다
        $this->assertEqualsCanonicalizing([$all->id], $this->getUserIds());

        // 기간이 끝났거나, 환불했거나, 시작 전인 이용권과 회원권만 있으면 PT, MEMBERSHIP 글이 오지 않는다. 다른 센터 명부 행의 이용권도 세지 않는다
        PtTicket::factory()->expired()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        PtTicket::factory()->refunded()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        PtTicket::factory()->notStarted()->create(['center_user_id' => $this->leeJihoon->id, 'trainer_id' => $this->kimMinsu->id]);
        Membership::factory()->expired()->create(['center_user_id' => $this->leeJihoon->id]);
        Membership::factory()->refunded()->create(['center_user_id' => $this->leeJihoon->id]);
        $this->giveAlivePtTicket(CenterUser::factory()->create(['center_id' => $this->seolleung->id, 'user_id' => $this->user->id]));

        $this->assertEqualsCanonicalizing([$all->id], $this->getUserIds());

        // 살아 있는 PT 이용권이 있으면 PT 글과 [PT, MEMBERSHIP] 글이 온다
        $alivePtTicket = $this->giveAlivePtTicket($this->leeJihoon);

        $this->assertEqualsCanonicalizing([$all->id, $pt->id, $ptOrMembership->id], $this->getUserIds());

        // 살아 있는 회원권만 있으면 MEMBERSHIP 글과 [PT, MEMBERSHIP] 글이 온다 (둘 중 하나만 있어도 온다)
        $alivePtTicket->delete();
        Membership::factory()->create(['center_user_id' => $this->leeJihoon->id]);

        $this->assertEqualsCanonicalizing([$all->id, $membership->id, $ptOrMembership->id], $this->getUserIds());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_게시글_상세를_조회할_수_있다()
    {
        $notice = $this->createNotice([
            'title' => '5월 휴무 안내 (어린이날)',
            'description' => '<p>안녕하세요, 스트롱핏 강남점입니다.</p><p>5월 5일 어린이날은 정상 휴무입니다.</p>',
            'published_at' => '2026-05-01 09:00:00',
        ]);

        $this->userJson('get', "/api/notices/{$notice->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $notice->id)
            ->assertJsonPath('data.type', NoticeType::NOTICE)
            ->assertJsonPath('data.title', '5월 휴무 안내 (어린이날)')
            ->assertJsonPath('data.description', '<p>안녕하세요, 스트롱핏 강남점입니다.</p><p>5월 5일 어린이날은 정상 휴무입니다.</p>')
            ->assertJsonPath('data.published_at', '2026-05-01 09:00:00')
            ->assertJsonPath('data.status', NoticeStatus::PUBLISHED)
            ->assertJsonPath('data.imgs', []);

        // 지금 센터의 명부 행이 없으면 볼 수 없다
        $this->user->update(['center_id' => $this->yeoksam->id]);
        $this->userJson('get', "/api/notices/{$notice->id}")->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        // 지운 글은 라우트 모델 바인딩이 404 를 낸다
        $this->user->update(['center_id' => $this->gangnam->id]);
        $notice->delete();
        $this->userJson('get', "/api/notices/{$notice->id}")->assertStatus(404);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_볼_수_없는_게시글_상세를_조회할_수_없다()
    {
        $notices = [
            '다른 센터 글' => $this->createNotice([], $this->seolleung),
            '임시저장 글' => Notice::factory()->draft()->create(['center_id' => $this->gangnam->id]),
            '예약 글' => Notice::factory()->scheduledAt(now()->addDay())->create(['center_id' => $this->gangnam->id]),
            '종료 글' => Notice::factory()->ended()->create(['center_id' => $this->gangnam->id]),
            'PT 회원만 글 (PT 이용권 없는 회원)' => $this->createNotice(['audiences' => [NoticeAudience::PT]]),
        ];

        foreach ($notices as $label => $notice) {
            $this->userJson('get', "/api/notices/{$notice->id}")->assertStatus(403)->assertJsonPath('message', '볼 수 없는 게시글입니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_게시글_조회수를_올릴_수_있다()
    {
        $notice = $this->createNotice();

        // 상세 조회(GET)만으로는 조회수가 오르지 않는다
        $this->userJson('get', "/api/notices/{$notice->id}")->assertStatus(200);
        $this->assertEquals(0, NoticeView::query()->count());

        $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(200);

        $view = NoticeView::query()->sole();
        $this->assertEquals([$notice->id, 'user', $this->user->id, '2026-05-20'], [$view->notice_id, $view->account_type, $view->account_id, $view->viewed_on]);

        // 대표 목록의 view_count 가 1 오른다
        $this->assertSame(1, $this->getOwnerRow($notice)['view_count']);

        // 지금 센터의 명부 행이 없으면 올릴 수 없다
        $this->user->update(['center_id' => null]);
        $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_같은_글을_하루에_한_번만_조회수에_더한다()
    {
        $notice = $this->createNotice(['audiences' => [NoticeAudience::ALL, NoticeAudience::TRAINER]]);

        // 같은 날 두 번 부르면 1행이다
        $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(200);
        $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(200);
        $this->assertEquals(1, NoticeView::query()->count());

        // 날짜를 다음 날로 옮기면 2행이 된다
        $this->travelTo(Carbon::parse('2026-05-21 09:00:00'));
        $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(200);
        $this->assertEquals(['2026-05-20', '2026-05-21'], NoticeView::query()->orderBy('viewed_on')->pluck('viewed_on')->all());

        // 다른 회원은 따로 센다
        $kimMinji = $this->createCenterUser('김민지');
        $this->actingAs($kimMinji->user)->json('post', "/api/notices/{$notice->id}/view")->assertStatus(200);
        $this->assertEquals(3, NoticeView::query()->count());

        // id 가 같은 트레이너가 트레이너 조회수 API 로 불러도 따로 센다 (account_type 이 다르다)
        $this->assertEquals($this->user->id, $this->kimMinsu->id);
        $this->trainerJson('post', "/api/trainer/notices/{$notice->id}/view")->assertStatus(200);

        $this->assertEquals(
            [['trainer', $this->kimMinsu->id], ['user', $this->user->id], ['user', $kimMinji->user_id]],
            NoticeView::query()->where('viewed_on', '2026-05-21')->orderBy('account_type')->orderBy('account_id')->get()
                ->map(fn (NoticeView $view) => [$view->account_type, $view->account_id])->all()
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_볼_수_없는_게시글의_조회수를_올릴_수_없다()
    {
        // 임시저장 글과 다른 센터 글
        $draft = Notice::factory()->draft()->create(['center_id' => $this->gangnam->id]);
        $seolleungNotice = $this->createNotice([], $this->seolleung);

        foreach ([$draft, $seolleungNotice] as $notice) {
            $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(403)->assertJsonPath('message', '볼 수 없는 게시글입니다.');
        }

        $this->assertEquals(0, NoticeView::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_조회수_요청을_1분에_정해진_횟수까지만_보낼_수_있다()
    {
        $notice = $this->createNotice(['audiences' => [NoticeAudience::ALL, NoticeAudience::TRAINER]]);

        for ($i = 0; $i < RouteServiceProvider::VIEW_REQUESTS_PER_MINUTE; $i++) {
            $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(200);
        }

        // 화면 뒤에서 부르는 요청이라 안내 문구 없이 429 로 거절한다. 트레이너 조회수 API 도 같은 IP 한도(view)를 쓴다
        $this->userJson('post', "/api/notices/{$notice->id}/view")->assertStatus(429);
        $this->trainerJson('post', "/api/trainer/notices/{$notice->id}/view")->assertStatus(429);
        $this->assertEquals(1, NoticeView::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_소식_API_를_쓸_수_없다()
    {
        // 트레이너 토큰은 회원 API 의 user 가드에서 통하지 않는다
        $this->actingAs($this->kimMinsu)->json('get', '/api/notices')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    // ─────────────────────────────────────────────────────────────
    // 트레이너 헬스장 소식과 게시글
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_지금_센터의_트레이너_대상_글_목록을_조회할_수_있다()
    {
        $trainerOnly = $this->createNotice(['title' => '주차장 만차 시 인근 공영주차장 이용 안내', 'audiences' => [NoticeAudience::TRAINER], 'published_at' => '2026-05-06 09:00:00']);
        $allAndTrainer = $this->createNotice(['audiences' => [NoticeAudience::ALL, NoticeAudience::TRAINER], 'published_at' => '2026-05-19 09:00:00']);
        $event = Notice::factory()->event()->create(['center_id' => $this->gangnam->id, 'audiences' => [NoticeAudience::TRAINER], 'published_at' => '2026-05-18 09:00:00']);
        $banner = Notice::factory()->event()->banner()->create(['center_id' => $this->gangnam->id, 'audiences' => [NoticeAudience::TRAINER], 'published_at' => '2026-05-17 09:00:00']);

        $response = $this->trainerJson('get', '/api/trainer/notices')->assertStatus(200);

        // 정렬과 페이지는 회원과 같다 (게시 시각 역순)
        $this->assertEquals([$allAndTrainer->id, $event->id, $banner->id, $trainerOnly->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.per_page', 10);
        $this->assertEquals([$banner->id, $trainerOnly->id], $this->getTrainerIds(['per_page' => 2, 'page' => 2]));

        // 분류, 상단 배너, 제목 검색어 조건도 회원과 같다
        $this->assertEquals([$event->id, $banner->id], $this->getTrainerIds(['type' => NoticeType::EVENT]));
        $this->assertEquals([$banner->id], $this->getTrainerIds(['is_banner' => 1]));
        $this->assertEquals([$trainerOnly->id], $this->getTrainerIds(['word' => '주차장']));

        // 지금 센터가 없으면 볼 수 없다
        $this->kimMinsu->update(['center_id' => null]);
        $this->trainerJson('get', '/api/trainer/notices')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_선택한_헬스장이_없으면_소식을_볼_수_없다()
    {
        $this->createNotice(['audiences' => [NoticeAudience::TRAINER]]);

        // trainers.center_id 가 null 인 트레이너
        $this->kimMinsu->update(['center_id' => null]);
        $this->trainerJson('get', '/api/trainer/notices')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        // 지금 센터에서 퇴사(RESIGNED)한 트레이너
        $this->kimMinsu->update(['center_id' => $this->gangnam->id]);
        CenterTrainer::query()->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::RESIGNED]);
        $this->trainerJson('get', '/api/trainer/notices')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');

        // 그 센터 소속이 없는 트레이너
        $this->kimMinsu->update(['center_id' => $this->yeoksam->id]);
        $this->trainerJson('get', '/api/trainer/notices')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_전체_회원과_트레이너_대상이_아닌_글을_볼_수_없다()
    {
        $allOnly = $this->createNotice(['audiences' => [NoticeAudience::ALL], 'published_at' => '2026-05-01 09:00:00']);
        $this->createNotice(['audiences' => [NoticeAudience::PT]]);
        $this->createNotice(['audiences' => [NoticeAudience::MEMBERSHIP]]);
        $allAndTrainer = $this->createNotice(['audiences' => [NoticeAudience::ALL, NoticeAudience::TRAINER]]);

        // 근무하는 다른 센터(선릉점) 글, 임시저장, 예약, 종료 글도 오지 않는다
        CenterTrainer::factory()->create(['center_id' => $this->seolleung->id, 'trainer_id' => $this->kimMinsu->id]);
        $this->createNotice(['audiences' => [NoticeAudience::TRAINER]], $this->seolleung);
        Notice::factory()->draft()->create(['center_id' => $this->gangnam->id, 'audiences' => [NoticeAudience::TRAINER]]);
        Notice::factory()->scheduledAt(now()->addDay())->create(['center_id' => $this->gangnam->id, 'audiences' => [NoticeAudience::TRAINER]]);
        Notice::factory()->ended()->create(['center_id' => $this->gangnam->id, 'audiences' => [NoticeAudience::TRAINER]]);

        $this->assertEquals([$allAndTrainer->id, $allOnly->id], $this->getTrainerIds());
        $this->trainerJson('get', "/api/trainer/notices/{$allOnly->id}")->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_게시글_상세를_조회할_수_있다()
    {
        $notice = $this->createNotice(['title' => '주차장 만차 시 인근 공영주차장 이용 안내', 'audiences' => [NoticeAudience::TRAINER]]);

        $this->trainerJson('get', "/api/trainer/notices/{$notice->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $notice->id)
            ->assertJsonPath('data.title', '주차장 만차 시 인근 공영주차장 이용 안내')
            ->assertJsonPath('data.status', NoticeStatus::PUBLISHED);

        // 지금 센터가 없으면 볼 수 없다
        $this->kimMinsu->update(['center_id' => null]);
        $this->trainerJson('get', "/api/trainer/notices/{$notice->id}")->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_볼_수_없는_게시글_상세를_조회할_수_없다()
    {
        $notices = [
            'PT 회원만 글' => $this->createNotice(['audiences' => [NoticeAudience::PT]]),
            '다른 센터 글' => $this->createNotice(['audiences' => [NoticeAudience::TRAINER]], $this->seolleung),
            '임시저장 글' => Notice::factory()->draft()->create(['center_id' => $this->gangnam->id, 'audiences' => [NoticeAudience::TRAINER]]),
        ];

        foreach ($notices as $label => $notice) {
            $this->trainerJson('get', "/api/trainer/notices/{$notice->id}")->assertStatus(403)->assertJsonPath('message', '볼 수 없는 게시글입니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_게시글_조회수를_올릴_수_있다()
    {
        $notice = $this->createNotice(['audiences' => [NoticeAudience::TRAINER]]);

        // 회원과 같이 같은 날 두 번 불러도 1행이다
        $this->trainerJson('post', "/api/trainer/notices/{$notice->id}/view")->assertStatus(200);
        $this->trainerJson('post', "/api/trainer/notices/{$notice->id}/view")->assertStatus(200);

        $view = NoticeView::query()->sole();
        $this->assertEquals([$notice->id, 'trainer', $this->kimMinsu->id, '2026-05-20'], [$view->notice_id, $view->account_type, $view->account_id, $view->viewed_on]);
        $this->assertSame(1, $this->getOwnerRow($notice)['view_count']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_볼_수_없는_게시글의_조회수를_올릴_수_없다()
    {
        // PT 회원만 글과 다른 센터 글
        $ptOnly = $this->createNotice(['audiences' => [NoticeAudience::PT]]);
        $seolleungNotice = $this->createNotice(['audiences' => [NoticeAudience::TRAINER]], $this->seolleung);

        foreach ([$ptOnly, $seolleungNotice] as $notice) {
            $this->trainerJson('post', "/api/trainer/notices/{$notice->id}/view")->assertStatus(403)->assertJsonPath('message', '볼 수 없는 게시글입니다.');
        }

        $this->assertEquals(0, NoticeView::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_트레이너_소식_API_를_쓸_수_없다()
    {
        $this->userJson('get', '/api/trainer/notices')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    // ─────────────────────────────────────────────────────────────
    // 대표 숫자 카드와 목록
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글_숫자를_조회할_수_있다()
    {
        $publishedNotice = $this->createNotice(['published_at' => '2026-05-19 09:00:00', 'created_at' => '2026-05-19 09:00:00']);
        $publishedEvent = Notice::factory()->event()->create(['center_id' => $this->gangnam->id, 'published_at' => '2026-04-25 09:00:00', 'created_at' => '2026-04-25 09:00:00']);
        Notice::factory()->event()->scheduledAt(Carbon::parse('2026-06-01 09:00:00'))->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-05-10 09:00:00']);
        Notice::factory()->draft()->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-04-28 09:00:00']);
        $ended = Notice::factory()->event()->ended()->create(['center_id' => $this->gangnam->id, 'published_at' => '2026-05-01 09:00:00', 'created_at' => '2026-05-01 09:00:00']);
        $deleted = $this->createNotice(['published_at' => '2026-04-29 09:00:00', 'created_at' => '2026-04-29 09:00:00']);
        // 다른 센터 글과 조회는 세지 않는다
        $seolleungNotice = $this->createNotice(['created_at' => '2026-05-15 09:00:00'], $this->seolleung);

        $viewOn = fn (Notice $notice, string $date, int $count = 1) => NoticeView::factory()->count($count)->for($notice)->viewedOn($date)->create();
        $viewOn($publishedNotice, '2026-05-19', 2);
        $viewOn($publishedNotice, '2026-05-20');
        $viewOn($publishedEvent, '2026-04-30', 2);
        $viewOn($publishedEvent, '2026-05-01');
        $viewOn($ended, '2026-05-02');
        // 지운 글의 조회도 센다
        $viewOn($deleted, '2026-04-29');
        $viewOn($deleted, '2026-05-16');
        $deleted->delete();
        // 두 달 전 조회는 어느 쪽에도 들지 않는다
        $viewOn($publishedEvent, '2026-03-31');
        $viewOn($seolleungNotice, '2026-05-20', 5);
        $viewOn($seolleungNotice, '2026-04-20', 5);

        $this->assertEquals([
            'total_count' => 5,
            // 이번 달에 쓴 글 (게시중 1, 예약 1, 종료 1)
            'this_month_count' => 3,
            'published_count' => 2,
            'scheduled_count' => 1,
            // 분류 탭 건수는 임시저장도 센다
            'notice_count' => 2,
            'event_count' => 3,
            'draft_count' => 1,
            'this_month_view_count' => 6,
            'last_month_view_count' => 3,
        ], $this->getSummary());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_게시글_목록을_조회할_수_있다()
    {
        // 지금 센터 글 전체 (임시저장, 예약, 종료 포함). 최신순(작성 시각 역순)이다
        $published = $this->createNotice(['created_at' => '2026-05-20 09:00:00']);
        $draft = Notice::factory()->draft()->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-05-19 09:00:00']);
        $scheduled = Notice::factory()->scheduledAt(now()->addDay())->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-05-18 09:00:00']);
        $ended = Notice::factory()->ended()->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-05-17 09:00:00']);
        // 대표가 가진 다른 지점, 다른 대표 센터의 글은 오지 않는다
        $this->createNotice(['created_at' => '2026-05-20 09:30:00'], $this->yeoksam);
        $this->createNotice(['created_at' => '2026-05-20 09:30:00'], $this->seolleung);

        $response = $this->ownerJson('get', '/api/owner/notices')->assertStatus(200);

        $this->assertEquals([$published->id, $draft->id, $scheduled->id, $ended->id], collect($response->json('data'))->pluck('id')->all());
        $this->assertEquals([NoticeStatus::PUBLISHED, NoticeStatus::DRAFT, NoticeStatus::SCHEDULED, NoticeStatus::ENDED], collect($response->json('data'))->pluck('status')->all());

        // 작성자와 조회수를 같이 싣는다
        $response->assertJsonPath('data.0.owner.name', '박지훈')->assertJsonPath('data.0.view_count', 0);

        // 응답 meta 의 from, to, total 이 "1 - 2 / 4 건" 이고 마지막 페이지는 last_page 다
        $this->ownerJson('get', '/api/owner/notices', ['per_page' => 2])
            ->assertStatus(200)
            ->assertJsonPath('meta.from', 1)
            ->assertJsonPath('meta.to', 2)
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.last_page', 2);

        // owners.center_id 가 비었거나 내 지점이 아니면 지금 센터가 없다 (Owner::currentCenterQuery)
        foreach ([null, $this->seolleung->id] as $centerId) {
            $this->owner->update(['center_id' => $centerId]);

            $this->ownerJson('get', '/api/owner/notices')->assertStatus(403)->assertJsonPath('message', '선택한 헬스장이 없습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_분류와_상태와_제목으로_목록을_거를_수_있다()
    {
        $publishedNotice = $this->createNotice(['title' => '샤워실 온수 공급 시간 변경 안내', 'created_at' => '2026-05-20 09:00:00']);
        $draftNotice = Notice::factory()->draft()->create(['center_id' => $this->gangnam->id, 'title' => '개인정보 처리방침 개정 안내', 'created_at' => '2026-05-19 09:00:00']);
        $scheduledEvent = Notice::factory()->event()->scheduledAt(now()->addDays(12))->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-05-18 09:00:00']);
        $endedEvent = Notice::factory()->event()->ended()->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-05-17 09:00:00']);
        $publishedEvent = Notice::factory()->event()->create(['center_id' => $this->gangnam->id, 'title' => '여름맞이 PT 이벤트', 'created_at' => '2026-05-16 09:00:00']);

        // type=NOTICE 는 공지만 (임시저장 포함)
        $this->assertEquals([$publishedNotice->id, $draftNotice->id], $this->getOwnerIds(['type' => NoticeType::NOTICE]));
        $this->assertEquals([$scheduledEvent->id, $endedEvent->id, $publishedEvent->id], $this->getOwnerIds(['type' => NoticeType::EVENT]));

        // 상태는 각 스코프대로다. 임시저장 탭은 status=DRAFT 다
        $this->assertEquals([$draftNotice->id], $this->getOwnerIds(['status' => NoticeStatus::DRAFT]));
        $this->assertEquals([$scheduledEvent->id], $this->getOwnerIds(['status' => NoticeStatus::SCHEDULED]));
        $this->assertEquals([$endedEvent->id], $this->getOwnerIds(['status' => NoticeStatus::ENDED]));
        $this->assertEquals([$publishedNotice->id, $publishedEvent->id], $this->getOwnerIds(['status' => NoticeStatus::PUBLISHED]));

        // 제목 검색과 함께 거른다
        $this->assertEquals([$publishedNotice->id], $this->getOwnerIds(['word' => '샤워실']));
        $this->assertEquals([$publishedEvent->id], $this->getOwnerIds(['type' => NoticeType::EVENT, 'status' => NoticeStatus::PUBLISHED]));

        foreach ([['type' => 'NEWS'], ['status' => 'CANCELED']] as $filters) {
            $this->ownerJson('get', '/api/owner/notices', $filters)->assertStatus(422)->assertJsonValidationErrors(array_key_first($filters));
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 대표 작성
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글을_바로_게시할_수_있다()
    {
        $response = $this->storeNotice([
            'type' => NoticeType::EVENT,
            'title' => '여름맞이 PT 10회 이벤트',
            'description' => '<p>PT 10회 등록 시 2회 추가 증정</p>',
            // 게시중은 보낸 게시 시각을 쓰지 않고 지금으로 둔다
            'published_at' => '2026-05-01 09:00:00',
            'started_on' => '2026-05-18',
            'ended_on' => '2026-06-30',
            'is_banner' => 1,
            'audiences' => [NoticeAudience::PT, NoticeAudience::MEMBERSHIP],
        ])->assertStatus(200);

        $response->assertJsonPath('data.center_id', $this->gangnam->id)
            ->assertJsonPath('data.type', NoticeType::EVENT)
            ->assertJsonPath('data.title', '여름맞이 PT 10회 이벤트')
            ->assertJsonPath('data.status', NoticeStatus::PUBLISHED)
            ->assertJsonPath('data.published_at', '2026-05-20 10:00:00')
            ->assertJsonPath('data.started_on', '2026-05-18')
            ->assertJsonPath('data.ended_on', '2026-06-30')
            ->assertJsonPath('data.is_banner', 1)
            ->assertJsonPath('data.audiences', [NoticeAudience::PT, NoticeAudience::MEMBERSHIP]);

        // 작성자는 로그인한 대표다. 대표 id 는 회원, 트레이너, 관리자 id 와 달라 다른 계정 id 가 들어가면 드러난다. status 는 컬럼이 아니라 저장하지 않는다
        $this->assertNotContains($this->owner->id, [$this->user->id, $this->kimMinsu->id, $this->admin->id]);
        $this->assertDatabaseHas('notices', [
            'id' => $response->json('data.id'),
            'center_id' => $this->gangnam->id,
            'owner_id' => $this->owner->id,
            'published_at' => '2026-05-20 10:00:00',
        ]);
        $this->assertContains($response->json('data.id'), $this->getOwnerIds());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글을_예약해서_등록할_수_있다()
    {
        $response = $this->storeNotice(['status' => NoticeStatus::SCHEDULED, 'published_at' => '2026-05-21 09:00:00'])
            ->assertStatus(200)
            ->assertJsonPath('data.published_at', '2026-05-21 09:00:00')
            ->assertJsonPath('data.status', NoticeStatus::SCHEDULED);
        $noticeId = $response->json('data.id');

        $this->assertNotContains($noticeId, $this->getUserIds());

        // 그 시각 뒤로 옮기면 서버 작업 없이 회원 목록에 나오고 status 는 PUBLISHED 다
        $this->travelTo(Carbon::parse('2026-05-21 09:00:00'));

        $this->assertContains($noticeId, $this->getUserIds());
        $this->ownerJson('get', "/api/owner/notices/{$noticeId}")->assertStatus(200)->assertJsonPath('data.status', NoticeStatus::PUBLISHED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지난_시각으로_예약할_수_없다()
    {
        // 한 시간 전, 지금과 같은 시각은 막는다
        foreach (['2026-05-20 09:00:00', '2026-05-20 10:00:00'] as $publishedAt) {
            $this->storeNotice(['status' => NoticeStatus::SCHEDULED, 'published_at' => $publishedAt])
                ->assertStatus(403)
                ->assertJsonPath('message', '예약 시각은 지금 이후여야 합니다.');
        }

        // 예약인데 발행 시각이 없으면 422
        $this->storeNotice(['status' => NoticeStatus::SCHEDULED])->assertStatus(422)->assertJsonValidationErrors('published_at');

        $this->assertEquals(0, Notice::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글을_임시저장할_수_있다()
    {
        $response = $this->storeNotice([
            'status' => NoticeStatus::DRAFT,
            'description' => null,
            'audiences' => [NoticeAudience::ALL, NoticeAudience::TRAINER],
        ])->assertStatus(200);

        $response->assertJsonPath('data.published_at', null)
            ->assertJsonPath('data.description', null)
            ->assertJsonPath('data.status', NoticeStatus::DRAFT);

        // 회원, 트레이너 목록에 나오지 않는다
        $this->assertNotContains($response->json('data.id'), $this->getUserIds());
        $this->assertNotContains($response->json('data.id'), $this->getTrainerIds());

        // 게시중, 예약은 본문이 있어야 한다 (빈 글자는 null 로 온다)
        foreach ([null, ''] as $description) {
            $this->storeNotice(['status' => NoticeStatus::PUBLISHED, 'description' => $description])->assertStatus(422)->assertJsonValidationErrors('description');
        }

        $this->assertEquals(1, Notice::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상단_배너를_3개_넘게_켤_수_없다()
    {
        // 게시중 배너 2개와 예약 배너 1개가 있다
        $liveBanners = Notice::factory()->banner()->count(2)->create(['center_id' => $this->gangnam->id]);
        Notice::factory()->banner()->scheduledAt(now()->addDay())->create(['center_id' => $this->gangnam->id]);
        // 종료된 배너 글, 임시저장 배너 글, 다른 센터 배너 글은 세지 않는다
        Notice::factory()->banner()->ended()->create(['center_id' => $this->gangnam->id]);
        $draftBanner = Notice::factory()->banner()->draft()->create(['center_id' => $this->gangnam->id]);
        Notice::factory()->banner()->create(['center_id' => $this->yeoksam->id]);
        $noticeCount = Notice::query()->count();

        foreach ([[], ['status' => NoticeStatus::SCHEDULED, 'published_at' => '2026-05-21 09:00:00']] as $data) {
            $this->storeNotice(['is_banner' => 1, ...$data])->assertStatus(403)->assertJsonPath('message', '상단 배너는 최대 3개까지 노출할 수 있습니다.');
        }
        $this->assertEquals($noticeCount, Notice::query()->count());

        // 같은 때 임시저장으로 is_banner 1 을 보내면 저장된다
        $this->storeNotice(['is_banner' => 1, 'status' => NoticeStatus::DRAFT])->assertStatus(200)->assertJsonPath('data.is_banner', 1);

        // 수정할 때는 그 글 자신을 세지 않는다
        $this->updateNotice($liveBanners[0], ['is_banner' => 1, 'title' => '배너 제목 수정'])->assertStatus(200);

        // 다른 글을 배너로 켜거나 임시저장 배너를 게시하는 수정은 막는다
        $plain = $this->createNotice(['title' => '배너가 아닌 글']);
        $this->updateNotice($plain, ['is_banner' => 1])->assertStatus(403)->assertJsonPath('message', '상단 배너는 최대 3개까지 노출할 수 있습니다.');
        $this->updateNotice($draftBanner, ['is_banner' => 1])->assertStatus(403);
        $this->assertDatabaseHas('notices', ['id' => $plain->id, 'is_banner' => 0, 'title' => '배너가 아닌 글']);
        $this->assertDatabaseHas('notices', ['id' => $draftBanner->id, 'published_at' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_종료된_배너_글을_고칠_때는_배너_수에_막히지_않는다()
    {
        // 종료된 배너 글은 배너 수에 들지 않아, 살아 있는 배너가 3개여도 그 글의 내용은 고칠 수 있다
        Notice::factory()->banner()->count(3)->create(['center_id' => $this->gangnam->id]);
        $endedBanner = Notice::factory()->event()->banner()->ended()->create(['center_id' => $this->gangnam->id, 'published_at' => '2026-05-01 09:00:00']);

        $this->updateNotice($endedBanner, [
            'type' => NoticeType::EVENT,
            'title' => '4월 출석왕 이벤트 결과 발표',
            'is_banner' => 1,
            'ended_on' => '2026-05-19',
        ])->assertStatus(200)->assertJsonPath('data.status', NoticeStatus::ENDED);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_요청이_먼저_켠_배너까지_세어_3개를_넘지_않는다()
    {
        // 센터 행을 기다리는 사이 다른 요청이 세 번째 배너를 먼저 저장한 순서를 흉내 낸다 (실제 동시 요청은 SQLite 테스트 DB 로 재현되지 않는다)
        Notice::factory()->banner()->count(2)->create(['center_id' => $this->gangnam->id]);
        $this->changeWhenLocked($this->gangnam, fn () => Notice::factory()->banner()->create(['center_id' => $this->gangnam->id]));

        $this->storeNotice(['is_banner' => 1])->assertStatus(403)->assertJsonPath('message', '상단 배너는 최대 3개까지 노출할 수 있습니다.');

        $this->assertEquals(3, Notice::query()->where('is_banner', 1)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글을_저장할_때_센터_행을_잡은_뒤_게시글을_저장한다()
    {
        // 잠그는 순서는 센터, 공지다. 배너 수를 센터 행을 잡고 센다 (실제 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다)
        $storeLockOrder = $this->recordLockOrder([$this->gangnam], [Notice::class]);
        $this->storeNotice(['is_banner' => 1])->assertStatus(200);
        $this->assertEquals(['Center', 'new Notice'], $storeLockOrder->all());

        $notice = $this->createNotice();
        $updateLockOrder = $this->recordLockOrder([$this->gangnam, $notice]);
        $this->updateNotice($notice, ['is_banner' => 1])->assertStatus(200);
        $this->assertEquals(['Center', 'Notice'], $updateLockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미지를_5장까지_올릴_수_있다()
    {
        $images = collect(range(1, 5))->map(fn (int $number) => UploadedFile::fake()->image("notice{$number}.jpg"))->all();

        $data = $this->storeNotice(['imgs' => $images])->assertStatus(200)->json('data');

        $this->assertEquals(['notice1.jpg', 'notice2.jpg', 'notice3.jpg', 'notice4.jpg', 'notice5.jpg'], collect($data['imgs'])->pluck('name')->all());

        // 수정에서 남길 이미지는 받은 {id, name, url} 로, 새 이미지는 파일로 보낸다
        $notice = Notice::query()->findOrFail($data['id']);
        $keptImg = $data['imgs'][1];

        $updated = $this->updateNotice($notice, ['imgs' => [$keptImg, UploadedFile::fake()->image('added.png')]])->assertStatus(200)->json('data');

        $this->assertEquals(['notice2.jpg', 'added.png'], collect($updated['imgs'])->pluck('name')->all());
        $this->assertEquals($keptImg['id'], $updated['imgs'][0]['id']);
        $this->assertCount(2, $notice->fresh()->getMedia('imgs'));

        // 6장을 보내면 422 이고, 이미지가 아닌 파일은 받지 않는다
        $sixImages = collect(range(1, 6))->map(fn (int $number) => UploadedFile::fake()->image("notice{$number}.jpg"))->all();
        $this->storeNotice(['imgs' => $sixImages])->assertStatus(422)->assertJsonValidationErrors('imgs');
        $this->storeNotice(['imgs' => [UploadedFile::fake()->create('notice.php', 10, 'application/x-php')]])->assertStatus(422)->assertJsonValidationErrors('imgs.0');

        // 첨부 이미지 키가 빠진 저장은 이미지를 비운다 (작성 화면은 늘 첨부 이미지 전체를 보낸다)
        $this->assertEquals([], $this->updateNotice($notice)->assertStatus(200)->json('data.imgs'));
        $this->assertCount(0, $notice->fresh()->getMedia('imgs'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_형식이_틀린_값으로_게시글을_저장할_수_없다()
    {
        $cases = [
            'type' => ['type' => 'NEWS'],
            // 종료는 기간 끝으로 정해져 고르지 않는다
            'status' => ['status' => NoticeStatus::ENDED],
            'title' => ['title' => str_repeat('가', Notice::TITLE_MAX_LENGTH + 1)],
            'audiences' => ['audiences' => []],
            'audiences.0' => ['audiences' => ['USER']],
            'audiences.1' => ['audiences' => [NoticeAudience::ALL, NoticeAudience::ALL]],
            'ended_on' => ['started_on' => '2026-06-30', 'ended_on' => '2026-06-01'],
            'is_push' => ['is_push' => 'yes'],
            'published_at' => ['status' => NoticeStatus::SCHEDULED, 'published_at' => '다음 주'],
        ];

        foreach ($cases as $field => $data) {
            $this->storeNotice($data)->assertStatus(422)->assertJsonValidationErrors($field);
        }

        $this->assertEquals(0, Notice::query()->count());

        // 제목은 20자까지 받는다 (작성 화면 "0/20", 정해야할것 13-E)
        $this->storeNotice(['title' => str_repeat('가', Notice::TITLE_MAX_LENGTH)])->assertStatus(200);

        // 기간은 고르지 않아도 되고 끝 날짜만 넣어도 된다 (배너 "~ 5월 31일까지", 정해야할것 13-A)
        $this->storeNotice(['ended_on' => '2026-05-31'])->assertStatus(200)->assertJsonPath('data.started_on', null)->assertJsonPath('data.ended_on', '2026-05-31');
    }

    // ─────────────────────────────────────────────────────────────
    // 대표 상세, 수정, 삭제
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글_상세를_조회할_수_있다()
    {
        $notice = Notice::factory()->event()->create([
            'center_id' => $this->gangnam->id,
            'audiences' => [NoticeAudience::PT, NoticeAudience::TRAINER],
            'is_push' => 1,
            'started_on' => '2026-05-18',
            'ended_on' => '2026-06-30',
        ]);
        $notice->imgs()->syncMedia([UploadedFile::fake()->image('event.jpg')]);

        $data = $this->ownerJson('get', "/api/owner/notices/{$notice->id}")->assertStatus(200)->json('data');

        // 수정 폼에 채울 값 (첨부 이미지, 노출 대상, 푸시 알림 발송, 기간 포함)
        $this->assertEquals(
            [NoticeType::EVENT, [NoticeAudience::PT, NoticeAudience::TRAINER], 1, '2026-05-18', '2026-06-30', ['event.jpg']],
            [$data['type'], $data['audiences'], $data['is_push'], $data['started_on'], $data['ended_on'], collect($data['imgs'])->pluck('name')->all()]
        );

        // 임시저장 글도 연다
        $draft = Notice::factory()->draft()->create(['center_id' => $this->gangnam->id]);
        $this->ownerJson('get', "/api/owner/notices/{$draft->id}")->assertStatus(200)->assertJsonPath('data.status', NoticeStatus::DRAFT);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_게시글을_조회할_수_없다()
    {
        // 대표가 가진 다른 지점(지금 센터가 아닌 역삼점) 글도 막는다
        foreach ([$this->createNotice([], $this->yeoksam), $this->createNotice([], $this->seolleung)] as $notice) {
            $this->ownerJson('get', "/api/owner/notices/{$notice->id}")->assertStatus(403)->assertJsonPath('message', '자기 센터 게시글만 볼 수 있습니다.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글을_수정할_수_있다()
    {
        $notice = $this->createNotice(['title' => '샤워실 온수 공급 시간 변경 안내']);

        // 칸을 모두 바꾼다
        $this->updateNotice($notice, [
            'type' => NoticeType::EVENT,
            'title' => '여름맞이 특별 할인!',
            'description' => '<p>여름맞이 특별 할인</p>',
            'started_on' => '2026-05-18',
            'ended_on' => '2026-06-30',
            'is_banner' => 1,
            'audiences' => [NoticeAudience::PT],
        ])->assertStatus(200);

        $notice->refresh();
        $this->assertEquals(
            [NoticeType::EVENT, '여름맞이 특별 할인!', '<p>여름맞이 특별 할인</p>', '2026-05-18', '2026-06-30', 1, [NoticeAudience::PT]],
            [$notice->type, $notice->title, $notice->description, $notice->started_on, $notice->ended_on, $notice->is_banner, $notice->audiences]
        );

        // status SCHEDULED 는 요청 값이다
        $this->updateNotice($notice, ['status' => NoticeStatus::SCHEDULED, 'published_at' => '2026-05-25 09:00:00'])
            ->assertStatus(200)
            ->assertJsonPath('data.published_at', '2026-05-25 09:00:00')
            ->assertJsonPath('data.status', NoticeStatus::SCHEDULED);

        // 예약 글을 status PUBLISHED 로 고치면 지금 게시한다
        $this->updateNotice($notice)->assertStatus(200)->assertJsonPath('data.published_at', '2026-05-20 10:00:00');

        // status DRAFT 는 null 이다. 게시중 글을 임시저장으로 바꾸면 회원앱에서 빠진다
        $this->updateNotice($notice, ['status' => NoticeStatus::DRAFT])->assertStatus(200)->assertJsonPath('data.published_at', null);
        $this->assertNotContains($notice->id, $this->getUserIds());

        // 임시저장 글을 게시하면 지금 게시한다
        $this->travelTo(Carbon::parse('2026-05-20 11:00:00'));
        $this->updateNotice($notice)->assertStatus(200)->assertJsonPath('data.published_at', '2026-05-20 11:00:00');
        $this->assertContains($notice->id, $this->getUserIds());

        // 예약 시각, 배너 3개 조건은 작성과 같다. 작성자는 바뀌지 않는다
        $this->updateNotice($notice, ['status' => NoticeStatus::SCHEDULED, 'published_at' => '2026-05-20 10:00:00'])
            ->assertStatus(403)
            ->assertJsonPath('message', '예약 시각은 지금 이후여야 합니다.');
        $this->assertDatabaseHas('notices', ['id' => $notice->id, 'owner_id' => $this->owner->id, 'center_id' => $this->gangnam->id, 'published_at' => '2026-05-20 11:00:00']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_게시글을_수정할_수_없다()
    {
        foreach ([$this->createNotice(['title' => '역삼점 공지'], $this->yeoksam), $this->createNotice(['title' => '선릉점 공지'], $this->seolleung)] as $notice) {
            $this->updateNotice($notice, ['title' => '바꾼 제목'])->assertStatus(403)->assertJsonPath('message', '자기 센터 게시글만 수정할 수 있습니다.');

            $this->assertDatabaseHas('notices', ['id' => $notice->id, 'title' => $notice->title]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시중인_글을_수정해도_게시일이_바뀌지_않는다()
    {
        $notice = $this->createNotice(['published_at' => '2026-05-17 10:00:00']);

        // 사흘 전 게시한 글을 status PUBLISHED 로 제목만 바꿔 저장한다
        $this->updateNotice($notice, ['title' => '제목만 바꾼 공지'])
            ->assertStatus(200)
            ->assertJsonPath('data.title', '제목만 바꾼 공지')
            ->assertJsonPath('data.published_at', '2026-05-17 10:00:00');

        // 종료된 글을 고쳐도 게시일은 그대로다
        $ended = Notice::factory()->ended()->create(['center_id' => $this->gangnam->id, 'published_at' => '2026-05-01 09:00:00']);
        $this->updateNotice($ended, ['ended_on' => '2026-05-19'])->assertStatus(200)->assertJsonPath('data.published_at', '2026-05-01 09:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_게시글을_삭제할_수_있다()
    {
        $notice = $this->createNotice(['published_at' => '2026-04-20 09:00:00']);
        NoticeView::factory()->for($notice)->viewedOn('2026-04-30')->create();

        $this->ownerJson('delete', "/api/owner/notices/{$notice->id}")->assertStatus(200);

        // soft delete. 대표, 회원 목록에서 빠지고 회원 상세는 404 다
        $this->assertSoftDeleted('notices', ['id' => $notice->id]);
        $this->assertNotContains($notice->id, $this->getOwnerIds());
        $this->assertNotContains($notice->id, $this->getUserIds());
        $this->userJson('get', "/api/notices/{$notice->id}")->assertStatus(404);

        // 조회 기록은 남는다 (지난 달 조회수가 줄지 않게)
        $this->assertEquals(1, NoticeView::query()->count());
        $this->assertEquals(1, $this->getSummary()['last_month_view_count']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_게시글을_삭제할_수_없다()
    {
        foreach ([$this->createNotice([], $this->yeoksam), $this->createNotice([], $this->seolleung)] as $notice) {
            $this->ownerJson('delete', "/api/owner/notices/{$notice->id}")->assertStatus(403)->assertJsonPath('message', '자기 센터 게시글만 삭제할 수 있습니다.');

            $this->assertNotSoftDeleted('notices', ['id' => $notice->id]);
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 게시 알림과 예약 작업
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_푸시를_켜고_게시하면_노출_대상에게_알림을_보낸다()
    {
        $this->fakeFcm();
        // 이지훈은 살아 있는 PT 이용권이 있다. 김민지는 PT 이용권이 없고, 오하늘은 지금 센터가 역삼점이다 (강남점 이용권은 있다)
        $this->giveAlivePtTicket($this->leeJihoon);
        $kimMinji = $this->createCenterUser('김민지');
        $ohHaneul = $this->createCenterUser('오하늘');
        $this->giveAlivePtTicket($ohHaneul);
        $ohHaneul->user->update(['center_id' => $this->yeoksam->id]);
        // 탈퇴한 회원, 명부에서 지운 회원, 앱과 이어지지 않은 명부 행은 받지 않는다
        $this->createCenterUser('정태우')->user->withdraw(null);
        $this->createCenterUser('최유진')->delete();
        CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id]);
        // 휴직 트레이너는 받고, 퇴사한 트레이너와 지금 센터가 다른 트레이너는 받지 않는다
        $onLeave = $this->createCenterTrainer('노수민', CenterTrainerStatus::ON_LEAVE);
        $this->createCenterTrainer('조현우', CenterTrainerStatus::RESIGNED);
        $elsewhere = $this->createCenterTrainer('박정호');
        CenterTrainer::factory()->create(['center_id' => $this->seolleung->id, 'trainer_id' => $elsewhere->id]);
        $elsewhere->update(['center_id' => $this->seolleung->id]);

        // [PT] 이면 이 센터가 지금 센터이고 살아 있는 PT 이용권이 있는 회원만 받는다
        $ptNoticeId = $this->storeNotice(['is_push' => 1, 'audiences' => [NoticeAudience::PT]])->assertStatus(200)->json('data.id');

        $this->assertEquals('2026-05-20 10:00:00', Notice::query()->findOrFail($ptNoticeId)->pushed_at);
        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($ptNoticeId));

        $notification = Notification::query()->where('notifiable_type', 'notice')->where('notifiable_id', $ptNoticeId)->sole();
        $this->assertEquals(
            [NotificationType::NOTICE_PUBLISHED, NotificationCategory::NOTICE, '5월 휴무 안내 (어린이날)', '새 공지가 등록됐어요'],
            [$notification->type, NotificationType::getCategory($notification->type), $notification->title, $notification->message]
        );

        // [ALL, TRAINER] 이면 이어진 명부 행이 있는 회원 전부와 이 센터가 지금 센터이고 퇴사하지 않은 트레이너가 받는다.
        // 회원과 id 가 같은 트레이너도 따로 받는다 (account_type 이 다르다). 알림 분류는 type 대로다
        $this->assertEquals($this->user->id, $this->kimMinsu->id);
        $eventId = $this->storeNotice(['type' => NoticeType::EVENT, 'title' => '여름맞이 특별 할인!', 'is_push' => 1, 'audiences' => [NoticeAudience::ALL, NoticeAudience::TRAINER]])
            ->assertStatus(200)
            ->json('data.id');

        $this->assertEquals(
            [['trainer', $this->kimMinsu->id], ['trainer', $onLeave->id], ['user', $this->user->id], ['user', $kimMinji->user_id]],
            $this->getNotifiedAccounts($eventId)
        );
        $this->assertEquals(
            [[NotificationType::EVENT_PUBLISHED, NotificationCategory::EVENT, '새 이벤트가 등록됐어요']],
            Notification::query()->where('notifiable_type', 'notice')->where('notifiable_id', $eventId)->get()
                ->map(fn (Notification $eventNotification) => [$eventNotification->type, NotificationType::getCategory($eventNotification->type), $eventNotification->message])
                ->unique()->values()->all()
        );

        // [ALL, PT] 처럼 겹치는 회원은 한 번만 받는다
        $overlapId = $this->storeNotice(['is_push' => 1, 'audiences' => [NoticeAudience::ALL, NoticeAudience::PT]])->assertStatus(200)->json('data.id');

        $this->assertEquals([['user', $this->user->id], ['user', $kimMinji->user_id]], $this->getNotifiedAccounts($overlapId));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_정기권_회원만_고른_글을_살아_있는_회원권이_있는_회원에게만_보낸다()
    {
        $this->fakeFcm();
        // 이지훈은 살아 있는 회원권이 있다. 김민지는 PT 이용권만 있고, 정태우는 기간이 끝난 회원권만, 최유진은 환불한 회원권만, 오하늘은 시작 전 회원권만 있다
        Membership::factory()->create(['center_user_id' => $this->leeJihoon->id]);
        $kimMinji = $this->createCenterUser('김민지');
        $this->giveAlivePtTicket($kimMinji);
        Membership::factory()->expired()->create(['center_user_id' => $this->createCenterUser('정태우')->id]);
        Membership::factory()->refunded()->create(['center_user_id' => $this->createCenterUser('최유진')->id]);
        Membership::factory()->notStarted()->create(['center_user_id' => $this->createCenterUser('오하늘')->id]);

        // [MEMBERSHIP] 이면 살아 있는 회원권이 있는 회원만 받는다
        $membershipNoticeId = $this->storeNotice(['is_push' => 1, 'audiences' => [NoticeAudience::MEMBERSHIP]])->assertStatus(200)->json('data.id');

        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($membershipNoticeId));

        // [PT, MEMBERSHIP] 이면 살아 있는 PT 이용권과 회원권 가운데 하나만 있어도 받는다
        $eitherNoticeId = $this->storeNotice(['is_push' => 1, 'audiences' => [NoticeAudience::PT, NoticeAudience::MEMBERSHIP]])->assertStatus(200)->json('data.id');

        $this->assertEquals([['user', $this->user->id], ['user', $kimMinji->user_id]], $this->getNotifiedAccounts($eitherNoticeId));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_푸시를_끄고_게시하면_알림을_보내지_않는다()
    {
        $this->fakeFcm();

        $publishedId = $this->storeNotice(['is_push' => 0])->assertStatus(200)->json('data.id');

        $this->assertNull(Notice::query()->findOrFail($publishedId)->pushed_at);
        $this->assertEquals(0, Notification::query()->count());

        // 임시저장은 is_push 1 이어도 보내지 않는다
        $draftId = $this->storeNotice(['status' => NoticeStatus::DRAFT, 'is_push' => 1])->assertStatus(200)->json('data.id');

        $this->assertNull(Notice::query()->findOrFail($draftId)->pushed_at);
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_예약한_글의_알림을_발행_시각에_한_번만_보낸다()
    {
        $this->fakeFcm();

        // is_push 1 예약 글은 저장할 때 보내지 않는다
        $scheduledId = $this->storeNotice(['is_push' => 1, 'status' => NoticeStatus::SCHEDULED, 'published_at' => '2026-05-21 09:00:00'])->assertStatus(200)->json('data.id');
        $this->assertEquals(0, Notification::query()->count());

        // is_push 0 글, 임시저장 글, 예약 중에 지운 글, 발행 전에 기간이 끝난 글은 작업이 보내지 않는다
        $noPush = $this->createNotice(['published_at' => '2026-05-21 09:00:00', 'is_push' => 0]);
        $draft = Notice::factory()->draft()->create(['center_id' => $this->gangnam->id, 'is_push' => 1]);
        $deleted = $this->createNotice(['published_at' => '2026-05-21 09:00:00', 'is_push' => 1]);
        $deleted->delete();
        $endedBeforePublish = $this->createNotice(['published_at' => '2026-05-21 09:00:00', 'ended_on' => '2026-05-20', 'is_push' => 1]);

        // 발행 시각 전에는 보내지 않는다
        $this->artisan('notices:push')->assertSuccessful();
        $this->assertEquals(0, Notification::query()->count());

        // published_at 뒤로 옮기고 notices:push 를 두 번 돌리면 알림은 한 번이고 pushed_at 이 채워진다
        $this->travelTo(Carbon::parse('2026-05-21 09:00:00'));
        $this->artisan('notices:push')->assertSuccessful();
        $this->artisan('notices:push')->assertSuccessful();

        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($scheduledId));
        $this->assertEquals(2, Notification::query()->count()); // 받는 사람 1 + 대표 1
        $this->assertEquals('2026-05-21 09:00:00', Notice::query()->findOrFail($scheduledId)->pushed_at);

        foreach ([$noPush, $draft, $deleted, $endedBeforePublish] as $notice) {
            $this->assertNull(Notice::withTrashed()->findOrFail($notice->id)->pushed_at);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_작업은_글을_읽은_뒤_게시할_수_없게_바뀐_글에_알림을_보내지_않는다()
    {
        // 작업이 글을 읽은 뒤 알림을 보내기 전에 대표 수정이나 삭제가 먼저 커밋된 순서를 흉내 낸다 (실제 동시 요청은 SQLite 테스트 DB 로 재현되지 않는다).
        // 읽어 둔 값이 아니라 그때 DB 의 값으로 판단해, 바뀐 글에는 보내지 않고 보낸 시각도 채우지 않는다
        $this->fakeFcm();
        $changes = [
            '임시저장으로 내림' => ['published_at' => null],
            '푸시 알림 발송을 끔' => ['is_push' => 0],
            '삭제' => ['deleted_at' => '2026-05-20 10:00:00'],
            '기간 끝을 어제로 고침' => ['ended_on' => '2026-05-19'],
        ];

        // 경우마다 [그 글을 가리키는 알림 수, 보낸 시각]
        $results = collect($changes)->map(function (array $change) {
            $notice = $this->createNotice(['published_at' => '2026-05-20 09:59:00', 'is_push' => 1]);
            $this->changeAfterRead($notice, fn () => Notice::withTrashed()->whereKey($notice->id)->update($change));

            $this->artisan('notices:push')->assertSuccessful();

            return [count($this->getNotifiedAccounts($notice->id)), Notice::withTrashed()->findOrFail($notice->id)->pushed_at];
        });

        $this->assertEquals(array_fill_keys(array_keys($changes), [0, null]), $results->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_작업은_글을_읽은_뒤_바뀐_노출_대상과_분류와_제목으로_알림을_보낸다()
    {
        // 작업이 글을 읽은 뒤 대표가 노출 대상을 트레이너로, 분류를 이벤트로, 제목을 바꿔 먼저 커밋한 순서를 흉내 낸다. 보낼 때 다시 읽은 값으로 받는 사람과 문구를 정한다
        $this->fakeFcm();
        $notice = $this->createNotice(['title' => '처음 쓴 공지 제목', 'published_at' => '2026-05-20 09:59:00', 'is_push' => 1, 'audiences' => [NoticeAudience::ALL]]);
        $this->changeAfterRead($notice, fn () => Notice::query()->whereKey($notice->id)->update([
            'type' => NoticeType::EVENT,
            'title' => '바꾼 이벤트 제목',
            'audiences' => json_encode([NoticeAudience::TRAINER]),
        ]));

        $this->artisan('notices:push')->assertSuccessful();

        $this->assertEquals([['trainer', $this->kimMinsu->id]], $this->getNotifiedAccounts($notice->id));
        $notification = Notification::query()->where('notifiable_type', 'notice')->sole();
        $this->assertEquals(
            [NotificationType::EVENT_PUBLISHED, '바꾼 이벤트 제목', '새 이벤트가 등록됐어요'],
            [$notification->type, $notification->title, $notification->message]
        );
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 예약_작업은_게시_알림을_보낼_때_그_글_행만_잡는다()
    {
        // 보낸 시각을 채우며 그 글 행을 잡고 센터 행은 잡지 않아, 대표와 관리자 저장(센터, 공지 순서)과 교착하지 않는다
        // (실제 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다)
        $this->fakeFcm();
        $notice = $this->createNotice(['published_at' => '2026-05-20 09:59:00', 'is_push' => 1]);
        $lockOrder = $this->recordLockOrder([$this->gangnam, $notice]);

        $this->artisan('notices:push')->assertSuccessful();

        $this->assertEquals(['Notice'], $lockOrder->all());
        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($notice->id));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_알림을_보낸_글을_수정해도_다시_보내지_않는다()
    {
        $this->fakeFcm();
        $notice = Notice::query()->findOrFail($this->storeNotice(['is_push' => 1])->assertStatus(200)->json('data.id'));
        $this->assertEquals(2, Notification::query()->count()); // 받는 사람 1 + 대표 1

        // pushed_at 이 있는 글을 status PUBLISHED, is_push 1 로 다시 저장해도, 임시저장으로 내렸다가 다시 게시해도 알림이 늘지 않는다
        $this->updateNotice($notice, ['title' => '다시 고친 공지', 'is_push' => 1])->assertStatus(200);
        $this->updateNotice($notice, ['status' => NoticeStatus::DRAFT, 'is_push' => 1])->assertStatus(200);
        $this->updateNotice($notice, ['is_push' => 1])->assertStatus(200);
        $this->artisan('notices:push')->assertSuccessful();

        $this->assertEquals(2, Notification::query()->count()); // 받는 사람 1 + 대표 1

        // 게시중으로 바꾸는 수정(임시저장 글을 게시)에서 is_push 1 이고 pushed_at 이 null 이면 그때 보낸다
        $draft = Notice::query()->findOrFail($this->storeNotice(['status' => NoticeStatus::DRAFT, 'is_push' => 1])->assertStatus(200)->json('data.id'));
        $this->assertEquals(2, Notification::query()->count()); // 받는 사람 1 + 대표 1

        $this->updateNotice($draft, ['is_push' => 1])->assertStatus(200);

        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($draft->id));
        $this->assertEquals('2026-05-20 10:00:00', $draft->fresh()->pushed_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원과_트레이너는_게시_알림을_누르면_그_게시글로_간다()
    {
        $this->fakeFcm();
        $userToken = PushToken::factory()->for($this->user, 'account')->create();
        $trainerToken = PushToken::factory()->for($this->kimMinsu, 'account')->create();

        $noticeId = $this->storeNotice(['is_push' => 1, 'audiences' => [NoticeAudience::ALL, NoticeAudience::TRAINER]])->assertStatus(200)->json('data.id');

        // 회원은 /news/{id}, 트레이너는 /trainer/news/{id} 다 (13 알림을 만드는 사건)
        $messages = $this->getSentMessages();
        $this->assertEquals("/news/{$noticeId}", $messages[$userToken->token]['data']['url']);
        $this->assertEquals("/trainer/news/{$noticeId}", $messages[$trainerToken->token]['data']['url']);
        $this->assertEquals('5월 휴무 안내 (어린이날)', $messages[$userToken->token]['notification']['title']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_소식_알림을_끄면_게시_알림을_받지_않는다()
    {
        // 알림 설정의 소식 공지 항목(NEWS)을 끈 사람은 알림 목록에도 남지 않고 푸시도 가지 않는다 (15)
        $this->fakeFcm();
        PushToken::factory()->for($this->user, 'account')->create();
        NotificationSetting::factory()->for($this->user, 'account')->create(['type' => NotificationSettingType::NEWS, 'is_enabled' => 0]);
        $kimMinji = $this->createCenterUser('김민지');

        $noticeId = $this->storeNotice(['is_push' => 1])->assertStatus(200)->json('data.id');

        $this->assertEquals([['user', $kimMinji->user_id]], $this->getNotifiedAccounts($noticeId));
        $this->assertEquals([], $this->getSentMessages());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이벤트_푸시는_마케팅_수신에_동의한_사람에게만_보내고_알림_목록에는_모두_남긴다()
    {
        $this->fakeFcm();
        $kimMinji = $this->createCenterUser('김민지');
        $noSuminTrainer = $this->createCenterTrainer('노수민');
        $this->user->recordConsent('MARKETING', $this->gangnam->id);
        $this->kimMinsu->recordConsent('MARKETING', $this->gangnam->id);
        $tokens = collect([$this->user, $kimMinji->user, $this->kimMinsu, $noSuminTrainer])
            ->map(fn (User|Trainer $account) => PushToken::factory()->for($account, 'account')->create()->token);
        $audiences = [NoticeAudience::ALL, NoticeAudience::TRAINER];

        $eventId = $this->storeNotice(['type' => NoticeType::EVENT, 'is_push' => 1, 'audiences' => $audiences])->assertStatus(200)->json('data.id');

        $this->assertEqualsCanonicalizing([$tokens[0], $tokens[2]], array_keys($this->getSentMessages()));
        $this->assertEquals(
            [['trainer', $this->kimMinsu->id], ['trainer', $noSuminTrainer->id], ['user', $this->user->id], ['user', $kimMinji->user_id]],
            $this->getNotifiedAccounts($eventId)
        );

        // 공지는 광고가 아니라 마케팅 수신 동의와 상관없이 보낸다
        $this->storeNotice(['is_push' => 1, 'audiences' => $audiences])->assertStatus(200);

        $this->assertEqualsCanonicalizing($tokens->all(), array_keys($this->getSentMessages()));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지점_광고_수신을_켠_지점의_이벤트만_푸시한다()
    {
        $this->fakeFcm();
        $pushToken = PushToken::factory()->for($this->user, 'account')->create();
        // 프로티 광고 동의만 있으면 지점 광고는 보내지 않는다
        $this->user->update(['marketing_agreed_at' => now()]);
        $this->storeNotice(['type' => NoticeType::EVENT, 'is_push' => 1])->assertStatus(200);
        $this->assertEquals([], $this->getSentMessages());

        $owner = auth()->user();
        $this->actingAs($this->user)->json('patch', "/api/marketing-centers/{$this->gangnam->id}", ['is_enabled' => true])
            ->assertStatus(200)->assertJsonPath('data.0.is_enabled', 1);
        $this->actingAs($owner);
        $this->storeNotice(['type' => NoticeType::EVENT, 'is_push' => 1])->assertStatus(200);
        $this->assertArrayHasKey($pushToken->token, $this->getSentMessages());

        $this->actingAs($this->user)->json('patch', "/api/marketing-centers/{$this->gangnam->id}", ['is_enabled' => false])
            ->assertStatus(200)->assertJsonPath('data.0.is_enabled', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 밤에_게시한_이벤트의_알림은_아침_8시에_보내고_공지는_바로_보낸다()
    {
        $this->fakeFcm();
        $this->user->recordConsent('MARKETING', $this->gangnam->id);
        $pushToken = PushToken::factory()->for($this->user, 'account')->create();

        $this->travelTo(Carbon::parse('2026-05-20 21:00:00'));
        $eventId = $this->storeNotice(['type' => NoticeType::EVENT, 'title' => '여름맞이 특별 할인!', 'is_push' => 1])->assertStatus(200)->json('data.id');
        // 아침이 되기 전에 기간이 끝나는 이벤트는 아침에 열어볼 수 없어 보내지 않는다
        $endedId = $this->storeNotice(['type' => NoticeType::EVENT, 'ended_on' => '2026-05-20', 'is_push' => 1])->assertStatus(200)->json('data.id');
        $noticeId = $this->storeNotice(['is_push' => 1])->assertStatus(200)->json('data.id');

        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($noticeId));
        $this->assertEquals('5월 휴무 안내 (어린이날)', $this->getSentMessages()[$pushToken->token]['notification']['title']);

        // 예약 작업이 밤새 매분 돌아도 보내지 않는다. 글은 바로 게시되어 있다
        foreach (['2026-05-20 21:01:00', '2026-05-21 00:00:00', '2026-05-21 07:59:00'] as $quietTime) {
            $this->travelTo(Carbon::parse($quietTime));
            $this->artisan('notices:push')->assertSuccessful();
        }

        $this->assertEquals([], $this->getNotifiedAccounts($eventId));
        $this->assertNull(Notice::query()->findOrFail($eventId)->pushed_at);
        $this->assertEquals('2026-05-20 21:00:00', Notice::query()->findOrFail($eventId)->published_at);

        $this->travelTo(Carbon::parse('2026-05-21 08:00:00'));
        $this->artisan('notices:push')->assertSuccessful();
        $this->artisan('notices:push')->assertSuccessful();

        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($eventId));
        $this->assertEquals('2026-05-21 08:00:00', Notice::query()->findOrFail($eventId)->pushed_at);
        $this->assertEquals([], $this->getNotifiedAccounts($endedId));
        $this->assertEquals('(광고) 여름맞이 특별 할인!', $this->getSentMessages()[$pushToken->token]['notification']['title']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 광고_푸시는_다시_보낼_때도_시각과_동의를_확인한다()
    {
        $this->fakeFcm();
        $this->user->recordConsent('MARKETING', $this->gangnam->id);
        $pushToken = PushToken::factory()->for($this->user, 'account')->create();
        $retry = fn () => (new SendPush($pushToken->id, 'user', $this->user->id, '(광고) 할인', '내용', '/notifications', null, null, $this->gangnam->id))->handle(app(Fcm::class));

        $this->travelTo(Carbon::parse('2026-05-20 21:00:00'));
        $retry();
        $this->travelTo(Carbon::parse('2026-05-20 10:00:00'));
        $this->user->withdrawConsent('MARKETING', $this->gangnam->id);
        $retry();
        $this->assertEquals([], $this->getSentMessages());

        $this->user->recordConsent('MARKETING', $this->gangnam->id);
        $retry();
        $this->assertArrayHasKey($pushToken->token, $this->getSentMessages());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이벤트_푸시에는_광고_표시와_헬스장_이름과_연락처와_수신거부_방법이_있다()
    {
        // 정보통신망법 시행령 별표 6: 시작에 (광고), 보내는 곳 이름, 전화번호 또는 주소, 끝에 무료 수신거부 방법
        $this->fakeFcm();
        $this->user->recordConsent('MARKETING', $this->gangnam->id);
        $pushToken = PushToken::factory()->for($this->user, 'account')->create();
        $this->gangnam->update(['contact' => '0212345678', 'address' => '서울 강남구 테헤란로 123']);

        $eventId = $this->storeNotice(['type' => NoticeType::EVENT, 'title' => '여름맞이 특별 할인!', 'is_push' => 1])->assertStatus(200)->json('data.id');

        $this->assertEquals([
            'title' => '(광고) 여름맞이 특별 할인!',
            'body' => "(광고) 스트롱핏 강남점 (02-1234-5678) 새 이벤트가 등록됐어요\n무료 수신거부: 마이페이지 > 알림설정 > 헬스장 광고",
        ], $this->getSentMessages()[$pushToken->token]['notification']);

        // 앱 안 알림 목록에는 붙이지 않는다
        $notification = Notification::query()->where('notifiable_type', 'notice')->where('notifiable_id', $eventId)->sole();
        $this->assertEquals(['여름맞이 특별 할인!', '새 이벤트가 등록됐어요'], [$notification->title, $notification->message]);

        // 전화번호가 없는 헬스장은 주소를 쓰고, 대표가 제목에 직접 쓴 (광고)는 겹쳐 붙이지 않는다
        $this->gangnam->update(['contact' => null]);
        $this->storeNotice(['type' => NoticeType::EVENT, 'title' => '(광고)가을 할인', 'is_push' => 1])->assertStatus(200);

        $this->assertEquals([
            'title' => '(광고) 가을 할인',
            'body' => "(광고) 스트롱핏 강남점 (서울 강남구 테헤란로 123) 새 이벤트가 등록됐어요\n무료 수신거부: 마이페이지 > 알림설정 > 헬스장 광고",
        ], $this->getSentMessages()[$pushToken->token]['notification']);

        // 공지에는 붙이지 않는다
        $this->storeNotice(['is_push' => 1])->assertStatus(200);

        $this->assertEquals(['title' => '5월 휴무 안내 (어린이날)', 'body' => '새 공지가 등록됐어요'], $this->getSentMessages()[$pushToken->token]['notification']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 스케줄에_예약_공지_알림이_매분_있다()
    {
        $pushNotices = collect(app(Schedule::class)->events())->first(fn (Event $event) => Str::contains($event->command, 'notices:push'));

        $this->assertEquals('* * * * *', $pushNotices->expression);
        $this->assertTrue($pushNotices->withoutOverlapping);
        // 돌던 schedule:run 이 죽어 잠금이 남아도 몇 분 뒤 다시 돈다
        $this->assertEquals(5, $pushNotices->expiresAt);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_대표_공지_API_를_쓸_수_없다()
    {
        // 회원 토큰은 대표 API 의 owner 가드에서 통하지 않는다
        $this->userJson('get', '/api/owner/notices')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    // ─────────────────────────────────────────────────────────────
    // 관리자
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_게시글_목록을_조회할_수_있다()
    {
        $showerNotice = $this->createNotice(['title' => '샤워실 온수 공급 시간 변경 안내', 'created_at' => '2026-05-19 09:00:00']);
        $draftNotice = Notice::factory()->draft()->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-05-18 09:00:00']);
        $event = Notice::factory()->event()->create(['center_id' => $this->gangnam->id, 'created_at' => '2026-04-30 09:00:00']);
        $seolleungNotice = $this->createNotice(['created_at' => '2026-05-20 09:00:00'], $this->seolleung);
        NoticeView::factory()->count(2)->for($showerNotice)->create();

        $this->actingAs($this->admin, 'admin');
        $idsOf = fn (array $filters = []) => collect($this->json('get', '/api/admin/notices', $filters)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 모든 센터 글. 정렬을 주지 않으면 최신순이다
        $this->assertEquals([$seolleungNotice->id, $showerNotice->id, $draftNotice->id, $event->id], $idsOf());

        // 작성자와 조회수를 싣는다
        $row = collect($this->json('get', '/api/admin/notices')->json('data'))->firstWhere('id', $showerNotice->id);
        $this->assertEquals(['박지훈', 2], [$row['owner']['name'], $row['view_count']]);
        // 여러 센터의 같은 제목 글을 구분할 수 있게 센터를 싣는다
        $this->assertEquals($this->gangnam->id, $row['center']['id']);

        // 거르기: 센터, 분류, 상태, 제목, 작성일 기간
        $this->assertEquals([$showerNotice->id, $draftNotice->id, $event->id], $idsOf(['center_id' => $this->gangnam->id]));
        $this->assertEquals([$event->id], $idsOf(['type' => NoticeType::EVENT]));
        $this->assertEquals([$draftNotice->id], $idsOf(['status' => NoticeStatus::DRAFT]));
        $this->assertEquals([$showerNotice->id], $idsOf(['word' => '샤워실']));
        $this->assertEquals([$showerNotice->id, $draftNotice->id], $idsOf(['started_at' => '2026-05-18', 'ended_at' => '2026-05-19']));

        // 정렬은 id, title, published_at, created_at 을 받는다
        $this->assertEquals([$showerNotice->id, $draftNotice->id, $event->id, $seolleungNotice->id], $idsOf(['order_by' => 'id', 'order_direction' => 'asc']));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_허용하지_않은_값으로_게시글_목록을_정렬할_수_없다()
    {
        $this->actingAs($this->admin, 'admin')->json('get', '/api/admin/notices', ['order_by' => 'audiences'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_게시글_상세를_조회할_수_있다()
    {
        $notice = $this->createNotice(['title' => '주차장 만차 시 인근 공영주차장 이용 안내']);
        NoticeView::factory()->for($notice)->create();

        $this->actingAs($this->admin, 'admin')->json('get', "/api/admin/notices/{$notice->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $notice->id)
            ->assertJsonPath('data.title', '주차장 만차 시 인근 공영주차장 이용 안내')
            ->assertJsonPath('data.owner.name', '박지훈')
            ->assertJsonPath('data.view_count', 1)
            // 대표 한 명이 여러 지점을 가질 수 있어 작성자로는 센터를 알 수 없다
            ->assertJsonPath('data.center.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_게시글을_수정할_수_있다()
    {
        $this->fakeFcm();
        $notice = $this->createNotice(['published_at' => '2026-05-17 10:00:00']);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/notices/{$notice->id}", $this->noticeForm(['title' => '관리자가 고친 공지', 'is_push' => 1]))
            ->assertStatus(200)
            ->assertJsonPath('data.title', '관리자가 고친 공지')
            ->assertJsonPath('data.published_at', '2026-05-17 10:00:00')
            ->assertJsonPath('data.owner.name', '박지훈');

        // owner_id 와 center_id 는 바뀌지 않는다 (작성자는 글을 쓴 대표 그대로다. 대표 id 는 관리자 id 와 달라 관리자 id 가 들어가면 드러난다). 게시 알림 사건은 대표 수정과 같다
        $this->assertNotEquals($this->admin->id, $this->owner->id);
        $this->assertDatabaseHas('notices', ['id' => $notice->id, 'owner_id' => $this->owner->id, 'center_id' => $this->gangnam->id]);
        $this->assertEquals([['user', $this->user->id]], $this->getNotifiedAccounts($notice->id));

        // 예약 시각, 상단 배너 3개 규칙도 대표 수정과 같다
        $this->json('patch', "/api/admin/notices/{$notice->id}", $this->noticeForm(['status' => NoticeStatus::SCHEDULED, 'published_at' => '2026-05-20 09:00:00']))
            ->assertStatus(403)
            ->assertJsonPath('message', '예약 시각은 지금 이후여야 합니다.');

        Notice::factory()->banner()->count(3)->create(['center_id' => $this->gangnam->id]);
        $this->json('patch', "/api/admin/notices/{$notice->id}", $this->noticeForm(['is_banner' => 1]))
            ->assertStatus(403)
            ->assertJsonPath('message', '상단 배너는 최대 3개까지 노출할 수 있습니다.');
        $this->assertDatabaseHas('notices', ['id' => $notice->id, 'is_banner' => 0, 'title' => '관리자가 고친 공지']);

        // 지운 센터의 글도 고친다
        $seolleungNotice = $this->createNotice([], $this->seolleung);
        $this->seolleung->delete();
        $this->json('patch', "/api/admin/notices/{$seolleungNotice->id}", $this->noticeForm(['title' => '지운 센터 공지']))->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_게시글을_여러_개_삭제할_수_있다()
    {
        $first = $this->createNotice();
        $second = $this->createNotice([], $this->seolleung);
        $kept = $this->createNotice();

        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/notices', ['ids' => [$first->id, $second->id]])->assertStatus(200);

        $this->assertSoftDeleted('notices', ['id' => $first->id]);
        $this->assertSoftDeleted('notices', ['id' => $second->id]);
        $this->assertNotSoftDeleted('notices', ['id' => $kept->id]);

        $this->json('delete', '/api/admin/notices', ['ids' => ['abc']])->assertStatus(422)->assertJsonValidationErrors('ids.0');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_게시글을_바꿀_수_없다()
    {
        // 상단 배너는 3개 확인을, 푸시 알림 발송은 게시 알림 사건을 거쳐야 해서 목록 토글을 두지 않는다 (정해야할것 00-20)
        $notice = $this->createNotice();

        foreach (['is_banner', 'is_push'] as $field) {
            $this->actingAs($this->admin, 'admin')
                ->json('patch', '/api/admin/update', ['model_url' => "/api/admin/notices/{$notice->id}", $field => 1])
                ->assertStatus(403)
                ->assertJsonPath('message', '게시글은 게시글 수정에서 바꿔 주세요.');
        }

        $this->assertDatabaseHas('notices', ['id' => $notice->id, 'is_banner' => 0, 'is_push' => 0]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_게시글_API_를_쓸_수_없다()
    {
        // 대표 토큰은 관리자 API 의 admin 가드에서 통하지 않아 401 이다 (AdminMiddleware)
        $this->actingAs($this->owner)->json('get', '/api/admin/notices')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
    }

    // ─────────────────────────────────────────────────────────────
    // 데이터
    // ─────────────────────────────────────────────────────────────

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_게시글_값을_조회할_수_있다()
    {
        $noticeId = $this->storeNotice([
            'type' => NoticeType::EVENT,
            'title' => '여름맞이 PT 이벤트',
            'description' => '<p>여름맞이</p><p>PT 10회 등록 시 2회 추가</p>',
            'started_on' => '2026-05-18',
            'ended_on' => '2026-06-30',
            'is_banner' => 1,
            'is_push' => 0,
            'audiences' => [NoticeAudience::PT, NoticeAudience::TRAINER],
        ])->assertStatus(200)->json('data.id');

        $row = $this->getOwnerRow(Notice::query()->findOrFail($noticeId));

        $this->assertSame(
            [$noticeId, NoticeType::EVENT, '여름맞이 PT 이벤트', '<p>여름맞이</p><p>PT 10회 등록 시 2회 추가</p>', '2026-05-20 10:00:00', '2026-05-18', '2026-06-30', 1, 0, [NoticeAudience::PT, NoticeAudience::TRAINER]],
            [$row['id'], $row['type'], $row['title'], $row['description'], $row['published_at'], $row['started_on'], $row['ended_on'], $row['is_banner'], $row['is_push'], $row['audiences']]
        );
        // created_at 은 UTC ISO 글자로 내려간다
        $this->assertTrue(Carbon::parse($row['created_at'])->equalTo(Carbon::parse('2026-05-20 10:00:00')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_상태를_조회할_수_있다()
    {
        // published_at null 은 DRAFT, 내일은 SCHEDULED, 어제이고 ended_on 어제는 ENDED, 어제이고 ended_on 오늘은 PUBLISHED
        $cases = [
            NoticeStatus::DRAFT => Notice::factory()->draft()->create(['center_id' => $this->gangnam->id]),
            NoticeStatus::SCHEDULED => Notice::factory()->scheduledAt(now()->addDay())->create(['center_id' => $this->gangnam->id]),
            NoticeStatus::ENDED => $this->createNotice(['published_at' => '2026-05-19 10:00:00', 'ended_on' => '2026-05-19']),
            NoticeStatus::PUBLISHED => $this->createNotice(['published_at' => '2026-05-19 10:00:00', 'ended_on' => '2026-05-20']),
        ];

        foreach ($cases as $status => $notice) {
            $this->assertSame($status, $this->getOwnerRow($notice)['status'], $status);
            $this->assertSame($status, $notice->getStatus(), $status);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_조회수를_조회할_수_있다()
    {
        $viewed = $this->createNotice();
        $notViewed = $this->createNotice();
        NoticeView::factory()->count(2)->for($viewed)->create();
        NoticeView::factory()->for($viewed)->for($this->kimMinsu, 'account')->viewedOn('2026-05-19')->create();

        // 대표 목록의 view_count 가 그 글의 NoticeView 행 수다
        $this->assertSame(3, $this->getOwnerRow($viewed)['view_count']);
        $this->assertSame(0, $this->getOwnerRow($notViewed)['view_count']);

        // 회원 목록에는 view_count 가 없다 (withCount 하지 않는다)
        $userRow = collect($this->userJson('get', '/api/notices')->assertStatus(200)->json('data'))->firstWhere('id', $viewed->id);
        $this->assertArrayNotHasKey('view_count', $userRow);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_작성자를_조회할_수_있다()
    {
        $notice = $this->createNotice();

        // 대표 목록의 owner 에 id, name 이 있다
        $owner = $this->getOwnerRow($notice)['owner'];
        $this->assertEquals([$this->owner->id, '박지훈'], [$owner['id'], $owner['name']]);
        $this->assertNull($owner['deleted_at']);

        // 작성한 대표가 탈퇴(관리자 soft delete)해도 null 이 아니다
        $this->owner->delete();

        $row = collect($this->actingAs($this->admin, 'admin')->json('get', '/api/admin/notices')->assertStatus(200)->json('data'))->firstWhere('id', $notice->id);
        $this->assertEquals([$this->owner->id, '박지훈'], [$row['owner']['id'], $row['owner']['name']]);
        $this->assertNotNull($row['owner']['deleted_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_이미지를_조회할_수_있다()
    {
        $withImage = $this->createNotice(['published_at' => '2026-05-19 09:00:00']);
        $withImage->imgs()->syncMedia([UploadedFile::fake()->image('holiday.jpg')]);
        $withoutImage = $this->createNotice(['published_at' => '2026-05-18 09:00:00']);

        $rows = collect($this->userJson('get', '/api/notices')->assertStatus(200)->json('data'))->keyBy('id');

        // [{id, name, url}] 배열이다. 없으면 빈 배열이다
        $imgs = $rows[$withImage->id]['imgs'];
        $this->assertCount(1, $imgs);
        $this->assertEquals(['id', 'name', 'url'], array_keys($imgs[0]));
        $this->assertEquals('holiday.jpg', $imgs[0]['name']);
        $this->assertSame([], $rows[$withoutImage->id]['imgs']);
    }
}
