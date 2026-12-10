<?php
namespace Tests\Feature;
use App\Models\User;
use App\Notifications\ClinicalAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class NotificationAccessIntegrityTest extends TestCase {
 use RefreshDatabase;
 private function account(bool $active=true): User {
  Role::findOrCreate('estudiante','web'); $u=User::factory()->create(['activo'=>$active,'nivel_educativo'=>'4_medio','curso'=>'4.º Medio C']); $u->assignRole('estudiante'); return $u;
 }
 private function notice(User $u,string $url='/estudiante/casos',string $title='Aviso QA') {
  return $u->notifications()->create(['id'=>(string)Str::uuid(),'type'=>ClinicalAlert::class,'data'=>['titulo'=>$title,'mensaje'=>'Mensaje ficticio QA','url'=>$url]]);
 }
 private function read($n): string {return '/notificaciones/'.$n->id.'/leer';}
 public function test_d01_own_inbox_only(): void {
  $u=$this->account(); $v=$this->account(); $this->notice($u,'/estudiante/casos','Aviso propio QA'); $this->notice($v,'/estudiante/casos','Aviso ajeno QA'); $this->actingAs($u)->get('/notificaciones')->assertOk()->assertSee('Aviso propio QA')->assertDontSee('Aviso ajeno QA');
 }
 public function test_d02_foreign_read_rejected(): void {
  $u=$this->account(); $n=$this->notice($this->account()); $this->actingAs($u)->post($this->read($n))->assertNotFound(); $this->assertNull($n->fresh()->read_at);
 }
 public function test_d03_guest_rejected(): void {
  $n=$this->notice($this->account()); $this->getJson('/notificaciones')->assertUnauthorized(); $this->postJson($this->read($n))->assertUnauthorized(); $this->assertNull($n->fresh()->read_at);
 }
 public function test_d04_inactive_rejected(): void {
  $u=$this->account(false); $n=$this->notice($u); $this->actingAs($u)->postJson($this->read($n))->assertForbidden(); $this->assertNull($n->fresh()->read_at);
 }
 public function test_d05_get_cannot_mark_read(): void {
  $u=$this->account(); $n=$this->notice($u); $this->actingAs($u)->get($this->read($n))->assertStatus(405); $this->assertNull($n->fresh()->read_at);
 }
 public function test_d06_read_and_counter(): void {
  $u=$this->account(); $n=$this->notice($u); $other=$this->notice($u); $this->actingAs($u); $this->assertSame(2,$u->unreadNotifications()->count()); $this->post($this->read($n))->assertRedirect('/estudiante/casos'); $this->assertNotNull($n->fresh()->read_at); $this->assertNull($other->fresh()->read_at); $this->assertSame(1,$u->unreadNotifications()->count());
 }
 public function test_d07_repeated_read_idempotent(): void {
  $u=$this->account(); $n=$this->notice($u); $this->actingAs($u)->post($this->read($n))->assertRedirect(); $first=$n->fresh()->read_at->toDateTimeString(); $this->travel(2)->minutes(); $this->post($this->read($n))->assertRedirect(); $this->assertSame($first,$n->fresh()->read_at->toDateTimeString()); $this->assertSame(0,$u->unreadNotifications()->count());
 }
 public function test_d08_sidebar_counter(): void {
  $u=$this->account(); $n=$this->notice($u); $this->actingAs($u); $this->assertStringContainsString('1 notificaciones sin leer',view('shared.notifications-link')->render()); $this->post($this->read($n))->assertRedirect(); $this->assertStringNotContainsString('notificaciones sin leer',view('shared.notifications-link')->render());
 }
 public function test_d09_pagination(): void {
  $u=$this->account(); for($i=0;$i<16;$i++){ $n=$this->notice($u); $n->forceFill(['created_at'=>now()->subMinutes($i)])->save(); } $this->actingAs($u)->get('/notificaciones')->assertOk()->assertViewHas('notices',fn($p)=>$p->count()===15 && $p->total()===16); $this->get('/notificaciones?page=2')->assertOk()->assertViewHas('notices',fn($p)=>$p->count()===1);
 }
 public function test_d10_relative_query_preserved(): void {
  $u=$this->account(); $n=$this->notice($u,'/estudiante/casos?qa=1'); $this->actingAs($u)->post($this->read($n))->assertRedirect('/estudiante/casos?qa=1');
 }
 public function test_d11_legacy_absolute_stays_local(): void {
  $u=$this->account(); $n=$this->notice($u,'https://example.invalid/estudiante/casos?qa=1'); $this->actingAs($u)->post($this->read($n))->assertRedirect('/estudiante/casos?qa=1');
 }
 public function test_d12_unsafe_backslash_redirect_rejected(): void {
  $u=$this->account(); $n=$this->notice($u,'/\\example.invalid/path'); $this->actingAs($u)->post($this->read($n))->assertRedirect(route('notifications.index'));
 }
 public function test_notifications_include_navigation_and_header_for_each_role(): void {
  foreach (['estudiante','docente','administrador'] as $role) {
   $u=$this->account(); $u->syncRoles([Role::findOrCreate($role,'web')]);
   $response=$this->actingAs($u)->get('/notificaciones')->assertOk()->assertSee('id="sidebar"',false)->assertSee('class="topbar"',false)->assertSee('id="menuToggle"',false)->assertSee($u->name)->assertSee('id="fichaBell"',false);
   if ($role==='administrador') $response->assertSee('Gestión de usuarios');
   if ($role==='docente') $response->assertSee('Revisión de fichas')->assertDontSee('Gestión de usuarios');
   if ($role==='estudiante') $response->assertSee('Mis casos clínicos')->assertDontSee('Revisión de fichas');
  }
 }
}
