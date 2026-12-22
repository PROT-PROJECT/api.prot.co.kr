<?php

namespace Tests\Feature;

use App\Http\Resources\LessonResource;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\PtTicketResource;
use App\Models\CenterUser;
use App\Models\Lesson;
use App\Models\Owner;
use App\Models\Payment;
use App\Models\PtTicket;
use App\Models\Trainer;
use App\Models\User;
use App\Utils\StringUtils;
use Illuminate\Support\Facades\Route;
use Tests\BaseTestCase;

/*
 * 00 공통 규칙 연락처, 이메일 (정해야할것 00-19). User, Owner, CenterUser 의 contact, email 은 본인, 대표 경로, 관리자 경로 응답에만 넣는다.
 * 트레이너 경로에서 회원은 id, name 만, 회원 경로에서 트레이너는 연락처 없이 내려간다.
 * 이 Resource 를 싣는 LessonResource, PaymentResource, PtTicketResource 를 경로 앞부분만 다른 테스트 전용 경로로 확인한다
 */
class ResourceContactTest extends BaseTestCase
{
    const PREFIXES = ['api', 'api/trainer', 'api/owner', 'api/admin'];

    private Trainer $trainer;

    private CenterUser $centerUser;

    private PtTicket $ptTicket;

    private Lesson $lesson;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::PREFIXES as $prefix) {
            Route::get("/{$prefix}/test-resource/lessons/{id}", fn ($id) => LessonResource::make(
                Lesson::query()->with(['centerUser.user', 'trainer', 'ptTicket.trainer'])->findOrFail($id)
            ));
            Route::get("/{$prefix}/test-resource/payments/{id}", fn ($id) => PaymentResource::make(
                Payment::query()->with(['centerUser.user', 'trainer'])->findOrFail($id)
            ));
            Route::get("/{$prefix}/test-resource/pt-tickets/{id}", fn ($id) => PtTicketResource::make(
                PtTicket::query()->with('trainer')->withUsedCount()->findOrFail($id)
            ));
        }

        $this->user = User::factory()->create();
        $this->trainer = Trainer::factory()->create();
        $this->centerUser = CenterUser::factory()->create(['user_id' => $this->user->id, 'email' => 'user@test.com']);
        $this->ptTicket = PtTicket::factory()->for($this->centerUser)->create(['trainer_id' => $this->trainer->id]);
        $this->lesson = Lesson::factory()->for($this->ptTicket)->create();
        $this->payment = Payment::factory()->for($this->centerUser)->create(['trainer_id' => $this->trainer->id, 'pt_ticket_id' => $this->ptTicket->id]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너_경로에서는_회원을_id와_이름만_내려준다()
    {
        $this->actingAs($this->trainer);
        $expected = ['id' => $this->centerUser->id, 'name' => $this->centerUser->name];

        $this->json('get', "/api/trainer/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user', $expected)
            // 트레이너 본인 연락처는 내려간다
            ->assertJsonPath('data.trainer.contact', $this->trainer->contact);

        $this->json('get', "/api/trainer/test-resource/payments/{$this->payment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user', $expected);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_경로에서는_트레이너_연락처를_내려주지_않는다()
    {
        $this->actingAs($this->user);

        $this->json('get', "/api/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.trainer.name', $this->trainer->name)
            ->assertJsonMissingPath('data.trainer.contact')
            ->assertJsonMissingPath('data.trainer.email')
            ->assertJsonMissingPath('data.pt_ticket.trainer.contact')
            // 회원 본인의 명부 행과 계정은 연락처가 내려간다
            ->assertJsonPath('data.center_user.contact', $this->centerUser->contact)
            ->assertJsonPath('data.center_user.email', 'user@test.com')
            ->assertJsonPath('data.center_user.user.contact', $this->user->contact);

        $this->json('get', "/api/test-resource/pt-tickets/{$this->ptTicket->id}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.trainer.contact');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_경로에서_본인이_아닌_회원의_연락처는_내려주지_않는다()
    {
        $this->actingAs($this->other);

        $this->json('get', "/api/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.name', $this->centerUser->name)
            ->assertJsonMissingPath('data.center_user.contact')
            ->assertJsonMissingPath('data.center_user.email')
            ->assertJsonMissingPath('data.center_user.user.contact');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 마케팅_수신_동의_시각은_본인과_관리자_응답에만_내려준다()
    {
        $this->user->update(['marketing_agreed_at' => '2026-11-01 10:00:00']);
        $this->trainer->update(['marketing_agreed_at' => '2026-10-01 10:00:00']);

        // 회원 경로: 본인 계정은 내려가고 트레이너 것은 내려가지 않는다
        $this->actingAs($this->user)
            ->json('get', "/api/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.user.marketing_agreed_at', '2026-11-01 10:00:00')
            ->assertJsonMissingPath('data.trainer.marketing_agreed_at');

        // 트레이너 경로: 트레이너 본인 것만 내려간다
        $this->actingAs($this->trainer)
            ->json('get', "/api/trainer/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.trainer.marketing_agreed_at', '2026-10-01 10:00:00');

        // 대표 경로는 연락처와 달리 내려가지 않는다
        $this->actingAs(Owner::factory()->create())
            ->json('get', "/api/owner/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonMissingPath('data.center_user.user.marketing_agreed_at')
            ->assertJsonMissingPath('data.trainer.marketing_agreed_at');

        $this->actingAs($this->admin, 'admin')
            ->json('get', "/api/admin/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.user.marketing_agreed_at', '2026-11-01 10:00:00')
            ->assertJsonPath('data.trainer.marketing_agreed_at', '2026-10-01 10:00:00');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_경로에서는_연락처와_이메일을_내려준다()
    {
        $this->actingAs(Owner::factory()->create());

        $this->json('get', "/api/owner/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.contact', $this->centerUser->contact)
            ->assertJsonPath('data.center_user.email', 'user@test.com')
            ->assertJsonPath('data.center_user.user.contact', $this->user->contact)
            ->assertJsonPath('data.trainer.contact', $this->trainer->contact)
            ->assertJsonPath('data.pt_ticket.trainer.contact', $this->trainer->contact);

        $this->json('get', "/api/owner/test-resource/payments/{$this->payment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.contact', $this->centerUser->contact)
            ->assertJsonPath('data.trainer.contact', $this->trainer->contact);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 관리자_경로에서는_회원_연락처를_가리고_이메일을_내려주지_않는다()
    {
        $this->actingAs($this->admin, 'admin');

        $this->json('get', "/api/admin/test-resource/lessons/{$this->lesson->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.contact', StringUtils::maskContact($this->centerUser->contact))
            ->assertJsonMissingPath('data.center_user.email')
            ->assertJsonPath('data.center_user.user.contact', StringUtils::maskContact($this->user->contact))
            ->assertJsonPath('data.trainer.contact', $this->trainer->contact)
            ->assertJsonPath('data.pt_ticket.trainer.contact', $this->trainer->contact);

        $this->json('get', "/api/admin/test-resource/payments/{$this->payment->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.center_user.contact', StringUtils::maskContact($this->centerUser->contact))
            ->assertJsonPath('data.trainer.contact', $this->trainer->contact);
    }
}
