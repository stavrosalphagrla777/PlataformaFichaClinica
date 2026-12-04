<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use Tests\TestCase;

class ThirdYearHistoricalIntegrityTest extends TestCase
{
    private const CODE = 'CAS-QA05-H';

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

    private function renewed(): array
    {
        $assignment = $this->assignment();
        $student = $this->student();
        $old = $this->startRecord($assignment, $student);
        $old->update(['estado' => 'Entregada', 'submitted_at' => now()]);
        $new = $assignment->replicate();
        $new->inicio = now()->subMinute();
        $new->save();
        $current = $this->startRecord($new, $student);
        $this->putJson($this->saveUrl(), $this->antecedentes('Registro renovado'))->assertOk();
        return [$old, $current];
    }

    private function sectionUrl(StudentCase $record, string $section = 'antecedentes-3ro'): string
    {
        return '/estudiante/3ro/'.$section.'?caso='.self::CODE.'&ficha='.$record->id;
    }

    public function test_d12_historical_snapshot_is_exact(): void
    {
        [$old, $current] = $this->renewed();
        $this->get($this->sectionUrl($old))->assertOk()
            ->assertViewHas('thirdYearContext', fn ($ctx) => $ctx['assignment_id'] === $old->case_assignment_id && $ctx['snapshot']['form']['motivo_consulta'] === 'Consulta educativa original.' && $ctx['editable'] === false);
    }

    public function test_d13_renewed_snapshot_remains_editable(): void
    {
        [$old, $current] = $this->renewed();
        $this->get($this->sectionUrl($current))->assertOk()
            ->assertViewHas('thirdYearContext', fn ($ctx) => $ctx['assignment_id'] === $current->case_assignment_id && $ctx['snapshot']['form']['motivo_consulta'] === 'Registro renovado' && $ctx['editable'] === true);
    }

    public function test_d14_foreign_section_id_rejected(): void
    {
        $assignment = $this->assignment();
        $old = $this->startRecord($assignment, $this->student());
        $this->actingAs($this->student())->get($this->sectionUrl($old))->assertNotFound();
    }

    public function test_d15_unknown_section_record_id_rejected(): void
    {
        $assignment = $this->assignment();
        $old = $this->startRecord($assignment, $this->student());
        $this->get('/estudiante/3ro/antecedentes-3ro?caso='.self::CODE.'&ficha='.($old->id+10000))->assertNotFound();
    }

    public function test_d16_detail_links_preserve_record(): void
    {
        [$old, $current] = $this->renewed();
        $response = $this->get('/estudiante/ficha/'.$old->id)->assertOk();
        foreach (array_keys(\App\Support\ThirdYear::SECTIONS) as $section) {
            $response->assertSee($this->sectionUrl($old, $section));
        }
    }

    public function test_d17_historical_section_links_preserve_record(): void
    {
        [$old, $current] = $this->renewed();
        foreach (array_keys(\App\Support\ThirdYear::SECTIONS) as $section) {
            $response = $this->get($this->sectionUrl($old, $section))->assertOk();
            foreach (array_keys(\App\Support\ThirdYear::SECTIONS) as $target) {
                $response->assertSee($this->sectionUrl($old, $target));
            }
        }
    }
}
