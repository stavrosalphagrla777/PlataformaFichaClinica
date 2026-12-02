<?php
namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserAdministrationIntegrityTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }
    private function admin(bool $api = false): User
    {
        $u = User::factory()->create(['activo'=>true, 'email'=>'admin-qa@example.org']);
        $u->assignRole('administrador');
        if ($api) $this->withToken($u->createToken('qa')->plainTextToken);
        else $this->actingAs($u);
        return $u;
    }
    private function payload(array $extra = []): array
    {
        return array_merge(['name'=>'Estudiante QA B','username'=>'qa_b_student','email'=>'qa-b@example.org','password'=>'PruebaSegura2026','rol'=>'estudiante','nivel_educativo'=>'3_medio','curso'=>'3.º Medio D','activo'=>true], $extra);
    }
    private function reject(bool $api, array $extra, string $field): void
    {
        $this->admin($api);
        $p = $this->payload($extra);
        $this->postJson($api ? '/api/admin/users' : '/admin/usuarios', $p)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseMissing('users',['email'=>$p['email']]);
    }
    private function createWeb(string $course): void
    {
        $this->admin();
        $p = $this->payload(['curso'=>$course]);
        $this->post('/admin/usuarios',$p)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('users',['email'=>$p['email'],'username'=>$p['username'],'curso'=>$course,'nivel_educativo'=>'3_medio']);
        $this->assertTrue(User::where('email',$p['email'])->firstOrFail()->hasRole('estudiante'));
    }
    public function test_b01_web_day_student(): void { $this->createWeb('3.º Medio D'); }
    public function test_b02_web_evening_student(): void { $this->createWeb('V3ro'); }
    public function test_b03_web_unknown_course(): void { $this->reject(false,['curso'=>'3.º Medio Z'],'curso'); }
    public function test_b04_web_wrong_level_course(): void { $this->reject(false,['curso'=>'V4to'],'curso'); }
    public function test_b05_api_unknown_course(): void { $this->reject(true,['curso'=>'3.º Medio Z'],'curso'); }
    public function test_b06_api_wrong_level_course(): void { $this->reject(true,['curso'=>'V4to'],'curso'); }
    public function test_b07_api_invalid_level(): void { $this->reject(true,['nivel_educativo'=>'9_medio'],'nivel_educativo'); }
    public function test_b08_api_role_change_wrong_course(): void
    {
        $this->admin(true);
        $u = User::factory()->create(); $u->assignRole('docente');
        $before = $u->fresh()->getAttributes();
        $this->patchJson('/api/admin/users/'.$u->id.'/rol-nivel',['rol'=>'estudiante','nivel_educativo'=>'3_medio','curso'=>'V4to'])->assertUnprocessable()->assertJsonValidationErrors('curso');
        $this->assertSame($before,$u->fresh()->getAttributes());
        $this->assertTrue($u->fresh()->hasRole('docente'));
    }
    public function test_b09_web_duplicate_username(): void
    {
        User::factory()->create(['username'=>'qa_b_student']);
        $this->reject(false,[],'username');
    }
    public function test_b10_api_short_password(): void { $this->reject(true,['password'=>'Ab1234'],'password'); }
    public function test_b11_api_production_password(): void
    {
        $this->app->instance('env','production');
        $this->reject(true,['password'=>'Ab123456'],'password');
    }
    public function test_b12_web_production_password(): void
    {
        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
        $this->app->instance('env','production');
        $this->reject(false,['password'=>'Ab123456'],'password');
    }
    private function search(string $field): void
    {
        $this->admin(true);
        $u = User::factory()->create(['username'=>'qausernameonlyb13','email'=>'qa-b-unique-search@example.org','name'=>'Persona QA independiente']);
        $u->assignRole('estudiante');
        $this->getJson('/api/admin/users?'.http_build_query(['search'=>$u->{$field}]))->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.id',$u->id);
    }
    public function test_b13_api_search_username(): void { $this->search('username'); }
    public function test_b14_api_search_email(): void { $this->search('email'); }
    private function jornada(string $jornada): void
    {
        $this->admin();
        $day = User::factory()->create(['name'=>'QA B Diurno Unico','nivel_educativo'=>'3_medio','curso'=>'3.º Medio D']); $day->assignRole('estudiante');
        $night = User::factory()->create(['name'=>'QA B Vespertino Unico','nivel_educativo'=>'3_medio','curso'=>'V3ro']); $night->assignRole('estudiante');
        $this->get('/admin/usuarios?rol=estudiante&jornada='.$jornada)->assertOk()->assertSee($jornada==='diurno'?$day->name:$night->name)->assertDontSee($jornada==='diurno'?$night->name:$day->name);
    }
    public function test_b15_web_day_filter(): void { $this->jornada('diurno'); }
    public function test_b16_web_evening_filter(): void { $this->jornada('vespertino'); }
}