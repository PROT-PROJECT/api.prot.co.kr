<?php

namespace Tests\Feature;

use App\Enums\CenterHourType;
use App\Enums\Weekday;
use App\Http\Controllers\Api\Owner\AuthController;
use App\Models\Admin;
use App\Models\Center;
use App\Models\CenterHour;
use App\Models\ContactVerification;
use App\Models\Owner;
use App\Models\Trainer;
use App\Models\User;
use App\Services\BusinessNumberChecker;
use App\Utils\Constants;
use App\Utils\LoginThrottle;
use App\Utils\StringUtils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\BaseTestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/*
 * 01 가입과 로그인: 대표 센터 가입(사업자 확인), 로그인(헬스장 코드와 비밀번호), 비밀번호 찾기, 로그아웃과 내 정보.
 * 대표는 owners 표의 계정이고 owner 가드로 로그인한다. 휴대폰 인증은 대표 웹 것(/api/owner/contact-verifications)을 쓴다
 */
class OwnerAuthTest extends BaseTestCase
{
    const CONTACT = '01023456789';

    const BUSINESS_NUMBER = '1234567890';

    const PASSWORD = 'Strong1234!';

    const SIGN_IN_FAILED_MESSAGE = '헬스장 코드 또는 비밀번호가 맞지 않습니다.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->logout();

        // 국세청에 실제로 묻지 않는다. 응답은 테스트마다 Http::fake 로 정한다
        Http::preventStrayRequests();
        config(['services.nts.service_key' => 'test-service-key']);

