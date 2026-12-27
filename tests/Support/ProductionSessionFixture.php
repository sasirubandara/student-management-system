<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;

class ProductionSessionFixture
{
    public static function configuration(string $cookie = 'sms-production-test-session'): array
    {
        return [
            'session.driver' => 'database',
            'session.connection' => null,
            'session.table' => 'sessions',
            'session.encrypt' => true,
            'session.lifetime' => 120,
            'session.expire_on_close' => false,
            'session.cookie' => $cookie,
            'session.path' => '/',
            'session.domain' => null,
            'session.secure' => true,
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.partitioned' => false,
            'session.lottery' => [0, 100],
        ];
    }

    public static function resetServices(): void
    {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Facade::clearResolvedInstance('session.store');
        app()->forgetInstance('cookie');
        Facade::clearResolvedInstance('cookie');
        Auth::forgetGuards();
        // DatabaseSessionHandler resolves the default guard through this binding.
        app()->forgetInstance('auth.driver');

        app('redirect')->setSession(app('session.store'));
    }
}
