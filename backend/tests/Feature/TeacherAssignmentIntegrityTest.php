<?php
namespace Tests\Feature;
use App\Models\{ClinicalCase, CaseAssignment, StudentCase, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class TeacherAssignmentIntegrityTest extends TestCase
{
    use RefreshDatabase;
    private function account(string $role='docente'): User {
        Role::findOrCreate($role,'web');
        $u=User::factory()->create(['activo'=>true]); $u->assignRole($role); return $u;
    }
    private function clinical(User $u,string $level='4.º medio',string $state='Publicado'): ClinicalCase {
        return ClinicalCase::create(['docente_id'=>$u->id,'codigo'=>'CAS-QAB-'.\Illuminate\Support\Str::random(16),'titulo'=>'QA B','descripcion'=>'Caso ficticio','nivel'=>$level,'tipo'=>'Tarea','estado'=>$state,'servicio'=>$level==='3.º medio'?'Atención primaria (CESFAM)':'Servicio de urgencias','duracion'=>90]);
    }
    private function payload(ClinicalCase $c,array $extra=[]): array {
        return array_replace(['codigo'=>$c->codigo,'nivel'=>$c->nivel,'curso'=>$c->nivel==='3.º medio'?'3.º Medio D':'4.º Medio C','inicio'=>now()->subHour()->format('Y-m-d\TH:i'),'termino'=>now()->addDay()->format('Y-m-d\TH:i'),'duracion'=>90,'estado'=>'Activa'], $extra);
    }
    private function createAssignment(User $u,ClinicalCase $c,array $extra=[]): CaseAssignment {
        $id=$this->actingAs($u)->postJson('/docente/asignaciones',$this->payload($c,$extra))->assertCreated()->json('data.id');
        return CaseAssignment::findOrFail($id);
    }
    public function test_b01_valid_course(): void {
        $u=$this->account(); $c=$this->clinical($u,'3.º medio');
        $a=$this->createAssignment($u,$c,['curso'=>'3.º Medio D']);
        $this->assertDatabaseHas('case_assignments',['id'=>$a->id,'clinical_case_id'=>$c->id,'docente_id'=>$u->id,'nivel'=>'3.º medio','curso'=>'3.º Medio D']);
    }
    public function test_b02_valid_course(): void {
        $u=$this->account(); $c=$this->clinical($u,'4.º medio');
        $a=$this->createAssignment($u,$c,['curso'=>'4.º Medio C']);
        $this->assertDatabaseHas('case_assignments',['id'=>$a->id,'clinical_case_id'=>$c->id,'docente_id'=>$u->id,'nivel'=>'4.º medio','curso'=>'4.º Medio C']);
    }
    public function test_b03_valid_course(): void {
        $u=$this->account(); $c=$this->clinical($u,'3.º medio');
        $a=$this->createAssignment($u,$c,['curso'=>'V3ro']);
        $this->assertDatabaseHas('case_assignments',['id'=>$a->id,'clinical_case_id'=>$c->id,'docente_id'=>$u->id,'nivel'=>'3.º medio','curso'=>'V3ro']);
    }
    public function test_b04_valid_course(): void {
        $u=$this->account(); $c=$this->clinical($u,'4.º medio');
        $a=$this->createAssignment($u,$c,['curso'=>'V4to']);
        $this->assertDatabaseHas('case_assignments',['id'=>$a->id,'clinical_case_id'=>$c->id,'docente_id'=>$u->id,'nivel'=>'4.º medio','curso'=>'V4to']);
    }
    public function test_b05_unknown_course(): void {
        $u=$this->account(); $c=$this->clinical($u,'4.º medio','Publicado');
        $this->actingAs($u)->postJson('/docente/asignaciones',$this->payload($c,['curso'=>'4.º Medio A']))->assertStatus(422);
        $this->assertDatabaseCount('case_assignments',0);
    }
    public function test_b06_wrong_course_level(): void {
        $u=$this->account(); $c=$this->clinical($u,'4.º medio','Publicado');
        $this->actingAs($u)->postJson('/docente/asignaciones',$this->payload($c,['curso'=>'V3ro']))->assertStatus(422);
        $this->assertDatabaseCount('case_assignments',0);
    }
    public function test_b07_unpublished_case(): void {
        $u=$this->account(); $c=$this->clinical($u,'4.º medio','Borrador');
        $this->actingAs($u)->postJson('/docente/asignaciones',$this->payload($c,[]))->assertStatus(404);
        $this->assertDatabaseCount('case_assignments',0);
    }
    public function test_b08_wrong_case_level(): void {
        $u=$this->account(); $c=$this->clinical($u,'4.º medio','Publicado');
        $this->actingAs($u)->postJson('/docente/asignaciones',$this->payload($c,['nivel'=>'3.º medio','curso'=>'3.º Medio D']))->assertStatus(404);
        $this->assertDatabaseCount('case_assignments',0);
    }
    public function test_b09_invalid_period(): void {
        $u=$this->account(); $c=$this->clinical($u,'4.º medio','Publicado');
        $this->actingAs($u)->postJson('/docente/asignaciones',$this->payload($c,['termino'=>now()->subDay()->format('Y-m-d\TH:i')]))->assertStatus(422);
        $this->assertDatabaseCount('case_assignments',0);
    }
    public function test_b10_overlap_rejected(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c);
        $this->postJson('/docente/asignaciones',$this->payload($c))->assertUnprocessable()->assertJsonValidationErrors('curso');
        $this->assertDatabaseCount('case_assignments',1);
    }
    public function test_b11_course_normalization(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c,['curso'=>' 4.º Medio C ']);
        $this->assertSame('4.º Medio C',$a->curso);
        $this->postJson('/docente/asignaciones',$this->payload($c))->assertUnprocessable();
        $this->assertDatabaseCount('case_assignments',1);
    }
    public function test_b12_custom_duration(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c,['duracion'=>35]);
        $this->assertSame(35,$a->effectiveDuration()); $this->assertSame(35,$a->duracion_minutos);
        $this->assertEquals(90,$c->fresh()->duracion);
    }
    public function test_b13_assignment_listing_is_shared_with_delete_permissions(): void {
        $u=$this->account(); $v=$this->account(); $c=$this->clinical($u);
        $a=$this->createAssignment($u,$c); $b=$this->createAssignment($v,$c,['curso'=>'4.º Medio G']);
        foreach ([[$u,$a],[$v,$b]] as [$teacher,$own]) {
            $rows=collect($this->actingAs($teacher)->getJson('/docente/asignaciones/datos')->assertOk()->assertJsonCount(2,'data')->json('data'))->keyBy('id');
            $this->assertTrue($rows[$own->id]['puedeEliminar']);
            $this->assertFalse($rows[$own->id===$a->id?$b->id:$a->id]['puedeEliminar']);
        }
    }
    public function test_b14_owner_can_edit(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c);
        $this->putJson('/docente/asignaciones/'.$a->id,$this->payload($c,['duracion'=>45]))->assertOk();
        $this->assertSame(45,$a->fresh()->effectiveDuration()); $this->assertDatabaseCount('case_assignments',1);
    }
    public function test_b15_shared_edit_preserves_creator(): void {
        $u=$this->account(); $v=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c); $before=$a->fresh()->getAttributes();
        $this->actingAs($v)->putJson('/docente/asignaciones/'.$a->id,$this->payload($c,['duracion'=>45]))->assertOk();
        $this->assertSame(45,$a->fresh()->effectiveDuration());
        $this->assertSame($u->id,$a->fresh()->docente_id);
        $this->deleteJson('/docente/asignaciones/'.$a->id)->assertForbidden();
    }
    public function test_b16_started_record_protects_assignment(): void {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->createAssignment($u,$c); $student=$this->account('estudiante');
        $r=StudentCase::create(['case_assignment_id'=>$a->id,'estudiante_id'=>$student->id,'started_at'=>now(),'estado'=>'En desarrollo']);
        $before=$a->fresh()->getAttributes(); $recordBefore=$r->fresh()->getAttributes();
        foreach ([['duracion'=>45],['curso'=>'4.º Medio G']] as $change) {
            $this->actingAs($u)->putJson('/docente/asignaciones/'.$a->id,$this->payload($c,$change))->assertUnprocessable();
            $this->assertSame($before,$a->fresh()->getAttributes()); $this->assertSame($recordBefore,$r->fresh()->getAttributes());
        }
    }
}
