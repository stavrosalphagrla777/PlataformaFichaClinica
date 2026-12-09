<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    public function actingAs(\Illuminate\Contracts\Auth\Authenticatable $user, $guard = null)
    {
        if ($user instanceof \App\Models\User) {
            $user->refresh();
        }

        $result = parent::actingAs($user, $guard);

        if (($guard ?? config('auth.defaults.guard')) === 'web' && $user instanceof \App\Models\User) {
            $this->withSession([
                'auth.session_version' => (string) $user->session_version,
            ]);
        }

        return $result;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\RoleSeeder::class);
    }
}
