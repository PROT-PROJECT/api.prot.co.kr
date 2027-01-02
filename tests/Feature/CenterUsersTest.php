<?php

namespace Tests\Feature;

use App\Enums\CenterTrainerStatus;
use App\Enums\LessonStatus;
use App\Enums\NotificationType;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PtBookingStatus;
use App\Enums\PtProductType;
use App\Enums\TrainerUserSource;
use App\Enums\UserStatus;
use App\Exceptions\SmsException;
use App\Models\Center;
use App\Models\CenterTrainer;
use App\Models\CenterUser;
use App\Models\CheckIn;
use App\Models\ContactVerification;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\MembershipProduct;
use App\Models\Notification;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtProduct;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\TrainerUser;
use App\Models\User;
use App\Services\Sms;
use App\Utils\Constants;
use App\Utils\StringUtils;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\BaseTestCase;
use Tests\Concerns\CreatesTrainers;

/*
 * 01 가입과 로그인: 회원 센터 고르기 (가입의 센터 선택, 헬스장 변경. POST /api/center-users)
 * 11 회원과 트레이너 관리: 대표 웹 회원 관리 (숫자 카드, 회원 표, 회원 추가와 수정 모달, 삭제, 일괄 연동)와 관리자 명부 API
 */
class CenterUsersTest extends BaseTestCase
{
    use CreatesTrainers;

    const CONTACT = '01055663344';

    // 대표가 회원 추가 모달에 넣는 회원 (정태우)
    const NEW_CONTACT = '01012345678';

    private Owner $owner;

    private Center $gangnam;

    private Center $yeoksam;

    private Trainer $kimMinsu;

    private MembershipProduct $oneMonth;

    private MembershipProduct $threeMonths;

    private PtProduct $pt15;

    private PtProduct $trial;

