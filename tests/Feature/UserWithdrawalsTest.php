<?php

namespace Tests\Feature;

use App\Enums\AccountStatus;
use App\Enums\ConsultationStatus;
use App\Enums\LessonStatus;
use App\Enums\PtBookingStatus;
use App\Enums\WithdrawReason;
use App\Models\Center;
use App\Models\CenterUser;
use App\Models\Consultation;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtBooking;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\Constants;
use Carbon\Carbon;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 16 마이와 탈퇴: 회원 탈퇴(회원탈퇴 화면의 사유, 회원탈퇴 모달의 해지하기)와 관리자 회원 계정 API 의 탈퇴 계정 조회.
 * 탈퇴는 사유를 남기고 soft delete 하고 요청에 쓴 토큰을 무효화할 뿐, 명부 행, 신청, 이용권, 결제는 그대로다 (정해야할것 16-1).
 * 탈퇴하면 기기 토큰이 지워지는 것은 PushTokensTest, 7일 안 계정 복구와 재가입 막기는 UserAuthTest 에 있다
 */
class UserWithdrawalsTest extends BaseTestCase
{
    private Center $gangnam;

    private Center $yeoksam;

    // 로그인한 회원 이지훈의 지금 센터(강남점) 명부 행
    private CenterUser $centerUser;

    // 헬스장을 바꾸기 전 다니던 역삼점 명부 행
    private CenterUser $yeoksamCenterUser;

    private Trainer $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-05-20 10:00:00'));

