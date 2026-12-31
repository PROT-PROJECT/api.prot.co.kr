<?php

namespace Tests\Feature;

use App\Exceptions\SmsException;
use App\Services\Sms;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\BaseTestCase;

// 네이버 클라우드 SENS 문자 발송 (App\Services\Sms). 요청 모양은 SENS SMS API v2 메시지 발송과 Ncloud API 시그니처 생성 문서대로다
class SmsTest extends BaseTestCase
{
    const SERVICE_ID = 'ncp:sms:kr:000000000000:prot';

    const SEND_URL = 'https://sens.apigw.ntruss.com/sms/v2/services/' . self::SERVICE_ID . '/messages';

    const PROD_CLIENT_URL = 'https://app.prot.co.kr';

    protected function setUp(): void
    {
        parent::setUp();

        // 가짜로 바꾸지 않은 주소로 요청이 나가면 실제 SENS 로 가지 않고 실패하게 한다
        Http::preventStrayRequests();

        // 운영서버에서만 보내므로 운영 판정으로 둔다
        config(['app.client_url' => self::PROD_CLIENT_URL]);
        config(['services.sens' => [
            'access_key' => 'test-access-key',
            'secret_key' => 'test-secret-key',
            'service_id' => self::SERVICE_ID,
            'from' => '0212345678',
        ]]);
    }

    private function fakeSuccess(): void
    {
        Http::fake([self::SEND_URL => Http::response(['requestId' => 'RSLA-1', 'statusCode' => '202', 'statusName' => 'success'], 202)]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 짧은_글은_SMS_로_서명한_요청을_보낸다()
    {
        $this->fakeSuccess();
        $this->freezeTime();

        app(Sms::class)->send(['01012345678'], '[PROT] 인증번호는 123456입니다. 3분 안에 입력해주세요.');

        Http::assertSent(function (Request $request) {
            $timestamp = (string) now()->getTimestampMs();
            $signature = base64_encode(hash_hmac('sha256', "POST /sms/v2/services/" . self::SERVICE_ID . "/messages\n{$timestamp}\ntest-access-key", 'test-secret-key', true));

            return $request->method() === 'POST'
                && $request->url() === self::SEND_URL
                && $request->header('x-ncp-apigw-timestamp')[0] === $timestamp
                && $request->header('x-ncp-iam-access-key')[0] === 'test-access-key'
                && $request->header('x-ncp-apigw-signature-v2')[0] === $signature
                && $request['type'] === 'SMS'
                && $request['contentType'] === 'COMM'
                && $request['countryCode'] === '82'
                && $request['from'] === '0212345678'
                && $request['content'] === '[PROT] 인증번호는 123456입니다. 3분 안에 입력해주세요.'
                && $request['messages'] === [['to' => '01012345678']];
        });
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 글이_90바이트를_넘으면_LMS_로_보낸다()
    {
        $this->fakeSuccess();

        // 한글은 EUC-KR 2바이트라 46자면 92바이트다
        app(Sms::class)->send(['01012345678'], str_repeat('가', 46));
        app(Sms::class)->send(['01012345678'], str_repeat('가', 45));

        $types = Http::recorded()->map(fn (array $record) => $record[0]['type'])->all();
        $this->assertEquals(['LMS', 'SMS'], $types);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function EUC_KR_에_없는_글자는_물음표로_바꿔_보낸다()
    {
        $this->fakeSuccess();

        // 이모지와 CP949 에만 있는 확장 한글(똠)도 바꾼다. SENS 는 EUC-KR 로 보낸다
        app(Sms::class)->send(['01012345678'], '💪똠방짐에서 연동을 요청했어요.');

        Http::assertSent(fn (Request $request) => $request['content'] === '??방짐에서 연동을 요청했어요.');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 받는_번호가_100개를_넘으면_나눠_보낸다()
    {
        $this->fakeSuccess();
        $contacts = collect(range(1, 150))->map(fn (int $number) => sprintf('010%08d', $number))->all();

        app(Sms::class)->send($contacts, '[PROT] 안내');

        $recipientCounts = Http::recorded()->map(fn (array $record) => count($record[0]['messages']))->all();
        $this->assertEquals([100, 50], $recipientCounts);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function SENS_가_실패로_답하면_발송_실패_예외를_던진다()
    {
        Http::fake([self::SEND_URL => Http::response(['status' => 401, 'error' => 'Unauthorized'], 401)]);

        $this->expectException(SmsException::class);
        $this->expectExceptionMessage(Sms::FAILED_MESSAGE);

        app(Sms::class)->send(['01012345678'], '[PROT] 안내');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function SENS_에_연결하지_못하면_발송_실패_예외를_던진다()
    {
        Http::fake([self::SEND_URL => Http::failedConnection()]);

        $this->expectException(SmsException::class);

        app(Sms::class)->send(['01012345678'], '[PROT] 안내');
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 로컬과_개발서버는_설정이_있어도_보내지_않는다()
    {
        $this->fakeSuccess();

        config(['app.client_url' => 'http://prot.localhost:3000']);
        app(Sms::class)->send(['01012345678'], '[PROT] 안내');

        config(['app.client_url' => 'https://app.dev.prot.co.kr']);
        app(Sms::class)->send(['01012345678'], '[PROT] 안내');

        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 개발서버도_시험_번호에는_보낸다()
    {
        $this->fakeSuccess();
        config(['app.client_url' => 'https://app.dev.prot.co.kr', 'services.sens.test_contacts' => ['01000000009']]);

        app(Sms::class)->send(['01012345678', '01000000009'], '[PROT] 안내');

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request['messages'] === [['to' => '01000000009']]);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 운영에_설정이_없으면_오류를_낸다()
    {
        Http::fake();
        config(['services.sens.access_key' => null]);

        $this->expectException(RuntimeException::class);

        try {
            app(Sms::class)->send(['01012345678'], '[PROT] 안내');
        } finally {
            Http::assertNothingSent();
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function 업체를_솔라피로_바꾸면_솔라피_주소로_서명한_요청을_보낸다()
    {
        config(['services.sms_provider' => 'solapi', 'services.solapi' => ['api_key' => 'test-key', 'api_secret' => 'test-secret', 'from' => '0212345678']]);
        Http::fake(['https://api.solapi.com/messages/v4/send-many/fast' => Http::sequence()
            ->push(['failedMessageList' => [], 'groupInfo' => ['count' => ['total' => 1, 'registeredFailed' => 0]]])
            ->push(['failedMessageList' => [['statusCode' => '1062']], 'groupInfo' => ['count' => ['total' => 1, 'registeredFailed' => 1]]])]);

        app(Sms::class)->send(['01012345678'], '[PROT] 안내');

        Http::assertSent(function (Request $request) {
            preg_match('/^HMAC-SHA256 apiKey=test-key, date=(\S+), salt=(\w+), signature=(\w+)$/', $request->header('Authorization')[0], $parts);

            return $parts && hash_hmac('sha256', $parts[1] . $parts[2], 'test-secret') === $parts[3]
                && $request['messages'] === [['to' => '01012345678', 'from' => '0212345678', 'text' => '[PROT] 안내']];
        });

        $this->expectException(SmsException::class);
        app(Sms::class)->send(['01012345678'], '[PROT] 안내');
    }
}
