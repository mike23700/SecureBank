<?php

namespace Tests\Feature\Api\Auth;

use App\Models\AuditLog;
use App\Services\AuditLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLoggerTest extends TestCase
{
    use RefreshDatabase;

    public function test_chain_links_each_row_to_the_previous_hash_with_a_single_genesis(): void
    {
        $logger = app(AuditLogger::class);

        $a = $logger->record('test.one', null, 'x', '1', ['b' => 2, 'a' => ['z' => 1, 'y' => 2]]);
        $b = $logger->record('test.two');
        $c = $logger->record('test.three');

        $this->assertNull($a->prev_hash);
        $this->assertSame($a->hash, $b->prev_hash);
        $this->assertSame($b->hash, $c->prev_hash);
        $this->assertSame(1, AuditLog::whereNull('prev_hash')->count());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $c->hash);
    }

    public function test_hash_is_recomputable_from_stored_row(): void
    {
        $log = app(AuditLogger::class)->record('test.verify', null, 's', '9', ['k' => ['b' => 1, 'a' => 2]]);
        $row = AuditLog::findOrFail($log->id);

        $expected = AuditLogger::computeHash($row->prev_hash, [
            'occurred_at' => $row->occurred_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'actor_user_id' => $row->actor_user_id,
            'action' => $row->action,
            'subject_type' => $row->subject_type,
            'subject_id' => $row->subject_id,
            'ip' => $row->ip,
            'user_agent' => $row->user_agent,
            'metadata' => $row->metadata,
        ]);

        $this->assertSame($expected, $row->hash);
    }

    public function test_row_is_rolled_back_with_the_caller_transaction(): void
    {
        $before = AuditLog::count();
        try {
            \DB::transaction(function () {
                app(AuditLogger::class)->record('test.rollback');
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException) {
        }

        $this->assertSame($before, AuditLog::count());
    }
}
