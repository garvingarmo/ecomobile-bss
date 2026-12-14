<?php

namespace App\Providers;

use App\Suppliers\Suppliers;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(Suppliers::class);
    }

    public function boot(): void
    {
        // Settings → Integrations: plain settings saved on the page override .env (never secrets).
        \App\Integrations\Integrations::apply();
        // Email through SendGrid when it is switched on (Settings > Integrations > SendGrid), else the log
        \App\Mail\MailSetup::apply();

        // Fmt:: in Blade views (money, data, dates, allowances, status colours).
        \Illuminate\Foundation\AliasLoader::getInstance()->alias('Fmt', \App\Support\Fmt::class);

        // Per channel (or per IP before the channel is known).
        RateLimiter::for('api', function (Request $request) {
            $channel = $request->attributes->get('channel');

            return Limit::perMinute(600)->by($channel ? 'channel:'.$channel->id : 'ip:'.$request->ip());
        });
    }
}
