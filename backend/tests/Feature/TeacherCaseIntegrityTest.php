<?php
namespace Tests\Feature;

use App\Models\{AuditEvent, ClinicalCase, CaseAssignment, StudentCase, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeacherCaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private function account(string $role = 'docente'): User
    {
        Role::findOrCreate($role, 'web');
        $u = User::factory()->create(['activo'=>true]);
        $u->assignRole($role);
        return $u;
    }

    private function payload(string $level = '4.º medio'): array
    {
        return ['titulo'=>'Simulación QA03','descripcion'=>'Caso ficticio de prueba',
            'nivel'=>$level,'tipo'=>'Tarea','estado'=>'Publicado','duracion'=>90,
            'servicio'=>$level === '3.º medio' ? 'Atención primaria (CESFAM)' : 'Servicio de urgencias'];
    }

    private function clinical(User $u): ClinicalCase
    {
        $id=$this->actingAs($u)->postJson('/docente/casos',$this->payload())->assertCreated()->json('data.id');
        return ClinicalCase::findOrFail($id);
    }

    private function assignment(ClinicalCase $c): CaseAssignment
    {
        return CaseAssignment::create(['clinical_case_id'=>$c->id,'docente_id'=>$c->docente_id,
            'nivel'=>$c->nivel,'curso'=>'4.º Medio C','inicio'=>now()->subHour(),
            'termino'=>now()->addDay(),'estado'=>'Activa']);
    }

    public function test_a01_generated_codes_for_both_levels(): void
    {
        $u=$this->account(); $codes=[];
        foreach (['3.º medio','4.º medio','4.º medio'] as $level) {
            $r=$this->actingAs($u)->postJson('/docente/casos',$this->payload($level))->assertCreated();
            $code=$r->json('data.codigo');
            $this->assertMatchesRegularExpression('/^CAS-\\d+(?:-\\d+)?$/',$code);
            $this->assertDatabaseHas('clinical_cases',['id'=>$r->json('data.id'),'codigo'=>$code,'nivel'=>$level,'docente_id'=>$u->id]);
            $codes[]=$code;
        }
        $this->assertCount(3,array_unique($codes));
    }

    public function test_a02_client_code_and_author_are_ignored(): void
    {
        $u=$this->account(); $other=$this->account();
        $r=$this->actingAs($u)->postJson('/docente/casos',$this->payload()+['codigo'=>'FORGED','docente_id'=>$other->id])->assertCreated();
        $this->assertNotSame('FORGED',$r->json('data.codigo'));
        $this->assertDatabaseHas('clinical_cases',['id'=>$r->json('data.id'),'docente_id'=>$u->id]);
    }

    public function test_a03_generated_case_is_visible_in_catalog(): void
    {
        $u=$this->account(); $c=$this->clinical($u);
        $this->get('/docente/casos')->assertOk()->assertSee($c->codigo)->assertSee($c->titulo);
    }

    public function test_a04_catalog_flags_for_two_teachers(): void
    {
        $a=$this->account(); $b=$this->account(); $ca=$this->clinical($a); $cb=$this->clinical($b);
        foreach ([[$a,$ca,$cb],[$b,$cb,$ca]] as [$u,$own,$foreign]) {
            $this->actingAs($u)->get('/docente/casos')->assertOk()->assertViewHas('casos',function($rows) use($own,$foreign,$u){
                $rows=collect($rows)->keyBy('id');
                return $rows->has($own->id) && $rows->has($foreign->id)
                    && $rows[$own->id]['creadoPorMi'] === true && $rows[$own->id]['puedeEliminar'] === true
                    && $rows[$foreign->id]['creadoPorMi'] === false && $rows[$foreign->id]['puedeEliminar'] === false
                    && $rows[$own->id]['creadoPor'] === $u->name;
            });
        }
    }

    public function test_a05_foreign_case_deletion_is_forbidden(): void
    {
        $a=$this->account(); $b=$this->account(); $c=$this->clinical($a); $before=$c->fresh()->getAttributes();
        $this->actingAs($b)->deleteJson('/docente/casos/'.$c->id)->assertForbidden();
        $this->assertSame($before,$c->fresh()->getAttributes());
        $this->assertDatabaseMissing('audit_events',['action'=>'eliminar_caso','actor_id'=>$b->id]);
    }

    public function test_a06_owner_deletion_removes_case(): void
    {
        $u=$this->account(); $c=$this->clinical($u);
        $this->deleteJson('/docente/casos/'.$c->id)->assertOk();
        $this->assertDatabaseMissing('clinical_cases',['id'=>$c->id]);
        $this->assertDatabaseHas('audit_events',['action'=>'eliminar_caso','actor_id'=>$u->id]);
    }

    public function test_a07_unused_assignments_are_removed_with_case(): void
    {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->assignment($c);
        $this->deleteJson('/docente/casos/'.$c->id)->assertOk();
        $this->assertDatabaseMissing('clinical_cases',['id'=>$c->id]);
        $this->assertDatabaseMissing('case_assignments',['id'=>$a->id]);
    }

    public function test_a08_started_record_protects_case(): void
    {
        $u=$this->account(); $c=$this->clinical($u); $a=$this->assignment($c); $s=$this->account('estudiante');
        $r=StudentCase::create(['case_assignment_id'=>$a->id,'estudiante_id'=>$s->id,'started_at'=>now(),'estado'=>'En desarrollo']);
        $before=$r->fresh()->getAttributes();
        $this->actingAs($u)->deleteJson('/docente/casos/'.$c->id)->assertUnprocessable()->assertJsonValidationErrors('caso');
        $this->assertDatabaseHas('clinical_cases',['id'=>$c->id]);
        $this->assertDatabaseHas('case_assignments',['id'=>$a->id]);
        $this->assertSame($before,$r->fresh()->getAttributes());
        $this->assertDatabaseMissing('audit_events',['action'=>'eliminar_caso']);
    }

    public function test_a09_invalid_case_does_not_persist(): void
    {
        $u=$this->account();
        $this->actingAs($u)->postJson('/docente/casos',array_replace($this->payload(),['duracion'=>0,'titulo'=>'']))->assertUnprocessable()->assertJsonValidationErrors(['duracion','titulo']);
        $this->assertDatabaseCount('clinical_cases',0);
        $this->assertDatabaseMissing('audit_events',['action'=>'crear_caso']);
    }

    public function test_a10_student_cannot_create_or_delete_cases(): void
    {
        $u=$this->account(); $c=$this->clinical($u); $s=$this->account('estudiante');
        $this->actingAs($s)->postJson('/docente/casos',$this->payload())->assertForbidden();
        $this->deleteJson('/docente/casos/'.$c->id)->assertForbidden();
        $this->assertDatabaseCount('clinical_cases',1);
        $this->assertDatabaseHas('clinical_cases',['id'=>$c->id]);
    }

    public function test_a11_third_year_requires_cesfam(): void
    {
        $u=$this->account();
        $this->actingAs($u)->postJson('/docente/casos',array_replace($this->payload('3.º medio'),['servicio'=>'Servicio de urgencias']))->assertUnprocessable();
        $this->assertDatabaseCount('clinical_cases',0);
    }

    public function test_a12_fourth_year_requires_urgency(): void
    {
        $u=$this->account();
        $this->actingAs($u)->postJson('/docente/casos',array_replace($this->payload(),['servicio'=>'Atención primaria (CESFAM)']))->assertUnprocessable();
        $this->assertDatabaseCount('clinical_cases',0);
    }

    public function test_a13_owner_cannot_delete_case_with_foreign_assignment(): void
    {
        $owner = $this->account(); $other = $this->account();
        $case = $this->clinical($owner);
        $foreign = $this->assignment($case);
        $foreign->update(['docente_id' => $other->id]);
        $this->actingAs($owner)->deleteJson('/docente/casos/'.$case->id)->assertForbidden();
        $this->assertDatabaseHas('clinical_cases', ['id' => $case->id]);
        $this->assertDatabaseHas('case_assignments', ['id' => $foreign->id, 'docente_id' => $other->id]);
    }

    public function test_a14_mixed_assignments_prevent_case_deletion(): void
    {
        $owner = $this->account(); $other = $this->account();
        $case = $this->clinical($owner);
        $own = $this->assignment($case);
        $foreign = $this->assignment($case);
        $foreign->update(['docente_id' => $other->id, 'curso' => 'V4to']);
        $this->actingAs($owner)->deleteJson('/docente/casos/'.$case->id)->assertForbidden();
        $this->assertDatabaseHas('clinical_cases', ['id' => $case->id]);
        $this->assertDatabaseHas('case_assignments', ['id' => $own->id, 'docente_id' => $owner->id]);
        $this->assertDatabaseHas('case_assignments', ['id' => $foreign->id, 'docente_id' => $other->id]);
    }

    public function test_a15_catalog_disables_deletion_with_foreign_assignment(): void
    {
        $owner = $this->account(); $other = $this->account();
        $case = $this->clinical($owner);
        $this->assignment($case)->update(['docente_id' => $other->id]);
        $this->actingAs($owner)->get('/docente/casos')->assertOk()
            ->assertViewHas('casos', function ($rows) use ($case) {
                $row = collect($rows)->firstWhere('id', $case->id);
                return $row !== null && $row['creadoPorMi'] === true && $row['puedeEliminar'] === false;
            });
    }

    public function test_a16_catalog_disables_deletion_with_started_record(): void
    {
        $owner = $this->account(); $student = $this->account('estudiante');
        $case = $this->clinical($owner); $assignment = $this->assignment($case);
        StudentCase::create(['case_assignment_id' => $assignment->id, 'estudiante_id' => $student->id,
            'started_at' => now(), 'estado' => 'En desarrollo']);
        $this->actingAs($owner)->get('/docente/casos')->assertOk()
            ->assertViewHas('casos', function ($rows) use ($case) {
                $row = collect($rows)->firstWhere('id', $case->id);
                return $row !== null && $row['creadoPorMi'] === true && $row['puedeEliminar'] === false;
            });
    }

    public function test_a17_rejected_deletion_preserves_all_records(): void
    {
        $owner = $this->account(); $other = $this->account(); $student = $this->account('estudiante');
        $case = $this->clinical($owner); $own = $this->assignment($case);
        $foreign = $this->assignment($case);
        $foreign->update(['docente_id' => $other->id, 'curso' => 'V4to']);
        $record = StudentCase::create(['case_assignment_id' => $foreign->id, 'estudiante_id' => $student->id,
            'started_at' => now(), 'estado' => 'En desarrollo']);
        $models = [$case, $own, $foreign, $record];
        $before = array_map(fn ($model) => $model->fresh()->getAttributes(), $models);
        $this->actingAs($owner)->deleteJson('/docente/casos/'.$case->id)->assertForbidden();
        foreach ($models as $i => $model) {
            $this->assertNotNull($model->fresh());
            $this->assertSame($before[$i], $model->fresh()->getAttributes());
        }
    }

    public function test_a18_rejected_deletion_does_not_log_success(): void
    {
        $owner = $this->account(); $other = $this->account();
        $case = $this->clinical($owner);
        $this->assignment($case)->update(['docente_id' => $other->id]);
        $this->actingAs($owner)->deleteJson('/docente/casos/'.$case->id)->assertForbidden();
        $this->assertDatabaseMissing('audit_events', ['action' => 'eliminar_caso']);
        $this->assertDatabaseMissing('audit_events', ['action' => 'eliminar_asignacion']);
    }
}
