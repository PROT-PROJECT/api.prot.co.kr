<?php

namespace Tests\Feature;

use App\Exceptions\SmsException;
use App\Models\ContactVerification;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Services\Sms;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Providers\RouteServiceProvider;
use Illuminate\Support\Facades\RateLimiter;
use Tests\BaseTestCase;

class VerificationsTest extends BaseTestCase
{
    // 문자 발송을 바꾼 가짜. 받은 [번호, 글] 을 sentMessages 에 모은다
    private Sms $sms;

    protected function setUp(): void
    {
        parent::setUp();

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
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 연락처_인증번호를_발송하고_확인하면_소비할_수_있다()
    {
        // 로컬 판정(APP_CLIENT_URL=localhost)이라 고정 코드가 저장되고 실제 발송은 하지 않는다
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);

        $this->assertEquals('123456', ContactVerification::where('contact', '01012345678')->first()->code);
        $this->assertEquals([], $this->sms->sentMessages);

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(200);

        $this->forgetTokens();
        $this->assertTrue(ContactVerification::consume(User::class, '01012345678'));

        // 소비하면 행이 지워져 같은 인증을 재사용할 수 없다
        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 앞_요청_처리가_길어지면_잠시_후_다시_하라고_안내한다()
    {
        $this->freezeTime();
        Sleep::fake(syncWithCarbon: true);
        Cache::lock('contact-verification-send:01012345678', 10)->get();

        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(403)->assertJson(['status_code' => 403]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 확인을_거치지_않은_인증번호는_소비할_수_없다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);

        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 틀린_인증번호를_5회_입력하면_맞는_번호도_거절된다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678']);

        for ($i = 0; $i < ContactVerification::MAX_ATTEMPTS; $i++) {
            $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '000000'])
                ->assertStatus(403)
                ->assertJsonPath('message', '유효하지 않은 인증번호입니다.');
        }

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(403)
            ->assertJsonPath('message', '입력 횟수를 초과했습니다. 인증번호를 다시 발송해주세요.');

        $verification = ContactVerification::where('contact', '01012345678')->first();
        $this->assertNull($verification->verified_at);
        $this->assertEquals(ContactVerification::MAX_ATTEMPTS, $verification->attempts);
        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 만료된_인증번호는_확인할_수_없다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678']);

        ContactVerification::query()->update(['expires_at' => now()->subMinute()]);

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(403)
            ->assertJsonPath('message', '인증번호가 만료되었습니다. 다시 발송해주세요.');

