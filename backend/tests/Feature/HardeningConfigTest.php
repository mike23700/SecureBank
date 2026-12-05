<?php

namespace Tests\Feature;

use Illuminate\Contracts\Validation\UncompromisedVerifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use ReflectionProperty;
use Tests\TestCase;

class HardeningConfigTest extends TestCase
{
    public function test_session_cookie_is_secure_by_default_in_production(): void
    {
        $this->assertTrue($this->sessionSecureFor('production', null));
        $this->assertFalse($this->sessionSecureFor('local', null));
        $this->assertTrue($this->sessionSecureFor('staging', null), 'tout environnement exposé (staging…) : Secure par défaut');
        $this->assertFalse($this->sessionSecureFor('testing', null));
        $this->assertFalse($this->sessionSecureFor('production', 'false'), 'une surcharge explicite reste possible');
    }

    public function test_pwned_passwords_check_has_a_short_timeout_and_fails_open(): void
    {
        $verifier = $this->app->make(UncompromisedVerifier::class);
        $timeout = new ReflectionProperty($verifier, 'timeout');
        $this->assertSame(2, $timeout->getValue($verifier));

        Http::fake(fn () => throw new ConnectionException('timeout'));
        $validator = Validator::make(['p' => 'Zq7-Lantern-Orbit-5519'], ['p' => Password::min(12)->uncompromised()]);
        $this->assertTrue($validator->passes(), 'API HIBP injoignable : echec ouvert');
    }

    private function sessionSecureFor(string $appEnv, ?string $override): bool
    {
        $keys = ['APP_ENV' => $appEnv, 'SESSION_SECURE_COOKIE' => $override];
        $saved = [];
        foreach ($keys as $k => $v) {
            $saved[$k] = [$_ENV[$k] ?? null, $_SERVER[$k] ?? null, getenv($k)];
            if ($v === null) {
                unset($_ENV[$k], $_SERVER[$k]);
                putenv($k);
            } else {
                $_ENV[$k] = $_SERVER[$k] = $v;
                putenv("$k=$v");
            }
        }

        try {
            return (bool) (require config_path('session.php'))['secure'];
        } finally {
            foreach ($saved as $k => [$e, $s, $g]) {
                if ($e === null) {
                    unset($_ENV[$k]);
                } else {
                    $_ENV[$k] = $e;
                }
                if ($s === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $s;
                }
                $g === false ? putenv($k) : putenv("$k=$g");
            }
        }
    }
}
