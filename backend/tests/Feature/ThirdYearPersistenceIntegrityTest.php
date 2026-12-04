<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use Tests\TestCase;

class ThirdYearPersistenceIntegrityTest extends TestCase
{
    private const CODE = 'CAS-QA05-D';

    private function teacher(): User
    {
        $user = User::factory()->create([
            'activo' => true,
        ]);

        $user->assignRole('docente');

        return $user;
    }

    private function student(string $course = '3° D'): User
    {
        $user = User::factory()->create([
            'nivel_educativo' => '3_medio',
            'curso' => $course,
            'activo' => true,
        ]);

        $user->assignRole('estudiante');

        return $user;
    }

    private function assignment(
        ?int $duration = null,
        int $availableMinutes = 1440,
        string $course = '3.º Medio D'
    ): CaseAssignment {
        $teacher = $this->teacher();

        $case = ClinicalCase::create([
            'docente_id' => $teacher->id,
            'codigo' => self::CODE,
            'titulo' => 'Simulación controlada CESFAM',
            'descripcion' => 'Caso ficticio para pruebas automatizadas.',
            'nivel' => '3.º medio',
            'tipo' => 'Tarea',
            'estado' => 'Publicado',
            'servicio' => 'CESFAM',
            'duracion' => 90,
        ]);

        return CaseAssignment::create([
            'clinical_case_id' => $case->id,
            'docente_id' => $teacher->id,
            'nivel' => '3.º medio',
            'curso' => $course,
            'duracion_minutos' => $duration,
            'inicio' => now()->subMinutes(10),
            'termino' => now()->addMinutes($availableMinutes),
            'estado' => 'Activa',
        ]);
    }

    private function saveUrl(
        string $section = 'antecedentes-3ro'
    ): string {
        return '/3ro/casos/' . self::CODE
            . '/secciones/' . $section;
    }

    private function antecedentes(
        string $reason = 'Consulta educativa original.'
    ): array {
        return [
            'form' => [
                'motivo_consulta' => $reason,
                'observaciones' => 'Registro ficticio QA.',
                'tiene_patologias' => 'no_informado',
                'tiene_alergias' => 'no_informado',
                'tiene_medicamentos' => 'no_informado',
            ],
            'tables' => [
                'patologias' => [],
                'alergias' => [],
                'medicamentos' => [],
            ],
        ];
    }

    private function startRecord(
        CaseAssignment $assignment,
        User $student
    ): StudentCase {
        $this->actingAs($student)
            ->putJson(
                $this->saveUrl(),
                $this->antecedentes()
            )
            ->assertOk();

        return StudentCase::query()
            ->where('case_assignment_id', $assignment->id)
            ->where('estudiante_id', $student->id)
            ->firstOrFail();
    }

    private function snapshot(StudentCase $record): array
    {
        return $record->sections()->orderBy('id')->get()->map(fn ($s) => $s->getRawOriginal())->all();
    }

    public function test_d01_wrong_student_context_rejected(): void
    {
        $assignment = $this->assignment();
        $student = $this->student();
        $record = $this->startRecord($assignment, $student);
        $other = $this->student();
        $before = $this->snapshot($record);
        $this->putJson($this->saveUrl(), $this->antecedentes('Cambio indebido'), [
            'X-Ficha-Student-Id' => (string) $other->id,
            'X-Ficha-Assignment-Id' => (string) $assignment->id,
        ])->assertStatus(409);
        $this->assertSame($before, $this->snapshot($record));
    }

    public function test_d02_wrong_assignment_context_rejected(): void
    {
        $assignment = $this->assignment();
        $record = $this->startRecord($assignment, $this->student());
        $before = $this->snapshot($record);
        $this->putJson($this->saveUrl(), $this->antecedentes('Cambio indebido'), [
            'X-Ficha-Assignment-Id' => (string) ($assignment->id + 10000),
        ])->assertStatus(409);
        $this->assertSame($before, $this->snapshot($record));
    }

    public function test_d03_wrong_context_cannot_submit(): void
    {
        $assignment = $this->assignment();
        $record = $this->startRecord($assignment, $this->student());
        $this->putJson($this->saveUrl('citaciones-3ro'), ['form'=>['estado_citacion'=>'pendiente']])->assertOk();
        $this->postJson('/3ro/casos/'.self::CODE.'/entregar', [], [
            'X-Ficha-Assignment-Id' => (string) ($assignment->id + 10000),
        ])->assertStatus(409);
        $this->assertNull($record->fresh()->submitted_at);
    }

    public function test_d04_own_snapshot_restored(): void
    {
        $assignment = $this->assignment();
        $student = $this->student();
        $this->startRecord($assignment, $student);
        $this->get('/estudiante/3ro/antecedentes-3ro?caso='.self::CODE)->assertOk()
            ->assertViewHas('thirdYearContext', fn ($ctx) => $ctx['snapshot']['form']['motivo_consulta'] === 'Consulta educativa original.');
    }

    public function test_d05_other_student_snapshot_is_empty(): void
    {
        $assignment = $this->assignment();
        $record = $this->startRecord($assignment, $this->student());
        $before = $this->snapshot($record);
        $this->actingAs($this->student())->get('/estudiante/3ro/antecedentes-3ro?caso='.self::CODE)->assertOk()
            ->assertViewHas('thirdYearContext', fn ($ctx) => $ctx['snapshot'] === null);
        $this->assertSame($before, $this->snapshot($record));
    }

    public function test_d06_oversized_payload_rejected_without_changes(): void
    {
        $assignment = $this->assignment();
        $record = $this->startRecord($assignment, $this->student());
        $before = $this->snapshot($record);
        $original = $record->fresh()->getRawOriginal();
        $this->putJson($this->saveUrl(), $this->antecedentes(str_repeat('x', 524289)))->assertStatus(422);
        $this->assertSame($before, $this->snapshot($record));
        $this->assertSame($original, $record->fresh()->getRawOriginal());
    }

    public function test_d07_historical_detail_is_exact_and_readonly(): void
    {
        $assignment = $this->assignment();
        $record = $this->startRecord($assignment, $this->student());
        $record->update(['estado'=>'Entregada','submitted_at'=>now()]);
        $this->get('/estudiante/ficha/'.$record->id)->assertOk()
            ->assertViewHas('record', fn ($r) => $r->id === $record->id)
            ->assertViewHas('editable', false);
    }

    public function test_d08_foreign_historical_detail_rejected(): void
    {
        $assignment = $this->assignment();
        $record = $this->startRecord($assignment, $this->student());
        $this->actingAs($this->student())->get('/estudiante/ficha/'.$record->id)->assertNotFound();
    }
}