    // 문자 발송을 바꾼 가짜. 받은 [번호, 글] 을 sentMessages 에 모은다
    private Sms $sms;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $this->owner->id, 'name' => '스트롱핏 역삼점']);
        $this->owner->update(['center_id' => $this->gangnam->id]);

        // 대표 회원 등록에 쓰는 강남점 상품. 김민수 PT 15회는 800,000 원, 15회, 6개월, 60분이다 (00 PtProduct SEEDER)
        $this->kimMinsu = $this->createTrainer('김민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $this->oneMonth = MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'name' => '정기 1개월', 'months' => 1, 'price' => 89000]);
        $this->threeMonths = MembershipProduct::factory()->create(['center_id' => $this->gangnam->id, 'name' => '정기 3개월', 'months' => 3, 'price' => 240000]);
        $this->pt15 = PtProduct::factory()->create([
            'center_id' => $this->gangnam->id,
            'trainer_id' => $this->kimMinsu->id,
            'name' => 'PT 15회',
            'lesson_count' => 15,
            'lesson_minutes' => 60,
            'price' => 800000,
            'valid_months' => 6,
        ]);
        $this->trial = PtProduct::factory()->trial()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->sms = new class extends Sms {
            public array $sentMessages = [];

            public function send(array $contacts, string $message): void
            {
                foreach ($contacts as $contact) {
                    $this->sentMessages[] = [$contact, $message];
                }
            }
        };
        $this->app->instance(Sms::class, $this->sms);

        // 가입 직후라 지금 센터가 없는 회원
        $this->user = User::factory()->create(['name' => '박서연', 'contact' => self::CONTACT, 'center_id' => null]);
        $this->actingAs($this->user);
    }

    private function selectCenter(Center $center)
    {
        return $this->json('post', '/api/center-users', ['center_id' => $center->id, 'agrees' => ['third_party' => true]]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_센터를_고르면_명부_행이_생기고_지금_센터가_된다()
    {
        $this->freezeTime();

        $response = $this->selectCenter($this->gangnam)->assertStatus(200);

        $rows = CenterUser::query()->where('center_id', $this->gangnam->id)->get();
        $this->assertCount(1, $rows);

        $row = $rows->first();
        $this->assertEquals($this->user->id, $row->user_id);
        $this->assertEquals('박서연', $row->name);
        $this->assertEquals(self::CONTACT, $row->contact);
        $this->assertNull($row->email);
        $this->assertEquals(today()->toDateString(), $row->joined_on);
        $this->assertEquals(now()->toDateTimeString(), $row->linked_at);

        $this->assertEquals($this->gangnam->id, $this->user->fresh()->center_id);

        $response->assertJsonPath('data.center_user.id', $row->id)
            ->assertJsonPath('data.center_user.user_id', $this->user->id)
            ->assertJsonPath('data.user.center_id', $this->gangnam->id)
            ->assertJsonPath('data.user.center.id', $this->gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_연결한_센터를_다시_고르면_알려_준다()
    {
        $this->selectCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.already_linked', false);
        $this->selectCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.already_linked', true);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 처음_연결하는_센터는_개인정보_제공에_동의해야_고를_수_있다()
    {
        // 대표가 추가해 앱과 이어지지 않은 행이 있어도 동의 없이는 잇지 않는다
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'contact' => self::CONTACT]);

        foreach ([[], ['agrees' => ['third_party' => false]]] as $agreeForm) {
            $this->json('post', '/api/center-users', ['center_id' => $this->gangnam->id, ...$agreeForm])
                ->assertStatus(403)
                ->assertJsonPath('message', '헬스장에 개인정보를 제공하는 데 동의해주세요.');
        }

        $this->assertNull($unlinked->fresh()->user_id);
        $this->assertNull($unlinked->fresh()->linked_at);
        $this->assertNull($this->user->fresh()->center_id);
        $this->assertFalse(CenterUser::query()->where('user_id', $this->user->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_이어진_센터로_바꿀_때는_개인정보_제공_동의를_다시_받지_않는다()
    {
        $this->selectCenter($this->gangnam)->assertStatus(200);
        $this->selectCenter($this->yeoksam)->assertStatus(200);

        $this->json('post', '/api/center-users', ['center_id' => $this->gangnam->id])->assertStatus(200);

        $this->assertEquals($this->gangnam->id, $this->user->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_고른_센터에_같은_번호의_이어지지_않은_명부_행이_있으면_그_행에_이어진다()
    {
        // 대표가 추가해 앱과 이어지지 않은 행 (대표 웹 연동필요)
        $unlinked = CenterUser::factory()->unlinked()->create([
            'center_id' => $this->gangnam->id,
            'name' => '박서연 (대표 등록)',
            'contact' => self::CONTACT,
            'email' => 'seoyeon@gmail.com',
            'joined_on' => today()->subDays(100)->toDateString(),
        ]);

        $this->freezeTime();

        $this->selectCenter($this->gangnam)
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.id', $unlinked->id);

        $unlinked->refresh();
        $this->assertEquals($this->user->id, $unlinked->user_id);
        $this->assertEquals(now()->toDateTimeString(), $unlinked->linked_at);

        // 대표가 넣은 값은 그대로다
        $this->assertEquals('박서연 (대표 등록)', $unlinked->name);
        $this->assertEquals('seoyeon@gmail.com', $unlinked->email);
        $this->assertEquals(today()->subDays(100)->toDateString(), $unlinked->joined_on);

        $this->assertEquals(1, CenterUser::query()->where('center_id', $this->gangnam->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 동의를_철회해_끊긴_명부_행은_원래_계정만_이어받는다()
    {
        $withdrawn = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'contact' => self::CONTACT, 'withdrawn_user_id' => $this->user->id]);

        $this->selectCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.center_user.id', $withdrawn->id);

        $withdrawn->refresh();
        $this->assertEquals($this->user->id, $withdrawn->user_id);
        $this->assertNull($withdrawn->withdrawn_user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_계정이_철회하고_남긴_명부_행은_이어받지_않고_새_행을_만든다()
    {
        $otherAccount = User::factory()->create();
        $withdrawn = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'contact' => self::CONTACT, 'withdrawn_user_id' => $otherAccount->id]);

        $response = $this->selectCenter($this->gangnam)->assertStatus(200);

        $this->assertNotEquals($withdrawn->id, $response->json('data.center_user.id'));
        $this->assertSoftDeleted($withdrawn);
        $this->assertEquals($this->user->id, CenterUser::query()->findOrFail($response->json('data.center_user.id'))->user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_전에_이어진_센터를_다시_고르면_그_명부_행을_쓴다()
    {
        $this->selectCenter($this->gangnam)->assertStatus(200);
        $gangnamRow = CenterUser::query()->where('center_id', $this->gangnam->id)->firstOrFail();

        $this->travel(1)->days();

        $this->selectCenter($this->yeoksam)->assertStatus(200);
        $this->assertEquals($this->yeoksam->id, $this->user->fresh()->center_id);

        $this->selectCenter($this->gangnam)
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.id', $gangnamRow->id);

        $this->assertEquals(1, CenterUser::query()->where('center_id', $this->gangnam->id)->count());
        $this->assertEquals($this->gangnam->id, $this->user->fresh()->center_id);

        // 처음 이어진 시각이 그대로다
        $this->assertEquals($gangnamRow->linked_at, $gangnamRow->fresh()->linked_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 다른_센터의_이어지지_않은_명부_행에는_잇지_않는다()
    {
        $yeoksamRow = CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id, 'contact' => self::CONTACT]);

        $this->selectCenter($this->gangnam)->assertStatus(200);

        $this->assertTrue(CenterUser::query()->where('center_id', $this->gangnam->id)->where('user_id', $this->user->id)->exists());
        $this->assertNull($yeoksamRow->fresh()->user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표가_지운_명부_행은_되살리지_않고_새_행을_만든다()
    {
        $deletedRow = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id]);
        $deletedRow->delete();

        $response = $this->selectCenter($this->gangnam)->assertStatus(200);

        $this->assertNotEquals($deletedRow->id, $response->json('data.center_user.id'));
        $this->assertTrue($deletedRow->fresh()->trashed());
        $this->assertEquals(1, CenterUser::query()->where('center_id', $this->gangnam->id)->count());
    }

    // 메서드 이름이 숫자로 시작할 수 없어 test_ 를 붙였다
    public function test_7일이_지나_새로_가입한_회원은_예전_계정의_명부_행에_잇지_않는다()
    {
        // 탈퇴한 지 6일째는 같은 번호로 새로 가입할 수 없어 예전 계정과 행이 그대로다. 8일째 새로 가입한 계정이 센터를 고르면 예전 행에 잇지 않는다 (정해야할것 00-10, 01-F)
        $contact = '01077778888';
        $oldAccount = User::factory()->withdrawn(6)->create(['contact' => $contact]);
        $oldRow = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $oldAccount->id, 'contact' => $contact]);
        // 휴대폰 인증은 30분 안에 마친 것만 받아 가입할 때마다 새로 인증한다
        $signUp = function () use ($contact) {
            $this->logout();
            ContactVerification::query()->where('contact', $contact)->delete();
            $this->verifyContact($contact);

            return $this->json('post', '/api/sign-up', ['name' => '김하늘', 'contact' => $contact, 'agrees' => ['age' => 1, 'terms' => 1, 'privacy' => 1, 'marketing' => 1]]);
        };

        $signUp()->assertStatus(403)->assertJsonPath('message', '탈퇴 후 7일 이내에는 재가입이 불가합니다.');
        $this->assertEquals(1, User::withTrashed()->where('contact', $contact)->count());
        $this->assertNotSoftDeleted($oldRow);

        $this->travel(2)->days();
        $newAccountId = $signUp()->assertStatus(200)->json('data.user.id');
        $this->actingAs(User::query()->findOrFail($newAccountId));

        $response = $this->selectCenter($this->gangnam)->assertStatus(200);

        // 예전 계정과 이어진 행은 지운 채로 남고, 같은 센터의 같은 번호 행은 새 행 하나다 (정해야할것 01-F)
        $oldRow = $oldRow->fresh();
        $this->assertTrue($oldRow->trashed());
        $this->assertEquals($oldAccount->id, $oldRow->user_id);

        $newRowId = $response->json('data.center_user.id');
        $this->assertNotEquals($oldRow->id, $newRowId);
        $this->assertEquals($newAccountId, CenterUser::query()->findOrFail($newRowId)->user_id);
        $this->assertEquals(1, CenterUser::query()->where('center_id', $this->gangnam->id)->where('contact', $contact)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지워진_센터는_고를_수_없다()
    {
        $this->yeoksam->delete();

        $this->selectCenter($this->yeoksam)
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장을 찾을 수 없습니다.');

        $this->json('post', '/api/center-users', ['center_id' => $this->yeoksam->id + 100, 'agrees' => ['third_party' => true]])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장을 찾을 수 없습니다.');

        $this->assertNull($this->user->fresh()->center_id);
        $this->assertFalse(CenterUser::query()->where('user_id', $this->user->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_센터를_동시에_두_번_골라도_명부_행이_하나만_생긴다()
    {
        /*
         * users 행 lockForUpdate 로 같은 회원의 두 요청이 줄을 서고, 뒤 요청은 앞 요청이 이은 행을 찾는다.
         * 테스트 DB(SQLite)는 행 잠금이 없어 잠금 경합은 재현되지 않는다. 여기서는 앞 요청이 끝난 뒤의 요청이 새 행을 만들지 않는 것만 본다.
         * 잠금은 MySQL 에서 같은 토큰으로 두 요청을 동시에 보내 명부 행이 하나인지로 확인한다
         */
        $firstRowId = $this->selectCenter($this->gangnam)->assertStatus(200)->json('data.center_user.id');

        $this->selectCenter($this->gangnam)
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.id', $firstRowId);

        $this->assertEquals(1, CenterUser::query()->where('center_id', $this->gangnam->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_센터를_고를_때_같은_번호_명부_행을_센터_행보다_먼저_잡는다()
    {
        // 잠그는 순서는 회원 계정, 명부 행, 센터다 (00 공통 규칙). 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        // 같은 번호의 이어지지 않은 행에 잇는 경우
        $unlinked = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'contact' => self::CONTACT]);
        $lockOrder = $this->recordLockOrder(['회원 계정' => $this->user, '같은 번호 명부 행' => $unlinked, '센터' => $this->gangnam]);

        $this->selectCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.center_user.id', $unlinked->id);

        $this->assertEquals(['회원 계정', '같은 번호 명부 행', '센터'], $lockOrder->all());

        // 탈퇴한 예전 계정과 이어진 같은 번호 행을 지우고 새 행을 만드는 경우 (정해야할것 01-F)
        $oldRow = CenterUser::factory()->create([
            'center_id' => $this->yeoksam->id,
            'user_id' => User::factory()->withdrawn(40)->create(['contact' => self::CONTACT])->id,
        ]);
        $lockOrder = $this->recordLockOrder(['회원 계정' => $this->user, '같은 번호 명부 행' => $oldRow, '센터' => $this->yeoksam], [CenterUser::class]);

        $this->selectCenter($this->yeoksam)->assertStatus(200);

        $this->assertEquals(['회원 계정', '같은 번호 명부 행', '센터', 'new CenterUser'], $lockOrder->all());
        $this->assertTrue($oldRow->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_센터_잠금을_기다리는_사이_대표가_같은_번호로_추가한_회원에_이어진다()
    {
        /*
         * 센터 행을 잡기 전에 읽은 같은 번호 행만 보면, 잠금을 기다리는 사이 대표가 같은 번호로 추가한 행을 놓쳐 같은 번호 행이 둘 생긴다 (단위 13 점검).
         * 센터 행을 잡은 때 대표 추가가 먼저 끝난 순서를 흉내 낸다. 실제 동시 요청과 MySQL 스냅샷은 SQLite 테스트 DB 로 재현되지 않는다
         */
        $ownerAdded = null;
        $this->changeWhenLocked($this->gangnam, function () use (&$ownerAdded) {
            $ownerAdded = CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, 'contact' => self::CONTACT]);
        });

        $this->selectCenter($this->gangnam)
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.id', $ownerAdded->id);

        $this->assertEquals($this->user->id, $ownerAdded->fresh()->user_id);
        $this->assertEquals(1, CenterUser::query()->where('center_id', $this->gangnam->id)->where('contact', self::CONTACT)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원이_센터를_고르는_사이_관리자가_센터를_지우면_명부_행을_만들지_않는다()
    {
        // 센터를 확인한 뒤 센터 행을 잡기 전에 관리자 센터 삭제가 먼저 끝난 순서를 흉내 낸다 (회원 계정 행을 잡은 때 지운다)
        $this->changeWhenLocked($this->user, fn () => $this->gangnam->delete());

        $this->selectCenter($this->gangnam)
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장을 찾을 수 없습니다.');

        $this->assertFalse(CenterUser::withTrashed()->where('user_id', $this->user->id)->exists());
        $this->assertNull($this->user->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_센터_고르기를_할_수_없다()
    {
        // 트레이너 토큰은 회원 경로의 api 가드, 대표 경로의 owner 가드에서 통하지 않아 401 이다
        $trainer = Trainer::factory()->create(['center_id' => null]);

        $this->actingAs($trainer)
            ->selectCenter($this->gangnam)
            ->assertStatus(401);

        $this->assertNull($trainer->fresh()->center_id);
        $this->assertEquals(0, CenterUser::query()->where('center_id', $this->gangnam->id)->count());
    }

    public function test_명부를_이을_때_등록_정보를_확인한다()
    {
        $centerUser = $this->createUnlinkedCenterUser(['name' => '정태우', 'contact' => self::NEW_CONTACT]);
        $this->updateCenterUser($centerUser, ['contact' => self::CONTACT])->assertStatus(200);
        $this->assertNotNull($centerUser->fresh()->contact_changed_at);

        $this->actingAs($this->user);
        $this->selectCenter($this->gangnam)
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장에 등록된 이름과 달라 연결할 수 없어요. 헬스장에 확인해 주세요.');
        $this->assertNull($centerUser->fresh()->user_id);

        // 띄어쓰기만 다른 이름은 같은 이름이다
        $centerUser->fresh()->update(['name' => '박 서연']);
        $this->selectCenter($this->gangnam)->assertStatus(200)->assertJsonPath('data.center_user.id', $centerUser->id);
        $this->assertEquals($this->user->id, $centerUser->fresh()->user_id);
    }

    // 강남점 명부 행. 대표가 추가해 앱과 이어지지 않은 회원이다
    private function createUnlinkedCenterUser(array $attributes = []): CenterUser
    {
        return CenterUser::factory()->unlinked()->create(['center_id' => $this->gangnam->id, ...$attributes]);
    }

    // 회원 추가 모달. 이름과 연락처는 늘 보낸다
    private function storeCenterUser(array $data = [])
    {
        return $this->actingAs($this->owner)->json('post', '/api/owner/center-users', [
            'name' => '정태우',
            'contact' => self::NEW_CONTACT,
            ...$data,
        ]);
    }

    // 회원 수정 모달. 지금 이름과 연락처를 같이 보낸다 (모달이 지금 값으로 시작한다)
    private function updateCenterUser(CenterUser $centerUser, array $data = [])
    {
        return $this->actingAs($this->owner)->json('patch', "/api/owner/center-users/{$centerUser->id}", [
            'name' => $centerUser->name,
            'contact' => $centerUser->contact,
            ...$data,
        ]);
    }

    private function getCenterUsers(array $query = [])
    {
        return $this->actingAs($this->owner)->json('get', '/api/owner/center-users', $query);
    }

    private function getCenterUserSummary()
    {
        return $this->actingAs($this->owner)->json('get', '/api/owner/center-users/summary')->assertStatus(200);
    }

    private function requestLink(array $ids)
    {
        return $this->actingAs($this->owner)->json('post', '/api/owner/center-users/link-requests', ['ids' => $ids]);
    }

    // 김민수 PT 이용권. 완료 수업 $completedCount 개를 같이 만든다
    private function createKimMinsuTicket(CenterUser $centerUser, int $completedCount = 0, array $attributes = []): PtTicket
    {
        $ptTicket = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $this->kimMinsu->id, ...$attributes]);
        Lesson::factory()->for($ptTicket)->completed()->count($completedCount)->create();

        return $ptTicket;
    }

    // 다섯 가지 경우의 회원 (만료, 만료 임박, 휴면, 이용중, 지운 행)
    private function createStatusCenterUsers(): array
    {
        $expired = $this->createUnlinkedCenterUser(['name' => '김재현']);

        $expiring = $this->createUnlinkedCenterUser(['name' => '정태우']);
        Membership::factory()->for($expiring)->endingInDays(5)->create();

        $dormant = $this->createUnlinkedCenterUser(['name' => '조현우', 'joined_on' => today()->subDays(20)->toDateString()]);
        Membership::factory()->for($dormant)->create();

        $active = $this->createUnlinkedCenterUser(['name' => '유다인']);
        $this->createKimMinsuTicket($active);

        $deleted = $this->createUnlinkedCenterUser(['name' => '지운 회원']);
        $this->createKimMinsuTicket($deleted);
        $deleted->delete();

        return [
            UserStatus::EXPIRED => $expired,
            UserStatus::EXPIRING => $expiring,
            UserStatus::DORMANT => $dormant,
            UserStatus::ACTIVE => $active,
        ];
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원_숫자_카드와_상태별_인원을_조회할_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 10:00:00'));

        $centerUsers = $this->createStatusCenterUsers();
        $centerUsers[UserStatus::EXPIRED]->update(['joined_on' => '2026-10-31']);

        // 다른 센터 회원은 세지 않는다
        $yeoksamCenterUser = CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id]);
        PtTicket::factory()->for($yeoksamCenterUser)->create();

        $this->getCenterUserSummary()
            ->assertJsonPath('data.total_count', 4)
            // 이번 달 1일 ~ 오늘 가입: 정태우, 유다인 (오늘). 조현우는 20일 전(10월 30일), 김재현은 지난달 말일이다
            ->assertJsonPath('data.joined_this_month_count', 2)
            ->assertJsonPath('data.pt_active_count', 1)
            ->assertJsonPath('data.re_registration_rate', null)
            ->assertJsonPath('data.status_counts', [
                UserStatus::ACTIVE => 1,
                UserStatus::EXPIRING => 1,
                UserStatus::EXPIRED => 1,
                UserStatus::DORMANT => 1,
            ]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_재등록률을_조회할_수_있다()
    {
        // 끝난 NORMAL 이용권이 없으면 null
        $this->getCenterUserSummary()->assertJsonPath('data.re_registration_rate', null);

        // 끝난 NORMAL 이용권 회원 4명 (만료, 환불, 횟수 다 씀, 만료) 중 NORMAL 이용권 2개 이상 3명
        $reRegistered = $this->createUnlinkedCenterUser();
        PtTicket::factory()->for($reRegistered)->expired()->create(['trainer_id' => $this->kimMinsu->id]);
        $this->createKimMinsuTicket($reRegistered);

        $refunded = $this->createUnlinkedCenterUser();
        PtTicket::factory()->for($refunded)->refunded()->create(['trainer_id' => $this->kimMinsu->id]);
        PtTicket::factory()->for($refunded)->notStarted()->create(['trainer_id' => $this->kimMinsu->id]);

        $usedUp = $this->createUnlinkedCenterUser();
        $this->createKimMinsuTicket($usedUp, 10);
        PtTicket::factory()->for($usedUp)->expired()->create(['trainer_id' => $this->kimMinsu->id]);

        $notReRegistered = $this->createUnlinkedCenterUser();
        PtTicket::factory()->for($notReRegistered)->expired()->create(['trainer_id' => $this->kimMinsu->id]);

        // 무료 체험만 끝나고 NORMAL 하나를 산 회원은 분모에 들어가지 않는다
        $trialOnly = $this->createUnlinkedCenterUser();
        PtTicket::factory()->for($trialOnly)->expired()->create(['trainer_id' => $this->kimMinsu->id, 'type' => PtProductType::TRIAL, 'lesson_count' => 1, 'price' => 0]);
        $this->createKimMinsuTicket($trialOnly);

        // 이용 중인 NORMAL 이용권만 있는 회원도 분모에 들어가지 않는다
        $this->createKimMinsuTicket($this->createUnlinkedCenterUser());

        $this->getCenterUserSummary()->assertJsonPath('data.re_registration_rate', 75);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_자기_센터_회원_목록을_조회할_수_있다()
    {
        $older = $this->createUnlinkedCenterUser(['name' => '박서연', 'joined_on' => today()->subDays(10)->toDateString()]);
        $sameDayFirst = $this->createUnlinkedCenterUser(['name' => '정태우', 'joined_on' => today()->toDateString()]);
        $sameDaySecond = $this->createUnlinkedCenterUser(['name' => '한지원', 'joined_on' => today()->toDateString()]);

        // 가입일 최근순, 같으면 id 역순
        $response = $this->getCenterUsers(['per_page' => 2])->assertStatus(200);

        $this->assertEquals([$sameDaySecond->id, $sameDayFirst->id], collect($response->json('data'))->pluck('id')->all());
        $response->assertJsonPath('meta.total', 3)->assertJsonPath('meta.per_page', 2);

        $this->getCenterUsers(['page' => 2, 'per_page' => 2])->assertStatus(200)->assertJsonPath('data.0.id', $older->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상태로_회원_목록을_거를_수_있다()
    {
        $centerUsers = $this->createStatusCenterUsers();

        foreach ($centerUsers as $status => $centerUser) {
            $rows = $this->getCenterUsers(['status' => $status])->assertStatus(200)->json('data');

            $this->assertEquals([$centerUser->id], collect($rows)->pluck('id')->all(), $status);
        }

        // 대표 회원 관리에는 신규 탭이 없다
        $this->getCenterUsers(['status' => UserStatus::NEW])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이름으로_회원을_검색할_수_있다()
    {
        $parkSeoyeon = $this->createUnlinkedCenterUser(['name' => '박서연']);
        $this->createUnlinkedCenterUser(['name' => '정태우']);

        $rows = $this->getCenterUsers(['word' => '서연'])->assertStatus(200)->json('data');

        $this->assertEquals([$parkSeoyeon->id], collect($rows)->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원을_목록에서_보지_않는다()
    {
        $mine = $this->createUnlinkedCenterUser();
        CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id]);
        $this->createUnlinkedCenterUser()->delete();

        $rows = $this->getCenterUsers()->assertStatus(200)->json('data');

        $this->assertEquals([$mine->id], collect($rows)->pluck('id')->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_대표_회원_관리를_볼_수_없다()
    {
        $this->actingAs($this->kimMinsu)
            ->json('get', '/api/owner/center-users')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->actingAs($this->kimMinsu)->json('post', '/api/owner/center-users', ['name' => '정태우', 'contact' => self::NEW_CONTACT])->assertStatus(401);
        $this->assertFalse(CenterUser::query()->where('contact', self::NEW_CONTACT)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원을_추가할_수_있다()
    {
        $response = $this->storeCenterUser([
            'email' => 'taewoo@naver.com',
            'joined_on' => '2025-01-18',
        ])->assertStatus(200);

        $centerUser = CenterUser::query()->where('contact', self::NEW_CONTACT)->sole();
        $this->assertEquals(
            [$this->gangnam->id, null, '정태우', 'taewoo@naver.com', '2025-01-18', null],
            [$centerUser->center_id, $centerUser->user_id, $centerUser->name, $centerUser->email, $centerUser->joined_on, $centerUser->linked_at]
        );

        $response->assertJsonPath('data.id', $centerUser->id)
            ->assertJsonPath('data.user_id', null)
            ->assertJsonPath('data.contact', self::NEW_CONTACT)
            ->assertJsonPath('data.status', UserStatus::EXPIRED);

        // 가입일을 비우면 오늘이다. 상품 없이 보내면 회원권, 이용권, 결제가 생기지 않는다
        $this->storeCenterUser(['name' => '한지원', 'contact' => '01087654321'])->assertStatus(200);

        $hanJiwon = CenterUser::query()->where('contact', '01087654321')->sole();
        $this->assertEquals(today()->toDateString(), $hanJiwon->joined_on);
        $this->assertEquals(0, Membership::query()->count() + PtTicket::query()->count() + Payment::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원을_추가하면서_회원권을_등록하고_결제를_남길_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 10:00:00'));

        $this->storeCenterUser([
            'membership_product_id' => $this->oneMonth->id,
            'method' => PaymentMethod::CARD,
            'installment_months' => 0,
        ])->assertStatus(200)->assertJsonPath('data.membership.name', '정기 1개월');

        $membership = Membership::query()->sole();
        $this->assertEquals(
            [$this->oneMonth->id, '정기 1개월', 1, 89000, '2026-11-19', '2026-12-18'],
            [$membership->membership_product_id, $membership->name, $membership->months, $membership->price, $membership->started_on, $membership->ended_on]
        );

        $payment = Payment::query()->sole();
        $this->assertEquals(
            [$membership->id, null, null, '정기 1개월', 89000, PaymentMethod::CARD, 0, PaymentStatus::PAID, '2026-11-19 10:00:00'],
            [$payment->membership_id, $payment->pt_ticket_id, $payment->trainer_id, $payment->product_name, $payment->amount, $payment->method, $payment->installment_months, $payment->status, $payment->paid_at]
        );
        $this->assertEquals($membership->center_user_id, $payment->center_user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원을_추가하면서_PT_이용권을_등록하고_결제를_남길_수_있다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 10:00:00'));

        // 김민수와 id 가 같은 회원 계정. 알림이 그 계정에 생기지 않는다 (회원과 트레이너는 id 가 겹친다)
        $sameIdUser = User::query()->find($this->kimMinsu->id) ?? User::factory()->create(['id' => $this->kimMinsu->id]);

        $response = $this->storeCenterUser([
            'pt_product_id' => $this->pt15->id,
            'method' => PaymentMethod::CARD,
            'installment_months' => 3,
        ])->assertStatus(200);

        $ptTicket = PtTicket::query()->sole();
        $this->assertEquals(
            [$this->kimMinsu->id, $this->pt15->id, 'PT 15회', PtProductType::NORMAL, 15, 60, 800000, '2026-11-19', '2027-05-18'],
            [$ptTicket->trainer_id, $ptTicket->pt_product_id, $ptTicket->name, $ptTicket->type, $ptTicket->lesson_count, $ptTicket->lesson_minutes, $ptTicket->price, $ptTicket->started_on, $ptTicket->expired_on]
        );
        $response->assertJsonPath('data.pt_ticket.id', $ptTicket->id)
            ->assertJsonPath('data.pt_ticket.trainer.name', '김민수')
            ->assertJsonPath('data.pt_ticket.used_count', 0);

        $payment = Payment::query()->sole();
        $this->assertEquals(
            [$ptTicket->id, $this->kimMinsu->id, 'PT 15회', 800000, PaymentMethod::CARD, 3],
            [$payment->pt_ticket_id, $payment->trainer_id, $payment->product_name, $payment->amount, $payment->method, $payment->installment_months]
        );

        $trainerUser = TrainerUser::query()->sole();
        $this->assertEquals([$this->kimMinsu->id, $ptTicket->center_user_id, TrainerUserSource::TICKET], [$trainerUser->trainer_id, $trainerUser->center_user_id, $trainerUser->source]);

        // 김민수 트레이너 계정에 담당 회원 등록 알림 하나. 같은 id 의 회원 계정에는 생기지 않는다
        $notification = Notification::query()->where('type', NotificationType::USER_ASSIGNED)->sole();
        $this->assertEquals(
            [$this->kimMinsu->getMorphClass(), $this->kimMinsu->id, '정태우', '담당 회원으로 등록됐어요', 'trainer_user', $trainerUser->id],
            [$notification->account_type, $notification->account_id, $notification->title, $notification->message, $notification->notifiable_type, $notification->notifiable_id]
        );
        $this->assertFalse(Notification::query()->where('account_type', $sameIdUser->getMorphClass())->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_같은_센터에_이미_있는_연락처로_회원을_추가할_수_없다()
    {
        $this->createUnlinkedCenterUser(['contact' => self::NEW_CONTACT]);

        $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id, 'method' => PaymentMethod::CASH])
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 등록된 연락처입니다.');

        $this->assertEquals(1, CenterUser::query()->where('contact', self::NEW_CONTACT)->count());
        $this->assertEquals(0, Membership::query()->count() + Payment::query()->count());

        /*
         * 센터 행 lockForUpdate 뒤 같은 번호 행을 잠그는 조회로 다시 읽어 확인한다. 동시에 두 요청이 오는 경우는 SQLite 테스트로 재현되지 않아
         * MySQL 에서 같은 연락처 두 요청을 동시에 보내 하나만 생기는지 확인한다. 다른 센터의 같은 번호는 막지 않는다
         */
        CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id, 'contact' => '01087654321']);
        $this->storeCenterUser(['contact' => '01087654321'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_추가가_센터_잠금을_기다리는_사이_같은_번호_회원이_생기면_추가하지_않는다()
    {
        // 같은 번호 두 요청 가운데 뒤 요청이 센터 행을 잡은 때 앞 요청이 끝나 있던 순서를 흉내 낸다. 센터 행을 잡은 뒤 다시 읽어 막는다
        $this->changeWhenLocked($this->gangnam, fn () => $this->createUnlinkedCenterUser(['contact' => self::NEW_CONTACT]));

        $this->storeCenterUser()
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 등록된 연락처입니다.');

        $this->assertEquals(1, CenterUser::query()->where('contact', self::NEW_CONTACT)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원을_추가할_때_트레이너_같은_번호_명부_행_센터_순서로_잡는다()
    {
        // 잠그는 순서는 트레이너, 명부 행, 센터다 (00 공통 규칙). 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        // 같은 번호 행이 있어 막히는 경우. 같은 번호 행을 잡는 단계가 트레이너와 센터 사이에 있다
        $sameContact = $this->createUnlinkedCenterUser(['contact' => self::NEW_CONTACT]);
        $lockOrder = $this->recordLockOrder(['트레이너' => $this->kimMinsu, '같은 번호 명부 행' => $sameContact, '센터' => $this->gangnam], [CenterUser::class, PtTicket::class, Payment::class, TrainerUser::class]);

        $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'method' => PaymentMethod::CARD])
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 등록된 연락처입니다.');
        $this->assertEquals(['트레이너', '같은 번호 명부 행', '센터'], $lockOrder->all());

        // 만드는 경우. 새 명부 행, 이용권, 결제, 연결은 센터 행을 잡은 뒤에 넣는다 (넣을 때 외래 키가 센터 행을 공유 잠금으로 잡는다)
        $sameContact->delete();
        $lockOrder = $this->recordLockOrder(['트레이너' => $this->kimMinsu, '센터' => $this->gangnam], [CenterUser::class, PtTicket::class, Payment::class, TrainerUser::class]);

        $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'method' => PaymentMethod::CARD])->assertStatus(200);
        $this->assertEquals(['트레이너', '센터', 'new CenterUser', 'new PtTicket', 'new Payment', 'new TrainerUser'], $lockOrder->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_지운_회원과_같은_연락처로_회원을_추가할_수_있다()
    {
        $deleted = $this->createUnlinkedCenterUser(['contact' => self::NEW_CONTACT]);
        $deleted->delete();

        $centerUserId = $this->storeCenterUser()->assertStatus(200)->json('data.id');

        $this->assertNotEquals($deleted->id, $centerUserId);
        $this->assertEquals(1, CenterUser::query()->where('contact', self::NEW_CONTACT)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_상품으로_등록할_수_없다()
    {
        $yeoksamProduct = MembershipProduct::factory()->create(['center_id' => $this->yeoksam->id]);
        $deletedProduct = PtProduct::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $this->kimMinsu->id]);
        $deletedProduct->delete();

        foreach ([['membership_product_id' => $yeoksamProduct->id], ['pt_product_id' => $deletedProduct->id], ['membership_product_id' => $this->oneMonth->id + 100]] as $data) {
            $this->storeCenterUser([...$data, 'method' => PaymentMethod::CARD])
                ->assertStatus(403)
                ->assertJsonPath('message', '헬스장 상품을 찾을 수 없습니다.');
        }

        // 숨긴 상품은 고를 수 있다 (정해야할것 04-B)
        $this->oneMonth->update(['is_visible' => 0]);
        $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id, 'method' => PaymentMethod::CARD])->assertStatus(200);

        $this->assertEquals(1, CenterUser::query()->count());
        $this->assertEquals(1, Membership::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_활동중이_아닌_트레이너를_담당으로_고를_수_없다()
    {
        $onLeave = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $resigned = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);
        $otherCenter = $this->createTrainer('도현', [$this->yeoksam->id => CenterTrainerStatus::ACTIVE]);
        // 관리자 탈퇴 처리는 계정 행만 지워 소속 행이 ACTIVE 로 남는다 (정해야할것 16-10)
        $withdrawn = $this->createTrainer('박민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $withdrawn->delete();

        foreach ([$onLeave->id, $resigned->id, $otherCenter->id, $withdrawn->id, $this->kimMinsu->id + 100] as $trainerId) {
            $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'trainer_id' => $trainerId, 'method' => PaymentMethod::CARD])
                ->assertStatus(403)
                ->assertJsonPath('message', '활동중인 소속 트레이너만 고를 수 있습니다.');
        }

        // 상품의 담당 트레이너가 휴직, 탈퇴했을 때도 같다
        foreach ([$onLeave, $withdrawn] as $productTrainer) {
            $product = PtProduct::factory()->create(['center_id' => $this->gangnam->id, 'trainer_id' => $productTrainer->id]);

            $this->storeCenterUser(['pt_product_id' => $product->id, 'method' => PaymentMethod::CARD])
                ->assertStatus(403)
                ->assertJsonPath('message', '활동중인 소속 트레이너만 고를 수 있습니다.');
        }

        $this->assertEquals(0, CenterUser::query()->where('contact', self::NEW_CONTACT)->count() + PtTicket::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이용이_정지된_트레이너를_담당으로_PT_이용권을_등록하거나_담당을_바꿀_수_없다()
    {
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $centerUser = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser);
        $parkJungho->changeSuspension(true);

        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '이용이 정지된 트레이너는 담당으로 선택할 수 없습니다.');
        $this->assertEquals($this->kimMinsu->id, $ptTicket->fresh()->trainer_id);

        $this->kimMinsu->changeSuspension(true);

        $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'method' => PaymentMethod::CARD])
            ->assertStatus(403)
            ->assertJsonPath('message', '이용이 정지된 트레이너는 담당으로 선택할 수 없습니다.');
        $this->assertEquals(0, CenterUser::query()->where('contact', self::NEW_CONTACT)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_PT_이용권_등록이_잠금을_기다리는_사이_트레이너가_휴직으로_바뀌면_등록하지_않는다()
    {
        // 대표 퇴사, 휴직 처리(트레이너 행을 잡고 소속 상태를 바꾼다)가 먼저 끝난 순서를 흉내 낸다. 트레이너 행을 잡은 뒤 소속 상태를 본다
        $this->changeWhenLocked($this->kimMinsu, fn () => CenterTrainer::query()->where('trainer_id', $this->kimMinsu->id)->update(['status' => CenterTrainerStatus::ON_LEAVE]));

        $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'method' => PaymentMethod::CARD])
            ->assertStatus(403)
            ->assertJsonPath('message', '활동중인 소속 트레이너만 고를 수 있습니다.');

        $this->assertEquals(0, CenterUser::query()->where('contact', self::NEW_CONTACT)->count() + PtTicket::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_담당_트레이너_칸을_비우면_상품의_담당_트레이너로_PT_이용권을_등록한다()
    {
        /*
         * PT 상품은 담당 트레이너가 비지 않는다(pt_products.trainer_id 필수, 00 PtProduct). 그래서 설계의 "상품 trainer_id 와 요청 trainer_id 가 모두 비면" 은 생기지 않고,
         * 담당 트레이너 칸을 비우면 상품의 담당 트레이너로 등록되어 담당 트레이너가 빈 이용권이 만들어지지 않는다
         */
        $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'method' => PaymentMethod::CARD])->assertStatus(200);

        $this->assertEquals([$this->kimMinsu->id], PtTicket::query()->pluck('trainer_id')->all());
        $this->assertNotNull(TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->first());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상품의_담당_트레이너와_다른_트레이너를_고를_수_없다()
    {
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'trainer_id' => $parkJungho->id, 'method' => PaymentMethod::CARD])
            ->assertStatus(403)
            ->assertJsonPath('message', '이 상품의 담당 트레이너와 다릅니다.');

        // 상품의 담당 트레이너와 같으면 된다
        $this->storeCenterUser(['pt_product_id' => $this->pt15->id, 'trainer_id' => $this->kimMinsu->id, 'method' => PaymentMethod::CARD])->assertStatus(200);
        $this->assertEquals(1, PtTicket::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_PT_종류_없이_담당_트레이너만_골라_회원을_추가할_수_없다()
    {
        $this->storeCenterUser(['trainer_id' => $this->kimMinsu->id, 'membership_product_id' => $this->oneMonth->id, 'method' => PaymentMethod::CARD])
            ->assertStatus(403)
            ->assertJsonPath('message', '담당 트레이너는 PT 종류와 같이 골라 주세요.');

        $this->assertEquals(0, CenterUser::query()->where('contact', self::NEW_CONTACT)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_결제_방식_없이_유료_상품을_등록할_수_없다()
    {
        $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '결제 방식을 골라 주세요.');

        // 0원 상품과 같이 골라도 유료 상품이 있으면 막는다
        $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id, 'pt_product_id' => $this->trial->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '결제 방식을 골라 주세요.');

        $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id, 'method' => 'COUPON'])->assertStatus(422);

        $this->assertEquals(0, CenterUser::query()->where('contact', self::NEW_CONTACT)->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_카드가_아닌_결제에_할부를_고를_수_없다()
    {
        foreach ([PaymentMethod::CASH, PaymentMethod::TRANSFER] as $method) {
            $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id, 'method' => $method, 'installment_months' => 3])
                ->assertStatus(403)
                ->assertJsonPath('message', '할부는 카드 결제만 고를 수 있습니다.');
        }

        // 할부는 0(일시불) 또는 2 ~ 12 개월이다 (정해야할것 11-N)
        foreach ([1, 13] as $installmentMonths) {
            $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id, 'method' => PaymentMethod::CARD, 'installment_months' => $installmentMonths])->assertStatus(422);
        }

        $this->storeCenterUser(['membership_product_id' => $this->oneMonth->id, 'method' => PaymentMethod::CASH, 'installment_months' => 0])->assertStatus(200);
        $this->assertEquals([PaymentMethod::CASH, 0], [Payment::query()->sole()->method, Payment::query()->sole()->installment_months]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_무료_체험을_했던_회원에게_다시_무료_체험을_등록할_수_없다()
    {
        $centerUser = $this->createUnlinkedCenterUser();
        $usedTrial = PtTicket::factory()->for($centerUser)->create(['trainer_id' => $this->kimMinsu->id, 'type' => PtProductType::TRIAL, 'lesson_count' => 1, 'price' => 0]);
        // 지운 무료 체험 이용권도 센다 (정해야할것 00-14)
        $usedTrial->delete();

        $this->updateCenterUser($centerUser, ['pt_product_id' => $this->trial->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '무료 체험은 한 번만 등록할 수 있습니다.');

        $this->assertEquals(0, PtTicket::query()->count());

        // 무료 체험을 하지 않은 회원은 등록된다
        $this->updateCenterUser($this->createUnlinkedCenterUser(), ['pt_product_id' => $this->trial->id])->assertStatus(200);
        $this->assertEquals(1, PtTicket::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_가격이_0원인_상품을_등록하면_결제를_남기지_않는다()
    {
        $this->storeCenterUser(['pt_product_id' => $this->trial->id])->assertStatus(200);

        $ptTicket = PtTicket::query()->sole();
        $this->assertEquals([PtProductType::TRIAL, 0, 1], [$ptTicket->type, $ptTicket->price, $ptTicket->lesson_count]);
        $this->assertEquals(0, Payment::query()->count());
        $this->assertTrue(TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $ptTicket->center_user_id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원_정보를_수정할_수_있다()
    {
        $centerUser = $this->createUnlinkedCenterUser(['name' => '정태우', 'contact' => self::NEW_CONTACT, 'email' => 'taewoo@naver.com', 'joined_on' => '2025-01-18']);

        $this->updateCenterUser($centerUser, ['name' => '정태호', 'contact' => '01087654321', 'email' => 'taeho@naver.com'])
            ->assertStatus(200)
            ->assertJsonPath('data.name', '정태호')
            ->assertJsonPath('data.contact', '01087654321');

        // 가입일은 보냈을 때만 바꾼다 (수정 모달의 가입일 칸이 비어서 시작한다). 상품을 보내지 않으면 회원권, 이용권, 결제는 그대로다
        $centerUser->refresh();
        $this->assertEquals(['정태호', '01087654321', 'taeho@naver.com', '2025-01-18'], [$centerUser->name, $centerUser->contact, $centerUser->email, $centerUser->joined_on]);
        $this->assertEquals(0, Membership::query()->count() + PtTicket::query()->count() + Payment::query()->count());

        $this->updateCenterUser($centerUser, ['email' => null, 'joined_on' => '2025-02-01'])->assertStatus(200);

        $centerUser->refresh();
        $this->assertEquals([null, '2025-02-01'], [$centerUser->email, $centerUser->joined_on]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원_수정에서_회원권과_PT_이용권을_다시_등록할_수_있다()
    {
        $centerUser = $this->createUnlinkedCenterUser();
        $oldMembership = Membership::factory()->for($centerUser)->expired()->create();
        $oldTicket = $this->createKimMinsuTicket($centerUser, 0, ['started_on' => today()->subMonths(6)->toDateString(), 'expired_on' => today()->subDay()->toDateString()]);
        Payment::factory()->create(['center_user_id' => $centerUser->id, 'membership_id' => $oldMembership->id]);
        $codeLink = TrainerUser::factory()->byCode()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id]);

        $this->updateCenterUser($centerUser, [
            'membership_product_id' => $this->oneMonth->id,
            'pt_product_id' => $this->pt15->id,
            'method' => PaymentMethod::TRANSFER,
        ])->assertStatus(200)
            ->assertJsonPath('data.membership.name', '정기 1개월')
            ->assertJsonPath('data.pt_ticket.name', 'PT 15회')
            ->assertJsonPath('data.status', UserStatus::ACTIVE);

        // 기존 행은 그대로이고 회원권, 이용권, 결제가 하나씩 늘었다 (정해야할것 11-I)
        $this->assertEquals(2, Membership::query()->count());
        $this->assertEquals(2, PtTicket::query()->count());
        $this->assertEquals(3, Payment::query()->count());
        $this->assertNotNull($oldMembership->fresh());
        $this->assertNotNull($oldTicket->fresh());

        // 트레이너 코드로 이미 이어진 담당 트레이너는 연결이 그대로이고 담당 회원 등록 알림을 보내지 않는다
        $this->assertEquals(TrainerUserSource::CODE, $codeLink->fresh()->source);
        $this->assertEquals(1, TrainerUser::query()->count());
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원권이_남은_회원에게_재등록하면_끝나는_날_다음날부터_시작한다()
    {
        $this->travelTo(Carbon::parse('2026-11-19 10:00:00'));

        $centerUser = $this->createUnlinkedCenterUser();
        Membership::factory()->for($centerUser)->create(['started_on' => '2026-11-01', 'ended_on' => '2026-11-30']);
        // 환불한 회원권과 끝난 회원권은 잇지 않는다
        Membership::factory()->for($centerUser)->refunded()->create(['started_on' => '2026-11-01', 'ended_on' => '2027-10-31']);
        Membership::factory()->for($centerUser)->create(['started_on' => '2026-08-01', 'ended_on' => '2026-10-31']);

        $this->updateCenterUser($centerUser, ['membership_product_id' => $this->threeMonths->id, 'method' => PaymentMethod::CARD])->assertStatus(200);

        $registered = Membership::query()->latest('id')->firstOrFail();
        $this->assertEquals(['2026-12-01', '2027-02-28'], [$registered->started_on, $registered->ended_on]);

        // 시작 전 재등록분이 있으면 그 끝 다음 날부터다 (잇따라 등록해도 기간이 겹치지 않는다)
        $this->updateCenterUser($centerUser, ['membership_product_id' => $this->oneMonth->id, 'method' => PaymentMethod::CARD])->assertStatus(200);

        $nextRegistered = Membership::query()->latest('id')->firstOrFail();
        $this->assertEquals(['2027-03-01', '2027-03-31'], [$nextRegistered->started_on, $nextRegistered->ended_on]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_PT_이용권의_담당_트레이너를_바꿀_수_있다()
    {
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $centerUser = $this->createUnlinkedCenterUser(['name' => '유다인']);
        TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id]);

        // 지금 PT 이용권은 살아 있는 것 중 만료일이 가장 이른 것이다 (00)
        $current = $this->createKimMinsuTicket($centerUser, 3, ['expired_on' => today()->addMonth()->toDateString()]);
        $later = $this->createKimMinsuTicket($centerUser, 0, ['expired_on' => today()->addMonths(3)->toDateString()]);
        $payment = Payment::factory()->create(['center_user_id' => $centerUser->id, 'pt_ticket_id' => $current->id, 'trainer_id' => $this->kimMinsu->id]);

        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])
            ->assertStatus(200)
            ->assertJsonPath('data.pt_ticket.id', $current->id)
            ->assertJsonPath('data.pt_ticket.trainer.name', '박정호');

        $this->assertEquals($parkJungho->id, $current->fresh()->trainer_id);
        $this->assertEquals($this->kimMinsu->id, $later->fresh()->trainer_id);

        // 새 트레이너와 PT 이용권 경로로 이어지고, 이전 트레이너 연결은 그대로다
        $this->assertEquals(TrainerUserSource::TICKET, TrainerUser::query()->where('trainer_id', $parkJungho->id)->where('center_user_id', $centerUser->id)->sole()->source);
        $this->assertTrue(TrainerUser::query()->where('trainer_id', $this->kimMinsu->id)->where('center_user_id', $centerUser->id)->exists());

        // 알림은 새 트레이너 계정에만 생긴다
        $notification = Notification::query()->sole();
        $this->assertEquals([NotificationType::USER_ASSIGNED, $parkJungho->getMorphClass(), $parkJungho->id], [$notification->type, $notification->account_type, $notification->account_id]);

        // 그 이용권의 지난 결제 트레이너는 바꾸지 않는다 (정산은 수업의 trainer_id 로 센다)
        $this->assertEquals($this->kimMinsu->id, $payment->fresh()->trainer_id);

        // 지금 담당과 같으면 아무것도 바뀌지 않는다
        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])->assertStatus(200);
        $this->assertEquals(1, Notification::query()->count());
        $this->assertEquals(2, TrainerUser::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_활동중이_아닌_트레이너로_담당_트레이너를_바꿀_수_없다()
    {
        // 휴직, 퇴사, 다른 센터 소속, 관리자가 탈퇴 처리한 트레이너(소속 행은 ACTIVE 로 남는다), 없는 trainers id
        $onLeave = $this->createTrainer('노수민', [$this->gangnam->id => CenterTrainerStatus::ON_LEAVE]);
        $resigned = $this->createTrainer('조현우', [$this->gangnam->id => CenterTrainerStatus::RESIGNED]);
        $otherCenter = $this->createTrainer('도현', [$this->yeoksam->id => CenterTrainerStatus::ACTIVE]);
        $withdrawn = $this->createTrainer('박민수', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $withdrawn->delete();

        $centerUser = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser);

        foreach ([$onLeave->id, $resigned->id, $otherCenter->id, $withdrawn->id, $withdrawn->id + 100] as $trainerId) {
            $this->updateCenterUser($centerUser, ['trainer_id' => $trainerId])
                ->assertStatus(403)
                ->assertJsonPath('message', '활동중인 소속 트레이너만 고를 수 있습니다.');

            $this->assertEquals($this->kimMinsu->id, $ptTicket->fresh()->trainer_id, (string) $trainerId);
        }

        $this->assertEquals(0, TrainerUser::query()->count());
        $this->assertEquals(0, Notification::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_예정_수업이_있는_PT_이용권의_담당_트레이너를_바꿀_수_없다()
    {
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $centerUser = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser, 2);

        foreach ([LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS] as $status) {
            $lesson = Lesson::factory()->for($ptTicket)->create(['status' => $status]);

            $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])
                ->assertStatus(403)
                ->assertJsonPath('message', '예정된 수업이 있어 담당 트레이너를 바꿀 수 없습니다.');

            $lesson->update(['status' => LessonStatus::CANCELED]);
        }

        $this->assertEquals($this->kimMinsu->id, $ptTicket->fresh()->trainer_id);
        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_대기_중인_예약_신청이_있는_PT_이용권의_담당_트레이너를_바꿀_수_없다()
    {
        // 신청한 트레이너가 그 이용권으로 수업을 만들어, 담당을 바꾼 뒤 수락하면 담당이 아닌 트레이너의 수업이 생긴다 (설계에 없어 더한 거절)
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $centerUser = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser);
        $ptBooking = PtBooking::factory()->create([
            'center_user_id' => $centerUser->id,
            'trainer_id' => $this->kimMinsu->id,
            'pt_ticket_id' => $ptTicket->id,
            'scheduled_started_at' => today()->addDay()->setTime(19, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->addDay()->setTime(20, 0)->format('Y-m-d H:i:s'),
            'status' => PtBookingStatus::PENDING,
        ]);

        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '대기 중인 예약 신청이 있어 담당 트레이너를 바꿀 수 없습니다.');

        // 예약 시각이 지난 대기 신청은 수락할 수 없어 막지 않는다 (정해야할것 07-6)
        $ptBooking->update([
            'scheduled_started_at' => today()->subDay()->setTime(19, 0)->format('Y-m-d H:i:s'),
            'scheduled_ended_at' => today()->subDay()->setTime(20, 0)->format('Y-m-d H:i:s'),
        ]);

        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])->assertStatus(200);
        $this->assertEquals($parkJungho->id, $ptTicket->fresh()->trainer_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_살아_있는_PT_이용권이_없는_회원의_담당_트레이너만_바꿀_수_없다()
    {
        $centerUser = $this->createUnlinkedCenterUser();
        PtTicket::factory()->for($centerUser)->expired()->create(['trainer_id' => $this->kimMinsu->id]);
        PtTicket::factory()->for($centerUser)->refunded()->create(['trainer_id' => $this->kimMinsu->id]);

        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);

        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '담당 트레이너를 바꿀 PT 이용권이 없습니다.');

        $this->assertFalse(TrainerUser::query()->where('trainer_id', $parkJungho->id)->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_담당_트레이너를_바꾸는_사이_이용권을_환불하면_바꾸지_않는다()
    {
        /*
         * 대표 환불(결제 행, 이용권 순으로 잡는다)이 명부 행을 잡은 때 먼저 끝나 있던 순서를 흉내 낸다. 지금 PT 이용권은 명부 행을 잡은 뒤에 고르고,
         * 고른 뒤 이용권 행을 잡을 때 환불이 끝난 경우는 잡은 이용권 행의 값으로 다시 본다 (그 사이는 SQLite 테스트 DB 로 재현되지 않는다)
         */
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $centerUser = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser);
        $this->changeWhenLocked($centerUser, fn () => PtTicket::query()->whereKey($ptTicket->id)->update(['refunded_at' => now()->format('Y-m-d H:i:s')]));

        $this->updateCenterUser($centerUser, ['trainer_id' => $parkJungho->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '담당 트레이너를 바꿀 PT 이용권이 없습니다.');

        $this->assertEquals($this->kimMinsu->id, $ptTicket->fresh()->trainer_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원을_수정할_때_트레이너_명부_행_같은_번호_명부_행_이용권_센터_순서로_잡는다()
    {
        // 잠그는 순서는 트레이너, 명부 행, 이용권, 센터다 (00 공통 규칙). 교착은 SQLite 테스트 DB 로 재현되지 않아 잡는 순서만 본다
        $parkJungho = $this->createTrainer('박정호', [$this->gangnam->id => CenterTrainerStatus::ACTIVE]);
        $centerUser = $this->createUnlinkedCenterUser(['contact' => self::NEW_CONTACT]);
        $ptTicket = $this->createKimMinsuTicket($centerUser);
        $data = [
            'contact' => '01087654321',
            'trainer_id' => $parkJungho->id,
            'membership_product_id' => $this->oneMonth->id,
            'method' => PaymentMethod::CARD,
        ];

        // 바꿀 번호의 같은 번호 행이 있어 막히는 경우. 고칠 명부 행 다음, 이용권 앞에서 같은 번호 행을 잡는다
        $sameContact = $this->createUnlinkedCenterUser(['contact' => '01087654321']);
        $lockOrder = $this->recordLockOrder(['트레이너' => $parkJungho, '고칠 명부 행' => $centerUser, '같은 번호 명부 행' => $sameContact, '이용권' => $ptTicket, '센터' => $this->gangnam]);

        $this->updateCenterUser($centerUser, $data)
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 등록된 연락처입니다.');
        $this->assertEquals(['트레이너', '고칠 명부 행', '같은 번호 명부 행', '이용권', '센터'], $lockOrder->all());
        $this->assertEquals($this->kimMinsu->id, $ptTicket->fresh()->trainer_id);

        // 같은 번호 행이 없으면 바뀐다. 새 회원권, 결제, 연결은 센터 행을 잡은 뒤에 넣는다
        $sameContact->delete();
        $lockOrder = $this->recordLockOrder(['트레이너' => $parkJungho, '고칠 명부 행' => $centerUser, '이용권' => $ptTicket, '센터' => $this->gangnam], [Membership::class, Payment::class, TrainerUser::class]);

        $this->updateCenterUser($centerUser, $data)->assertStatus(200);

        $this->assertEquals(['트레이너', '고칠 명부 행', '이용권', '센터', 'new Membership', 'new Payment', 'new TrainerUser'], $lockOrder->all());
        $this->assertEquals('01087654321', $centerUser->fresh()->contact);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_회원과_겹치는_연락처로_수정할_수_없다()
    {
        $centerUser = $this->createUnlinkedCenterUser(['contact' => self::NEW_CONTACT]);
        $this->createUnlinkedCenterUser(['contact' => '01087654321']);

        $this->updateCenterUser($centerUser, ['contact' => '01087654321'])
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 등록된 연락처입니다.');

        $this->assertEquals(self::NEW_CONTACT, $centerUser->fresh()->contact);

        // 자기 행의 연락처 그대로는 겹치는 것이 아니다
        $this->updateCenterUser($centerUser, ['name' => '정태호'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_앱과_연동된_회원의_연락처를_바꿀_수_없다()
    {
        $linked = $this->createCenterUser($this->gangnam->id, '이지훈');

        $this->updateCenterUser($linked, ['contact' => '01087654321'])
            ->assertStatus(403)
            ->assertJsonPath('message', '앱과 연동된 회원의 연락처는 바꿀 수 없습니다.');

        $this->assertNotEquals('01087654321', $linked->fresh()->contact);

        // 이름, 이메일은 바꿀 수 있다
        $this->updateCenterUser($linked, ['name' => '이지훈 (센터)', 'email' => 'jihoon@gmail.com'])->assertStatus(200);
        $this->assertEquals('이지훈 (센터)', $linked->fresh()->name);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원을_수정할_수_없다()
    {
        $yeoksamCenterUser = CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id, 'name' => '정태우']);

        $this->updateCenterUser($yeoksamCenterUser, ['name' => '정태호', 'membership_product_id' => $this->oneMonth->id, 'method' => PaymentMethod::CARD])
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 센터 회원만 관리할 수 있습니다.');

        $this->assertEquals('정태우', $yeoksamCenterUser->fresh()->name);
        $this->assertEquals(0, Membership::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_회원을_삭제할_수_있다()
    {
        $centerUser = $this->createCenterUser($this->gangnam->id, '이지훈');
        $membership = Membership::factory()->for($centerUser)->create();
        $ptTicket = $this->createKimMinsuTicket($centerUser, 2);
        $payment = Payment::factory()->create(['center_user_id' => $centerUser->id, 'pt_ticket_id' => $ptTicket->id, 'trainer_id' => $this->kimMinsu->id]);
        $trainerUser = TrainerUser::factory()->create(['trainer_id' => $this->kimMinsu->id, 'center_user_id' => $centerUser->id]);

        $this->actingAs($this->owner)->json('delete', "/api/owner/center-users/{$centerUser->id}")->assertStatus(200);

        // soft delete. 회원권, 이용권, 결제, 트레이너 연결은 남는다
        $this->assertTrue($centerUser->fresh()->trashed());
        $this->assertNotNull($membership->fresh());
        $this->assertNotNull($ptTicket->fresh());
        $this->assertNotNull($trainerUser->fresh());
        $this->assertEquals($centerUser->name, $payment->fresh()->centerUser->name);

        // 대표 회원 목록과 트레이너앱 회원 목록에서 빠진다
        $this->assertEquals([], $this->getCenterUsers()->assertStatus(200)->json('data'));
        $this->actingAs($this->kimMinsu)->json('get', '/api/trainer/users')->assertStatus(200)->assertJsonPath('data', [])->assertJsonPath('total_count', 0);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_예정_수업이_있는_회원을_삭제할_수_없다()
    {
        $centerUser = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser);

        foreach ([LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS] as $status) {
            $lesson = Lesson::factory()->for($ptTicket)->create(['status' => $status]);

            $this->actingAs($this->owner)
                ->json('delete', "/api/owner/center-users/{$centerUser->id}")
                ->assertStatus(403)
                ->assertJsonPath('message', '예정된 수업이 있는 회원은 삭제할 수 없습니다.');

            $lesson->update(['status' => LessonStatus::COMPLETED]);
        }

        $this->assertFalse($centerUser->fresh()->trashed());
        $this->actingAs($this->owner)->json('delete', "/api/owner/center-users/{$centerUser->id}")->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_삭제가_잠금을_기다리는_사이_수업이_생기면_삭제하지_않는다()
    {
        // 예약 수락(명부 행을 잡고 수업을 만든다)이 먼저 끝난 순서를 흉내 낸다. 명부 행을 잡은 뒤 수업을 본다
        $centerUser = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser);
        $this->changeWhenLocked($centerUser, fn () => Lesson::factory()->for($ptTicket)->create());

        $this->actingAs($this->owner)
            ->json('delete', "/api/owner/center-users/{$centerUser->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '예정된 수업이 있는 회원은 삭제할 수 없습니다.');

        $this->assertFalse($centerUser->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원을_삭제할_수_없다()
    {
        $yeoksamCenterUser = CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id]);

        $this->actingAs($this->owner)
            ->json('delete', "/api/owner/center-users/{$yeoksamCenterUser->id}")
            ->assertStatus(403)
            ->assertJsonPath('message', '자기 센터 회원만 관리할 수 있습니다.');

        $this->assertFalse($yeoksamCenterUser->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_연동이_필요한_회원에게_연동_요청을_보낼_수_있다()
    {
        config(['app.client_url' => 'https://app.prot.co.kr']);
        $unlinked = $this->createUnlinkedCenterUser(['contact' => self::NEW_CONTACT]);
        $linked = $this->createCenterUser($this->gangnam->id, '이지훈');

        $this->requestLink([$unlinked->id, $linked->id])
            ->assertStatus(200)
            ->assertJsonPath('data.sent_count', 1);

        // 앱과 이어진 행은 건너뛰고, 이어지지 않은 행의 휴대폰으로 앱 설치 안내 문자를 보낸다
        $this->assertCount(1, $this->sms->sentMessages);
        [$contact, $message] = $this->sms->sentMessages[0];
        $this->assertEquals(self::NEW_CONTACT, $contact);
        $this->assertStringContainsString('스트롱핏 강남점에서 PROT 앱 연동을 요청했어요.', $message);
        $this->assertStringContainsString('스트롱핏 강남점을 선택하시면', $message);
        $this->assertStringEndsWith("\n앱 설치: https://app.prot.co.kr/install?center={$this->gangnam->id}", $message);

        // 명부 행은 바뀌지 않는다
        $this->assertNull($unlinked->fresh()->user_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_이미_연동된_회원만_골라_연동_요청을_보낼_수_없다()
    {
        $linked = $this->createCenterUser($this->gangnam->id, '이지훈');

        $this->requestLink([$linked->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '연동 요청을 보낼 회원이 없습니다.');

        $this->assertEquals([], $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_같은_회원에게_하루에_두_번_연동_요청을_보낼_수_없다()
    {
        $unlinked = $this->createUnlinkedCenterUser();

        // 보낸 행은 캐시 키를 남긴다. 키는 Cache::add 로 없을 때만 넣어 같은 행에 두 요청이 동시에 와도 하나만 보낸다 (동시 요청은 테스트로 재현되지 않는다)
        $this->requestLink([$unlinked->id])->assertStatus(200);
        $this->assertTrue(Cache::has(CenterUser::getLinkRequestKey($unlinked->id)));

        $this->requestLink([$unlinked->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '연동 요청을 보낼 회원이 없습니다.');

        $this->assertCount(1, $this->sms->sentMessages);

        // 다른 요청이 먼저 키를 넣은 행은 보내지 않는다
        $other = $this->createUnlinkedCenterUser();
        Cache::add(CenterUser::getLinkRequestKey($other->id), true, CenterUser::LINK_REQUEST_DECAY_SECONDS);
        $this->requestLink([$other->id])->assertStatus(403)->assertJsonPath('message', '연동 요청을 보낼 회원이 없습니다.');
        $this->assertCount(1, $this->sms->sentMessages);

        // 하루가 지나면 다시 보낸다 (정해야할것 11-M)
        $this->travel(CenterUser::LINK_REQUEST_DECAY_SECONDS + 1)->seconds();
        $this->requestLink([$unlinked->id])->assertStatus(200);
        $this->assertCount(2, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 연동_요청_문자를_보내지_못하면_실패를_알리고_바로_다시_보낼_수_있다()
    {
        $unlinked = $this->createUnlinkedCenterUser();
        $this->app->instance(Sms::class, new class extends Sms {
            public function send(array $contacts, string $message): void
            {
                throw new SmsException(Sms::FAILED_MESSAGE);
            }
        });

        $this->requestLink([$unlinked->id])
            ->assertStatus(403)
            ->assertJsonPath('message', Sms::FAILED_MESSAGE);

        // 보내지 못한 행은 24시간 제한을 남기지 않는다
        $this->assertFalse(Cache::has(CenterUser::getLinkRequestKey($unlinked->id)));

        $this->app->instance(Sms::class, $this->sms);
        $this->requestLink([$unlinked->id])->assertStatus(200);
        $this->assertCount(1, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운영에_문자_발송_설정이_없어_오류가_나도_연동_요청_제한을_남기지_않는다()
    {
        $unlinked = $this->createUnlinkedCenterUser();
        Http::fake();
        config(['app.client_url' => 'https://app.prot.co.kr', 'services.sens.access_key' => null]);
        $this->app->instance(Sms::class, new Sms());

        $this->requestLink([$unlinked->id])->assertStatus(500);

        // 설정을 채운 뒤 바로 다시 보낼 수 있게 24시간 제한을 남기지 않는다
        $this->assertFalse(Cache::has(CenterUser::getLinkRequestKey($unlinked->id)));
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_다른_센터_회원에게_연동_요청을_보낼_수_없다()
    {
        $mine = $this->createUnlinkedCenterUser();
        $yeoksamCenterUser = CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id]);
        $deleted = $this->createUnlinkedCenterUser();
        $deleted->delete();

        foreach ([$yeoksamCenterUser->id, $deleted->id] as $otherId) {
            $this->requestLink([$mine->id, $otherId])
                ->assertStatus(403)
                ->assertJsonPath('message', '자기 센터 회원만 고를 수 있습니다.');
        }

        $this->assertEquals([], $this->sms->sentMessages);
        $this->requestLink(['abc'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_유효한_회원권과_PT_이용권이_없는_회원을_만료로_본다()
    {
        $neverBought = $this->createUnlinkedCenterUser();

        $expired = $this->createUnlinkedCenterUser();
        Membership::factory()->for($expired)->expired()->create();
        PtTicket::factory()->for($expired)->expired()->create(['trainer_id' => $this->kimMinsu->id]);

        $refunded = $this->createUnlinkedCenterUser();
        Membership::factory()->for($refunded)->refunded()->create();

        // 12회를 모두 완료한 12회 이용권 (대표 회원 표 김재현 "12/12 완료")
        $usedUp = $this->createUnlinkedCenterUser();
        $this->createKimMinsuTicket($usedUp, 12, ['lesson_count' => 12]);

        $rows = collect($this->getCenterUsers(['status' => UserStatus::EXPIRED])->assertStatus(200)->json('data'));

        $this->assertEqualsCanonicalizing([$neverBought->id, $expired->id, $refunded->id, $usedUp->id], $rows->pluck('id')->all());
        $this->assertEquals([UserStatus::EXPIRED], $rows->pluck('status')->unique()->values()->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_끝나는_날까지_7일_이하인_회원을_만료_임박으로_본다()
    {
        $sevenDays = $this->createUnlinkedCenterUser();
        Membership::factory()->for($sevenDays)->endingInDays(7)->create();

        $eightDays = $this->createUnlinkedCenterUser();
        Membership::factory()->for($eightDays)->endingInDays(8)->create();

        // 끝나는 회원권 뒤에 시작 전 재등록 회원권이 있으면 만료 임박이 아니다
        $reRegistered = $this->createUnlinkedCenterUser();
        Membership::factory()->for($reRegistered)->endingInDays(3)->create();
        Membership::factory()->for($reRegistered)->create(['started_on' => today()->addDays(4)->toDateString(), 'ended_on' => today()->addMonths(3)->toDateString()]);

        // 만료 임박이면서 14일 넘게 체크인이 없어도 만료 임박이다 (순서)
        $dormantExpiring = $this->createUnlinkedCenterUser(['joined_on' => today()->subDays(30)->toDateString()]);
        Membership::factory()->for($dormantExpiring)->endingInDays(2)->create();

        $statusOf = fn (CenterUser $centerUser) => collect($this->getCenterUsers()->json('data'))->firstWhere('id', $centerUser->id)['status'];

        $this->assertEquals(UserStatus::EXPIRING, $statusOf($sevenDays));
        $this->assertEquals(UserStatus::ACTIVE, $statusOf($eightDays));
        $this->assertEquals(UserStatus::ACTIVE, $statusOf($reRegistered));
        $this->assertEquals(UserStatus::EXPIRING, $statusOf($dormantExpiring));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_14일_이상_체크인이_없는_회원을_휴면으로_본다()
    {
        $checkedIn14DaysAgo = $this->createUnlinkedCenterUser(['joined_on' => today()->subDays(60)->toDateString()]);
        Membership::factory()->for($checkedIn14DaysAgo)->create();
        CheckIn::factory()->for($checkedIn14DaysAgo)->daysAgo(14)->create();

        $checkedIn13DaysAgo = $this->createUnlinkedCenterUser(['joined_on' => today()->subDays(60)->toDateString()]);
        Membership::factory()->for($checkedIn13DaysAgo)->create();
        CheckIn::factory()->for($checkedIn13DaysAgo)->daysAgo(13)->create();

        // 체크인이 없으면 가입일로 본다 (오늘 가입은 이용중)
        $joinedToday = $this->createUnlinkedCenterUser();
        Membership::factory()->for($joinedToday)->create();

        $joined14DaysAgo = $this->createUnlinkedCenterUser(['joined_on' => today()->subDays(14)->toDateString()]);
        Membership::factory()->for($joined14DaysAgo)->create();

        $statuses = collect($this->getCenterUsers()->assertStatus(200)->json('data'))->pluck('status', 'id');

        $this->assertEquals(UserStatus::DORMANT, $statuses[$checkedIn14DaysAgo->id]);
        $this->assertEquals(UserStatus::ACTIVE, $statuses[$checkedIn13DaysAgo->id]);
        $this->assertEquals(UserStatus::ACTIVE, $statuses[$joinedToday->id]);
        $this->assertEquals(UserStatus::DORMANT, $statuses[$joined14DaysAgo->id]);

        // 대표 기준에는 신규가 나오지 않는다
        $this->assertNotContains(UserStatus::NEW, $statuses->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_상태_거르기와_같은_상태를_목록_데이터로_받는다()
    {
        $centerUsers = $this->createStatusCenterUsers();

        // 체크인이 오래된 휴면 회원 (가입일 대신 마지막 체크인으로 본다)
        $checkedInLongAgo = $this->createUnlinkedCenterUser(['joined_on' => today()->subDays(60)->toDateString()]);
        Membership::factory()->for($checkedInLongAgo)->create();
        CheckIn::factory()->for($checkedInLongAgo)->daysAgo(20)->create();

        foreach (UserStatus::getOwnerValues() as $status) {
            $rows = collect($this->getCenterUsers(['status' => $status, 'per_page' => 100])->assertStatus(200)->json('data'));

            $this->assertNotEmpty($rows, $status);
            $this->assertEquals([$status], $rows->pluck('status')->unique()->values()->all(), $status);
        }

        // 거른 목록을 합치면 전체 목록이다
        $total = collect(UserStatus::getOwnerValues())->sum(fn (string $status) => $this->getCenterUsers(['status' => $status])->json('meta.total'));
        $this->assertEquals(count($centerUsers) + 1, $total);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_회원_상태를_조회할_수_있다()
    {
        $centerUsers = $this->createStatusCenterUsers();

        $statuses = collect($this->getCenterUsers()->assertStatus(200)->json('data'))->pluck('status', 'id');

        foreach ($centerUsers as $status => $centerUser) {
            $this->assertEquals($status, $statuses[$centerUser->id]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_방문_수와_마지막_방문_시각을_조회할_수_있다()
    {
        $visited = $this->createUnlinkedCenterUser();
        CheckIn::factory()->for($visited)->daysAgo(5)->create();
        CheckIn::factory()->for($visited)->daysAgo(3)->create();
        CheckIn::factory()->for($visited)->at(today()->setTime(18, 30))->create();

        $neverVisited = $this->createUnlinkedCenterUser();

        $rows = collect($this->getCenterUsers()->assertStatus(200)->json('data'))->keyBy('id');

        $this->assertEquals([3, today()->setTime(18, 30)->format('Y-m-d H:i:s')], [$rows[$visited->id]['check_in_count'], $rows[$visited->id]['last_checked_in_at']]);
        $this->assertEquals([0, null], [$rows[$neverVisited->id]['check_in_count'], $rows[$neverVisited->id]['last_checked_in_at']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_지금_회원권을_조회할_수_있다()
    {
        $centerUser = $this->createUnlinkedCenterUser();
        Membership::factory()->for($centerUser)->create(['name' => '정기 1개월', 'ended_on' => today()->addDays(10)->toDateString()]);
        $later = Membership::factory()->for($centerUser)->create(['name' => '정기 3개월', 'ended_on' => today()->addMonths(3)->toDateString()]);
        // 환불한 회원권은 고르지 않는다
        Membership::factory()->for($centerUser)->refunded()->create(['name' => '정기 12개월', 'ended_on' => today()->addYear()->toDateString()]);

        $this->getCenterUsers()
            ->assertStatus(200)
            ->assertJsonPath('data.0.membership.id', $later->id)
            ->assertJsonPath('data.0.membership.name', '정기 3개월');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_지금_PT_이용권과_담당_트레이너와_진행_횟수를_조회할_수_있다()
    {
        // 박서연 "PT 24회", 담당 김민수 "18/24 진행" (예약해 둔 수업도 진행 횟수에 든다, 정해야할것 00-16)
        $centerUser = $this->createUnlinkedCenterUser(['name' => '박서연']);
        $ptTicket = $this->createKimMinsuTicket($centerUser, 17, ['name' => 'PT 24회', 'lesson_count' => 24]);
        Lesson::factory()->for($ptTicket)->create();
        Lesson::factory()->for($ptTicket)->canceled()->create();

        $noTicket = $this->createUnlinkedCenterUser(['name' => '송예진']);

        $rows = collect($this->getCenterUsers()->assertStatus(200)->json('data'))->keyBy('id');

        $this->assertEquals(
            ['PT 24회', '김민수', 24, 17, null],
            [$rows[$centerUser->id]['pt_ticket']['name'], $rows[$centerUser->id]['pt_ticket']['trainer']['name'], $rows[$centerUser->id]['pt_ticket']['lesson_count'], $rows[$centerUser->id]['pt_ticket']['used_count'], $rows[$centerUser->id]['pt_ticket']['payment']]
        );
        $this->assertNull($rows[$noTicket->id]['pt_ticket']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_앱_연동_여부를_조회할_수_있다()
    {
        $unlinked = $this->createUnlinkedCenterUser();
        $linked = $this->createCenterUser($this->gangnam->id, '이지훈');

        $rows = collect($this->getCenterUsers()->assertStatus(200)->json('data'))->keyBy('id');

        $this->assertNull($rows[$unlinked->id]['user_id']);
        $this->assertNull($rows[$unlinked->id]['user']);
        $this->assertEquals($linked->user_id, $rows[$linked->id]['user_id']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_탈퇴한_회원의_명부_행을_구분할_수_있다()
    {
        $withdrawn = $this->createCenterUser($this->gangnam->id, '최유진');
        $withdrawn->user->withdraw(null);
        $active = $this->createCenterUser($this->gangnam->id, '이지훈');

        $rows = collect($this->getCenterUsers()->assertStatus(200)->json('data'))->keyBy('id');

        // 탈퇴한 회원의 행은 user_id 가 그대로이고 user.deleted_at 이 있다 (정해야할것 16-9)
        $this->assertEquals($withdrawn->user_id, $rows[$withdrawn->id]['user_id']);
        $this->assertNotNull($rows[$withdrawn->id]['user']['deleted_at']);
        $this->assertNull($rows[$active->id]['user']['deleted_at']);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_이름과_연락처와_이메일과_가입일을_조회할_수_있다()
    {
        $centerUser = $this->createUnlinkedCenterUser(['name' => '박서연', 'contact' => self::CONTACT, 'email' => 'seoyeon@gmail.com', 'joined_on' => '2024-11-02']);

        $this->getCenterUsers()
            ->assertStatus(200)
            ->assertJsonPath('data.0.id', $centerUser->id)
            ->assertJsonPath('data.0.center_id', $this->gangnam->id)
            ->assertJsonPath('data.0.name', '박서연')
            ->assertJsonPath('data.0.contact', self::CONTACT)
            ->assertJsonPath('data.0.email', 'seoyeon@gmail.com')
            ->assertJsonPath('data.0.joined_on', '2024-11-02');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_명부_목록을_조회할_수_있다()
    {
        $parkSeoyeon = $this->createUnlinkedCenterUser(['name' => '박서연', 'contact' => self::CONTACT, 'joined_on' => '2026-03-02']);
        $jungTaewoo = $this->createUnlinkedCenterUser(['name' => '정태우', 'contact' => self::NEW_CONTACT, 'joined_on' => '2026-05-20']);
        $yeoksamCenterUser = CenterUser::factory()->unlinked()->create(['center_id' => $this->yeoksam->id, 'name' => '한지원', 'contact' => '01099998888', 'joined_on' => '2026-04-01']);

        $this->actingAs($this->admin, 'admin');
        $idsOf = fn (array $query) => collect($this->json('get', '/api/admin/center-users', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 최신순, 센터 이름을 같이 준다
        $this->json('get', '/api/admin/center-users')->assertStatus(200)->assertJsonPath('data.0.center.name', '스트롱핏 역삼점');
        $this->assertEquals([$yeoksamCenterUser->id, $jungTaewoo->id, $parkSeoyeon->id], $idsOf([]));

        $this->assertEquals([$yeoksamCenterUser->id], $idsOf(['center_id' => $this->yeoksam->id]));
        $this->assertEquals([$parkSeoyeon->id], $idsOf(['word' => '박서연']));
        $this->assertEquals([$jungTaewoo->id], $idsOf(['word' => '010-1234-5678']));
        $this->assertEquals([$yeoksamCenterUser->id, $jungTaewoo->id], $idsOf(['started_at' => '2026-04-01', 'ended_at' => '2026-05-20']));
        $this->assertEquals([$parkSeoyeon->id, $yeoksamCenterUser->id, $jungTaewoo->id], $idsOf(['order_by' => 'joined_on', 'order_direction' => 'asc']));

        // 허용하지 않은 칸으로는 정렬하지 않는다
        $this->json('get', '/api/admin/center-users', ['order_by' => 'contact'])->assertStatus(422);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_명부_상세를_조회할_수_있다()
    {
        $centerUser = $this->createCenterUser($this->gangnam->id, '이지훈');
        $centerUser->user->withdraw(null);
        $centerUser->delete();

        // 지운 행도 연다. 이어진 회원 계정은 탈퇴한 계정도 싣는다
        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/center-users/{$centerUser->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $centerUser->id)
            ->assertJsonPath('data.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.user.id', $centerUser->user_id)
            ->assertJsonPath('data.name', '이*훈')
            ->assertJsonPath('data.contact', StringUtils::maskContact($centerUser->contact));

        $this->assertNotNull($this->json('get', "/api/admin/center-users/{$centerUser->id}")->json('data.user.deleted_at'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_명부_가입일을_수정할_수_있다()
    {
        $centerUser = $this->createCenterUser($this->gangnam->id, '이지훈');

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/center-users/{$centerUser->id}", ['joined_on' => '2026-01-02'])
            ->assertStatus(200)
            ->assertJsonPath('data.joined_on', '2026-01-02');

        $this->assertEquals('2026-01-02', $centerUser->fresh()->joined_on);

        $this->json('patch', "/api/admin/center-users/{$centerUser->id}", ['user_id' => null, 'center_id' => $this->yeoksam->id, 'joined_on' => '2026-01-02'])->assertStatus(200);
        $this->assertEquals([$this->gangnam->id, true], [$centerUser->fresh()->center_id, $centerUser->fresh()->user_id !== null]);
        $this->json('patch', "/api/admin/center-users/{$centerUser->id}", [])->assertStatus(422)->assertJsonValidationErrors('joined_on');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_명부를_일괄_삭제할_수_있다()
    {
        $first = $this->createUnlinkedCenterUser();
        $second = $this->createUnlinkedCenterUser();
        $kept = $this->createUnlinkedCenterUser();
        $membership = Membership::factory()->for($first)->create();

        $this->actingAs($this->admin, 'admin')
            ->json('delete', '/api/admin/center-users', ['ids' => [$first->id, $second->id]])
            ->assertStatus(200);

        $this->assertTrue($first->fresh()->trashed());
        $this->assertTrue($second->fresh()->trashed());
        $this->assertFalse($kept->fresh()->trashed());
        $this->assertNotNull($membership->fresh());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자도_예정_수업이_있는_회원은_삭제할_수_없다()
    {
        // 대표 삭제와 같다 (정해야할것 11-L). 지운 회원의 예정 수업은 트레이너 일정에 남고 수업 30분 전 알림도 간다
        // 고른 회원 중 하나라도 걸리면 하나도 지우지 않는다 (센터 일괄 삭제와 같다)
        $centerUser = $this->createUnlinkedCenterUser();
        $other = $this->createUnlinkedCenterUser();
        $ptTicket = $this->createKimMinsuTicket($centerUser);
        $this->actingAs($this->admin, 'admin');

        foreach ([LessonStatus::SCHEDULED, LessonStatus::IN_PROGRESS] as $status) {
            $lesson = Lesson::factory()->for($ptTicket)->create(['status' => $status]);

            $this->json('delete', '/api/admin/center-users', ['ids' => [$other->id, $centerUser->id]])
                ->assertStatus(403)
                ->assertJsonPath('message', '예정된 수업이 있는 회원은 삭제할 수 없습니다.');

            $lesson->update(['status' => LessonStatus::COMPLETED]);
        }

        $this->assertFalse($centerUser->fresh()->trashed());
        $this->assertFalse($other->fresh()->trashed());
        $this->json('delete', '/api/admin/center-users', ['ids' => [$other->id, $centerUser->id]])->assertStatus(200);
        $this->assertTrue($centerUser->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_공용_수정으로_명부를_바꿀_수_없다()
    {
        $centerUser = $this->createUnlinkedCenterUser();

        $this->actingAs($this->admin, 'admin')
            ->json('patch', '/api/admin/update', ['model_url' => "/api/admin/center-users/{$centerUser->id}", 'center_id' => $this->yeoksam->id])
            ->assertStatus(403)
            ->assertJsonPath('message', '회원 명부는 명부 수정에서 바꿔 주세요.');

        $this->assertEquals($this->gangnam->id, $centerUser->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_관리자_명부_API를_쓸_수_없다()
    {
        $centerUser = $this->createUnlinkedCenterUser();

        $this->actingAs($this->owner)
            ->json('get', '/api/admin/center-users')
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->actingAs($this->owner)->json('delete', '/api/admin/center-users', ['ids' => [$centerUser->id]])->assertStatus(401);
        $this->assertFalse($centerUser->fresh()->trashed());
    }
}
