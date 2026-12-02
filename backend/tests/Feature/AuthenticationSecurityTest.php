<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function account(string $role, array $extra = []): User
    {
        $user = User::factory()->create(array_merge([
            'activo' => true,
            'nivel_educativo' => $role === 'estudiante' ? '4_medio' : null,
            'curso' => $role === 'estudiante' ? '4.Âº Medio C' : null,
        ], $extra));
        $user->assignRole($role);
        return $user;
    }

    private function denyWebReads(string $role): void
    {
        $user = $this->account($role);
        foreach (['/admin/dashboard', '/admin/usuarios', '/admin/usuarios/crear', '/admin/roles-niveles', '/admin/historial', '/admin/usuarios/'.$user->id.'/editar'] as $url) {
            $this->actingAs($user)->get($url)->assertForbidden();
        }
    }

    private function denyWebWrites(string $role): void
    {
        $user = $this->account($role);
        $target = $this->account('docente');
        $before = $target->fresh()->getAttributes();
        $count = User::count();
        $this->actingAs($user);
        $this->postJson('/admin/usuarios', [])->assertForbidden();
        $this->putJson('/admin/usuarios/'.$target->id, ['name' => 'Cambio indebido'])->assertForbidden();
        $this->patchJson('/admin/usuarios/'.$target->id.'/estado', [])->assertForbidden();
        $this->postJson('/admin/usuarios/lote', ['ids'=>[$target->id], 'activo'=>false])->assertForbidden();
        $this->postJson('/admin/roles-niveles/lote', ['ids'=>[$target->id], 'rol'=>'administrador'])->assertForbidden();
        $this->postJson('/admin/usuarios/importar', [])->assertForbidden();
        $this->assertSame($before, $target->fresh()->getAttributes());
        $this->assertTrue($target->fresh()->hasRole('docente'));
        $this->assertSame($count, User::count());
    }

    private function denyApiWrites(string $role): void
    {
        $user = $this->account($role);
        $target = $this->account('docente');
        $before = $target->fresh()->getAttributes();
        $count = User::count();
        $this->withToken($user->createToken('qa')->plainTextToken);
        $this->postJson('/api/admin/users', [])->assertForbidden();
        $this->putJson('/api/admin/users/'.$target->id, ['name'=>'Cambio indebido'])->assertForbidden();
        foreach (['activar', 'desactivar', 'rol-nivel'] as $action) {
            $this->patchJson('/api/admin/users/'.$target->id.'/'.$action, ['rol'=>'administrador'])->assertForbidden();
        }
        $this->assertSame($before, $target->fresh()->getAttributes());
        $this->assertTrue($target->fresh()->hasRole('docente'));
        $this->assertSame($count, User::count());
    }

    public function test_a01_student_cannot_read_admin_web(): void { $this->denyWebReads('estudiante'); }
    public function test_a02_teacher_cannot_read_admin_web(): void { $this->denyWebReads('docente'); }
    public function test_a03_student_cannot_write_admin_web(): void { $this->denyWebWrites('estudiante'); }
    public function test_a04_teacher_cannot_write_admin_web(): void { $this->denyWebWrites('docente'); }
    public function test_a05_student_cannot_write_admin_api(): void { $this->denyApiWrites('estudiante'); }
    public function test_a06_teacher_cannot_write_admin_api(): void { $this->denyApiWrites('docente'); }

    public function test_a07_guest_cannot_read_admin_web(): void
    {
        $this->get('/admin/dashboard')->assertRedirect(route('login'));
        $this->getJson('/admin/usuarios')->assertUnauthorized();
    }

    public function test_a08_admin_can_read_admin_web(): void
    {
        $this->actingAs($this->account('administrador'))->get('/admin/dashboard')->assertOk();
        $this->get('/admin/usuarios')->assertOk();
    }

    public function test_a09_student_cannot_read_teacher_web(): void
    {
        $this->actingAs($this->account('estudiante'))->get('/docente/dashboard')->assertForbidden();
    }

    public function test_a10_teacher_cannot_read_student_web(): void
    {
        $this->actingAs($this->account('docente'))->get('/estudiante/casos')->assertForbidden();
    }

    public function test_a11_inactive_account_cannot_login_web(): void
    {
        $user = $this->account('docente', ['activo'=>false]);
        $this->post('/login', ['login'=>$user->email, 'password'=>'password'])->assertSessionHasErrors('login');
        $this->assertGuest();
    }

    public function test_a12_disabled_account_cannot_continue_web_session(): void
    {
        $user = $this->account('administrador');
        $this->post('/login', ['login'=>$user->email, 'password'=>'password'])->assertRedirect(route('admin.dashboard'));
        $this->get('/admin/dashboard')->assertOk();
        User::whereKey($user->id)->update(['activo'=>false]);
        $this->app['auth']->forgetGuards();
        $response = $this->get('/admin/dashboard');
        $this->assertContains($response->status(), [302, 401, 403]);
    }

    public function test_a13_expired_token_is_rejected(): void
    {
        $user = $this->account('docente');
        $token = $user->createToken('qa', ['*'], now()->subMinute())->plainTextToken;
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_a14_revoked_token_cannot_be_reused(): void
    {
        $user = $this->account('docente');
        $token = $user->createToken('qa')->plainTextToken;
        $this->withToken($token)->postJson('/api/auth/logout')->assertOk();
        $this->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_a15_web_login_by_email(): void
    {
        $user = $this->account('docente');
        $this->post('/login', ['login'=>$user->email, 'password'=>'password'])->assertRedirect(route('preview.docente.dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_a16_web_logout_blocks_protected_routes(): void
    {
        $user = $this->account('administrador');
        $this->post('/login', ['login'=>$user->email, 'password'=>'password'])->assertRedirect(route('admin.dashboard'));
        $this->post('/logout')->assertRedirect(route('preview.login'));
        $this->assertGuest();
        $this->getJson('/admin/dashboard')->assertUnauthorized();
    }
}
