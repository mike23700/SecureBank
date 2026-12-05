<?php

namespace Tests\Feature\Api\Auth;

use App\Http\Controllers\Api\V1\AuthController;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG = 'Correct-Horse-42-Battery';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:8080', 'Referer' => 'http://localhost:8080/']);
    }

    public function test_csrf_cookie_returns_204_with_xsrf_token(): void
    {
        $this->get('/sanctum/csrf-cookie')->assertNoContent()->assertCookie('XSRF-TOKEN');
    }

    public function test_register_creates_user_profile_and_session(): void
    {
        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Alice', 'email' => 'Alice@Example.COM', 'password' => self::STRONG,
        ]);

        $res->assertCreated()->assertJsonPath('user.email', 'alice@example.com')
            ->assertJsonMissingPath('user.role')->assertJsonMissingPath('user.password');
        $user = User::where('email', 'alice@example.com')->firstOrFail();
        $this->assertSame('user', $user->role);
        $this->assertStringStartsWith('$argon2id$', $user->password);
        $this->assertNotNull($user->profile);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.registered', 'actor_user_id' => $user->id]);
    }

    public function test_register_with_taken_email_gives_generic_422_without_touching_existing_user(): void
    {
        $existing = User::factory()->create(['email' => 'bob@example.com']);
        $before = $existing->password;

        $res = $this->postJson('/api/v1/auth/register', [
            'name' => 'Mallory', 'email' => 'BOB@example.com', 'password' => self::STRONG,
        ]);

        $res->assertStatus(422)->assertJsonValidationErrors('email');
        $this->assertStringNotContainsString('already', strtolower($res->getContent()));
        $this->assertStringNotContainsString('pris', strtolower($res->getContent()));
        $this->assertSame($before, $existing->fresh()->password);
        $this->assertSame(1, User::where('email', 'bob@example.com')->count());
    }

    public function test_register_rejects_weak_password(): void
    {
        foreach (['short1A', 'alllowercase123', 'NoDigitsHereAtAll'] as $weak) {
            $this->postJson('/api/v1/auth/register', ['name' => 'Eve', 'email' => 'eve@example.com', 'password' => $weak])
                ->assertStatus(422)->assertJsonValidationErrors('password');
        }
        $this->assertDatabaseMissing('users', ['email' => 'eve@example.com']);
    }

    public function test_register_ignores_mass_assignment_of_role_and_status(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Eve', 'email' => 'eve@example.com', 'password' => self::STRONG,
            'role' => 'admin', 'status' => 'locked', 'balance' => 99999,
        ])->assertCreated();

        $user = User::where('email', 'eve@example.com')->firstOrFail();
        $this->assertSame('user', $user->role);
        $this->assertSame('active', $user->status);
    }

    public function test_register_is_throttled_after_three_attempts_per_ip(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/register', ['name' => 'Xy', 'email' => "u$i@example.com", 'password' => self::STRONG])
                ->assertCreated();
        }
        $this->postJson('/api/v1/auth/register', ['name' => 'Xy', 'email' => 'u4@example.com', 'password' => self::STRONG])
            ->assertStatus(429);
    }

    public function test_login_succeeds_and_audits(): void
    {
        $user = User::factory()->create(['email' => 'carol@example.com', 'password' => self::STRONG]);

        $this->postJson('/api/v1/auth/login', ['email' => 'Carol@Example.com', 'password' => self::STRONG])
            ->assertOk()->assertJsonPath('user.id', $user->id)->assertJsonMissingPath('user.role');

        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('user.role', 'user');
        $this->assertNotNull($user->fresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_succeeded', 'actor_user_id' => $user->id]);
    }

    public function test_wrong_password_and_unknown_email_give_identical_responses(): void
    {
        User::factory()->create(['email' => 'dave@example.com', 'password' => self::STRONG]);

        $wrong = $this->postJson('/api/v1/auth/login', ['email' => 'dave@example.com', 'password' => 'Wrong-Password-1234']);
        $unknown = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'Wrong-Password-1234']);

        $wrong->assertStatus(422);
        $this->assertSame($wrong->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($wrong->json(), $unknown->json());
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_failed_login_audit_hides_password_and_raw_email(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'ghost@example.com', 'password' => 'Secret-Password-999']);

        $log = AuditLog::where('action', 'auth.login_failed')->firstOrFail();
        $this->assertNull($log->actor_user_id);
        $raw = json_encode($log->getAttributes());
        $this->assertStringNotContainsString('Secret-Password-999', $raw);
        $this->assertStringNotContainsString('ghost@example.com', $raw);
        $this->assertArrayHasKey('email_hmac', $log->metadata);
    }

    public function test_sixth_login_attempt_is_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Wrong-Password-1234'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'a@example.com', 'password' => 'Wrong-Password-1234'])
            ->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_per_ip_throttle_applies_across_emails(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/v1/auth/login', ['email' => "u$i@example.com", 'password' => 'Wrong-Password-1234'])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/login', ['email' => 'u21@example.com', 'password' => 'Wrong-Password-1234'])->assertStatus(429);
    }

    public function test_account_locks_after_ten_failures_and_locked_response_is_identical_with_correct_password(): void
    {
        $user = User::factory()->create(['email' => 'lock@example.com', 'password' => self::STRONG]);
        $wrong = null;

        for ($i = 0; $i < 10; $i++) {
            $this->flushRateLimits();
            $wrong = $this->postJson('/api/v1/auth/login', ['email' => 'lock@example.com', 'password' => 'Wrong-Password-1234'])->assertStatus(422);
        }

        $user->refresh();
        $this->assertSame('locked', $user->status);
        $this->assertTrue($user->locked_until->isFuture());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.account_locked', 'actor_user_id' => $user->id]);

        // A1 : le bon mot de passe pendant le verrouillage donne exactement la meme reponse qu'un mauvais.
        $this->flushRateLimits();
        $right = $this->postJson('/api/v1/auth/login', ['email' => 'lock@example.com', 'password' => self::STRONG]);
        $right->assertStatus(422);
        $this->assertSame($wrong->json(), $right->json());
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_failures_during_lock_do_not_increment_counter_nor_extend_lock(): void
    {
        $until = now()->addMinutes(10)->startOfSecond();
        $user = User::factory()->create(['email' => 'lock2@example.com', 'password' => self::STRONG]);
        $user->forceFill(['status' => 'locked', 'locked_until' => $until, 'failed_login_attempts' => 10])->save();

        for ($i = 0; $i < 3; $i++) {
            $this->flushRateLimits();
            $this->postJson('/api/v1/auth/login', ['email' => 'lock2@example.com', 'password' => 'Wrong-Password-1234'])->assertStatus(422);
        }

        $user->refresh();
        $this->assertSame(10, $user->failed_login_attempts);
        $this->assertTrue($until->equalTo($user->locked_until));
        $this->assertSame(0, AuditLog::where('action', 'auth.account_locked')->count());
    }

    public function test_failed_attempts_counter_never_exceeds_smallint(): void
    {
        $user = User::factory()->create(['email' => 'big@example.com', 'password' => self::STRONG]);
        $user->forceFill(['failed_login_attempts' => 32767])->save();

        $this->postJson('/api/v1/auth/login', ['email' => 'big@example.com', 'password' => 'Wrong-Password-1234'])->assertStatus(422);

        $this->assertSame(32767, $user->fresh()->failed_login_attempts);
    }

    public function test_unknown_email_and_locked_account_never_compute_a_new_hash(): void
    {
        User::factory()->locked()->create(['email' => 'adm2@example.com', 'password' => self::STRONG]);

        // A2 : le hash factice est une constante ; aucun Argon2 supplementaire (Hash::make) n'est calcule.
        Hash::spy();
        Hash::shouldReceive('check')->twice()->andReturn(false);
        Hash::shouldNotReceive('make');

        $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.com', 'password' => 'Wrong-Password-1234'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'adm2@example.com', 'password' => self::STRONG])->assertStatus(422);
    }

    public function test_dummy_hash_uses_the_configured_argon2id_parameters(): void
    {
        $info = password_get_info(AuthController::DUMMY_HASH);

        $this->assertSame('argon2id', $info['algoName']);
        // Les tests reduisent Argon2 via l'environnement : on lit donc les valeurs par defaut
        // ecrites dans config/hashing.php, pour que le hash factice suive toute modification.
        $source = file_get_contents(config_path('hashing.php'));
        foreach (['memory_cost' => 'ARGON_MEMORY', 'time_cost' => 'ARGON_TIME', 'threads' => 'ARGON_THREADS'] as $option => $env) {
            $this->assertSame(1, preg_match("/env\\('{$env}',\\s*(\\d+)\\)/", $source, $m), "{$env} introuvable dans config/hashing.php");
            $this->assertSame((int) $m[1], $info['options'][$option], "DUMMY_HASH : {$option} differe de config/hashing.php");
        }
    }

    public function test_login_and_register_without_session_are_rejected_before_any_effect(): void
    {
        $user = User::factory()->create(['email' => 'nosess@example.com', 'password' => self::STRONG]);
        // Origine non stateful : Sanctum ne demarre pas la session.
        $headers = ['Origin' => 'http://evil.example', 'Referer' => 'http://evil.example/'];

        $this->withHeaders($headers)->postJson('/api/v1/auth/login', ['email' => 'nosess@example.com', 'password' => self::STRONG])
            ->assertStatus(400);
        $this->withHeaders($headers)->postJson('/api/v1/auth/register', ['name' => 'Zed', 'email' => 'zed@example.com', 'password' => self::STRONG])
            ->assertStatus(400);

        $this->assertDatabaseMissing('users', ['email' => 'zed@example.com']);
        $this->assertNull($user->fresh()->last_login_at);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_lock_expires_and_user_can_log_in_again(): void
    {
        $user = User::factory()->create(['email' => 'lock@example.com', 'password' => self::STRONG]);
        $user->forceFill(['status' => 'locked', 'locked_until' => now()->subMinute(), 'failed_login_attempts' => 10])->save();

        $this->postJson('/api/v1/auth/login', ['email' => 'lock@example.com', 'password' => self::STRONG])->assertOk();

        $user->refresh();
        $this->assertSame('active', $user->status);
        $this->assertSame(0, $user->failed_login_attempts);
    }

    public function test_admin_lock_without_expiry_stays_locked(): void
    {
        User::factory()->locked()->create(['email' => 'adm@example.com', 'password' => self::STRONG]);

        $this->postJson('/api/v1/auth/login', ['email' => 'adm@example.com', 'password' => self::STRONG])->assertStatus(422);
    }

    public function test_logout_invalidates_the_session(): void
    {
        $user = User::factory()->create(['email' => 'e@example.com', 'password' => self::STRONG]);
        $this->postJson('/api/v1/auth/login', ['email' => 'e@example.com', 'password' => self::STRONG])->assertOk();
        $this->getJson('/api/v1/me')->assertOk();

        $this->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.logout', 'actor_user_id' => $user->id]);
    }

    public function test_logout_without_session_is_401(): void
    {
        $this->postJson('/api/v1/auth/logout')->assertUnauthorized();
    }

    public function test_session_id_is_regenerated_on_login(): void
    {
        User::factory()->create(['email' => 'f@example.com', 'password' => self::STRONG]);
        $this->get('/sanctum/csrf-cookie');
        $before = session()->getId();

        $this->postJson('/api/v1/auth/login', ['email' => 'f@example.com', 'password' => self::STRONG])->assertOk();

        $this->assertNotSame($before, session()->getId());
    }

    public function test_cors_allows_only_the_front_origin_with_credentials(): void
    {
        $allowed = $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:8080',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        $this->assertSame('http://localhost:8080', $allowed->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('true', $allowed->headers->get('Access-Control-Allow-Credentials'));

        $this->withHeaders(['Origin' => 'http://evil.example']);
        $denied = $this->call('OPTIONS', '/api/v1/auth/login', [], [], [], [
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ]);
        $this->assertNotSame('http://evil.example', $denied->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('*', $denied->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_hash_driver_is_argon2id(): void
    {
        $this->assertSame('argon2id', config('hashing.driver'));
        $this->assertTrue(Hash::isHashed(Hash::make('x')));
    }

    private function flushRateLimits(): void
    {
        $this->app['cache']->store()->flush();
    }
}
