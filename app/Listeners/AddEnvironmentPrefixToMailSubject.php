<?php

namespace App\Listeners;

use App\Utils\Environment;
use Illuminate\Mail\Events\MessageSending;

class AddEnvironmentPrefixToMailSubject
{
    /*
     * 운영이 아닌 환경에서 나간 메일임을 제목만 봐도 알 수 있게 한다.
     * Mailable마다 제목에 붙이는 대신 발송 직전 이벤트에서 한 번에 처리하므로
     * 알림 메일 등 Mailable을 거치지 않는 발송에도 똑같이 적용된다.
     */
    public function handle(MessageSending $event)
    {
        if (Environment::isProd()) {
            return;
        }

        $prefix = Environment::isLocal() ? '[로컬] ' : '[개발] ';

        $event->message->subject($prefix . $event->message->getSubject());
    }
}
