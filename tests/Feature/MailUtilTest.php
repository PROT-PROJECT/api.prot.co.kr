<?php

namespace Tests\Feature;

use App\Mail\VerificationCode;
use App\Utils\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail as MailFacade;
use Mockery;
use Tests\BaseTestCase;

/*
 * 메일 발송이 실패하면 어떤 메일이 누구에게 안 나갔는지 로그만 보고 알 수 있어야 한다 (다시 보낼 대상을 찾는다).
 * 전에는 예외 문구만 남았다
 */
class MailUtilTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 메일_발송이_실패하면_메일_종류와_수신자를_로그에_남긴다()
    {
        // 로컬로 판정되면 수신자를 개발용 주소로 바꾸므로(Mail::resolveEmail) 서버 주소로 둔다
        config(['app.client_url' => 'https://example.com']);

        $pendingMail = Mockery::mock();
        $pendingMail->shouldReceive('send')->andThrow(new \RuntimeException('SMTP 연결 실패'));
        MailFacade::shouldReceive('to')->andReturn($pendingMail);
        Log::spy();

        $result = Mail::to('guest@example.com')->send(new VerificationCode('123456'));

        $this->assertTrue($result->isFailed());
        Log::shouldHaveReceived('error')->withArgs(fn ($message, $context = []) => $message === '메일 전송 실패'
            && ($context['mail'] ?? null) === 'VerificationCode'
            && ($context['to'] ?? null) === 'guest@example.com'
            && str_contains($context['exception'] ?? '', 'SMTP 연결 실패'))->once();
    }
}
