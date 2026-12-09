<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ClinicalLoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.10',
        ]);
    }

    private function attempt(string $login, string $route = '/api/auth/login')
    {
        return $this->postJson($route, [
            'login' => $login,
            'password' => 'synthetic-invalid-password',
        ]);
    }

    public function test_forty_distinct_identifiers_are_not_throttled(): void
    {
        for ($i = 1; $i <= 40; $i++) {
            $this->attempt('qa-load-'.$i)
                ->assertStatus(422);
        }
    }

    public function test_sixth_attempt_for_same_identifier_is_throttled(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('qa-repeated')
                ->assertStatus(422);
        }

        $this->attempt('qa-repeated')
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_identifier_normalization_preserves_limit(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('qa-normalized')
                ->assertStatus(422);
        }

        $this->attempt(' QA-NORMALIZED ')
            ->assertStatus(429);
    }

    public function test_global_ip_limit_blocks_sixty_first_request(): void
    {
        for ($i = 1; $i <= 60; $i++) {
            $this->attempt('qa-global-'.$i)
                ->assertStatus(422);
        }

        $this->attempt('qa-global-overflow')
            ->assertStatus(429);
    }

    public function test_api_and_web_share_identifier_limit(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('qa-shared')
                ->assertStatus(422);
        }

        $this->attempt('qa-shared', '/login')
            ->assertStatus(429);
    }

    public function test_different_ip_has_independent_limit(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('qa-independent')
                ->assertStatus(422);
        }

        $this->attempt('qa-independent')
            ->assertStatus(429);

        $this->withServerVariables([
            'REMOTE_ADDR' => '192.0.2.20',
        ]);

        $this->attempt('qa-independent')
            ->assertStatus(422);
    }

    public function test_forwarded_header_does_not_bypass_limit(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('qa-forwarded')
                ->assertStatus(422);
        }

        $this->withHeader(
            'X-Forwarded-For',
            '198.51.100.25'
        );

        $this->attempt('qa-forwarded')
            ->assertStatus(429);
    }

    public function test_limit_expires_after_one_minute(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->attempt('qa-expiration')
                ->assertStatus(422);
        }

        $this->attempt('qa-expiration')
            ->assertStatus(429);

        $this->travel(61)->seconds();

        try {
            $this->attempt('qa-expiration')
                ->assertStatus(422);
        } finally {
            $this->travelBack();
        }
    }
}