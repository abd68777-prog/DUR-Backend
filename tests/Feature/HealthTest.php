<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_is_public_and_returns_the_full_shape(): void
    {
        $response = $this->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.cache', 'ok')
            ->assertJsonStructure(['status', 'checks' => ['database', 'cache', 'disk' => ['used_percent', 'free_gb', 'total_gb']]])
            ->assertJsonMissingPath('checks.queue');

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        foreach (array_keys($response->headers->all()) as $header) {
            $this->assertStringStartsNotWith('x-ratelimit', strtolower($header));
        }

        foreach ($response->json('checks.disk') as $value) {
            $this->assertIsNumeric($value);
        }
        $this->assertGreaterThan(0, $response->json('checks.disk.total_gb'));
    }

    public function test_a_failing_cache_returns_503_without_leaking_the_error(): void
    {
        Log::spy();
        Cache::shouldReceive('get')
            ->with('health:probe')
            ->andThrow(new RuntimeException('Connection refused redis://10.0.0.5:6379 secret'));

        $response = $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('checks.cache', 'fail')
            ->assertJsonPath('checks.database', 'ok');

        $this->assertStringNotContainsString('10.0.0.5', $response->getContent());
        $this->assertStringNotContainsString('secret', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => str_contains($message, 'cache') && str_contains($context['message'], '10.0.0.5'))
            ->once();
    }

    public function test_a_failing_database_returns_503(): void
    {
        config(['database.connections.sqlite.database' => base_path('does-not-exist/health.sqlite')]);
        DB::purge('sqlite');

        $response = $this->getJson('/api/v1/health')
            ->assertStatus(503)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('checks.database', 'fail')
            ->assertJsonPath('checks.cache', 'ok');

        $this->assertStringNotContainsString('does-not-exist', $response->getContent());
    }
}
