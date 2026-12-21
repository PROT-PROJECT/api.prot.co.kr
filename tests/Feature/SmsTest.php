<?php

namespace Tests\Feature;

use App\Exceptions\SmsException;
use App\Services\Sms;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\BaseTestCase;

class SmsTest extends BaseTestCase
{
    const SERVICE_ID = 'ncp:sms:kr:000000000000:prot';

    const SEND_URL = 'https://sens.apigw.ntruss.com/sms/v2/services/' . self::SERVICE_ID . '/messages';

    const PROD_CLIENT_URL = 'https://app.prot.co.kr';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();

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

        app(Sms::class)->send(['01012345678'], str_repeat('가', 46));
        app(Sms::class)->send(['01012345678'], str_repeat('가', 45));

        $types = Http::recorded()->map(fn (array $record) => $record[0]['type'])->all();
        $this->assertEquals(['LMS', 'SMS'], $types);
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function EUC_KR_에_없는_글자는_물음표로_바꿔_보낸다()
    {
        $this->fakeSuccess();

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
}
