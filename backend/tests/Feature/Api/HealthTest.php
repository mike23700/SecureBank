<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_returns_ok_when_database_and_redis_respond(): void
    {
        $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertExactJson([
                'status' => 'ok',
                'checks' => ['database' => 'ok', 'redis' => 'ok'],
            ]);
    }

    public function test_health_returns_503_without_leaking_details_when_redis_fails(): void
    {
        Redis::shouldReceive('connection')->andThrow(new \RuntimeException('secret-host:6379 refused'));

        $response = $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.redis', 'fail')
            ->assertJsonPath('checks.database', 'ok');

        $this->assertStringNotContainsString('secret-host', $response->getContent());
    }
}