        $this->form = [
            'center_name' => '스트롱핏 강남점',
            'business_number' => self::BUSINESS_NUMBER,
            'contact' => '010-2345-6789',
            'address' => '서울 강남구 테헤란로 123, 5층',
            'latitude' => 37.497952,
            'longitude' => 127.032148,
            'name' => '박지훈',
            'opened_on' => '2020-03-02',
            'email' => 'owner@naver.com',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'agrees' => ['terms' => 1, 'privacy' => 1],
        ];
    }

    protected function tearDown(): void
    {
        StringUtils::createCodesUsing(null);

        parent::tearDown();
    }

    // 국세청 상태조회 응답. b_stt_cd 01 계속사업자, 02 휴업자, 03 폐업자, 등록되지 않은 번호는 빈 값이다
    private function fakeBusinessStatus(string $statusCode): void
    {
        $statuses = ['01' => '계속사업자', '02' => '휴업자', '03' => '폐업자', '' => ''];

        Http::fake([
            'api.odcloud.kr/*' => Http::response([
                'request_cnt' => 1,
                'status_code' => 'OK',
                'data' => [[
                    'valid' => '01',
                    'b_no' => self::BUSINESS_NUMBER,
                    'b_stt' => $statuses[$statusCode],
                    'b_stt_cd' => $statusCode,
                    'tax_type' => $statusCode === '' ? '국세청에 등록되지 않은 사업자등록번호입니다.' : '부가가치세 일반과세자',
                ]],
            ]),
        ]);
    }

    private function verifyBusinessNumber()
    {
        return $this->json('post', '/api/owner/business-numbers/verify', ['business_number' => self::BUSINESS_NUMBER]);
    }

    private function signUp(array $form = [])
    {
        return $this->json('post', '/api/owner/sign-up', [...$this->form, ...$form]);
    }

    private function signIn($code, string $password, array $data = [])
    {
        return $this->json('post', '/api/owner/sign-in', ['code' => $code, 'password' => $password, ...$data]);
    }

    // 틀린 비밀번호로 $times 번 로그인해 실패 횟수를 쌓는다. 대표 로그인은 틀려도 403 이다 (이메일 로그인의 failLogins 는 422)
    private function failSignIns(string $code, int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->signIn($code, 'wrong-password')->assertStatus(403)->assertJsonPath('message', self::SIGN_IN_FAILED_MESSAGE);
        }
    }

    // 그 대표 계정의 로그인 실패 횟수 (이 테스트의 요청 IP)
    private function getSignInAttempts(Owner $owner): int
    {
        return RateLimiter::attempts(LoginThrottle::key(AuthController::GUARD, $owner, '', '127.0.0.1'));
    }

    private function resetPassword(array $data)
    {
        return $this->json('post', '/api/owner/password-reset', [
            'code' => 'KS482',
            'contact' => self::CONTACT,
            'password' => 'NewPass123!',
            'password_confirmation' => 'NewPass123!',
            ...$data,
        ]);
    }

    // 강남점(KS482), 역삼점(YS735)을 가진 대표 박지훈. 지금 센터는 강남점
    private function createOwner(): array
    {
        $owner = Owner::factory()->create(['contact' => self::CONTACT, 'password' => self::PASSWORD]);
        $gangnam = Center::factory()->create(['owner_id' => $owner->id, 'code' => 'KS482']);
        $yeoksam = Center::factory()->create(['owner_id' => $owner->id, 'code' => 'YS735']);
        $owner->update(['center_id' => $gangnam->id]);

        return [$owner, $gangnam, $yeoksam];
    }

    private function assertNotSignedUp(): void
    {
        $this->assertFalse(Owner::withTrashed()->where('contact', self::CONTACT)->exists());
        $this->assertEquals(0, Center::withTrashed()->count());
        $this->assertEquals(0, CenterHour::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_사업자_등록번호를_가입_전에_확인할_수_있다()
    {
        $this->fakeBusinessStatus('01');

        $this->verifyBusinessNumber()->assertStatus(200);

        Http::assertSent(fn (Request $request) => Str::startsWith($request->url(), BusinessNumberChecker::URL)
            && Str::contains($request->url(), 'serviceKey=test-service-key')
            && $request['b_no'] === [self::BUSINESS_NUMBER]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴업한_사업자_등록번호로는_가입할_수_없다()
    {
        $this->fakeBusinessStatus('02');

        $this->verifyBusinessNumber()
            ->assertStatus(403)
            ->assertJsonPath('message', '휴업 중인 사업자 등록번호입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 폐업한_사업자_등록번호로는_가입할_수_없다()
    {
        $this->fakeBusinessStatus('03');

        $this->verifyBusinessNumber()
            ->assertStatus(403)
            ->assertJsonPath('message', '폐업한 사업자 등록번호입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 국세청에_없는_사업자_등록번호로는_가입할_수_없다()
    {
        $this->fakeBusinessStatus('');

        $this->verifyBusinessNumber()
            ->assertStatus(403)
            ->assertJsonPath('message', '국세청에 등록되지 않은 사업자 등록번호입니다.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 국세청_확인이_실패하면_다시_시도하라고_알린다()
    {
        // 오류 응답, 응답이 오지 않음, 상태 없는 응답 순서로 돌려준다. 어느 것도 성공으로 넘기지 않는다
        $responses = [
            fn () => Http::response('Internal Server Error', 500),
            fn () => throw new ConnectionException('cURL error 28: Operation timed out'),
            fn () => Http::response(['status_code' => 'OK', 'data' => []]),
        ];
        Http::fake(function () use (&$responses) {
            return array_shift($responses)();
        });

        for ($i = 0; $i < 3; $i++) {
            $this->verifyBusinessNumber()
                ->assertStatus(403)
                ->assertJsonPath('message', '사업자 확인에 실패했습니다. 잠시 후 다시 시도해 주세요.');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 누구나_휴대폰_인증과_사업자_확인을_마치고_센터를_가입할_수_있다()
    {
        $this->fakeBusinessStatus('01');
        $this->verifyContact(self::CONTACT, Owner::class);

        $response = $this->signUp()->assertStatus(200);

        $owner = Owner::query()->where('contact', self::CONTACT)->firstOrFail();
        $this->assertEquals('박지훈', $owner->name);
        $this->assertEquals('owner@naver.com', $owner->email);
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->password));
        // 대표는 owners 의 계정이고 회원(users), 관리자(admins)가 되지 않는다
        $this->assertFalse(User::withTrashed()->where('contact', self::CONTACT)->exists());
        $this->assertFalse(Admin::query()->where('email', 'owner@naver.com')->exists());
        $this->assertNotNull($owner->terms_agreed_at);
        $this->assertSame(['OWNER_TERMS'], $owner->consentRecords()->pluck('document')->all());

        $center = Center::query()->where('owner_id', $owner->id)->firstOrFail();
        $this->assertEquals('스트롱핏 강남점', $center->name);
        $this->assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{5}$/', $center->code);
        $this->assertEquals(self::BUSINESS_NUMBER, $center->business_number);
        $this->assertEquals('서울 강남구 테헤란로 123, 5층', $center->address);
        $this->assertEquals(37.497952, (float) $center->latitude);
        $this->assertEquals(127.032148, (float) $center->longitude);
        $this->assertNull($center->contact);
        $this->assertEquals($center->id, $owner->center_id);

        // 코드 발급 완료 화면이 가입 응답의 센터 이름, 코드, 발급일로 그린다
        $response->assertJsonPath('data.owner.id', $owner->id)
            ->assertJsonPath('data.owner.center.name', '스트롱핏 강남점')
            ->assertJsonPath('data.owner.center.code', $center->code)
            ->assertJsonMissingPath('data.user');
        $this->assertNotNull($response->json('data.owner.center.created_at'));

        $this->assertFalse(ContactVerification::query()->where('contact', self::CONTACT)->exists());
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($response->json('data.token')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 센터를_가입하면_운영_시간과_상담_시간이_8줄씩_생긴다()
    {
        $this->fakeBusinessStatus('01');
        $this->verifyContact(self::CONTACT, Owner::class);

        $this->signUp()->assertStatus(200);

        $center = Center::query()->firstOrFail();
        $this->assertEquals(16, $center->hours()->count());

        foreach (CenterHourType::getValues() as $type) {
            $hours = $center->hours()->where('type', $type)->get()->keyBy('day');
            $this->assertCount(8, $hours);

            foreach ([Weekday::MON, Weekday::TUE, Weekday::WED, Weekday::THU, Weekday::FRI] as $day) {
                $this->assertEquals(['06:00', '23:00', 0], [$hours[$day]->start_time, $hours[$day]->end_time, $hours[$day]->is_closed], "{$type} {$day}");
            }
            $this->assertEquals(['08:00', '20:00', 0], [$hours[Weekday::SAT]->start_time, $hours[Weekday::SAT]->end_time, $hours[Weekday::SAT]->is_closed]);
            $this->assertEquals(['09:00', '18:00', 0], [$hours[Weekday::SUN]->start_time, $hours[Weekday::SUN]->end_time, $hours[Weekday::SUN]->is_closed]);
            $this->assertEquals(['09:00', '18:00', 1], [$hours[Weekday::HOLIDAY]->start_time, $hours[Weekday::HOLIDAY]->end_time, $hours[Weekday::HOLIDAY]->is_closed]);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_가입은_휴대폰_인증을_마쳐야_한다()
    {
        $this->fakeBusinessStatus('01');

        $this->signUp()
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $this->assertNotSignedUp();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_사업자번호와_주소의_센터는_다시_가입할_수_없다()
    {
        $this->fakeBusinessStatus('01');
        [$owner] = $this->createOwner();
        $registered = Center::query()->where('owner_id', $owner->id)->firstOrFail();
        $this->verifyContact('01098765432', Owner::class);

        $this->signUp(['contact' => '01098765432', 'email' => 'second@naver.com', 'business_number' => $registered->business_number, 'address' => ' '.$registered->address])
            ->assertStatus(403)
            ->assertJsonPath('message', Center::ALREADY_REGISTERED_MESSAGE);

        // 탈퇴한 대표의 센터는 세지 않는다
        $owner->delete();
        $this->assertFalse(Center::isAlreadyRegistered($registered->business_number, $registered->address));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_가입은_계속사업자만_할_수_있다()
    {
        // 1단계 확인을 믿지 않고 가입 요청에서 다시 확인한다
        $this->fakeBusinessStatus('03');
        $this->verifyContact(self::CONTACT, Owner::class);

        $this->signUp()
            ->assertStatus(403)
            ->assertJsonPath('message', '폐업한 사업자 등록번호입니다.');

        Http::assertSentCount(1);
        $this->assertNotSignedUp();
        $this->assertTrue(ContactVerification::isVerified(Owner::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_가입된_휴대폰_번호로는_대표로_가입할_수_없다()
    {
        $this->fakeBusinessStatus('01');

        // 휴대폰 중복은 대표 표(owners) 안에서 본다
        $owner = Owner::factory()->create(['contact' => '01055556666']);
        $this->verifyContact($owner->contact, Owner::class);

        $this->signUp(['contact' => $owner->contact])
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 가입된 휴대폰 번호입니다.');

        $this->assertTrue(ContactVerification::isVerified(Owner::class, $owner->contact));
        $this->assertEquals(0, Center::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원_트레이너_계정과_같은_번호로도_대표로_가입할_수_있다()
    {
        // 회원(users), 트레이너(trainers) 계정의 번호여도 대표 표에 없으면 가입한다. 그 계정은 그대로 남는다
        $this->fakeBusinessStatus('01');
        $user = User::factory()->create(['contact' => '01011112222']);
        $trainer = Trainer::factory()->create(['contact' => '01033334444']);

        foreach ([$user, $trainer] as $index => $account) {
            $this->verifyContact($account->contact, Owner::class);

            $this->signUp(['contact' => $account->contact, 'email' => "owner{$index}@naver.com", 'address' => "서울 강남구 {$index}"])
                ->assertStatus(200)
                ->assertJsonPath('data.owner.contact', $account->contact);
        }

        $this->assertEquals(2, Owner::query()->count());
        $this->assertNotSoftDeleted($user);
        $this->assertNotSoftDeleted($trainer);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 회원앱이나_트레이너앱에서_받은_인증으로는_대표로_가입하거나_비밀번호를_바꿀_수_없다()
    {
        // 인증은 앱마다 따로라 같은 번호여도 회원앱, 트레이너앱 인증으로 대표 웹의 인증을 마친 것이 되지 않는다
        $this->fakeBusinessStatus('01');
        [$owner] = $this->createOwner();

        foreach ([User::class, Trainer::class] as $accountClass) {
            $this->verifyContact(self::CONTACT, $accountClass);

            $this->signUp(['email' => 'new-owner@naver.com'])
                ->assertStatus(403)
                ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

            $this->resetPassword([])
                ->assertStatus(403)
                ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

            // 그 앱의 인증은 소비되지 않고 남는다
            $this->assertTrue(ContactVerification::isVerified($accountClass, self::CONTACT));
        }

        $this->assertEquals(1, Owner::query()->count());
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->fresh()->password));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일_안에는_같은_번호로_대표로_가입할_수_없다()
    {
        $this->fakeBusinessStatus('01');
        Owner::factory()->withdrawn(3)->create(['contact' => self::CONTACT]);
        $this->verifyContact(self::CONTACT, Owner::class);

        $this->signUp()
            ->assertStatus(403)
            ->assertJsonPath('message', '탈퇴 후 7일 이내에는 재가입이 불가합니다.');

        $this->assertEquals(0, Center::query()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴_후_7일이_지나면_같은_번호로_대표로_다시_가입할_수_있다()
    {
        $this->fakeBusinessStatus('01');
        // 이메일은 탈퇴한 계정 것도 막혀(owners.email unique) 예전 계정과 다른 이메일로 가입한다
        $oldAccount = Owner::factory()->withdrawn(8)->create(['contact' => self::CONTACT, 'email' => 'old-owner@naver.com']);
        $this->verifyContact(self::CONTACT, Owner::class);

        $response = $this->signUp()->assertStatus(200);

        $this->assertNotEquals($oldAccount->id, $response->json('data.owner.id'));
        $this->assertEquals(1, Owner::query()->where('contact', self::CONTACT)->count());
        $this->assertTrue($oldAccount->fresh()->trashed());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이미_사용_중인_이메일로는_대표로_가입할_수_없다()
    {
        $this->fakeBusinessStatus('01');

        // 탈퇴한 계정의 이메일도 owners.email unique 인덱스가 잡는다
        Owner::factory()->withdrawn(100)->create(['email' => 'owner@naver.com', 'contact' => '01099998888']);
        $this->verifyContact(self::CONTACT, Owner::class);

        $this->signUp()
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 사용 중인 이메일입니다.');

        $this->assertNotSignedUp();
        $this->assertTrue(ContactVerification::isVerified(Owner::class, self::CONTACT));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_비밀번호는_규칙에_맞아야_한다()
    {
        $this->fakeBusinessStatus('01');
        $this->verifyContact(self::CONTACT, Owner::class);

        // 영문 소문자만 있다 (대문자, 소문자, 숫자, 특수문자 중 3가지, 8 ~ 16자)
        $this->signUp(['password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->signUp(['password_confirmation' => 'Other1234!'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertNotSignedUp();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 이메일_없이_가입한_대표가_여럿이어도_가입한다()
    {
        $this->fakeBusinessStatus('01');

        foreach (['010-2345-6789' => null, '010-3456-7890' => ''] as $contact => $email) {
            $this->verifyContact(str_replace('-', '', $contact), Owner::class);
            $this->signUp(['contact' => $contact, 'email' => $email, 'address' => "서울 {$contact}"])->assertStatus(200);
            $this->logout();
        }

        $this->assertSame(2, Owner::query()->whereNull('email')->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_가입은_필수_약관에_모두_동의해야_한다()
    {
        $this->fakeBusinessStatus('01');
        $this->verifyContact(self::CONTACT, Owner::class);

        foreach (['terms', 'privacy'] as $agree) {
            $form = $this->form;
            unset($form['agrees'][$agree]);

            $this->json('post', '/api/owner/sign-up', $form)
                ->assertStatus(422)
                ->assertJsonValidationErrors("agrees.{$agree}");
        }

        $this->assertNotSignedUp();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 헬스장_가입_코드는_헷갈리는_글자_없이_겹치지_않게_만든다()
    {
        $this->fakeBusinessStatus('01');
        Center::factory()->create(['code' => 'KS482'])->delete();

        // 생성 함수가 지워진 센터의 코드를 먼저 낸다
        $codes = ['KS482', 'AB234'];
        StringUtils::createCodesUsing(function () use (&$codes) {
            return array_shift($codes);
        });

        $this->verifyContact(self::CONTACT, Owner::class);

        $this->signUp()
            ->assertStatus(200)
            ->assertJsonPath('data.owner.center.code', 'AB234');

        $owner = Owner::query()->where('contact', self::CONTACT)->firstOrFail();
        $code = Center::query()->where('owner_id', $owner->id)->value('code');
        $this->assertEquals('AB234', $code);
        $this->assertMatchesRegularExpression('/^[2-9A-HJ-NP-Z]{5}$/', $code);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_헬스장_코드를_동시에_골라도_새_코드로_다시_저장한다()
    {
        $this->fakeBusinessStatus('01');
        $otherOwner = Owner::factory()->create();

        $codes = ['AB234', 'CD567'];
        StringUtils::createCodesUsing(function () use (&$codes) {
            return array_shift($codes);
        });

        // 이 요청이 겹치지 않는 코드를 고른 뒤 저장하기 직전에 다른 센터 가입이 같은 코드를 먼저 저장한 순간을 만든다
        $isTakenByOther = false;
        Center::creating(function (Center $center) use (&$isTakenByOther, $otherOwner) {
            if ($isTakenByOther) {
                return;
            }

            $isTakenByOther = true;

            DB::table('centers')->insert([
                'owner_id' => $otherOwner->id,
                'name' => '다른 센터',
                'code' => $center->code,
                'business_number' => '1111111111',
                'address' => '서울 강남구',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $this->verifyContact(self::CONTACT, Owner::class);

        // unique 제약에 걸려 500 으로 끝나지 않고 새 코드로 다시 저장한다
        $this->signUp()
            ->assertStatus(200)
            ->assertJsonPath('data.owner.center.code', 'CD567');

        $this->assertTrue($isTakenByOther);

        $center = Center::query()->where('code', 'CD567')->firstOrFail();
        $this->assertEquals(16, $center->hours()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_헬스장_코드와_비밀번호로_로그인할_수_있다()
    {
        [$owner, $gangnam] = $this->createOwner();

        // 앞서 틀린 횟수는 로그인에 성공하면 지워진다
        $this->signIn('KS482', 'wrong-password')->assertStatus(403);
        $this->assertEquals(1, $this->getSignInAttempts($owner));

        $response = $this->signIn('KS482', self::PASSWORD)
            ->assertStatus(200)
            ->assertJsonPath('data.owner.id', $owner->id)
            ->assertJsonPath('data.owner.center.id', $gangnam->id)
            ->assertJsonPath('data.owner.center.code', 'KS482')
            ->assertJsonMissingPath('data.user');

        $this->assertEquals($gangnam->id, $owner->fresh()->center_id);
        $this->assertEquals(0, $this->getSignInAttempts($owner));

        $token = $response->json('data.token');

        $this->forgetLogin()
            ->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$token}"])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $owner->id)
            ->assertJsonPath('data.center.code', 'KS482');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_어느_지점_코드로_들어와도_같은_계정이고_들어온_지점이_지금_센터가_된다()
    {
        [$owner, $gangnam, $yeoksam] = $this->createOwner();

        $this->signIn('YS735', self::PASSWORD)
            ->assertStatus(200)
            ->assertJsonPath('data.owner.id', $owner->id)
            ->assertJsonPath('data.owner.center.id', $yeoksam->id);

        $this->assertEquals($yeoksam->id, $owner->fresh()->center_id);

        $this->signIn('KS482', self::PASSWORD)
            ->assertStatus(200)
            ->assertJsonPath('data.owner.id', $owner->id);

        $this->assertEquals($gangnam->id, $owner->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 헬스장_코드는_대소문자와_하이픈을_가리지_않는다()
    {
        [$owner, $gangnam] = $this->createOwner();

        $this->signIn('ks-482', self::PASSWORD)
            ->assertStatus(200)
            ->assertJsonPath('data.owner.id', $owner->id)
            ->assertJsonPath('data.owner.center.id', $gangnam->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 틀린_비밀번호로는_대표_로그인할_수_없다()
    {
        [$owner, $gangnam, $yeoksam] = $this->createOwner();

        $this->signIn('YS735', 'wrong-password')
            ->assertStatus(403)
            ->assertJsonPath('message', self::SIGN_IN_FAILED_MESSAGE)
            ->assertJsonMissingPath('data.token');

        $this->assertEquals(1, $this->getSignInAttempts($owner));
        $this->assertEquals($gangnam->id, $owner->fresh()->center_id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 없는_헬스장_코드로는_대표_로그인할_수_없다()
    {
        $this->createOwner();

        $this->signIn('ZZ999', self::PASSWORD)
            ->assertStatus(403)
            ->assertJsonPath('message', self::SIGN_IN_FAILED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 숫자로_보낸_헬스장_코드는_받지_않는다()
    {
        /*
         * string 규칙으로 422. MySQL 은 숫자로 시작하지 않는 코드를 모두 0 과 같다고 봐서 막지 않으면 아무 센터나 잡힌다.
         * 테스트 DB(SQLite)에서는 그 일치가 재현되지 않아 422 응답만 확인한다
         */
        $this->createOwner();

        $this->signIn(0, self::PASSWORD)
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 지워진_센터의_코드로는_대표_로그인할_수_없다()
    {
        [, $gangnam] = $this->createOwner();
        $gangnam->delete();

        $this->signIn('KS482', self::PASSWORD)
            ->assertStatus(403)
            ->assertJsonPath('message', self::SIGN_IN_FAILED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 탈퇴한_대표는_로그인할_수_없다()
    {
        [$owner] = $this->createOwner();
        $owner->delete();

        $this->signIn('KS482', self::PASSWORD)
            ->assertStatus(403)
            ->assertJsonPath('message', self::SIGN_IN_FAILED_MESSAGE);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_비밀번호를_5회_틀리면_맞는_비밀번호도_거절된다()
    {
        $this->createOwner();

        $this->failSignIns('KS482', LoginThrottle::MAX_ATTEMPTS);

        // 잠금은 대표 계정으로 센다. 하이픈, 소문자로 바꿔 넣은 코드도 같은 대표라 잠긴 채다
        $this->signIn('ks-482', self::PASSWORD)
            ->assertStatus(403)
            ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_로그인_실패는_지점_코드가_달라도_같은_대표_계정으로_센다()
    {
        /*
         * 실패 횟수는 입력한 코드가 아니라 대표 계정으로 센다 (LoginThrottle).
         * 코드로 세면 지점이 여럿인 대표는 지점마다 5회씩 같은 계정의 비밀번호를 더 시도할 수 있다
         */
        [$owner] = $this->createOwner();

        $this->failSignIns('KS482', 3);
        $this->failSignIns('YS735', 2);

        $this->assertEquals(LoginThrottle::MAX_ATTEMPTS, $this->getSignInAttempts($owner));

        foreach (['KS482', 'YS735'] as $code) {
            $this->signIn($code, self::PASSWORD)
                ->assertStatus(403)
                ->assertJsonPath('message', '로그인 시도 횟수를 초과했습니다. 5분 후 다시 시도해주세요.')
                ->assertJsonMissingPath('data.token');
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_로그인이_잠겨도_다른_대표는_로그인할_수_있다()
    {
        $this->createOwner();
        $otherOwner = Owner::factory()->create(['password' => self::PASSWORD]);
        Center::factory()->create(['owner_id' => $otherOwner->id, 'code' => 'SL246']);

        $this->failSignIns('KS482', LoginThrottle::MAX_ATTEMPTS);

        $this->signIn('SL246', self::PASSWORD)
            ->assertStatus(200)
            ->assertJsonPath('data.owner.id', $otherOwner->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인_상태_유지를_켜면_토큰_유효_시간이_길다()
    {
        $this->createOwner();

        $token = $this->signIn('KS482', self::PASSWORD, ['keep_login' => 1])->assertStatus(200)->json('data.token');
        $this->assertEquals(config('jwt.ttl'), $this->getTokenTtlMinutes($token));

        $token = $this->signIn('KS482', self::PASSWORD, ['keep_login' => 0])->assertStatus(200)->json('data.token');
        $this->assertEquals(1440, $this->getTokenTtlMinutes($token));

        $token = $this->signIn('KS482', self::PASSWORD)->assertStatus(200)->json('data.token');
        $this->assertEquals(1440, $this->getTokenTtlMinutes($token));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로그인_상태_유지를_켠_토큰은_30일_끈_토큰은_1일_동안_쓸_수_있다()
    {
        $this->createOwner();

        $keptToken = $this->signIn('KS482', self::PASSWORD, ['keep_login' => 1])->assertStatus(200)->json('data.token');
        $shortToken = $this->signIn('KS482', self::PASSWORD, ['keep_login' => 0])->assertStatus(200)->json('data.token');

        $this->travel(24 * 60 - 1)->minutes();
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$shortToken}"])->assertStatus(200);

        $this->travel(2)->minutes();
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$shortToken}"])->assertStatus(401);
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$keptToken}"])->assertStatus(200);

        $this->travel(29 * 24 * 60 - 2)->minutes();
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$keptToken}"])->assertStatus(200);

        $this->travel(2)->minutes();
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$keptToken}"])->assertStatus(401);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_헬스장_코드와_휴대폰_인증으로_비밀번호를_바꿀_수_있다()
    {
        [$owner] = $this->createOwner();
        $issuedToken = JWTAuth::fromUser($owner);
        // 토큰의 발급 시각(iat)은 초 단위라 비밀번호를 바꾼 시각과 초가 달라야 먼저 발급한 토큰인지 가린다
        $this->travel(1)->seconds();

        // 비밀번호를 잊어 로그인이 잠긴 상태
        $this->failSignIns('KS482', LoginThrottle::MAX_ATTEMPTS);

        $this->verifyContact(self::CONTACT, Owner::class);

        $this->resetPassword(['code' => 'ks-482', 'contact' => '010-2345-6789'])->assertStatus(200);

        $this->assertTrue(Hash::check('NewPass123!', $owner->fresh()->password));
        $this->assertFalse(ContactVerification::query()->where('contact', self::CONTACT)->exists());

        // 로그인 실패 횟수가 지워져 바로 로그인한다. 이전 비밀번호는 안 되고 새 비밀번호로 된다
        $this->signIn('KS482', self::PASSWORD)->assertStatus(403)->assertJsonPath('message', self::SIGN_IN_FAILED_MESSAGE);
        $newToken = $this->signIn('KS482', 'NewPass123!')->assertStatus(200)->json('data.token');

        // 비밀번호를 바꾸기 전에 발급한 토큰은 다른 기기 것이어도 401 이다. 바꾼 뒤 로그인한 토큰은 쓴다 (정해야할것 01-M)
        $this->forgetLogin()
            ->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$issuedToken}"])
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        $this->forgetLogin()
            ->json('get', '/api/owner/owners/me', [], ['Authorization' => "Bearer {$newToken}"])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $owner->id);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 비밀번호_찾기는_휴대폰_인증을_마쳐야_한다()
    {
        [$owner] = $this->createOwner();

        $this->resetPassword([])
            ->assertStatus(403)
            ->assertJsonPath('message', '휴대폰 인증을 완료해 주세요.');

        $this->assertTrue(Hash::check(self::PASSWORD, $owner->fresh()->password));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 헬스장_코드와_대표자_휴대폰이_맞지_않으면_비밀번호를_바꿀_수_없다()
    {
        [$owner] = $this->createOwner();

        // 대표가 아닌 휴대폰
        $this->verifyContact('01099998888', Owner::class);
        $this->resetPassword(['contact' => '01099998888'])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장 코드와 대표자 휴대폰이 맞지 않습니다.');

        // 없는 헬스장 코드
        $this->verifyContact(self::CONTACT, Owner::class);
        $this->resetPassword(['code' => 'ZZ999'])
            ->assertStatus(403)
            ->assertJsonPath('message', '헬스장 코드와 대표자 휴대폰이 맞지 않습니다.');

        // 인증을 소비하지 않는다
        $this->assertTrue(ContactVerification::isVerified(Owner::class, '01099998888'));
        $this->assertTrue(ContactVerification::isVerified(Owner::class, self::CONTACT));
        $this->assertTrue(Hash::check(self::PASSWORD, $owner->fresh()->password));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 새_비밀번호는_규칙에_맞아야_한다()
    {
        [$owner] = $this->createOwner();
        $this->verifyContact(self::CONTACT, Owner::class);

        $this->resetPassword(['password' => 'abcdefgh', 'password_confirmation' => 'abcdefgh'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->resetPassword(['password_confirmation' => 'Other1234!'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password');

        $this->assertTrue(Hash::check(self::PASSWORD, $owner->fresh()->password));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 숫자로_보낸_헬스장_코드로는_비밀번호를_바꿀_수_없다()
    {
        [$owner] = $this->createOwner();
        $this->verifyContact(self::CONTACT, Owner::class);

        $this->resetPassword(['code' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors('code');

        $this->assertTrue(Hash::check(self::PASSWORD, $owner->fresh()->password));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호가_아닌_값으로는_대표로_가입할_수_없다()
    {
        // 휴대폰은 숫자 10 ~ 11자리다. "0" 은 extractNumber 가 null 로 바꿔 500 이 났다
        foreach (UserAuthTest::INVALID_CONTACTS as $contact) {
            $this->signUp(['contact' => $contact])
                ->assertStatus(422)
                ->assertJsonPath('message', '대표자 휴대폰 형식이 올바르지 않습니다.');
        }

        $this->assertEquals(0, Center::withTrashed()->count());
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 휴대폰_번호가_아닌_값으로는_비밀번호를_바꿀_수_없다()
    {
        [$owner] = $this->createOwner();

        foreach (UserAuthTest::INVALID_CONTACTS as $contact) {
            $this->resetPassword(['contact' => $contact])
                ->assertStatus(422)
                ->assertJsonPath('message', '대표자 휴대폰 형식이 올바르지 않습니다.');
        }

        $this->assertTrue(Hash::check(self::PASSWORD, $owner->fresh()->password));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 국세청_확인이_실패해도_서비스_키를_로그에_남기지_않는다()
    {
        Log::spy();

        // Guzzle 연결 실패 문구는 끝에 요청 주소(" for https://...?serviceKey=...")를 붙인다. 오류 응답 본문에 주소가 실려 오는 경우도 본다
        $responses = [
            fn (Request $request) => throw new ConnectionException("cURL error 28: Operation timed out after 5001 milliseconds for {$request->url()}"),
            fn (Request $request) => Http::response("Unauthorized request {$request->url()}", 401),
        ];
        Http::fake(function (Request $request) use (&$responses) {
            return array_shift($responses)($request);
        });

        for ($i = 0; $i < 2; $i++) {
            $this->verifyBusinessNumber()
                ->assertStatus(403)
                ->assertJsonPath('message', '사업자 확인에 실패했습니다. 잠시 후 다시 시도해 주세요.');
        }

        Http::assertSent(fn (Request $request) => Str::contains($request->url(), 'serviceKey=test-service-key'));

        Log::shouldHaveReceived('warning')->twice()->withArgs(function (string $message, array $context = []) {
            return !Str::contains($message . json_encode($context), 'test-service-key');
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_이메일로_동시에_대표_가입하면_뒤_요청은_이메일_중복을_알린다()
    {
        $this->fakeBusinessStatus('01');
        $this->verifyContact(self::CONTACT, Owner::class);

        // 이 요청이 이메일 확인을 통과한 뒤 저장하기 직전에 다른 가입이 같은 이메일로 먼저 저장한 순간을 만든다
        $isTakenByOther = false;
        Owner::creating(function (Owner $owner) use (&$isTakenByOther) {
            if ($isTakenByOther) {
                return;
            }

            $isTakenByOther = true;

            DB::table('owners')->insert([
                'name' => '다른 대표',
                'contact' => '01099998888',
                'email' => $owner->email,
                'password' => Hash::make('Other1234!'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        // owners.email unique 위반으로 500 이 나지 않고 이메일 중복을 알린다
        $this->signUp()
            ->assertStatus(403)
            ->assertJsonPath('message', '이미 사용 중인 이메일입니다.');

        // 트랜잭션을 되돌려 인증을 소비하지 않고 계정과 센터가 생기지 않는다
        $this->assertTrue($isTakenByOther);
        $this->assertTrue(ContactVerification::isVerified(Owner::class, self::CONTACT));
        $this->assertNotSignedUp();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표_가입은_사업자_확인을_마친_뒤에_이메일_중복을_알린다()
    {
        // 휴대폰 인증만으로 이메일 가입 여부를 맞춰 보지 못하게 계속사업자가 아니면 이메일을 보기 전에 거절한다
        $this->fakeBusinessStatus('03');
        Owner::factory()->create(['email' => 'owner@naver.com', 'contact' => '01099998888']);
        $this->verifyContact(self::CONTACT, Owner::class);

        $this->signUp()
            ->assertStatus(403)
            ->assertJsonPath('message', '폐업한 사업자 등록번호입니다.');

        $this->assertNotSignedUp();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_로그아웃할_수_있다()
    {
        [$owner] = $this->createOwner();
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($owner)];

        $this->json('post', '/api/owner/logout', [], $headers)->assertStatus(200);

        // 로그아웃한 토큰은 무효화되어(JWT blacklist) 다시 쓸 수 없다
        $this->forgetLogin()
            ->json('get', '/api/owner/owners/me', [], $headers)
            ->assertStatus(401)
            ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);

        // 회원 로그아웃(api 가드)으로는 대표 토큰을 무효화하지 못한다
        $otherHeaders = ['Authorization' => 'Bearer ' . JWTAuth::fromUser(Owner::factory()->create())];

        $this->forgetLogin()->json('post', '/api/logout', [], $otherHeaders)->assertStatus(401);
        $this->forgetLogin()->json('get', '/api/owner/owners/me', [], $otherHeaders)->assertStatus(200);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 대표는_내_정보를_조회할_수_있다()
    {
        [$owner, $gangnam] = $this->createOwner();

        $this->actingAs($owner)
            ->json('get', '/api/owner/owners/me')
            ->assertStatus(200)
            ->assertJsonPath('data.id', $owner->id)
            ->assertJsonPath('data.name', $owner->name)
            ->assertJsonPath('data.contact', self::CONTACT)
            ->assertJsonPath('data.email', $owner->email)
            ->assertJsonPath('data.center_id', $gangnam->id)
            ->assertJsonPath('data.center.code', 'KS482')
            // 대표는 회원의 닉네임, 마케팅 수신 동의가 없고 비밀번호는 내려가지 않는다
            ->assertJsonMissingPath('data.nickname')
            ->assertJsonMissingPath('data.marketing_agreed_at')
            ->assertJsonMissingPath('data.password');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 같은_id의_회원_트레이너_관리자_토큰으로는_대표_API를_쓸_수_없다()
    {
        // 가드끼리 같은 비밀키를 써도 토큰에 모델이 적혀 있어(lock_subject) id 가 같은 다른 계정으로 읽히지 않는다
        [$owner] = $this->createOwner();
        $trainer = Trainer::factory()->create();
        $this->assertEquals([$owner->id, $owner->id, $owner->id], [$this->user->id, $this->admin->id, $trainer->id]);

        foreach ([$this->user, $trainer, $this->admin] as $account) {
            $this->forgetLogin()
                ->json('get', '/api/owner/owners/me', [], ['Authorization' => 'Bearer ' . JWTAuth::fromUser($account)])
                ->assertStatus(401)
                ->assertJsonPath('message', Constants::UNAUTHORIZED_MESSAGE);
        }

        // 대표 토큰도 같은 id 의 회원, 트레이너, 관리자로 읽히지 않는다
        $headers = ['Authorization' => 'Bearer ' . JWTAuth::fromUser($owner)];

        foreach (['/api/users/me', '/api/trainer/trainers/me', '/api/admin/admins/me'] as $uri) {
            $this->forgetLogin()->json('get', $uri, [], $headers)->assertStatus(401);
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 국세청_등록_정보와_다르거나_확인하지_못하면_가입할_수_없다()
    {
        $status = ['data' => [['b_stt_cd' => '01']]];
        // [진위확인 응답, HTTP 상태, 안내 문구]
        $cases = [
            [['data' => [['valid' => '02']]], 200, BusinessNumberChecker::MISMATCH_MESSAGE],
            [['data' => [[]]], 200, BusinessNumberChecker::CHECK_FAILED_MESSAGE],
            [[], 500, BusinessNumberChecker::CHECK_FAILED_MESSAGE],
        ];
        $responses = Http::sequence();
        foreach ($cases as [$body, $code]) {
            $responses->push($body, $code);
        }
        Http::fake([
            'api.odcloud.kr/*/validate*' => $responses,
            'api.odcloud.kr/*/status*' => Http::response($status),
        ]);
        $this->verifyContact(self::CONTACT, Owner::class);

        foreach ($cases as [, , $message]) {
            $this->signUp()->assertStatus(403)->assertJsonPath('message', $message);
        }

        $this->assertNotSignedUp();
        Http::assertSent(fn (Request $request) => Str::startsWith($request->url(), BusinessNumberChecker::VALIDATE_URL)
            && $request['businesses'] === [['b_no' => self::BUSINESS_NUMBER, 'start_dt' => '20200302', 'p_nm' => '박지훈']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 개업일은_빠지거나_미래이거나_날짜가_아니면_안_된다()
    {
        foreach (['', now()->addDay()->toDateString(), '2020-02-30'] as $openedOn) {
            $this->signUp(['opened_on' => $openedOn])->assertStatus(422)->assertJsonValidationErrors('opened_on');
        }
    }
}
