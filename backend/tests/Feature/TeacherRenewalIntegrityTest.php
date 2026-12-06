<?php
namespace Tests\Feature;
use App\Models\{ClinicalCase, CaseAssignment, StudentCase, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class TeacherRenewalIntegrityTest extends TestCase
{
    use RefreshDatabase;
    private function account(string $role='docente'): User {
        Role::findOrCreate($role,'web');
        $u=User::factory()->create(['activo'=>true]); $u->assignRole($role); return $u;
    }
    private function clinical(User $u,string $level='4.º medio',string $state='Publicado'): ClinicalCase {
        return ClinicalCase::create(['docente_id'=>$u->id,'codigo'=>'CAS-QAD-'.\Illuminate\Support\Str::random(16),'titulo'=>'QA D','descripcion'=>'Caso ficticio','nivel'=>$level,'tipo'=>'Tarea','estado'=>$state,'servicio'=>$level==='3.º medio'?'Atención primaria (CESFAM)':'Servicio de urgencias','duracion'=>90]);
    }
    private function payload(ClinicalCase $c,array $extra=[]): array {
        return array_replace(['codigo'=>$c->codigo,'nivel'=>$c->nivel,'curso'=>$c->nivel==='3.º medio'?'3.º Medio D':'4.º Medio C','inicio'=>now()->subHour()->format('Y-m-d\TH:i'),'termino'=>now()->addDay()->format('Y-m-d\TH:i'),'duracion'=>90,'estado'=>'Activa'], $extra);
    }
    private function createAssignment(User $u,ClinicalCase $c,array $extra=[]): CaseAssignment {
        $id=$this->actingAs($u)->postJson('/docente/asignaciones',$this->payload($c,$extra))->assertCreated()->json('data.id');
        return CaseAssignment::findOrFail($id);
    }
    private function started(CaseAssignment $a): StudentCase {
        $s=$this->account('estudiante');
        $s->update(['curso'=>'4.º Medio C','nivel_educativo'=>'4_medio']);
        return StudentCase::create(['case_assignment_id'=>$a->id,'estudiante_id'=>$s->id,'started_at'=>now(),'estado'=>'En desarrollo']);
    }
    private function nextPeriod(): array {
        return ['inicio'=>now()->addDays(2)->format('Y-m-d\TH:i'),'termino'=>now()->addDays(3)->format('Y-m-d\TH:i')];
    }
    public function test_d01_renewal_creates_independent_assignment(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c);
        $before=$a->fresh()->getAttributes(); $b=$this->createAssignment($u,$c,$this->nextPeriod());
        $this->assertNotSame($a->id,$b->id); $this->assertSame($before,$a->fresh()->getAttributes());
        $this->assertSame($a->clinical_case_id,$b->clinical_case_id); $this->assertDatabaseCount('case_assignments',2);
    }
    public function test_d02_renewal_preserves_started_record(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c); $r=$this->started($a);
        $before=$r->fresh()->getAttributes(); $b=$this->createAssignment($u,$c,$this->nextPeriod());
        $this->assertSame($before,$r->fresh()->getAttributes()); $this->assertSame(0,$b->studentCases()->count());
        $this->assertDatabaseCount('student_cases',1);
    }
    public function test_d03_renewal_preserves_final_evaluation(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c);
        $s=$this->account('estudiante'); $s->update(['curso'=>'4.º Medio C','nivel_educativo'=>'4_medio']);
        $this->actingAs($s)->putJson('/4to/casos/'.$c->codigo.'/secciones/destino',[
            'storage_key'=>\App\Support\FourthYear::storageKey('destino',$c->codigo),
            'storage_type'=>\App\Support\FourthYear::SECTIONS['destino'][2],
            'payload'=>json_encode(['destino' => 'Alta', 'diagnostico' => 'Diagnostico QA', 'resumen' => 'Resumen QA','justificacion'=>'Simulación QA'])
        ])->assertOk();
        $this->postJson('/4to/casos/'.$c->codigo.'/entregar')->assertOk();
        $r=$a->studentCases()->firstOrFail();
        $this->actingAs($u)->postJson('/docente/fichas/'.$r->id.'/evaluacion',[
            'criterios'=>array_fill(0,9,'si'),'notas'=>array_fill(0,9,''),'retroalimentacion'=>'QA histórica','finalizar'=>true
        ])->assertOk()->assertJsonPath('data.estado','finalizada');
        $e=\App\Models\CaseEvaluation::where('student_case_id',$r->id)->firstOrFail();
        $before=$e->getAttributes(); $record=$r->fresh()->getAttributes(); $assignment=$a->fresh()->getAttributes();
        $sections=\App\Models\CaseSection::where('student_case_id',$r->id)->orderBy('id')->get()->map(fn($x)=>$x->getAttributes())->all();
        $b=$this->createAssignment($u,$c,$this->nextPeriod());
        $this->assertSame($before,$e->fresh()->getAttributes()); $this->assertSame($record,$r->fresh()->getAttributes());
        $this->assertSame($assignment,$a->fresh()->getAttributes());
        $this->assertSame($sections,\App\Models\CaseSection::where('student_case_id',$r->id)->orderBy('id')->get()->map(fn($x)=>$x->getAttributes())->all());
        $this->assertDatabaseCount('case_evaluations',1); $this->assertSame(0,$b->studentCases()->count());
    }
    public function test_d04_started_assignment_cannot_be_deleted(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c); $r=$this->started($a);
        $before=$a->fresh()->getAttributes(); $record=$r->fresh()->getAttributes();
        $this->actingAs($u)->deleteJson('/docente/asignaciones/'.$a->id)->assertStatus(409);
        $this->assertSame($before,$a->fresh()->getAttributes()); $this->assertSame($record,$r->fresh()->getAttributes());
    }
    public function test_d05_foreign_assignment_cannot_be_deleted(): void {
        $u=$this->account(); $v=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c);
        $before=$a->fresh()->getAttributes();
        $this->actingAs($v)->deleteJson('/docente/asignaciones/'.$a->id)->assertForbidden();
        $this->assertSame($before,$a->fresh()->getAttributes());
    }
    public function test_d06_inactive_assignment_can_be_replaced_without_deleting_history(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c); $r=$this->started($a);
        $before=$r->fresh()->getAttributes();
        $this->actingAs($u)->putJson('/docente/asignaciones/'.$a->id,$this->payload($c,['estado'=>'Inactiva']))->assertOk();
        $this->assertSame('Inactiva',$a->fresh()->estado);
        $b=$this->createAssignment($u,$c);
        $this->assertNotSame($a->id,$b->id); $this->assertSame($before,$r->fresh()->getAttributes());
        $this->assertSame(0,$b->studentCases()->count()); $this->assertDatabaseCount('case_assignments',2);
    }
}
