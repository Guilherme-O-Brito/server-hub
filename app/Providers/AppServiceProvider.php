<?php

namespace App\Providers;

use App\Models\MinecraftServer;
use App\Services\Minecraft\MinecraftQueryManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(MinecraftQueryManager::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Relation::enforceMorphMap([
            MinecraftServer::MORPH_TYPE => MinecraftServer::class,
        ]);

        RateLimiter::for('login', function (Request $request) {
            $email = Str::lower(trim((string) $request->input('email')));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(5)->by('login-email:'.$email),
                Limit::perMinute(5)->by('login-ip:'.$ip),
            ];
        });

        RateLimiter::for('console-commands', function (Request $request) {
            $ip = (string) $request->ip();

            return [
                Limit::perSecond(5)->by('login-ip:'.$ip)
            ];
        });
    }
}
