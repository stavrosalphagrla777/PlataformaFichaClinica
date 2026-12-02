<?php
namespace Tests\Feature;
use App\Models\{User,FichaClinica,MedicalRecord,Triage,SignosVitales,EvaluacionAbcde,ClinicalCase,CaseAssignment,StudentCase};
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class ClinicalApiAccessIntegrityTest extends TestCase {
 use RefreshDatabase;
 protected function setUp(): void { parent::setUp(); $this->seed(RoleSeeder::class); }
 private function account(string $role='estudiante',string $course='4.º Medio C'): User { $u=User::factory()->create(['activo'=>true,'nivel_educativo'=>$role==='estudiante'?'4_medio':null,'curso'=>$role==='estudiante'?$course:null]); $u->assignRole($role); return $u; }
 private function ficha(User $u, ?User $recordOwner=null, bool $linked=true): FichaClinica { $v=$recordOwner??$u; $r=$linked?MedicalRecord::create(['user_id'=>$v->id,'patient_id'=>$v->id,'esi_triage'=>5]):null; return FichaClinica::create(['user_id'=>$u->id,'medical_record_id'=>$r?->id,'motivo_consulta'=>'Simulacion QA','estado'=>'en_espera']); }
 private function sendAs(User $u,string $url,array $data) { return $this->withToken($u->createToken('qa')->plainTextToken)->postJson($url,$data); }
 private function payload(string $section): array { $v=['frecuencia_cardiaca'=>70,'presion_arterial'=>'120/80','frecuencia_respiratoria'=>16,'saturacion_oxigeno'=>98,'temperatura'=>36.7]; if($section==='triage') return $v+['motivo_consulta'=>'QA','prioridad_esi'=>3,'escala_glasgow'=>15]; if($section==='signos-vitales') return $v+['peso'=>70,'talla'=>1.7]; return ['obstruccion'=>'No','collar'=>'No indicado','aspiracion'=>'No requerida','intubacion'=>'No requerido','murmullo'=>'Conservado','simetria'=>'Simétrica','ventilacion'=>'Espontánea','oxigenoterapia'=>'sin','pulso'=>70,'ritmo'=>'Regular','calidad'=>'Normal','hemorragia'=>'No presenta','capilar'=>'Menor','accesos'=>'No tiene','ocular'=>'4','verbal'=>'5','motora'=>'6','pupilas'=>'Iguales reactivas','avdi'=>'Alerta','termica'=>'Normotermia','quemaduras'=>'No presenta','glasgow'=>15]; }
 private function modelFor(string $s): string { return match($s){'triage'=>Triage::class,'signos-vitales'=>SignosVitales::class,default=>EvaluacionAbcde::class}; }
 private function urlFor(int $id,string $s): string { return '/api/fichas/'.$id.'/'.$s; }
 private function allowed(string $s): void { $u=$this->account(); $f=$this->ficha($u); $m=$this->modelFor($s); $this->sendAs($u,$this->urlFor($f->id,$s),$this->payload($s))->assertCreated(); $this->assertDatabaseHas((new $m)->getTable(),['medical_record_id'=>$f->medical_record_id,($s==='signos-vitales'?'registrado_por_id':'estudiante_id')=>$u->id]); }
 private function denied(User $u,int $id,string $s,int $status): void { $m=$this->modelFor($s); $before=$m::query()->orderBy('id')->get()->toArray(); $this->sendAs($u,$this->urlFor($id,$s),$this->payload($s))->assertStatus($status); $this->assertSame($before,$m::query()->orderBy('id')->get()->toArray()); }
 public function test_e01_admission_link(): void { $u=$this->account(); $r=$this->sendAs($u,'/api/fichas',['paciente_id'=>99999,'motivo_consulta'=>'QA'])->assertCreated(); $f=FichaClinica::findOrFail($r->json('data.id')); $this->assertSame($u->id,(int)$f->user_id); $this->assertDatabaseHas('medical_records',['id'=>$f->medical_record_id,'user_id'=>$u->id,'patient_id'=>$u->id]); $this->assertSame(99999,(int)$f->paciente_id); }
 private function admissionDenied(string $role): void { $u=$this->account($role); $this->sendAs($u,'/api/fichas',['motivo_consulta'=>'QA'])->assertForbidden(); $this->assertDatabaseCount('fichas_clinicas',0); $this->assertDatabaseCount('medical_records',0); }
 public function test_e02_teacher(): void { $this->admissionDenied('docente'); }
 public function test_e03_admin(): void { $this->admissionDenied('administrador'); }
 public function test_e04_own_triage(): void { $this->allowed('triage'); }
 public function test_e05_foreign_triage(): void { $this->denied($this->account(),$this->ficha($this->account())->id,'triage',403); }
 public function test_e06_own_vitals(): void { $this->allowed('signos-vitales'); }
 public function test_e07_foreign_vitals(): void { $this->denied($this->account(),$this->ficha($this->account())->id,'signos-vitales',403); }
 public function test_e08_own_abcde(): void { $this->allowed('evaluacion-abcde'); }
 public function test_e09_foreign_abcde(): void { $this->denied($this->account(),$this->ficha($this->account())->id,'evaluacion-abcde',403); }
 public function test_e10_missing(): void { $this->denied($this->account(),999999,'triage',404); }
 public function test_e11_unlinked(): void { $u=$this->account(); $this->denied($u,$this->ficha($u,null,false)->id,'signos-vitales',409); }
 public function test_e12_foreign_link(): void { $u=$this->account(); $this->denied($u,$this->ficha($u,$this->account())->id,'evaluacion-abcde',404); }
 public function test_e13_guest(): void { $f=$this->ficha($this->account()); foreach(['triage','signos-vitales','evaluacion-abcde'] as $s){ $this->postJson($this->urlFor($f->id,$s),$this->payload($s))->assertUnauthorized(); $m=$this->modelFor($s); $this->assertSame(0,$m::count()); } }
 public function test_e14_changed_role(): void { $u=$this->account(); $f=$this->ficha($u); $u->syncRoles(['docente']); foreach(['triage','signos-vitales','evaluacion-abcde'] as $s) $this->denied($u,$f->id,$s,403); }
 private function assignment(string $code,string $course): CaseAssignment { $t=$this->account('docente'); $c=ClinicalCase::create(['docente_id'=>$t->id,'codigo'=>$code,'titulo'=>'QA','descripcion'=>'Simulacion','nivel'=>'4.º medio','tipo'=>'Tarea','estado'=>'Publicado','servicio'=>'Servicio de urgencias','duracion'=>90]); return CaseAssignment::create(['clinical_case_id'=>$c->id,'docente_id'=>$t->id,'nivel'=>'4.º medio','curso'=>$course,'inicio'=>now()->subMinutes(10),'termino'=>now()->addDay(),'estado'=>'Activa']); }
 public function test_e15_assigned_only(): void { $u=$this->account(); $a=$this->assignment('CAS-E15-OWN','4.º Medio C'); $this->assignment('CAS-E15-OTHER','4.º Medio G'); $this->assignment('CAS-E15-NIGHT','V4to'); $other=StudentCase::create(['case_assignment_id'=>$a->id,'estudiante_id'=>$this->account()->id,'started_at'=>now(),'estado'=>'En desarrollo']); $this->withToken($u->createToken('qa')->plainTextToken)->getJson('/api/estudiante/casos')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.codigo','CAS-E15-OWN')->assertJsonPath('data.0.ficha_id',null); $this->getJson('/api/estudiante/casos/CAS-E15-OWN')->assertOk()->assertJsonPath('data.ficha',null); }
 public function test_e16_course_and_shift(): void { $u=$this->account('estudiante','V4to'); $this->assignment('CAS-E16-DAY','4.º Medio C'); $this->assignment('CAS-E16-ALL','Todos los cursos'); $this->assignment('CAS-E16-NIGHT','V4to'); $this->withToken($u->createToken('qa')->plainTextToken)->getJson('/api/estudiante/casos')->assertOk()->assertJsonCount(1,'data')->assertJsonPath('data.0.codigo','CAS-E16-NIGHT'); $this->getJson('/api/estudiante/casos/CAS-E16-DAY')->assertNotFound(); $this->getJson('/api/estudiante/casos/CAS-E16-ALL')->assertNotFound(); }
}
