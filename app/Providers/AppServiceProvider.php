<?php

namespace App\Providers;

use App\Services\Activity\ActivityLogger;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\View;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Bagikan data title ke view tertentu
        View::composer('wip', function ($view) {
            $view->with('tittle', 'Work in Progress');
        });

        // Activity log: login, logout, login gagal
        Event::listen(Login::class, fn (Login $e) => ActivityLogger::log(
            'login', null, $e->remember ? ['via' => 'remember me'] : [], $e->user
        ));

        Event::listen(Logout::class, fn (Logout $e) => $e->user
            ? ActivityLogger::log('logout', null, [], $e->user)
            : null
        );

        Event::listen(Failed::class, fn (Failed $e) => ActivityLogger::log(
            'login_failed', null, [], $e->user, $e->credentials['npk'] ?? null    // user null = NPK tidak terdaftar
        ));
    }
}
