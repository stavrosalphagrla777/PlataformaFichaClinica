<?php
namespace Tests\Feature;
use App\Models\{ClinicalCase,CaseAssignment,StudentCase,User};
use App\Support\FourthYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class EvaluationNotificationIntegrityTest extends TestCase {
 use RefreshDatabase;
 private function account(string $role,bool $active=true,array $extra=[]): User {
  Role::findOrCreate($role,'web'); $u=User::factory()->create(array_replace(['activo'=>$active],$extra)); $u->assignRole($role); return $u;
 }
 private function scenario(bool $third=false,bool $shared=false): array {
  $owner=$this->account('docente'); $teacher=$shared?$this->account('docente'):$owner;
  $level=$third?'3.º medio':'4.º medio'; $course=$third?'3.º Medio D':'4.º Medio C';
  $s=$this->account('estudiante',true,['nivel_educativo'=>$third?'3_medio':'4_medio','curso'=>$course]);
  $c=ClinicalCase::create(['docente_id'=>$owner->id,'codigo'=>'CAS-QA04C-'.\Illuminate\Support\Str::random(12),'titulo'=>'QA04 C','descripcion'=>'Simulacion ficticia','nivel'=>$level,'tipo'=>'Tarea','estado'=>'Publicado','servicio'=>$third?'CESFAM':'Servicio de urgencias','duracion'=>90]);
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
 private function delivered(bool $third=false): array {
  [$o,$t,$s,$a,$base]=$this->scenario($third); $r=$this->prepare($s,$a,$base,$third); $this->postJson($base.'/entregar')->assertOk(); return [$t,$s,$r,$a];
 }
 private function evaluate(User $t,StudentCase $r,array $extra=[]) {
  return $this->actingAs($t)->postJson('/docente/fichas/'.$r->id.'/evaluacion',array_replace(['criterios'=>array_fill(0,9,'si'),'notas'=>array_fill(0,9,''),'retroalimentacion'=>'QA ficticia','finalizar'=>true],$extra));
 }
 public function test_c01_final_urgency(): void {
  [$t,$s,$r]=$this->delivered(); $this->evaluate($t,$r)->assertOk()->assertJsonPath('data.estado','finalizada'); $this->assertSame(1,$s->notifications()->count());
 }
 public function test_c02_final_cesfam(): void {
  [$t,$s,$r]=$this->delivered(true); $this->evaluate($t,$r)->assertOk()->assertJsonPath('data.estado','finalizada'); $this->assertSame(1,$s->notifications()->count());
 }
 public function test_c03_draft_no_alert(): void {
  [$t,$s,$r]=$this->delivered(); $this->evaluate($t,$r,['finalizar'=>false])->assertOk()->assertJsonPath('data.estado','borrador'); $this->assertSame(0,$s->notifications()->count());
 }
 public function test_c04_draft_then_final(): void {
  [$t,$s,$r]=$this->delivered(); $this->evaluate($t,$r,['finalizar'=>false])->assertOk(); $this->assertSame(0,$s->notifications()->count()); $this->evaluate($t,$r)->assertOk(); $this->assertSame(1,$s->notifications()->count());
 }
 public function test_c05_duplicate_final(): void {
  [$t,$s,$r]=$this->delivered(); $this->evaluate($t,$r)->assertOk(); $this->evaluate($t,$r)->assertStatus(409); $this->assertSame(1,$s->notifications()->count());
 }
 public function test_c06_invalid_final_no_alert(): void {
  [$t,$s,$r]=$this->delivered(); $this->evaluate($t,$r,['criterios'=>array_fill(0,9,'pendiente')])->assertUnprocessable(); $this->assertSame(0,$s->notifications()->count());
 }
 public function test_c07_shared_teacher_final_sends_alert(): void {
  [$t,$s,$r]=$this->delivered(); $this->evaluate($this->account('docente'),$r)->assertOk(); $this->assertSame(1,$s->notifications()->count());
 }
 public function test_c08_exact_record_and_private_payload(): void {
  [$t,$s,$r,$a]=$this->delivered(); $peer=$this->account('estudiante',true,['nivel_educativo'=>'4_medio','curso'=>'4.º Medio C']); $this->evaluate($t,$r)->assertOk(); $n=$s->notifications()->sole(); $this->assertSame(0,$peer->notifications()->count()); $this->assertSame('Ficha evaluada',$n->data['titulo']); $this->assertSame('Tu ficha del caso '.$a->clinicalCase->codigo.' ya tiene una evaluación disponible.',$n->data['mensaje']); $this->assertNull($n->read_at); $this->assertSame(1,$s->unreadNotifications()->count()); $this->assertSame('/estudiante/ficha/'.$r->id,$n->data['url']);
 }

 private function historical(bool $third): void {
  [$t,$s,$r,$a]=$this->delivered($third); $this->evaluate($t,$r)->assertOk();
  $next=$a->replicate(); $next->inicio=now()->addDays(2); $next->termino=now()->addDays(3); $next->save();
  $n=$s->notifications()->sole();
  $this->actingAs($s)->post(route('notifications.read',$n->id))->assertRedirect('/estudiante/ficha/'.$r->id);
  $this->get($n->data['url'])->assertOk()->assertViewHas('record',fn($x)=>$x->id===$r->id && $x->evaluation->estado==='finalizada')->assertViewHas('assignment',fn($x)=>$x->id===$a->id)->assertViewHas('editable',false);
  $this->assertSame(0,$next->studentCases()->count());
 }
 public function test_c09_historical_urgency(): void { $this->historical(false); }
 public function test_c10_historical_cesfam(): void { $this->historical(true); }
 public function test_c11_foreign_record(): void {
  [$t,$s,$r]=$this->delivered(); $peer=$this->account('estudiante',true,['nivel_educativo'=>'4_medio','curso'=>'4.º Medio C']);
  $this->actingAs($peer)->get('/estudiante/ficha/'.$r->id)->assertNotFound();
 }
 public function test_c12_missing_record(): void {
  [$t,$s,$r]=$this->delivered(); $this->actingAs($s)->get('/estudiante/ficha/999999999')->assertNotFound();
 }
}
