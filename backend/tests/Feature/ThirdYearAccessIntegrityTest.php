<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use Tests\TestCase;

class ThirdYearAccessIntegrityTest extends TestCase
{
    private const CODE = 'CAS-QA05-A';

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

    public function test_a01_guest_cannot_save(): void
    {
        $this->assignment();
        $this->putJson($this->saveUrl(), $this->antecedentes())->assertUnauthorized();
        $this->assertDatabaseCount('student_cases', 0);
    }

    public function test_a02_teacher_cannot_save(): void
    {
        $this->assignment();
        $this->actingAs($this->teacher())->putJson($this->saveUrl(), $this->antecedentes())->assertForbidden();
        $this->assertDatabaseCount('student_cases', 0);
    }

    public function test_a03_fourth_year_cannot_save(): void
    {
        $this->assignment();
        $student = $this->student();
        $student->update(['nivel_educativo' => '4_medio', 'curso' => '4° C']);
        $this->actingAs($student)->putJson($this->saveUrl(), $this->antecedentes())->assertNotFound();
        $this->assertDatabaseCount('student_cases', 0);
    }

    public function test_a04_unknown_section_cannot_create_record(): void
    {
        $this->assignment();
        $this->actingAs($this->student())->putJson($this->saveUrl('abcde'), $this->antecedentes())->assertNotFound();
        $this->assertDatabaseCount('student_cases', 0);
    }

    public function test_a05_future_assignment_cannot_start(): void
    {
        $assignment = $this->assignment();
        $assignment->update(['inicio' => now()->addHour(), 'estado' => 'Programada']);
        $this->actingAs($this->student())->putJson($this->saveUrl(), $this->antecedentes())->assertStatus(409);
        $this->assertDatabaseCount('student_cases', 0);
    }

    public function test_a06_evening_student_can_save_own_assignment(): void
    {
        $assignment = $this->assignment(null, 1440, 'V3ro');
        $student = $this->student('V3ro');
        $record = $this->startRecord($assignment, $student);
        $this->assertSame($student->id, $record->estudiante_id);
        $this->assertDatabaseCount('case_sections', 1);
    }

    public function test_a07_missing_case_cannot_create_record(): void
    {
        $this->actingAs($this->student())->putJson('/3ro/casos/QA05-NO-EXISTE/secciones/antecedentes-3ro', $this->antecedentes())->assertNotFound();
        $this->assertDatabaseCount('student_cases', 0);
    }

    public function test_a08_inactive_student_cannot_save(): void
    {
        $this->assignment();
        $student = $this->student();
        $student->update(['activo' => false]);
        $this->actingAs($student)->putJson($this->saveUrl(), $this->antecedentes())->assertForbidden();
        $this->assertDatabaseCount('student_cases', 0);
    }
}
