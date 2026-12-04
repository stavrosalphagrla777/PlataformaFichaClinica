<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use Tests\TestCase;

class ThirdYearSegmentaryIntegrityTest extends TestCase
{
    private const CODE = 'CAS-QA05-E';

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

    private function fixedCase(CaseAssignment $assignment): array
    {
        $fixed = ['cabeza_cuello' => 'Hallazgo docente A', 'torax_abdomen' => 'Hallazgo docente B', 'extremidades_piel' => 'Hallazgo docente C', 'neurologico' => 'Hallazgo docente D'];
        $assignment->clinicalCase->update(['segmentario' => $fixed]);
        return $fixed;
    }

    public function test_e01_fixed_findings_render_from_case(): void
    {
        $assignment = $this->assignment();
        $fixed = $this->fixedCase($assignment);
        $record = $this->startRecord($assignment, $this->student());
        $this->get('/estudiante/3ro/examen-fisico-3ro?caso='.self::CODE.'&ficha='.$record->id)
            ->assertOk()->assertViewHas('segmentario', $fixed);
    }

    public function test_e02_forged_flat_findings_not_persisted(): void
    {
        $assignment = $this->assignment();
        $fixed = $this->fixedCase($assignment);
        $record = $this->startRecord($assignment, $this->student());
        $this->putJson($this->saveUrl('examen-fisico-3ro'), ['form' => array_fill_keys(array_keys($fixed), 'Alterado') + ['interpretacion_clinica' => 'Interpretacion QA'], 'tables' => []])->assertOk();
        $this->assertSame($fixed, $assignment->clinicalCase->fresh()->segmentario);
        $payload = json_decode($record->sections()->where('clave', 'examen-fisico-3ro')->firstOrFail()->payload, true);
        $this->assertSame('Interpretacion QA', $payload['form']['interpretacion_clinica']);
        foreach (array_keys($fixed) as $key) { $this->assertArrayNotHasKey($key, $payload['form']); }
    }

    public function test_e03_forged_nested_findings_not_persisted(): void
    {
        $assignment = $this->assignment();
        $fixed = $this->fixedCase($assignment);
        $record = $this->startRecord($assignment, $this->student());
        $this->putJson($this->saveUrl('examen-fisico-3ro'), ['form' => ['segmentario' => ['neurologico' => 'Alterado'], 'interpretacion_clinica' => 'Interpretacion QA'], 'tables' => ['segmentario' => [['neurologico' => 'Alterado']]]])->assertOk();
        $this->assertSame($fixed, $assignment->clinicalCase->fresh()->segmentario);
        $payload = json_decode($record->sections()->where('clave', 'examen-fisico-3ro')->firstOrFail()->payload, true);
        $this->assertArrayNotHasKey('segmentario', $payload['form']);
        $this->assertArrayNotHasKey('segmentario', $payload['tables']);
    }

    public function test_e04_valid_interpretation_persists(): void
    {
        $assignment = $this->assignment();
        $fixed = $this->fixedCase($assignment);
        $record = $this->startRecord($assignment, $this->student());
        $this->putJson($this->saveUrl('examen-fisico-3ro'), ['form' => ['interpretacion_clinica' => 'Interpretacion QA', 'eva_habilitada' => false, 'eva' => null], 'tables' => []])->assertOk();
        $this->get('/estudiante/3ro/examen-fisico-3ro?caso='.self::CODE.'&ficha='.$record->id)->assertOk()->assertViewHas('segmentario', $fixed)->assertViewHas('thirdYearContext', fn ($ctx) => $ctx['snapshot']['form']['interpretacion_clinica'] === 'Interpretacion QA');
    }
}
