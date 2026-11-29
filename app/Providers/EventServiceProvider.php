<?php

namespace App\Providers;

use App\Listeners\MarkMailOutboxFailed;
use App\Listeners\RecordMailOutboxSent;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;

class EventServiceProvider extends ServiceProvider
{
    /**
     * @var array<class-string, array<int, class-string>>
     */
    protected $listen = [
        Registered::class => [
            SendEmailVerificationNotification::class,
        ],
        MessageSent::class => [
            RecordMailOutboxSent::class,
        ],
        JobFailed::class => [
            MarkMailOutboxFailed::class,
        ],
    ];

    public function boot()
    {
        //
    }
}