        $this->assertNull(ContactVerification::where('contact', '01012345678')->first()->verified_at);
        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 재발송하면_인증_완료_상태가_풀린다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678']);
        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(200);

        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);

        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인증_완료_후_30분이_지나면_소비할_수_없다()
    {
        ContactVerification::factory()->create([
            'contact' => '01012345678',
            'verified_at' => now()->subMinutes(ContactVerification::VERIFIED_TTL_MINUTES + 1),
        ]);

        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 연락처_인증은_하이픈이_섞여도_같은_번호로_본다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '010-1234-5678'])->assertStatus(200);

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(200);

        $this->forgetTokens();
        $this->assertTrue(ContactVerification::consume(User::class, '010-1234-5678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP는_1분에_10번까지만_발송을_요청할_수_있다()
    {
        // 같은 연락처 재발송은 행이 늘지 않아도 발송 시도로 세어져야 한다 (RateLimiter 기준)
        for ($i = 0; $i < ContactVerification::MAX_SENDS_PER_MINUTE; $i++) {
            $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        }

        // 다른 번호로 바꿔도 같은 IP 면 거절되고 인증번호 행이 생기지 않는다
        $this->json('post', '/api/contact-verifications', ['contact' => '01099998888'])
            ->assertStatus(403)
            ->assertJsonPath('message', '잠시 후 다시 시도해주세요.');

        $this->assertEquals(1, ContactVerification::count());
        $this->assertFalse(ContactVerification::where('contact', '01099998888')->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인증번호는_3분이_지나면_확인할_수_없다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);

        // 회원가입 안내 "인증은 3분간 유효해요" (정해야할것 01-C)
        $this->assertEquals(3, ContactVerification::CODE_TTL_MINUTES);

        $this->travel(ContactVerification::CODE_TTL_MINUTES)->minutes();
        $this->travel(1)->seconds();

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(403)
            ->assertJsonPath('message', '인증번호가 만료되었습니다. 다시 발송해주세요.');

        $this->assertFalse(ContactVerification::isVerified(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인증만_확인하면_인증_행이_지워지지_않는다()
    {
        ContactVerification::factory()->verified()->create(['contact' => '01012345678']);

        $this->assertTrue(ContactVerification::isVerified(User::class, '010-1234-5678'));
        $this->assertTrue(ContactVerification::query()->where('contact', '01012345678')->exists());

        $this->assertTrue(ContactVerification::consume(User::class, '01012345678'));
        $this->assertFalse(ContactVerification::isVerified(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_인증으로_동시에_두_번_소비할_수_없다()
    {
        ContactVerification::factory()->verified()->create(['contact' => '01012345678']);

        /*
         * consume 은 lockForUpdate 로 조회해 같은 번호의 두 요청이 행 잠금에서 줄을 서고, 뒤 요청은 지워진 행을 찾지 못한다.
         * 테스트 DB(SQLite)는 행 잠금이 없어 잠금 경합은 재현되지 않는다. 여기서는 앞 소비가 끝난 뒤의 소비가 false 인 것만 본다.
         * 잠금은 MySQL 에서 같은 번호로 가입 두 요청을 동시에 보내 users 행이 하나인지로 확인한다
         */
        $results = collect(range(1, 2))->map(fn () => DB::transaction(fn () => ContactVerification::consume(User::class, '01012345678')));

        $this->assertEquals([true, false], $results->all());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너앱_인증번호는_회원앱_인증과_따로_발송하고_확인한다()
    {
        // 같은 번호로 회원 계정과 트레이너 계정을 따로 가질 수 있어 계정 표마다 인증 행이 따로 있다
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])->assertStatus(200);

        // 트레이너앱 발송이 회원앱에서 확인한 인증을 풀지 않는다
        $this->json('post', '/api/trainer/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $this->assertEquals(2, ContactVerification::query()->where('contact', '01012345678')->count());
        $this->forgetTokens();
        $this->assertTrue(ContactVerification::isVerified(User::class, '01012345678'));
        $this->assertFalse(ContactVerification::isVerified(Trainer::class, '01012345678'));

        $this->json('post', '/api/trainer/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])->assertStatus(200);

        $this->forgetTokens();
        $this->assertTrue(ContactVerification::consume(Trainer::class, '01012345678'));
        $this->assertFalse(ContactVerification::consume(Trainer::class, '01012345678'));

        // 트레이너앱 인증을 소비해도 회원앱 인증은 남는다
        $this->assertTrue(ContactVerification::consume(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 한_앱에서_받은_인증은_다른_앱에서_쓸_수_없다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])->assertStatus(200);

        $this->assertFalse(ContactVerification::isVerified(Trainer::class, '01012345678'));
        $this->assertFalse(ContactVerification::consume(Trainer::class, '01012345678'));

        // 트레이너앱 확인 API 는 회원앱에서 보낸 인증번호를 찾지 않는다
        $this->json('post', '/api/trainer/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(403)
            ->assertJsonPath('message', '유효하지 않은 인증번호입니다.');

        // 반대로 트레이너앱 인증은 회원앱에서 쓸 수 없다
        ContactVerification::factory()->forTrainer()->verified()->create(['contact' => '01099998888']);

        $this->assertFalse(ContactVerification::isVerified(User::class, '01099998888'));
        $this->assertTrue(ContactVerification::isVerified(Trainer::class, '01099998888'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_웹_인증번호는_회원앱_트레이너앱_인증과_따로_발송하고_확인한다()
    {
        // 같은 번호로 회원, 트레이너, 대표 계정을 따로 가질 수 있어 대표 웹 인증 행도 따로 있다 (대표 가입, 비밀번호 찾기)
        foreach (['/api/contact-verifications', '/api/trainer/contact-verifications'] as $uri) {
            $this->json('post', $uri, ['contact' => '01012345678'])->assertStatus(200);
            $this->json('post', "{$uri}/verify", ['contact' => '01012345678', 'code' => '123456'])->assertStatus(200);
        }

        // 대표 웹 발송이 회원앱, 트레이너앱에서 확인한 인증을 풀지 않는다
        $this->json('post', '/api/owner/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $this->assertEquals(3, ContactVerification::query()->where('contact', '01012345678')->count());
        $this->forgetTokens();
        $this->assertEquals([true, true, false], [
            ContactVerification::isVerified(User::class, '01012345678'),
            ContactVerification::isVerified(Trainer::class, '01012345678'),
            ContactVerification::isVerified(Owner::class, '01012345678'),
        ]);

        // 대표 웹 확인 API 는 대표 웹에서 보낸 인증번호만 찾는다
        $this->json('post', '/api/owner/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])->assertStatus(200);

        $this->forgetTokens();
        $this->assertTrue(ContactVerification::consume(Owner::class, '01012345678'));
        $this->assertFalse(ContactVerification::consume(Owner::class, '01012345678'));

        // 대표 웹 인증을 소비해도 회원앱, 트레이너앱 인증은 남는다
        $this->assertTrue(ContactVerification::consume(User::class, '01012345678'));
        $this->assertTrue(ContactVerification::consume(Trainer::class, '01012345678'));

        // 회원앱에서만 보낸 번호는 대표 웹 확인 API 에서 찾지 않는다
        $this->json('post', '/api/contact-verifications', ['contact' => '01099998888'])->assertStatus(200);
        $this->json('post', '/api/owner/contact-verifications/verify', ['contact' => '01099998888', 'code' => '123456'])
            ->assertStatus(403)
            ->assertJsonPath('message', '유효하지 않은 인증번호입니다.');

        // 반대로 대표 웹 인증은 회원앱, 트레이너앱에서 쓸 수 없다
        ContactVerification::factory()->forOwner()->verified()->create(['contact' => '01077776666']);

        $this->assertFalse(ContactVerification::isVerified(User::class, '01077776666'));
        $this->assertFalse(ContactVerification::isVerified(Trainer::class, '01077776666'));
        $this->assertTrue(ContactVerification::isVerified(Owner::class, '01077776666'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 트레이너앱_발송도_같은_IP의_1분_10번_한도에_든다()
    {
        // 앱을 바꿔 가며 보내도 같은 IP 면 한도를 넘지 못한다
        for ($i = 0; $i < ContactVerification::MAX_SENDS_PER_MINUTE; $i++) {
            $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        }

        $this->json('post', '/api/trainer/contact-verifications', ['contact' => '01012345678'])
            ->assertStatus(403)
            ->assertJsonPath('message', '잠시 후 다시 시도해주세요.');

        // 대표 웹 발송도 같은 한도에 든다
        $this->json('post', '/api/owner/contact-verifications', ['contact' => '01012345678'])
            ->assertStatus(403)
            ->assertJsonPath('message', '잠시 후 다시 시도해주세요.');

        $this->assertFalse(ContactVerification::query()->where('account_type', ContactVerification::getAccountType(Trainer::class))->exists());
        $this->assertFalse(ContactVerification::query()->where('account_type', ContactVerification::getAccountType(Owner::class))->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 검증_오류_문구는_필드_이름과_조사를_한국어로_안내한다()
    {
        // 영문 필드명(code)이나 조사 표기('(을)를')가 그대로 보이면 안 된다. 받침 없는 이름 뒤에는 '를', '는'
        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678'])
            ->assertStatus(422)->assertJsonPath('message', '인증번호를 입력해주세요.');

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '12345678901'])
            ->assertStatus(422)->assertJsonPath('message', '인증번호는 10자를 초과할 수 없습니다.');

        // 받침 있는 이름 뒤에는 '을'
        $this->json('post', '/api/admin/login', ['password' => '1234'])
            ->assertStatus(422)->assertJsonPath('message', '이메일을 입력해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 검증_오류가_여러_개면_첫_문구_뒤에_나머지_건수를_한국어로_붙인다()
    {
        $this->json('post', '/api/contact-verifications/verify', [])
            ->assertStatus(422)
            ->assertJsonPath('message', '연락처를 입력해주세요. (외 1건)')
            ->assertJsonPath('errors.code.0', '인증번호를 입력해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 심사용_번호는_운영에서도_정해둔_인증번호로_인증한다()
    {
        config(['app.client_url' => 'https://app.prot.co.kr', 'app.review_contacts' => ['01000000001'], 'app.review_code' => '135790']);

        $this->json('post', '/api/contact-verifications', ['contact' => '010-0000-0001'])->assertStatus(200);
        $this->assertEquals('135790', ContactVerification::where('contact', '01000000001')->first()->code);
        // 심사용 번호에는 문자를 보내지 않는다
        $this->assertEquals([], $this->sms->sentMessages);

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01000000001', 'code' => '135790'])->assertStatus(200);
        $this->forgetTokens();
        $this->assertTrue(ContactVerification::consume(User::class, '01000000001'));

        // 트레이너앱도 같은 번호면 같은 인증번호를 쓴다
        $this->json('post', '/api/trainer/contact-verifications', ['contact' => '01000000001'])->assertStatus(200);
        $this->json('post', '/api/trainer/contact-verifications/verify', ['contact' => '01000000001', 'code' => '135790'])->assertStatus(200);
        $this->forgetTokens();
        $this->assertTrue(ContactVerification::consume(Trainer::class, '01000000001'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 심사용이_아닌_번호는_운영에서_정해둔_인증번호로_인증할_수_없다()
    {
        // 운영 인증번호는 100000~999999 라서 0 으로 시작하는 심사용 인증번호와 우연히 같아질 수 없다
        config(['app.client_url' => 'https://app.prot.co.kr', 'app.review_contacts' => ['01000000001'], 'app.review_code' => '013579']);

        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $code = ContactVerification::where('contact', '01012345678')->first()->code;
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertNotEquals('013579', $code);
        // 운영은 인증번호를 문자로 보낸다
        $this->assertEquals([['01012345678', "[PROT] 인증번호는 {$code}입니다. 3분 안에 입력해주세요."]], $this->sms->sentMessages);

        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '013579'])->assertStatus(403);
        $this->assertFalse(ContactVerification::isVerified(User::class, '01012345678'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 심사용_인증번호를_비워두면_심사용_번호도_운영에서_무작위_인증번호를_받는다()
    {
        config(['app.client_url' => 'https://app.prot.co.kr', 'app.review_contacts' => ['01000000001'], 'app.review_code' => null]);

        $this->json('post', '/api/contact-verifications', ['contact' => '01000000001'])->assertStatus(200);
        $code = ContactVerification::where('contact', '01000000001')->first()->code;
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        // 심사용 번호로 보지 않아 운영의 무작위 인증번호를 만든다 (무작위 값은 우연히 어느 값과도 같아질 수 있어 값으로 단언하지 않는다)
        $this->assertNull(ContactVerification::reviewCode('01000000001'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인증번호_문자를_보내지_못하면_발송_실패를_알리고_먼저_받은_인증번호를_그대로_둔다()
    {
        config(['app.client_url' => 'https://app.prot.co.kr']);
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $receivedCode = ContactVerification::where('contact', '01012345678')->first()->code;

        $this->app->instance(Sms::class, new class extends Sms {
            public function send(array $contacts, string $message): void
            {
                throw new SmsException(Sms::FAILED_MESSAGE);
            }
        });

        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])
            ->assertStatus(403)
            ->assertJsonPath('message', Sms::FAILED_MESSAGE);

        // 보내지 못한 인증번호로 바꾸지 않아 먼저 문자로 받은 인증번호로 인증할 수 있다
        $this->assertEquals($receivedCode, ContactVerification::where('contact', '01012345678')->first()->code);
        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => $receivedCode])->assertStatus(200);

        // 처음 보내는 번호는 인증 행을 남기지 않는다
        $this->json('post', '/api/contact-verifications', ['contact' => '01087654321'])->assertStatus(403);
        $this->assertFalse(ContactVerification::where('contact', '01087654321')->exists());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 쓰지_않은_인증_기록은_하루가_지나면_지운다()
    {
        $expired = ContactVerification::factory()->create(['updated_at' => now()->subHours(25)]);
        $kept = ContactVerification::factory()->verified()->create(['updated_at' => now()->subHours(23)]);

        $this->artisan('model:prune', ['--model' => [ContactVerification::class]])->assertSuccessful();

        $this->assertModelMissing($expired);
        $this->assertModelExists($kept);

        $prune = collect(app(Schedule::class)->events())->first(fn (Event $event) => Str::contains($event->command, 'model:prune') && Str::contains($event->command, 'ContactVerification'));
        $this->assertEquals('10 4 * * *', $prune->expression);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운영에서_같은_번호는_하루_한도까지만_발송한다()
    {
        config(['app.client_url' => 'https://app.prot.co.kr']);
        $paths = ['/api/contact-verifications', '/api/trainer/contact-verifications', '/api/owner/contact-verifications'];

        // 1분 한도와 IP 를 피해 가며 보내도 번호로 막는다
        for ($i = 0; $i < ContactVerification::MAX_SENDS_PER_DAY_BY_CONTACT; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
                ->json('post', $paths[$i % 3], ['contact' => '01012345678'])->assertStatus(200);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.1'])
            ->json('post', '/api/contact-verifications', ['contact' => '010-1234-5678'])
            ->assertStatus(403)
            ->assertJsonPath('message', '하루에 받을 수 있는 인증번호 횟수를 초과했습니다. 내일 다시 시도해주세요.');
        $this->assertCount(ContactVerification::MAX_SENDS_PER_DAY_BY_CONTACT, $this->sms->sentMessages);

        $this->json('post', '/api/contact-verifications', ['contact' => '01099998888'])->assertStatus(200);

        $this->travel(25)->hours();
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운영에서_같은_IP는_하루_한도까지만_발송한다()
    {
        config(['app.client_url' => 'https://app.prot.co.kr']);
        RateLimiter::increment('contact-verification-day:ip:127.0.0.1', 60 * 60 * 24, ContactVerification::MAX_SENDS_PER_DAY_BY_IP - 1);

        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $this->json('post', '/api/contact-verifications', ['contact' => '01099998888'])->assertStatus(403);
        $this->assertCount(1, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 개발서버의_시험_번호는_무작위_인증번호를_문자로_받고_다른_번호는_고정이다()
    {
        config(['app.client_url' => 'https://app.dev.prot.co.kr', 'services.sens.test_contacts' => ['01012345678']]);

        $this->json('post', '/api/contact-verifications', ['contact' => '010-1234-5678'])->assertStatus(200);
        $code = ContactVerification::where('contact', '01012345678')->first()->code;
        $this->assertNotEquals('123456', $code);
        $this->assertEquals([['01012345678', "[PROT] 인증번호는 {$code}입니다. 3분 안에 입력해주세요."]], $this->sms->sentMessages);
        $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => $code])->assertStatus(200);

        $this->json('post', '/api/contact-verifications', ['contact' => '01099998888'])->assertStatus(200);
        $this->assertEquals('123456', ContactVerification::where('contact', '01099998888')->first()->code);
        $this->assertCount(1, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 개발서버의_시험_번호는_하루_한도까지만_발송한다()
    {
        config(['app.client_url' => 'https://app.dev.prot.co.kr', 'services.sens.test_contacts' => ['01012345678']]);
        RateLimiter::increment('contact-verification-day:contact:01012345678', 60 * 60 * 24, ContactVerification::MAX_SENDS_PER_DAY_BY_CONTACT - 1);

        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(403);
        $this->assertCount(1, $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 시험_번호가_심사용_번호이기도_하면_문자_없이_심사용_인증번호를_쓴다()
    {
        config(['app.client_url' => 'https://app.dev.prot.co.kr', 'services.sens.test_contacts' => ['01000000001'], 'app.review_contacts' => ['01000000001'], 'app.review_code' => '135790']);

        $this->json('post', '/api/contact-verifications', ['contact' => '01000000001'])->assertStatus(200);
        $this->assertEquals('135790', ContactVerification::where('contact', '01000000001')->first()->code);
        $this->assertEquals([], $this->sms->sentMessages);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_IP는_1분에_정해진_횟수까지만_인증번호를_확인할_수_있다()
    {
        for ($i = 0; $i < RouteServiceProvider::VERIFY_REQUESTS_PER_MINUTE; $i++) {
            $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '000000'])
                ->assertJsonPath('message', '유효하지 않은 인증번호입니다.');
        }

        $this->json('post', '/api/trainer/contact-verifications/verify', ['contact' => '01012345678', 'code' => '000000'])
            ->assertStatus(403)
            ->assertJsonPath('message', '요청이 너무 많습니다. 잠시 후 다시 시도해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 인증은_확인값을_받은_요청만_쓸_수_있다()
    {
        $send = fn () => $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $send();
        $token = $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(200)->json('data.verification_token');

        $this->json('post', '/api/sign-in', ['contact' => '01012345678'])
            ->assertStatus(403)->assertJsonPath('message', ContactVerification::REQUIRED_MESSAGE);
        $this->json('post', '/api/sign-in', ['contact' => '01012345678'], [ContactVerification::TOKEN_HEADER => 'wrong'])
            ->assertStatus(403);
        $this->json('post', '/api/sign-in', ['contact' => '01012345678'], [ContactVerification::TOKEN_HEADER => $token])
            ->assertStatus(200)->assertJsonPath('data.result', 'not_registered');

        // 다시 보내면 앞 확인값은 버려진다
        $send();
        $this->assertNull(ContactVerification::query()->where('contact', '01012345678')->value('token_hash'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 확인할_때_받은_값을_보낸_요청만_인증을_한_번_쓸_수_있다()
    {
        $this->json('post', '/api/contact-verifications', ['contact' => '01012345678'])->assertStatus(200);
        $token = $this->json('post', '/api/contact-verifications/verify', ['contact' => '01012345678', 'code' => '123456'])
            ->assertStatus(200)->json('data.verification_token');

        request()->headers->set(ContactVerification::TOKEN_HEADER, 'other');
        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));

        request()->headers->set(ContactVerification::TOKEN_HEADER, $token);
        $this->assertFalse(ContactVerification::consume(User::class, '01000000000'));
        $this->assertFalse(ContactVerification::consume(Trainer::class, '01012345678'));

        $this->travel(31)->minutes();
        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
        $this->travelBack();

        $this->assertTrue(ContactVerification::consume(User::class, '01012345678'));
        $this->assertFalse(ContactVerification::consume(User::class, '01012345678'));
    }

    private function forgetTokens(): void
    {
        ContactVerification::query()->update(['token_hash' => null]);
    }
}
