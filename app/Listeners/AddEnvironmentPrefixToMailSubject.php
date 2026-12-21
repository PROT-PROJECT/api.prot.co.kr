<?php

namespace App\Listeners;

use App\Utils\Environment;
use Illuminate\Mail\Events\MessageSending;

class AddEnvironmentPrefixToMailSubject
{
    public function handle(MessageSending $event)
    {
        if (Environment::isProd()) {
            return;
        }

        $prefix = Environment::isLocal() ? '[로컬] ' : '[개발] ';

        $event->message->subject($prefix . $event->message->getSubject());
    }
}
