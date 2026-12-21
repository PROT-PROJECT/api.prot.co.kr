<?php

namespace App\Providers;

use App\Listeners\AddEnvironmentPrefixToMailSubject;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;

class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,

        ],
        MessageSending::class => [
            AddEnvironmentPrefixToMailSubject::class,
        ],
    ];

    public function boot()
    {
    }
}
