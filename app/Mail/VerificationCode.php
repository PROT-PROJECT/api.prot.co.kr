<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

// 인증번호 안내 메일. 인증 흐름은 즉시 도착이 중요해 큐에 태우지 않는다
class VerificationCode extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $code)
    {
    }

    public function build()
    {
        return $this->subject("[" . config("app.name") . "] 인증번호 안내")
            ->html("인증번호: {$this->code}");
    }
}
