<?php
namespace Tests\Feature;
use App\Models\{ClinicalCase, CaseAssignment, EvaluationRubric, StudentCase, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
class TeacherRubricIntegrityTest extends TestCase
{
    use RefreshDatabase;
    private function account(string $role='docente'): User {
        Role::findOrCreate($role,'web');
        $u=User::factory()->create(['activo'=>true]); $u->assignRole($role); return $u;
    }
    private function payload(string $level='4.º medio'): array {
        return ['nombre'=>'Pauta QA C','nivel'=>$level,'titulos'=>array_map(fn($i)=>'Criterio '.$i,range(1,9)), 'descripciones'=>array_map(fn($i)=>'Descripcion '.$i,range(1,9))];
    }
    private function rubric(User $u,string $level='4.º medio'): EvaluationRubric {
        $p=$this->payload($level);
        return EvaluationRubric::create(['docente_id'=>$u->id,'nombre'=>$p['nombre'],'nivel'=>$level,'criterios'=>array_map(null,$p['titulos'],$p['descripciones'])]);
    }
    private function clinical(User $u): ClinicalCase {
        return ClinicalCase::create(['docente_id'=>$u->id,'codigo'=>'CAS-QAC-'.\Illuminate\Support\Str::random(12),'titulo'=>'QA C','descripcion'=>'Caso ficticio','nivel'=>'4.º medio','tipo'=>'Tarea','estado'=>'Publicado','servicio'=>'Servicio de urgencias','duracion'=>90]);
    }
    private function assignment(ClinicalCase $c,array $extra=[]): array {
        return array_replace(['codigo'=>$c->codigo,'nivel'=>$c->nivel,'curso'=>'4.º Medio C','inicio'=>now()->subHour()->format('Y-m-d\TH:i'),'termino'=>now()->addDay()->format('Y-m-d\TH:i'),'duracion'=>90,'estado'=>'Activa'],$extra);
    }
    public function test_c01_create_nine_criteria_both_levels(): void {
        $u=$this->account();
        foreach (['3.º medio','4.º medio'] as $level) {
            $p=$this->payload($level);
            $response=$this->actingAs($u)->post('/docente/rubricas',$p);
            $r=EvaluationRubric::where('nivel',$level)->sole();
            $response->assertRedirect('/docente/rubricas/'.$r->id);
            $this->assertSame($u->id,$r->docente_id);
            $this->assertSame(array_map(null,$p['titulos'],$p['descripciones']),$r->criterios);
        }
    }
    public function test_c02_reject_eight_or_ten_criteria(): void {
        $u=$this->account();
        foreach ([8,10] as $n) {
            $p=$this->payload(); $p['titulos']=array_fill(0,$n,'Titulo'); $p['descripciones']=array_fill(0,$n,'Descripcion');
            $this->actingAs($u)->postJson('/docente/rubricas',$p)->assertUnprocessable();
        }
        $this->assertDatabaseCount('evaluation_rubrics',0);
    }
    public function test_c03_reject_invalid_level(): void {
        $this->actingAs($this->account())->postJson('/docente/rubricas',$this->payload('2.º medio'))->assertUnprocessable()->assertJsonValidationErrors('nivel');
        $this->assertDatabaseCount('evaluation_rubrics',0);
    }
    public function test_c04_reject_blank_title(): void {
        $p=$this->payload(); $p['titulos'][4]='   ';
        $this->actingAs($this->account())->postJson('/docente/rubricas',$p)->assertUnprocessable()->assertJsonValidationErrors('titulos.4');
        $this->assertDatabaseCount('evaluation_rubrics',0);
    }
    public function test_c05_catalog_shared_cases(): void {
        $u=$this->account(); $v=$this->account(); $r=$this->rubric($v); $own=$this->clinical($u); $other=$this->clinical($v);
        $response=$this->actingAs($u)->get('/docente/rubricas')->assertOk();
        $this->assertTrue($response->viewData('rubrics')->contains('id',$r->id));
        $this->assertTrue($response->viewData('cases')->contains('id',$own->id));
        $this->assertTrue($response->viewData('cases')->contains('id',$other->id));
    }
    public function test_c06_custom_detail_exact(): void {
        $u=$this->account(); $r=$this->rubric($u);
        $this->actingAs($u)->get('/docente/rubricas/'.$r->id)->assertOk()->assertViewHas('nombre',$r->nombre)->assertViewHas('nivel',$r->nivel)->assertViewHas('criterios',$r->criterios)->assertViewHas('autor',$u->name);
    }
    public function test_c07_default_details_both_levels(): void {
        $u=$this->account();
        foreach (['tercero'=>'3.º medio','cuarto'=>'4.º medio'] as $slug=>$level) {
            $res=$this->actingAs($u)->get('/docente/rubricas/predeterminada/'.$slug)->assertOk()->assertViewHas('nivel',$level);
            $this->assertCount(9,$res->viewData('criterios'));
        }
    }
    private function checkPdf(string $url): void {
        $res=$this->get($url)->assertOk()->assertHeader('Content-Type','application/pdf')->assertHeader('X-Content-Type-Options','nosniff');
        $this->assertStringContainsString('attachment',$res->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store',$res->headers->get('Cache-Control'));
        $this->assertStringStartsWith('%PDF-',$res->getContent());
        $this->assertStringEndsWith('%%EOF',trim($res->getContent()));
        $this->assertGreaterThan(2000,strlen($res->getContent()));
    }
    public function test_c08_custom_pdf(): void {
        $u=$this->account(); $r=$this->rubric($u); $this->actingAs($u); $this->checkPdf('/docente/rubricas/'.$r->id.'/pdf');
    }
    public function test_c09_default_pdf_both_levels(): void {
        $this->actingAs($this->account()); foreach (['tercero','cuarto'] as $slug) $this->checkPdf('/docente/rubricas/predeterminada/'.$slug.'/pdf');
    }
    public function test_c10_invalid_default_slug(): void {
        $this->actingAs($this->account())->get('/docente/rubricas/predeterminada/invalido')->assertNotFound();
        $this->get('/docente/rubricas/predeterminada/invalido/pdf')->assertNotFound();
    }
    public function test_c11_student_cannot_manage_catalog(): void {
        $u=$this->account(); $r=$this->rubric($u); $c=$this->clinical($u); $this->actingAs($this->account('estudiante'));
        $this->getJson('/docente/rubricas')->assertForbidden();
        $this->postJson('/docente/rubricas',$this->payload())->assertForbidden();
        $this->getJson('/docente/rubricas/'.$r->id.'/pdf')->assertForbidden();
        $this->postJson('/docente/rubricas/casos/'.$c->id,['rubric_id'=>$r->id])->assertForbidden();
        $this->assertDatabaseCount('evaluation_rubrics',1);
    }
    public function test_c12_any_teacher_assigns_shared_rubric(): void {
        $u=$this->account(); $v=$this->account(); $c=$this->clinical($u); $r=$this->rubric($v);
        $this->actingAs($v)->post('/docente/rubricas/casos/'.$c->id,['rubric_id'=>$r->id])->assertRedirect();
        $this->assertSame($r->id,$c->fresh()->rubric_id);
        $this->actingAs($u)->post('/docente/rubricas/casos/'.$c->id,['rubric_id'=>$r->id])->assertRedirect();
        $this->assertSame($r->id,$c->fresh()->rubric_id);
    }
    public function test_c13_assignment_rejects_wrong_level_rubric(): void {
        $u=$this->account(); $c=$this->clinical($u); $r=$this->rubric($u,'3.º medio');
        $this->actingAs($u)->postJson('/docente/asignaciones',$this->assignment($c,['rubric_id'=>$r->id]))->assertUnprocessable()->assertJsonValidationErrors('rubric_id');
        $this->assertDatabaseCount('case_assignments',0);
    }
    public function test_c14_assignment_rubric_persists_and_cannot_change_after_start(): void {
        $u=$this->account(); $c=$this->clinical($u); $r=$this->rubric($u); $other=$this->rubric($u);
        $p=$this->assignment($c,['rubric_id'=>$r->id]);
        $id=$this->actingAs($u)->postJson('/docente/asignaciones',$p)->assertCreated()->json('data.id');
        $a=CaseAssignment::findOrFail($id); $this->assertSame($r->id,$a->rubric_id);
        $s=$this->account('estudiante'); $record=StudentCase::create(['case_assignment_id'=>$id,'estudiante_id'=>$s->id,'started_at'=>now(),'estado'=>'En desarrollo']);
        $before=$a->fresh()->getAttributes(); $recordBefore=$record->fresh()->getAttributes();
        $this->actingAs($u)->putJson('/docente/asignaciones/'.$id,array_replace($p,['rubric_id'=>$other->id]))->assertUnprocessable()->assertJsonValidationErrors('rubric_id');
        $this->assertSame($before,$a->fresh()->getAttributes()); $this->assertSame($recordBefore,$record->fresh()->getAttributes());
    }
    public function test_student_can_download_assigned_rubric_at_each_level_and_shift(): void {
        $teacher=$this->account();
        foreach (['3.º Medio D','V3ro','4.º Medio C','V4to'] as $course) {
            $third=str_contains($course,'3');
            $level=$third?'3.º medio':'4.º medio';
            $case=$this->clinical($teacher);
            $case->update(['nivel'=>$level,'servicio'=>$third?'Atención primaria (CESFAM)':'Servicio de urgencias']);
            $caseRubric=$this->rubric($teacher,$level);
            $caseRubric->update(['nombre'=>'Pauta caso QA']);
            $case->update(['rubric_id'=>$caseRubric->id]);
            $specific=$this->rubric($teacher,$level);
            $specific->update(['nombre'=>'Pauta asignacion QA']);
            $assignment=CaseAssignment::create(['clinical_case_id'=>$case->id,'docente_id'=>$teacher->id,'nivel'=>$level,'curso'=>$course,'inicio'=>now()->subHour(),'termino'=>now()->addDay(),'estado'=>'Activa','rubric_id'=>$specific->id]);
            $student=$this->account('estudiante');
            $student->update(['nivel_educativo'=>$third?'3_medio':'4_medio','curso'=>$course]);
            $url=route('estudiante.rubrica.pdf',$assignment);
            $this->actingAs($student)->get(route('preview.estudiante.caso',$case->codigo))->assertOk()->assertSee('Descargar rúbrica')->assertSee($url);
            $this->checkPdf($url);
            $this->get($url)->assertSee('Pauta asignacion QA',false);
            $assignment->update(['rubric_id'=>null]);
            $this->get($url)->assertSee('Pauta caso QA',false);
            $case->update(['rubric_id'=>null]);
            $this->checkPdf($url);
            $record=StudentCase::create(['case_assignment_id'=>$assignment->id,'estudiante_id'=>$student->id,'started_at'=>now()->subMinutes(5),'submitted_at'=>now(),'estado'=>'Entregada']);
            $assignment->update(['estado'=>'Inactiva']);
            $this->get(route('estudiante.ficha',$record))->assertOk()->assertSee($url);
            $this->checkPdf($url);
            $peer=$this->account('estudiante');
            $peer->update(['nivel_educativo'=>$third?'3_medio':'4_medio','curso'=>$course]);
            $this->actingAs($peer)->get($url)->assertNotFound();
            $peer->update(['curso'=>$third?'3.º Medio F':'4.º Medio G']);
            $this->get($url)->assertForbidden();
        }
    }
}