        $owner = Owner::factory()->create(['name' => '박지훈']);
        $this->gangnam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 강남점']);
        $this->yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'name' => '스트롱핏 역삼점']);

        $this->user->update(['name' => '이지훈', 'nickname' => '지훈', 'center_id' => $this->gangnam->id]);
        $this->yeoksamCenterUser = CenterUser::factory()->create(['center_id' => $this->yeoksam->id, 'user_id' => $this->user->id, 'joined_on' => '2025-01-02']);
        $this->centerUser = CenterUser::factory()->create(['center_id' => $this->gangnam->id, 'user_id' => $this->user->id, 'joined_on' => '2025-09-01']);
        $this->trainer = Trainer::factory()->create(['name' => '김민수', 'center_id' => $this->gangnam->id]);
    }

    /*
     * 회원 토큰을 실어 보내는 탈퇴 요청. 탈퇴는 요청에 쓴 토큰을 무효화해서(auth()->logout()) actingAs 가 아니라 토큰으로 보낸다.
     * 토큰을 주지 않으면 이 요청에 쓸 토큰을 새로 만든다
     */
    private function withdraw(array $data = [], ?string $token = null)
    {
        $token ??= JWTAuth::fromUser($this->user);

        return $this->forgetLogin()->json('delete', '/api/users', $data, ['Authorization' => 'Bearer ' . $token]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴_사유를_골라_탈퇴할_수_있다()
    {
        $this->withdraw(['withdraw_reason' => WithdrawReason::PRICE])->assertStatus(200)->assertJsonPath('success', true);

        $this->assertSoftDeleted('users', ['id' => $this->user->id, 'withdraw_reason' => WithdrawReason::PRICE]);
        $this->assertEquals(now()->format('Y-m-d H:i:s'), User::withTrashed()->findOrFail($this->user->id)->deleted_at->format('Y-m-d H:i:s'));

        // 다른 회원은 그대로다
        $this->assertNotSoftDeleted($this->other);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원은_탈퇴_사유를_고르지_않고도_탈퇴할_수_있다()
    {
        $this->withdraw()->assertStatus(200);

        $this->assertSoftDeleted('users', ['id' => $this->user->id, 'withdraw_reason' => null]);

        // 사유를 비워 보내도 같다
        $this->withdraw(['withdraw_reason' => null], JWTAuth::fromUser($this->other))->assertStatus(200);

        $this->assertSoftDeleted('users', ['id' => $this->other->id, 'withdraw_reason' => null]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 목록에_없는_탈퇴_사유로는_탈퇴할_수_없다()
    {
        $token = JWTAuth::fromUser($this->user);

        // 기타 사유도 글을 받지 않는다 (정해야할것 16-5)
        foreach (['NOT_LISTED', '헬스장을 옮겨요', 0, [WithdrawReason::PRICE]] as $withdrawReason) {
            $this->withdraw(['withdraw_reason' => $withdrawReason], $token)
                ->assertStatus(422)
                ->assertJsonValidationErrors('withdraw_reason');
        }

        $this->assertNotSoftDeleted($this->user);
        $this->assertNull($this->user->fresh()->withdraw_reason);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴해도_지금_센터와_닉네임과_명부_연결은_그대로다()
    {
        $this->withdraw(['withdraw_reason' => WithdrawReason::UNSUPPORTED_GYM])->assertStatus(200);

        // 01 의 7일 안 계정 복구가 지금 센터, 닉네임, 명부 행을 그대로 이어 쓴다
        $withdrawnUser = User::withTrashed()->findOrFail($this->user->id);
        $this->assertEquals([$this->gangnam->id, '지훈'], [$withdrawnUser->center_id, $withdrawnUser->nickname]);

        foreach ([$this->centerUser, $this->yeoksamCenterUser] as $centerUser) {
            $this->assertNotSoftDeleted($centerUser);
            $this->assertEquals($this->user->id, $centerUser->fresh()->user_id);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴해도_대기_중인_PT_예약_신청과_상담_신청은_그대로다()
    {
        $pendingBooking = PtBooking::factory()->for($this->centerUser)->create(['trainer_id' => $this->trainer->id]);
        $pendingConsultation = Consultation::factory()->for($this->centerUser)->create();

        // 승인된 신청, 수락된 상담, 예정 수업도 센터와 정한 일정이라 그대로다 (바꿀지는 트레이너, 대표가 정한다)
        $acceptedBooking = PtBooking::factory()->for($this->centerUser)->accepted()->startingAt(today()->addDays(2)->setTime(10, 0))->create(['trainer_id' => $this->trainer->id]);
        $acceptedConsultation = Consultation::factory()->for($this->centerUser)->visitingAt(today()->addDays(2)->setTime(14, 0))->accepted()->create();
        $ptTicket = PtTicket::factory()->for($this->centerUser)->create(['trainer_id' => $this->trainer->id]);
        $scheduledLesson = Lesson::factory()->for($ptTicket)->create(['pt_booking_id' => $acceptedBooking->id]);

        $this->withdraw()->assertStatus(200);

        // 07, 05 대로 대기 신청은 트레이너, 대표가 반려로 처리한다
        $this->assertEquals(PtBookingStatus::PENDING, $pendingBooking->fresh()->status);
        $this->assertEquals(ConsultationStatus::PENDING, $pendingConsultation->fresh()->status);
        $this->assertEquals(PtBookingStatus::ACCEPTED, $acceptedBooking->fresh()->status);
        $this->assertEquals(ConsultationStatus::ACCEPTED, $acceptedConsultation->fresh()->status);
        $this->assertEquals(LessonStatus::SCHEDULED, $scheduledLesson->fresh()->status);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴해도_남은_회원권과_PT_이용권과_결제_기록은_그대로다()
    {
        $membership = Membership::factory()->for($this->centerUser)->create();
        $ptTicket = PtTicket::factory()->for($this->centerUser)->create(['trainer_id' => $this->trainer->id, 'lesson_count' => 10]);
        Lesson::factory()->for($ptTicket)->completed()->create();
        $refundedTicket = PtTicket::factory()->for($this->centerUser)->refunded()->create(['trainer_id' => $this->trainer->id]);
        $payment = Payment::factory()->for($this->centerUser)->create([
            'trainer_id' => $this->trainer->id,
            'pt_ticket_id' => $ptTicket->id,
            'product_name' => $ptTicket->name,
            'amount' => $ptTicket->price,
        ]);
        $refundedAt = $refundedTicket->fresh()->refunded_at;

        $this->withdraw(['withdraw_reason' => WithdrawReason::PAYMENT])->assertStatus(200);

        // 앱 결제가 없는 센터 계약이라 환불하거나 지우지 않는다. 환불은 대표가 결제 내역에서 한다 (00-5, 10)
        foreach ([$membership, $ptTicket, $refundedTicket] as $row) {
            $this->assertNotSoftDeleted($row);
        }
        $this->assertModelExists($payment);
        $this->assertEquals(9, $ptTicket->fresh()->getRemainingCount());
        $this->assertNull($ptTicket->fresh()->refunded_at);
        $this->assertEquals($refundedAt, $refundedTicket->fresh()->refunded_at);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴한_계정의_토큰으로는_요청할_수_없다()
    {
        // UsersTest 의 로그아웃 확인처럼 토큰 두 개로 본다. 하나는 탈퇴에 쓰고 하나는 다른 기기에 남은 토큰이다
        $withdrawToken = JWTAuth::fromUser($this->user);
        $otherDeviceToken = JWTAuth::fromUser($this->user);

        $this->withdraw([], $withdrawToken)->assertStatus(200);

        foreach ([$withdrawToken, $otherDeviceToken] as $token) {
            $this->forgetLogin()
                ->json('get', '/api/users/me', [], ['Authorization' => 'Bearer ' . $token])
                ->assertStatus(401)
                ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        }

        // 탈퇴에 쓴 토큰은 blacklist 로 막혀 계정을 되살려도 쓸 수 없다. 다른 기기 토큰은 지운 계정이라 막혔던 것이다 (SoftDeletes 전역 스코프)
        User::withTrashed()->findOrFail($this->user->id)->restore();

        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => 'Bearer ' . $withdrawToken])->assertStatus(401);
        $this->forgetLogin()->json('get', '/api/users/me', [], ['Authorization' => 'Bearer ' . $otherDeviceToken])->assertStatus(200)->assertJsonPath('data.id', $this->user->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너는_회원_탈퇴_API로_탈퇴할_수_없다()
    {
        // 트레이너 토큰은 api 가드에서 통하지 않는다. 트레이너 계정과 id 가 같은 회원 계정도 지워지지 않는다
        $this->assertEquals($this->trainer->id, $this->user->id);

        $this->actingAs($this->trainer)
            ->json('delete', '/api/users', ['withdraw_reason' => WithdrawReason::PRICE])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        $this->assertNotSoftDeleted($this->trainer);
        $this->assertNotSoftDeleted($this->user);
        $this->assertNull($this->user->fresh()->withdraw_reason);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_탈퇴한_계정만_골라_조회할_수_있다()
    {
        $priceUser = User::factory()->withdrawn(10)->create(['withdraw_reason' => WithdrawReason::PRICE]);
        $appErrorUser = User::factory()->withdrawn(3)->create(['withdraw_reason' => WithdrawReason::APP_ERROR]);
        // 관리자 탈퇴 처리는 사유 없이 지운다
        $noReasonUser = User::factory()->withdrawn(40)->create();

        $this->actingAs($this->admin, 'admin');
        $listedIds = fn (array $query) => collect($this->json('get', '/api/admin/users', $query)->assertStatus(200)->json('data'))->pluck('id')->all();

        // 보내지 않거나 활동 중이면 탈퇴하지 않은 계정만, 탈퇴면 탈퇴한 계정만 온다 (정지는 AccountSuspensionsTest)
        $this->assertEqualsCanonicalizing([$this->user->id, $this->other->id], $listedIds([]));
        $this->assertEqualsCanonicalizing([$this->user->id, $this->other->id], $listedIds(['status' => AccountStatus::ACTIVE]));
        $this->assertEqualsCanonicalizing([$priceUser->id, $appErrorUser->id, $noReasonUser->id], $listedIds(['status' => AccountStatus::WITHDRAWN]));

        // 탈퇴 사유로 거른다. 사유는 탈퇴한 계정에만 있어 상태 없이 보내도 탈퇴한 계정에서 찾는다
        $this->assertEquals([$priceUser->id], $listedIds(['status' => AccountStatus::WITHDRAWN, 'withdraw_reason' => WithdrawReason::PRICE]));
        $this->assertEquals([$appErrorUser->id], $listedIds(['withdraw_reason' => WithdrawReason::APP_ERROR]));

        // 탈퇴 시각으로 정렬한다
        $this->assertEquals([$appErrorUser->id, $priceUser->id, $noReasonUser->id], $listedIds(['status' => AccountStatus::WITHDRAWN, 'order_by' => 'deleted_at', 'order_direction' => 'desc']));
        $this->assertEquals([$noReasonUser->id, $priceUser->id, $appErrorUser->id], $listedIds(['status' => AccountStatus::WITHDRAWN, 'order_by' => 'deleted_at', 'order_direction' => 'asc']));

        // 목록 행에 탈퇴 시각과 사유가 있다
        $row = $this->json('get', '/api/admin/users', ['withdraw_reason' => WithdrawReason::PRICE])->json('data.0');
        $this->assertEquals([$priceUser->id, WithdrawReason::PRICE], [$row['id'], $row['withdraw_reason']]);
        $this->assertNotNull($row['deleted_at']);

        // 목록에 없는 값과 받지 않는 정렬 칸은 422 다 (00 공통 규칙 관리자 정렬)
        $this->json('get', '/api/admin/users', ['withdraw_reason' => 'NOT_LISTED'])->assertStatus(422)->assertJsonValidationErrors('withdraw_reason');
        $this->json('get', '/api/admin/users', ['status' => 'yes'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->json('get', '/api/admin/users', ['order_by' => 'withdraw_reason'])->assertStatus(422)->assertJsonValidationErrors('order_by');

        // 대표 목록에는 상태 필터와 탈퇴 시각 정렬이 없다 (ValidatesAdminAccounts)
        $this->json('get', '/api/admin/owners', ['order_by' => 'deleted_at'])->assertStatus(422)->assertJsonValidationErrors('order_by');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_같은_시각에_탈퇴한_계정을_탈퇴_시각으로_정렬해도_페이지_순서가_흔들리지_않는다()
    {
        // 관리자 일괄 탈퇴는 여러 계정을 같은 초에 지운다. 같은 탈퇴 시각끼리는 id 를 같은 방향으로 정렬한다 (ApiController::filterAccounts)
        $withdrawnIds = User::factory()->count(3)->create()->pluck('id')->all();
        $this->actingAs($this->admin, 'admin')->json('delete', '/api/admin/users', ['ids' => $withdrawnIds])->assertStatus(200);
        $this->assertEquals(1, User::onlyTrashed()->whereKey($withdrawnIds)->distinct()->count('deleted_at'));

        foreach (['asc' => $withdrawnIds, 'desc' => array_reverse($withdrawnIds)] as $direction => $expectedIds) {
            $pageIds = fn (int $page) => collect($this->json('get', '/api/admin/users', [
                'status' => AccountStatus::WITHDRAWN,
                'order_by' => 'deleted_at',
                'order_direction' => $direction,
                'per_page' => 2,
                'page' => $page,
            ])->assertStatus(200)->json('data'))->pluck('id')->all();

            $this->assertEquals($expectedIds, [...$pageIds(1), ...$pageIds(2)], $direction);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자는_탈퇴한_회원_계정을_고칠_수_없다()
    {
        // 상세만 탈퇴한 계정도 열고(라우트 withTrashed) 이름, 닉네임 수정은 탈퇴하지 않은 계정만이다 (정해야할것 16-12)
        $withdrawnUser = User::factory()->withdrawn(10)->create(['name' => '이지훈', 'nickname' => '훈이', 'withdraw_reason' => WithdrawReason::PRICE]);

        $this->actingAs($this->admin, 'admin')
            ->json('patch', "/api/admin/users/{$withdrawnUser->id}", ['nickname' => '헬린이'])
            ->assertStatus(404);

        $this->assertSoftDeleted($withdrawnUser);
        $unchangedUser = User::withTrashed()->findOrFail($withdrawnUser->id);
        $this->assertEquals(['이지훈', '훈이', WithdrawReason::PRICE], [$unchangedUser->name, $unchangedUser->nickname, $unchangedUser->withdraw_reason]);

        $this->json('get', "/api/admin/users/{$withdrawnUser->id}")->assertStatus(200)->assertJsonPath('data.name', '이*훈');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 데이터에서_탈퇴_시각과_탈퇴_사유를_조회할_수_있다()
    {
        $this->withdraw(['withdraw_reason' => WithdrawReason::SLOW_ANSWER])->assertStatus(200);
        $withdrawnUser = User::withTrashed()->findOrFail($this->user->id);

        // 탈퇴한 계정의 관리자 상세는 404 가 아니다 (라우트 withTrashed)
        $this->forgetLogin()->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/users/{$this->user->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $this->user->id)
            ->assertJsonPath('data.deleted_at', $withdrawnUser->deleted_at->toJSON())
            ->assertJsonPath('data.withdraw_reason', WithdrawReason::SLOW_ANSWER)
            ->assertJsonPath('data.center.id', $this->gangnam->id);

        // 탈퇴하지 않은 계정은 deleted_at 이 null 이다
        $this->json('get', "/api/admin/users/{$this->other->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.deleted_at', null)
            ->assertJsonPath('data.withdraw_reason', null);

        // 탈퇴 사유는 관리자 응답에만 넣는다. 회원 본인의 내 정보에는 키가 없다
        $this->actingAs($this->other)
            ->json('get', '/api/users/me')
            ->assertStatus(200)
            ->assertJsonPath('data.deleted_at', null)
            ->assertJsonMissingPath('data.withdraw_reason');
    }
}
