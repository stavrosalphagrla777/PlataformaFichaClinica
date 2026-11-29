<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\CaseSection;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use App\Support\FourthYear;
use Tests\TestCase;

class ThirdYearDeliveryTest extends TestCase
{
    private const CODE = 'CAS-INTEGRACION-3';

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

    private function submitUrl(): string
    {
        return '/3ro/casos/' . self::CODE . '/entregar';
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

    private function citaciones(): array
    {
        return [
            'form' => [
                'fecha_hora' => now()
                    ->addDays(7)
                    ->format('Y-m-d\TH:i'),
                'tipo_control' => 'Control preventivo QA',
                'periodicidad' => 'Cada 6 meses',
                'estado_citacion' => 'pendiente',
                'indicaciones' => 'Indicaciones simuladas.',
                'educacion_paciente' => 'Educación simulada.',
                'educacion_confirmada' => false,
            ],
            'tables' => [],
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

    private function prepareSubmission(User $student): void
    {
        $this->actingAs($student)
            ->putJson(
                $this->saveUrl('citaciones-3ro'),
                $this->citaciones()
            )
            ->assertOk();
    }

    private function snapshot(StudentCase $record): array
    {
        $fresh = $record->fresh();

        return [
            'record' => $fresh->getRawOriginal(),
            'sections' => $fresh->sections()
                ->orderBy('id')
                ->get()
                ->map(
                    fn (CaseSection $section) =>
                        $section->getRawOriginal()
                )
                ->all(),
            'record_count' => StudentCase::count(),
            'section_count' => CaseSection::count(),
        ];
    }

    private function assertUnchanged(
        StudentCase $record,
        array $before
    ): void {
        $this->assertSame(
            $before,
            $this->snapshot($record),
            'Una solicitud rechazada alteró los registros.'
        );
    }

    // BE-01: Guardado válido y actualización sin duplicados.

    public function test_student_can_save_and_update_within_deadline(): void
    {
        $assignment = $this->assignment();
        $student = $this->student();

        $record = $this->startRecord(
            $assignment,
            $student
        );

        $this->assertSame(
            'En desarrollo',
            $record->estado
        );

        $this->assertNull($record->submitted_at);

        $section = $record->sections()
            ->where('clave', 'antecedentes-3ro')
            ->firstOrFail();

        $this->assertSame(
            'ficha-tp-3ro:' . self::CODE . ':antecedentes-3ro',
            $section->storage_key
        );

        $this->assertSame('local', $section->storage_type);

        $updated = $this->antecedentes(
            'Consulta educativa actualizada.'
        );

        $this->actingAs($student)
            ->putJson($this->saveUrl(), $updated)
            ->assertOk();

        $this->assertSame(
            $updated,
            json_decode($section->fresh()->payload, true)
        );

        $this->assertDatabaseCount('student_cases', 1);
        $this->assertDatabaseCount('case_sections', 1);
    }

    // BE-02 y BE-10: Vencimiento individual e integridad.

    public function test_save_is_rejected_after_individual_deadline(): void
    {
        $this->freezeSecond();

        try {
            $assignment = $this->assignment(30);
            $student = $this->student();

            $record = $this->startRecord(
                $assignment,
                $student
            );

            $before = $this->snapshot($record);

            $this->travel(31)->minutes();

            $this->assertTrue(
                FourthYear::canStart($assignment->fresh())
            );

            $this->assertFalse(
                FourthYear::editable($record->fresh())
            );

            $this->actingAs($student)
                ->putJson(
                    $this->saveUrl(),
                    $this->antecedentes('Cambio fuera de plazo.')
                )
                ->assertStatus(423);

            $this->assertUnchanged($record, $before);
        } finally {
            $this->travelBack();
        }
    }

    // BE-03 y BE-10: Término general de la asignación.

    public function test_save_is_rejected_after_assignment_deadline(): void
    {
        $this->freezeSecond();

        try {
            $assignment = $this->assignment(null, 10);
            $student = $this->student();

            $record = $this->startRecord(
                $assignment,
                $student
            );

            $before = $this->snapshot($record);

            $this->travel(11)->minutes();

            $this->assertFalse(
                FourthYear::canStart($assignment->fresh())
            );

            $this->assertTrue(
                now()->lessThan(
                    $record->started_at->copy()
                        ->addMinutes(90)
                )
            );

            $this->actingAs($student)
                ->putJson(
                    $this->saveUrl(),
                    $this->antecedentes('Cambio no autorizado.')
                )
                ->assertStatus(423);

            $this->assertUnchanged($record, $before);
        } finally {
            $this->travelBack();
        }
    }

    // BE-04: Entrega fuera del plazo individual.

    public function test_submission_is_rejected_after_individual_deadline(): void
    {
        $this->freezeSecond();

        try {
            $assignment = $this->assignment(30);
            $student = $this->student();

            $record = $this->startRecord(
                $assignment,
                $student
            );

            $this->prepareSubmission($student);

            $before = $this->snapshot($record);

            $this->travel(31)->minutes();

            $this->actingAs($student)
                ->postJson($this->submitUrl())
                ->assertStatus(423);

            $this->assertUnchanged($record, $before);
            $this->assertNull($record->fresh()->submitted_at);
        } finally {
            $this->travelBack();
        }
    }

    // BE-05: Entrega después del término de la asignación.

    public function test_submission_is_rejected_after_assignment_deadline(): void
    {
        $this->freezeSecond();

        try {
            $assignment = $this->assignment(null, 10);
            $student = $this->student();

            $record = $this->startRecord(
                $assignment,
                $student
            );

            $this->prepareSubmission($student);

            $before = $this->snapshot($record);

            $this->travel(11)->minutes();

            $this->actingAs($student)
                ->postJson($this->submitUrl())
                ->assertStatus(423);

            $this->assertUnchanged($record, $before);
            $this->assertNull($record->fresh()->submitted_at);
        } finally {
            $this->travelBack();
        }
    }

    // BE-06: Protección de una ficha entregada.

    public function test_delivered_record_cannot_be_modified(): void
    {
        $assignment = $this->assignment();
        $student = $this->student();

        $record = $this->startRecord(
            $assignment,
            $student
        );

        $this->prepareSubmission($student);

        $this->actingAs($student)
            ->postJson($this->submitUrl())
            ->assertOk();

        $this->assertSame(
            'Entregada',
            $record->fresh()->estado
        );

        $this->assertNotNull(
            $record->fresh()->submitted_at
        );

        $before = $this->snapshot($record);

        $this->actingAs($student)
            ->putJson(
                $this->saveUrl(),
                $this->antecedentes('Modificación posterior.')
            )
            ->assertStatus(423);

        $this->assertUnchanged($record, $before);
    }

    // BE-07: Prevención de entregas duplicadas.

    public function test_duplicate_submission_is_rejected(): void
    {
        $assignment = $this->assignment();
        $student = $this->student();

        $record = $this->startRecord(
            $assignment,
            $student
        );

        $this->prepareSubmission($student);

        $this->actingAs($student)
            ->postJson($this->submitUrl())
            ->assertOk();

        $before = $this->snapshot($record);

        $this->actingAs($student)
            ->postJson($this->submitUrl())
            ->assertStatus(423);

        $this->assertUnchanged($record, $before);
    }

    // BE-08: Impedir el inicio de una actividad vencida.

    public function test_expired_assignment_cannot_create_new_record(): void
    {
        $this->assignment(null, -1);

        $student = $this->student();

        $this->actingAs($student)
            ->putJson(
                $this->saveUrl(),
                $this->antecedentes()
            )
            ->assertStatus(409);

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);
    }

    // BE-09: Restricción por curso.

    public function test_student_from_wrong_course_cannot_save(): void
    {
        $this->assignment();

        $student = $this->student('3° F');

        $this->actingAs($student)
            ->putJson(
                $this->saveUrl(),
                $this->antecedentes()
            )
            ->assertNotFound();

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);
    }

    // BE-09: Separación entre jornadas.

    public function test_evening_student_cannot_access_day_assignment(): void
    {
        $this->assignment();

        $student = $this->student('V3ro');

        $this->actingAs($student)
            ->putJson(
                $this->saveUrl(),
                $this->antecedentes()
            )
            ->assertNotFound();

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);
    }

