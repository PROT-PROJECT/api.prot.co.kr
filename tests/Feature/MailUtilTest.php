<?php

namespace Tests\Feature;

use App\Mail\VerificationCode;
use App\Utils\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail as MailFacade;
use Mockery;
use Tests\BaseTestCase;

class MailUtilTest extends BaseTestCase
{
    #[\PHPUnit\Framework\Attributes\Test]
    public function 메일_발송이_실패하면_메일_종류와_수신자를_로그에_남긴다()
    {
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
