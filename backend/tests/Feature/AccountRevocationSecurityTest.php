<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\AccountAccessRevocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class AccountRevocationSecurityTest extends TestCase
{
    private function account(string $role = 'administrador'): User
    {
        $user = User::factory()->create(['activo' => true]);
        $user->assignRole($role);
        return $user;
    }

    public function test_rev01_revocation_increments_version_and_removes_tokens(): void
    {
        $user = $this->account();
        $user->createToken('qa');
        $version = $user->session_version;
        DB::transaction(fn () => AccountAccessRevocation::revoke($user));
        $this->assertSame($version + 1, $user->fresh()->session_version);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotEmpty($user->fresh()->remember_token);
    }

    public function test_rev02_stale_session_is_rejected(): void
    {
        $user = $this->account();
        $this->actingAs($user);
        $version = $user->session_version;
        DB::transaction(fn () => AccountAccessRevocation::revoke($user));
        $this->withSession(['auth.session_version' => (string) $version]);
        $this->getJson('/admin/dashboard')->assertForbidden();
        $this->assertGuest();
    }

    public function test_rev03_missing_session_version_is_rejected(): void
    {
        $user = $this->account();
        Auth::guard('web')->setUser($user);
        $this->app['session']->forget('auth.session_version');
        $this->getJson('/admin/dashboard')->assertForbidden();
        $this->assertGuest();
    }

    public function test_rev04_current_session_version_is_accepted(): void
    {
        $user = $this->account();
        $this->post('/login', ['login' => $user->email, 'password' => 'password'])->assertRedirect(route('admin.dashboard'));
        $this->assertSame((string) $user->session_version, session('auth.session_version'));
        $this->get('/admin/dashboard')->assertOk();
    }

    public function test_rev05_revocation_requires_transaction(): void
    {
        $user = $this->account();
        DB::shouldReceive('transactionLevel')->once()->andReturn(0);
        $this->expectException(\LogicException::class);
        AccountAccessRevocation::revoke($user);
    }

    public function test_rev06_rollback_preserves_credentials(): void
    {
        $user = $this->account();
        $user->createToken('qa');
        $version = $user->session_version;
        $remember = $user->remember_token;
        DB::beginTransaction();
        try {
            AccountAccessRevocation::revoke($user);
            $this->assertSame(0, $user->tokens()->count());
        } finally {
            DB::rollBack();
        }
        $this->assertSame($version, $user->fresh()->session_version);
        $this->assertSame($remember, $user->fresh()->remember_token);
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_rev07_reactivation_does_not_restore_old_credentials(): void
    {
        $admin = $this->account();
        $target = $this->account();
        $adminToken = $admin->createToken('qa-admin')->plainTextToken;
        $oldToken = $target->createToken('qa-target')->plainTextToken;
        $version = $target->session_version;
        $this->withToken($adminToken)->patchJson('/api/admin/users/'.$target->id.'/desactivar')->assertOk();
        $this->withToken($adminToken)->patchJson('/api/admin/users/'.$target->id.'/activar')->assertOk();
        $this->assertTrue($target->fresh()->activo);
        $this->assertGreaterThan($version, $target->fresh()->session_version);
        $this->withToken($oldToken)->getJson('/api/auth/me')->assertUnauthorized();
        $this->actingAs($target->fresh());
        $this->withSession(['auth.session_version' => (string) $version]);
        $this->getJson('/admin/dashboard')->assertForbidden();
        $this->assertGuest();
    }

    public function test_rev08_session_version_is_hidden(): void
    {
        $user = $this->account();
        $this->assertArrayNotHasKey('session_version', $user->toArray());
        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertArrayNotHasKey('remember_token', $user->toArray());
    }
}
