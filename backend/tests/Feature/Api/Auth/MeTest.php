<?php

namespace Tests\Feature\Api\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeTest extends TestCase
{
    use RefreshDatabase;

    private const STRONG = 'Correct-Horse-42-Battery';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:8080', 'Referer' => 'http://localhost:8080/']);
    }

    private function signIn(array $attrs = []): User
    {
        $user = User::factory()->create($attrs + ['password' => self::STRONG]);
        $this->actingAs($user, 'web');

        return $user;
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
        $this->putJson('/api/v1/me/profile', ['locale' => 'en'])->assertUnauthorized();
        $this->putJson('/api/v1/me/password', [])->assertUnauthorized();
    }

    public function test_me_returns_user_with_role_and_profile(): void
    {
        $user = $this->signIn();

        $this->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('user.id', $user->id)->assertJsonPath('user.role', 'user')
            ->assertJsonStructure(['user', 'profile' => ['phone', 'address', 'birth_date', 'locale', 'notification_prefs']])
            ->assertJsonMissingPath('user.password')->assertJsonMissingPath('user.remember_token');
    }

    public function test_profile_update_applies_whitelist_and_ignores_other_fields(): void
    {
        $user = $this->signIn();

        $this->putJson('/api/v1/me/profile', [
            'phone' => '+33 6 12 34 56 78', 'locale' => 'en', 'birth_date' => '1990-05-17',
            'role' => 'admin', 'status' => 'locked', 'user_id' => 'x', 'name' => 'Hacked', 'email' => 'x@evil.test',
        ])->assertOk()->assertJsonPath('profile.locale', 'en')->assertJsonPath('profile.birth_date', '1990-05-17');

        $user->refresh();
        $this->assertSame('user', $user->role);
        $this->assertSame('active', $user->status);
        $this->assertNotSame('Hacked', $user->name);
        $this->assertSame('+33 6 12 34 56 78', $user->profile->phone);
    }

    public function test_profile_update_validates_input(): void
    {
        $this->signIn();

        $this->putJson('/api/v1/me/profile', ['locale' => 'xx', 'birth_date' => '2999-01-01', 'phone' => 'abc'])
            ->assertStatus(422)->assertJsonValidationErrors(['locale', 'birth_date', 'phone']);
    }

    public function test_password_change_requires_current_password(): void
    {
        $user = $this->signIn();
        $old = $user->password;

        $this->putJson('/api/v1/me/password', ['current_password' => 'Wrong-Password-1234', 'password' => 'Another-Strong-Pass-77'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');
        $this->assertSame($old, $user->fresh()->password);
    }

    public function test_password_change_succeeds_audits_and_new_password_works(): void
    {
        $user = $this->signIn();

        $this->putJson('/api/v1/me/password', ['current_password' => self::STRONG, 'password' => 'Another-Strong-Pass-77'])
            ->assertNoContent();

        $this->assertTrue(\Hash::check('Another-Strong-Pass-77', $user->fresh()->password));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.password_changed', 'actor_user_id' => $user->id]);
    }

    public function test_password_change_invalidates_other_sessions_but_keeps_current_one(): void
    {
        $user = User::factory()->create(['email' => 'multi@example.com', 'password' => self::STRONG]);
        $this->postJson('/api/v1/auth/login', ['email' => 'multi@example.com', 'password' => self::STRONG])->assertOk();
        $oldHash = session('password_hash_web');
        $this->assertNotNull($oldHash);

        $this->putJson('/api/v1/me/password', ['current_password' => self::STRONG, 'password' => 'Another-Strong-Pass-77'])->assertNoContent();

        // Session courante : toujours valide (son hash de session suit le nouveau mot de passe).
        $this->getJson('/api/v1/me')->assertOk();
        $this->assertNotSame($oldHash, session('password_hash_web'));

        // Une autre session, restee sur l'ancien hash du mot de passe, est refusee.
        session()->put('password_hash_web', $oldHash);
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_validation_messages_are_in_french(): void
    {
        $this->signIn();

        $res = $this->putJson('/api/v1/me/password', ['current_password' => self::STRONG, 'password' => 'weak']);

        $res->assertStatus(422);
        $this->assertStringContainsString('mot de passe', $res->json('errors.password.0'));
        $this->assertStringNotContainsString('field', $res->json('errors.password.0'));
        $this->putJson('/api/v1/me/password', [])->assertJsonPath('errors.current_password.0', 'Le champ mot de passe actuel est obligatoire.');
    }

    public function test_password_change_rejects_weak_or_identical_password(): void
    {
        $this->signIn();

        $this->putJson('/api/v1/me/password', ['current_password' => self::STRONG, 'password' => 'weak'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->putJson('/api/v1/me/password', ['current_password' => self::STRONG, 'password' => self::STRONG])
            ->assertStatus(422)->assertJsonValidationErrors('password');
    }
}
