<?php

namespace Acc\Agent\Listeners;

use Acc\Agent\Agent;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;

class RecordAuthEvents
{
    public function __construct(private readonly Agent $agent) {}

    public function subscribe(Dispatcher $events): array
    {
        return [
            Login::class => 'login',
            Logout::class => 'logout',
            Failed::class => 'failed',
        ];
    }

    public function login(Login $event): void
    {
        $this->agent->activity('auth.login', ['guard' => $event->guard, 'remember' => $event->remember], $event->user);
    }

    public function logout(Logout $event): void
    {
        if ($event->user !== null) {
            $this->agent->activity('auth.logout', ['guard' => $event->guard], $event->user);
        }
    }

    public function failed(Failed $event): void
    {
        // Only the username field: the rest of the credentials hold the password.
        $username = collect($event->credentials)->except(['password'])->first();

        $this->agent->activity('auth.failed', array_filter([
            'guard' => $event->guard,
            'username' => is_scalar($username) ? (string) $username : null,
        ]), $event->user);
    }
}
