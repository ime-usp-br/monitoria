<?php

namespace App\Providers;

use App\Listeners\AttachCorrelationIdToJob;
use App\Listeners\AuditAuthenticationEvent;
use App\Listeners\MarkMailOutboxFailed;
use App\Listeners\NotifyTechnicalAlertOfJobFailure;
use App\Listeners\RecordMailOutboxSent;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Listeners\SendEmailVerificationNotification;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessing;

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
            NotifyTechnicalAlertOfJobFailure::class,
        ],
        JobProcessing::class => [
            AttachCorrelationIdToJob::class,
        ],
        Login::class => [
            AuditAuthenticationEvent::class,
        ],
        Logout::class => [
            AuditAuthenticationEvent::class,
        ],
    ];

    public function boot()
    {
        //
    }
}
