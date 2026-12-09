<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

use Tests\TestCase;

class AccountEmailSecurityTest extends TestCase
{
    private function account(string $role, array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'activo' => true,
            'password' => Hash::make('QaSecurePassword2026!'),
        ], $attributes));
        $user->assignRole($role);
        return $user;
    }

    private function production(): void
    {
        $this->app->instance('env', 'production');
    }

    private function webData(User $user, string $email): array
    {
        return [
            'name' => $user->name,
            'username' => $user->username ?? 'qa_email_target',
            'email' => $email,
            'rol' => 'docente',
            'activo' => true,
        ];
    }

    public function test_email01_api_rejects_reserved_domain_on_create(): void
    {
        $admin = $this->account('administrador');
        $this->production();
        $this->withToken($admin->createToken('qa-email-admin')->plainTextToken);
        $this->postJson('/api/admin/users', [
            'name' => 'QA Reserved',
            'email' => 'reserved@FICHA.TEST',
            'password' => 'QaSecurePassword2026!',
            'rol' => 'docente',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseMissing('users', ['email' => 'reserved@FICHA.TEST']);
    }

    public function test_email02_api_rejects_reserved_domain_on_update(): void
    {
        $admin = $this->account('administrador');
        $target = $this->account('docente');
        $original = $target->email;
        $this->production();
        $this->withToken($admin->createToken('qa-email-admin')->plainTextToken);
        $this->putJson('/api/admin/users/' . $target->id, [
            'email' => 'reserved@ficha.test',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame($original, $target->fresh()->email);
    }

    public function test_email03_api_email_change_revokes_credentials(): void
    {
        $admin = $this->account('administrador');
        $target = $this->account('docente');
        $target->createToken('old-token');
        $version = $target->session_version;
        $this->production();
        $this->withToken($admin->createToken('qa-email-admin')->plainTextToken);
        $this->putJson('/api/admin/users/' . $target->id, [
            'email' => 'changed@example.invalid',
        ])->assertOk();
        $this->assertSame('changed@example.invalid', $target->fresh()->email);
        $this->assertSame($version + 1, $target->fresh()->session_version);
        $this->assertSame(0, $target->tokens()->count());
    }

    public function test_email04_api_name_change_preserves_credentials(): void
    {
        $admin = $this->account('administrador');
        $target = $this->account('docente');
        $target->createToken('valid-token');
        $version = $target->session_version;
        $this->production();
        $this->withToken($admin->createToken('qa-email-admin')->plainTextToken);
        $this->putJson('/api/admin/users/' . $target->id, [
            'name' => 'QA Updated Name',
        ])->assertOk();
        $this->assertSame($version, $target->fresh()->session_version);
        $this->assertSame(1, $target->tokens()->count());
    }

    public function test_email05_web_rejects_reserved_domain_on_create(): void
    {
        $admin = $this->account('administrador');
        $this->production();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)->actingAs($admin)->postJson('/admin/usuarios', [
            'name' => 'QA Reserved',
            'username' => 'qa_reserved_email',
            'email' => 'reserved@ficha.test',
            'password' => 'QaSecurePassword2026!',
            'rol' => 'docente',
            'activo' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseMissing('users', ['username' => 'qa_reserved_email']);
    }

    public function test_email06_web_rejects_reserved_domain_on_update(): void
    {
        $admin = $this->account('administrador');
        $target = $this->account('docente');
        $original = $target->email;
        $this->production();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)->actingAs($admin)->putJson('/admin/usuarios/' . $target->id,
            $this->webData($target, 'reserved@FICHA.TEST')
        )->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame($original, $target->fresh()->email);
    }

    public function test_email07_web_email_change_revokes_credentials(): void
    {
        $admin = $this->account('administrador');
        $target = $this->account('docente');
        $target->createToken('old-token');
        $version = $target->session_version;
        $this->production();
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class)->actingAs($admin)->put('/admin/usuarios/' . $target->id,
            $this->webData($target, 'webchanged@example.invalid')
        )->assertRedirect(route('admin.usuarios'));
        $this->assertSame('webchanged@example.invalid', $target->fresh()->email);
        $this->assertSame($version + 1, $target->fresh()->session_version);
        $this->assertSame(0, $target->tokens()->count());
    }

    public function test_email08_reserved_account_can_be_corrected(): void
    {
        $admin = $this->account('administrador');
        $target = $this->account('docente', ['email' => 'legacy@ficha.test']);
        $target->createToken('legacy-token');
        $version = $target->session_version;
        $this->production();
        $this->withToken($admin->createToken('qa-email-admin')->plainTextToken);
        $this->putJson('/api/admin/users/' . $target->id, [
            'email' => 'corrected@example.invalid',
        ])->assertOk();
        $this->assertSame('corrected@example.invalid', $target->fresh()->email);
        $this->assertSame($version + 1, $target->fresh()->session_version);
        $this->assertSame(0, $target->tokens()->count());
    }
}
