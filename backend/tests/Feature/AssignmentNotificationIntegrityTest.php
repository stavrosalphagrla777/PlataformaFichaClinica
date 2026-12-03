<?php
namespace Tests\Feature;
use App\Models\{ClinicalCase, CaseAssignment, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class AssignmentNotificationIntegrityTest extends TestCase {
 use RefreshDatabase;
 private function account(string $role, ?string $level=null, ?string $course=null, bool $active=true): User {
  Role::findOrCreate($role,'web');
  $u=User::factory()->create(['activo'=>$active,'nivel_educativo'=>$level,'curso'=>$course]); $u->assignRole($role); return $u;
 }
 private function scenario(string $level='4.º medio', string $course='4.º Medio C'): array {
  $t=$this->account('docente');
  $c=ClinicalCase::create(['docente_id'=>$t->id,'codigo'=>'CAS-QA04-'.\Illuminate\Support\Str::random(12),'titulo'=>'QA04 ficticio','descripcion'=>'Simulacion','nivel'=>$level,'tipo'=>'Tarea','estado'=>'Publicado','servicio'=>$level==='3.º medio'?'Atención primaria (CESFAM)':'Servicio de urgencias','duracion'=>90]);
  $payload=['codigo'=>$c->codigo,'nivel'=>$level,'curso'=>$course,'inicio'=>now()->subHour()->format('Y-m-d\TH:i'),'termino'=>now()->addDay()->format('Y-m-d\TH:i'),'duracion'=>90,'estado'=>'Activa'];
  return [$t,$c,$payload];
 }
 private function send(User $t,array $p) { return $this->actingAs($t)->postJson('/docente/asignaciones',$p); }
 public function test_a01_course_recipients(): void {
  [$t,$c,$p]=$this->scenario('3.º medio','3.º Medio D');
  $yes=$this->account('estudiante','3_medio','3.º Medio D'); $yes2=$this->account('estudiante','3_medio','3.º Medio D');
  $no=$this->account('estudiante','3_medio','V3ro');
  $this->send($t,$p)->assertCreated();
  $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(1,$yes2->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',2);
 }
 public function test_a02_course_recipients(): void {
  [$t,$c,$p]=$this->scenario('4.º medio','4.º Medio C');
  $yes=$this->account('estudiante','4_medio','4.º Medio C'); $yes2=$this->account('estudiante','4_medio','4.º Medio C');
  $no=$this->account('estudiante','4_medio','V4to');
  $this->send($t,$p)->assertCreated();
  $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(1,$yes2->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',2);
 }
 public function test_a03_course_recipients(): void {
  [$t,$c,$p]=$this->scenario('3.º medio','V3ro');
  $yes=$this->account('estudiante','3_medio','V3ro'); $yes2=$this->account('estudiante','3_medio','V3ro');
  $no=$this->account('estudiante','3_medio','3.º Medio D');
  $this->send($t,$p)->assertCreated();
  $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(1,$yes2->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',2);
 }
 public function test_a04_course_recipients(): void {
  [$t,$c,$p]=$this->scenario('4.º medio','V4to');
  $yes=$this->account('estudiante','4_medio','V4to'); $yes2=$this->account('estudiante','4_medio','V4to');
  $no=$this->account('estudiante','4_medio','4.º Medio C');
  $this->send($t,$p)->assertCreated();
  $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(1,$yes2->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',2);
 }
 public function test_a05_inactive_student(): void {
  [$t,$c,$p]=$this->scenario(); $yes=$this->account('estudiante','4_medio','4.º Medio C'); $no=$this->account('estudiante','4_medio','4.º Medio C',false);
  $this->send($t,$p)->assertCreated(); $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',1);
 }
 public function test_a06_wrong_level(): void {
  [$t,$c,$p]=$this->scenario(); $yes=$this->account('estudiante','4_medio','4.º Medio C'); $no=$this->account('estudiante','3_medio','4.º Medio C');
  $this->send($t,$p)->assertCreated(); $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',1);
 }
 public function test_a07_wrong_role(): void {
  [$t,$c,$p]=$this->scenario(); $yes=$this->account('estudiante','4_medio','4.º Medio C'); $no=$this->account('docente','4_medio','4.º Medio C');
  $this->send($t,$p)->assertCreated(); $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',1);
 }
 public function test_a08_missing_course(): void {
  [$t,$c,$p]=$this->scenario(); $yes=$this->account('estudiante','4_medio','4.º Medio C'); $no=$this->account('estudiante','4_medio',null);
  $this->send($t,$p)->assertCreated(); $this->assertSame(1,$yes->notifications()->count()); $this->assertSame(0,$no->notifications()->count()); $this->assertDatabaseCount('notifications',1);
 }
 public function test_a09_inactive_assignment(): void {
  [$t,$c,$p]=$this->scenario(); $this->account('estudiante','4_medio','4.º Medio C'); $p['estado']='Inactiva';
  $this->send($t,$p)->assertCreated(); $this->assertDatabaseCount('notifications',0);
 }
 public function test_a10_rejected_assignment(): void {
  [$t,$c,$p]=$this->scenario(); $this->account('estudiante','4_medio','4.º Medio C'); $p['termino']=now()->subDay()->format('Y-m-d\TH:i');
  $this->send($t,$p)->assertUnprocessable(); $this->assertDatabaseCount('notifications',0); $this->assertDatabaseCount('case_assignments',0);
 }
 public function test_a11_duplicate_assignment(): void {
  [$t,$c,$p]=$this->scenario(); $this->account('estudiante','4_medio','4.º Medio C');
  $this->send($t,$p)->assertCreated(); $this->send($t,$p)->assertUnprocessable(); $this->assertDatabaseCount('notifications',1); $this->assertDatabaseCount('case_assignments',1);
 }
 public function test_a12_payload_and_unread(): void {
  [$t,$c,$p]=$this->scenario(); $u=$this->account('estudiante','4_medio','4.º Medio C');
  $this->send($t,$p)->assertCreated(); $n=$u->notifications()->sole();
  $this->assertSame(\App\Notifications\ClinicalAlert::class,$n->type);
  $this->assertSame(['titulo'=>'Caso clínico asignado','mensaje'=>'Se asignó el caso '.$c->codigo.' a tu curso.','url'=>route('preview.estudiante.caso',['id'=>$c->codigo],false)],$n->data);
  $this->assertNull($n->read_at); $this->assertSame(1,$u->unreadNotifications()->count());
 }
}
