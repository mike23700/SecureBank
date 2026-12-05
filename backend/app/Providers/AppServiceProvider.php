<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\NotPwnedVerifier;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Verificateur HIBP avec timeout court (30 s par defaut dans le framework). Si l'API est lente ou
        // injoignable, la verification echoue ouvert (mot de passe accepte) : l'inscription n'attend jamais plus de ce delai.
        // extend() : le binding du framework est differe, un bind() ici serait ecrase a la premiere resolution.
        $this->app->extend(UncompromisedVerifier::class, fn ($verifier, $app) => new NotPwnedVerifier(
            $app->make(HttpFactory::class),
            (int) config('services.pwned_passwords.timeout', 2),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // migrate:fresh, db:wipe, migrate:reset... refuses en production.
        DB::prohibitDestructiveCommands($this->app->isProduction());

        // Politique de mot de passe. `uncompromised` (appel reseau HaveIBeenPwned) est desactive en testing uniquement.
        Password::defaults(function () {
            $rule = Password::min(12)->letters()->mixedCase()->numbers();

            return $this->app->environment('testing') ? $rule : $rule->uncompromised();
        });

        // Le store de cache (Redis au runtime, array en test) porte les compteurs.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login:'.$request->ip().'|'.sha1(mb_strtolower(trim((string) (is_string($request->input('email')) ? $request->input('email') : ''))))),
            Limit::perMinute(20)->by('login-ip:'.$request->ip()),
        ]);
        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(3)->by('register:'.$request->ip()));
        RateLimiter::for('password', fn (Request $request) => Limit::perMinute(5)->by('password:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));
    }
}
