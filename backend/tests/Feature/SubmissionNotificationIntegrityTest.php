<?php
namespace Tests\Feature;
use App\Models\{ClinicalCase,CaseAssignment,StudentCase,User};
use App\Support\FourthYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class SubmissionNotificationIntegrityTest extends TestCase {
 use RefreshDatabase;
 private function account(string $role,bool $active=true,array $extra=[]): User {
  Role::findOrCreate($role,'web'); $u=User::factory()->create(array_replace(['activo'=>$active],$extra)); $u->assignRole($role); return $u;
 }
 private function scenario(bool $third=false,bool $shared=false): array {
  $owner=$this->account('docente'); $teacher=$shared?$this->account('docente'):$owner;
  $level=$third?'3.º medio':'4.º medio'; $course=$third?'3.º Medio D':'4.º Medio C';
  $s=$this->account('estudiante',true,['nivel_educativo'=>$third?'3_medio':'4_medio','curso'=>$course]);
  $c=ClinicalCase::create(['docente_id'=>$owner->id,'codigo'=>'CAS-QA04B-'.\Illuminate\Support\Str::random(12),'titulo'=>'QA04 B','descripcion'=>'Simulacion ficticia','nivel'=>$level,'tipo'=>'Tarea','estado'=>'Publicado','servicio'=>$third?'CESFAM':'Servicio de urgencias','duracion'=>90]);
  $a=CaseAssignment::create(['clinical_case_id'=>$c->id,'docente_id'=>$teacher->id,'nivel'=>$level,'curso'=>$course,'inicio'=>now()->subMinutes(10),'termino'=>now()->addDay(),'estado'=>'Activa','duracion_minutos'=>90]);
  $base=($third?'/3ro':'/4to').'/casos/'.$c->codigo;
  return [$owner,$teacher,$s,$a,$base];
 }
 private function prepare(User $s,CaseAssignment $a,string $base,bool $third=false): StudentCase {
  $this->actingAs($s);
  if($third){
   $this->putJson($base.'/secciones/antecedentes-3ro',['form'=>['motivo_consulta'=>'QA','observaciones'=>'QA','tiene_patologias'=>'no_informado','tiene_alergias'=>'no_informado','tiene_medicamentos'=>'no_informado'],'tables'=>['patologias'=>[],'alergias'=>[],'medicamentos'=>[]]])->assertOk();
   $this->putJson($base.'/secciones/citaciones-3ro',['form'=>['fecha_hora'=>now()->addDays(7)->format('Y-m-d\TH:i'),'tipo_control'=>'Control QA','periodicidad'=>'Cada 6 meses','estado_citacion'=>'pendiente','indicaciones'=>'QA','educacion_paciente'=>'QA','educacion_confirmada'=>false],'tables'=>[]])->assertOk();
  }else{
   $this->putJson($base.'/secciones/destino',['storage_key'=>FourthYear::storageKey('destino',$a->clinicalCase->codigo),'storage_type'=>FourthYear::SECTIONS['destino'][2],'payload'=>json_encode(['destino' => 'Alta', 'diagnostico' => 'Diagnostico QA', 'resumen' => 'Resumen QA','justificacion'=>'QA'])])->assertOk();
  }
  return $a->studentCases()->where('estudiante_id',$s->id)->firstOrFail();
 }
 public function test_b01_cesfam_submission(): void {
  [$o,$t,$s,$a,$base]=$this->scenario(true); $r=$this->prepare($s,$a,$base,true); $this->postJson($base.'/entregar')->assertOk(); $this->assertSame('Entregada',$r->fresh()->estado); $this->assertSame(1,$t->notifications()->count()); $this->assertDatabaseCount('notifications',1);
 }
 public function test_b02_urgency_submission(): void {
  [$o,$t,$s,$a,$base]=$this->scenario(); $r=$this->prepare($s,$a,$base); $this->postJson($base.'/entregar')->assertOk(); $this->assertSame('Entregada',$r->fresh()->estado); $this->assertSame(1,$t->notifications()->count()); $this->assertDatabaseCount('notifications',1);
 }
 public function test_b03_shared_case_and_admin(): void {
  [$o,$t,$s,$a,$base]=$this->scenario(false,true); $admin=$this->account('administrador'); $this->prepare($s,$a,$base); $this->postJson($base.'/entregar')->assertOk(); foreach([$o,$t,$admin] as $u) $this->assertSame(1,$u->notifications()->count()); $this->assertDatabaseCount('notifications',3);
 }
 public function test_b04_all_teachers_notified_students_excluded(): void {
  [$o,$t,$s,$a,$base]=$this->scenario(); $other=$this->account('docente'); $peer=$this->account('estudiante',true,['nivel_educativo'=>'4_medio','curso'=>'4.º Medio C']); $this->prepare($s,$a,$base); $this->postJson($base.'/entregar')->assertOk();  $this->assertSame(1,$other->notifications()->count()); foreach([$peer,$s] as $u) $this->assertSame(0,$u->notifications()->count()); $this->assertDatabaseCount('notifications',2);
 }
 public function test_b05_duplicate_submission(): void {
  foreach([true,false] as $third){ [$o,$t,$s,$a,$base]=$this->scenario($third); $this->prepare($s,$a,$base,$third); $this->postJson($base.'/entregar')->assertOk(); $this->postJson($base.'/entregar')->assertStatus(423); $this->assertSame(1,$t->notifications()->count()); } $this->assertDatabaseCount('notifications',3);
 }
 public function test_b06_expired_submission_no_alert(): void {
  [$o,$t,$s,$a,$base]=$this->scenario(true); $this->prepare($s,$a,$base,true); $this->travel(91)->minutes(); try { $this->postJson($base.'/entregar')->assertStatus(423); $this->assertDatabaseCount('notifications',0); } finally {$this->travelBack();}
 }
 public function test_b07_payload_and_unread(): void {
  [$o,$t,$s,$a,$base]=$this->scenario(); $r=$this->prepare($s,$a,$base); $this->postJson($base.'/entregar')->assertOk(); $n=$t->notifications()->sole(); $this->assertSame(['titulo'=>'Ficha entregada para revisión','mensaje'=>$s->name.' entregó el caso '.$a->clinicalCase->codigo.'.','url'=>route('preview.docente.evaluaciones',['ficha'=>$r->id],false)],$n->data); $this->assertNull($n->read_at); $this->assertSame(1,$t->unreadNotifications()->count());
 }
 public function test_b08_inactive_and_changed_role_recipients_excluded(): void {
  [$o,$t,$s,$a,$base]=$this->scenario(false,true); $inactive=$this->account('administrador',false); $admin=$this->account('administrador'); $o->syncRoles([Role::findOrCreate('estudiante','web')]); $this->prepare($s,$a,$base); $this->postJson($base.'/entregar')->assertOk(); $this->assertSame(1,$t->notifications()->count()); $this->assertSame(1,$admin->notifications()->count()); $this->assertSame(0,$inactive->notifications()->count()); $this->assertSame(0,$o->notifications()->count());
 }
}
