<?php

namespace Tests\Feature\Api\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Controle QA independant : parcours complet -> evenements d'audit, chaine recalculee, aucune donnee sensible. */
class AuditFlowIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private const PW = 'Correct-Horse-42-Battery';

    private const NEW_PW = 'Another-Horse-77-Staple';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withHeaders(['Origin' => 'http://localhost:8080', 'Referer' => 'http://localhost:8080/']);
    }

    public function test_full_flow_writes_expected_events_with_consistent_chain_and_no_sensitive_data(): void
    {
        $email = 'Flow.User@Example.com';
        $this->postJson('/api/v1/auth/register', ['name' => 'Flow', 'email' => $email, 'password' => self::PW])->assertCreated();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'Wrong-Pass-123x'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => 'ghost@example.com', 'password' => 'Wrong-Pass-123x'])->assertStatus(422);
        $this->postJson('/api/v1/auth/login', ['email' => strtoupper($email), 'password' => self::PW])->assertOk();
        $this->putJson('/api/v1/me/password', ['current_password' => self::PW, 'password' => self::NEW_PW])->assertNoContent();

        $logs = AuditLog::orderBy('id')->get();
        $actions = $logs->pluck('action')->all();
        foreach (['auth.registered', 'auth.logout', 'auth.login_failed', 'auth.login_succeeded', 'auth.password_changed'] as $expected) {
            $this->assertContains($expected, $actions);
        }
        $this->assertSame(2, collect($actions)->filter(fn ($a) => $a === 'auth.login_failed')->count());

        // Chaine : genese unique, chaque ligne pointe sur le hash precedent, hash recalcule independamment.
        $prev = null;
        foreach ($logs as $row) {
            $this->assertSame($prev, $row->prev_hash);
            $expected = hash('sha256', ($prev ?? '').$this->canonical([
                'occurred_at' => $row->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'),
                'actor_user_id' => $row->actor_user_id,
                'action' => $row->action,
                'subject_type' => $row->subject_type,
                'subject_id' => $row->subject_id,
                'ip' => $row->ip,
                'user_agent' => $row->user_agent,
                'metadata' => $row->metadata,
            ]));
            $this->assertSame($expected, $row->hash, "hash incoherent pour {$row->action}");
            $prev = $row->hash;
        }
        $this->assertSame(1, AuditLog::whereNull('prev_hash')->count());

        // Aucune fuite : ni e-mail en clair, ni mot de passe, dans aucune colonne.
        $dump = json_encode(AuditLog::all()->toArray());
        foreach ([strtolower($email), 'ghost@example.com', 'flow.user', self::PW, self::NEW_PW, 'Wrong-Pass-123x'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $dump);
        }
    }

    public function test_account_lock_is_audited_without_email(): void
    {
        $user = User::factory()->create(['email' => 'lock@example.com', 'password' => self::PW]);
        for ($i = 0; $i < 10; $i++) {
            $this->flushRateLimiters();
            $this->postJson('/api/v1/auth/login', ['email' => 'lock@example.com', 'password' => 'Wrong-Pass-123x'])->assertStatus(422);
        }

        $this->assertSame(1, AuditLog::where('action', 'auth.account_locked')->where('actor_user_id', $user->id)->count());
        $this->assertStringNotContainsString('lock@example.com', json_encode(AuditLog::all()->toArray()));
    }

    public function test_password_change_replaces_stored_hash(): void
    {
        $user = User::factory()->create(['email' => 'multi@example.com', 'password' => self::PW]);
        $this->postJson('/api/v1/auth/login', ['email' => 'multi@example.com', 'password' => self::PW])->assertOk();

        $this->putJson('/api/v1/me/password', ['current_password' => self::PW, 'password' => self::NEW_PW])->assertNoContent();

        // Ancien mot de passe refuse, nouveau accepte, hash en base change.
        $this->assertFalse(\Hash::check(self::PW, $user->fresh()->password));
        $this->assertTrue(\Hash::check(self::NEW_PW, $user->fresh()->password));
    }

    private function flushRateLimiters(): void
    {
        \Cache::flush();
    }

    private function canonical(array $payload): string
    {
        $sort = function ($v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            if (! array_is_list($v)) {
                ksort($v);
            }

            return $v;
        };

        return json_encode($sort($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