    public function test_day_student_cannot_access_evening_assignment(): void
    {
        $this->assignment(null, 1440, 'V3ro');

        $student = $this->student('3° D');

        $this->actingAs($student)
            ->putJson(
                $this->saveUrl(),
                $this->antecedentes()
            )
            ->assertNotFound();

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);
    }

    // BE-11: Aislamiento de registros entre estudiantes.

    public function test_students_have_independent_records(): void
    {
        $assignment = $this->assignment();

        $firstStudent = $this->student();
        $secondStudent = $this->student();

        $firstRecord = $this->startRecord(
            $assignment,
            $firstStudent
        );

        $firstSection = $firstRecord->sections()
            ->firstOrFail();

        $original = $firstSection->getRawOriginal();

        $secondPayload = $this->antecedentes(
            'Registro independiente del segundo estudiante.'
        );

        $this->actingAs($secondStudent)
            ->putJson($this->saveUrl(), $secondPayload)
            ->assertOk();

        $secondRecord = StudentCase::query()
            ->where('case_assignment_id', $assignment->id)
            ->where('estudiante_id', $secondStudent->id)
            ->firstOrFail();

        $secondSection = $secondRecord->sections()
            ->firstOrFail();

        $this->assertNotSame(
            $firstRecord->id,
            $secondRecord->id
        );

        $this->assertNotSame(
            $firstSection->id,
            $secondSection->id
        );

        $this->assertSame(
            $original,
            $firstSection->fresh()->getRawOriginal()
        );

        $this->assertSame(
            $secondPayload,
            json_decode($secondSection->payload, true)
        );

        $this->assertDatabaseCount('student_cases', 2);
        $this->assertDatabaseCount('case_sections', 2);
    }

    // BE-12: Límite exacto del vencimiento individual.

    public function test_individual_deadline_blocks_at_exact_limit(): void
    {
        $this->freezeSecond();

        try {
            $assignment = $this->assignment(30);
            $student = $this->student();

            $record = $this->startRecord(
                $assignment,
                $student
            );

            $this->assertSame(
                30,
                $assignment->effectiveDuration()
            );

            $this->travel(29)->minutes();

            $this->actingAs($student)
                ->putJson(
                    $this->saveUrl(),
                    $this->antecedentes('Guardado antes del límite.')
                )
                ->assertOk();

            $before = $this->snapshot($record);

            $this->travel(1)->minutes();

            $this->assertFalse(
                FourthYear::editable($record->fresh())
            );

            $this->actingAs($student)
                ->putJson(
                    $this->saveUrl(),
                    $this->antecedentes('Guardado en el límite.')
                )
                ->assertStatus(423);

            $this->assertUnchanged($record, $before);
        } finally {
            $this->travelBack();
        }
    }

    // BE-12: Caracterización del límite general inclusivo.
    // Documenta el comportamiento actual sin cambiarlo.

    public function test_current_assignment_deadline_is_inclusive(): void
    {
        $this->freezeSecond();

        try {
            $assignment = $this->assignment(null, 10);
            $student = $this->student();

            $record = $this->startRecord(
                $assignment,
                $student
            );

            $this->travel(10)->minutes();

            $this->assertTrue(
                FourthYear::canStart($assignment->fresh())
            );

            $this->assertTrue(
                FourthYear::editable($record->fresh())
            );

            $this->actingAs($student)
                ->putJson(
                    $this->saveUrl(),
                    $this->antecedentes('Guardado en límite general.')
                )
                ->assertOk();

            $before = $this->snapshot($record);

            $this->travel(1)->seconds();

            $this->actingAs($student)
                ->putJson(
                    $this->saveUrl(),
                    $this->antecedentes('Guardado posterior al límite.')
                )
                ->assertStatus(423);

            $this->assertUnchanged($record, $before);
        } finally {
            $this->travelBack();
        }
    }
}
