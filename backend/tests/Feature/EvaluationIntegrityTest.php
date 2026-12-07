<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\CaseEvaluation;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use App\Support\UrgencyRubric;
use Tests\TestCase;

class EvaluationIntegrityTest extends TestCase
{
    private function teacher(): User
    {
        $user = User::factory()->create([
            'activo' => true,
        ]);

        $user->assignRole('docente');

        return $user;
    }

    private function student(string $level = '4.º medio'): User
    {
        $third = $level === '3.º medio';

        $user = User::factory()->create([
            'nivel_educativo' => $third ? '3_medio' : '4_medio',
            'curso' => $third ? '3° D' : '4° C',
            'activo' => true,
        ]);

        $user->assignRole('estudiante');

        return $user;
    }

    private function assignment(
        User $teacher,
        string $level = '4.º medio',
        string $code = 'CAS-EVAL-QA'
    ): CaseAssignment {
        $third = $level === '3.º medio';

        $case = ClinicalCase::create([
            'docente_id' => $teacher->id,
            'codigo' => $code,
            'titulo' => 'Evaluación de integridad QA',
            'descripcion' => 'Caso ficticio para COR-QA-003.',
            'nivel' => $level,
            'tipo' => 'Tarea',
            'estado' => 'Publicado',
            'servicio' => $third
                ? 'CESFAM'
                : 'Servicio de urgencias',
            'duracion' => 90,
        ]);

        return CaseAssignment::create([
            'clinical_case_id' => $case->id,
            'docente_id' => $teacher->id,
            'nivel' => $level,
            'curso' => $third ? '3.º Medio D' : '4.º Medio C',
            'inicio' => now()->subHours(3),
            'termino' => now()->addDay(),
            'estado' => 'Activa',
        ]);
    }

    private function record(
        CaseAssignment $assignment,
        User $student,
        array $extra = []
    ): StudentCase {
        return StudentCase::create(array_merge([
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
            'started_at' => now()->subMinutes(10),
            'submitted_at' => now(),
            'estado' => 'Entregada',
        ], $extra));
    }

    private function scenario(
        string $level = '4.º medio',
        array $extra = []
    ): array {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher, $level);
        $student = $this->student($level);

        $record = $this->record(
            $assignment,
            $student,
            $extra
        );

        return [$teacher, $student, $assignment, $record];
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'criterios' => array_merge(
                array_fill(0, 6, 'si'),
                array_fill(0, 3, 'no')
            ),
            'notas' => array_fill(0, 9, ''),
            'retroalimentacion' => 'Retroalimentación ficticia QA.',
            'finalizar' => false,
        ], $extra);
    }

    private function evaluate(
        User $teacher,
        StudentCase $record,
        array $extra = []
    ) {
        return $this->actingAs($teacher)->postJson(
            '/docente/fichas/'.$record->id.'/evaluacion',
            $this->payload($extra)
        );
    }

    // A01: Guardado de borrador.

    public function test_draft_evaluation_is_persisted(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $this->evaluate($teacher, $record)
            ->assertOk()
            ->assertJsonPath('data.estado', 'borrador');

        $evaluation = CaseEvaluation::where(
            'student_case_id', $record->id
        )->firstOrFail();

        $this->assertSame('borrador', $evaluation->estado);
        $this->assertNull($evaluation->finalizada_at);
        $this->assertSame(
            $this->payload()['criterios'],
            $evaluation->criterios
        );
        $this->assertSame(
            'Retroalimentación ficticia QA.',
            $evaluation->retroalimentacion
        );
    }

    // A02: Recuperación del borrador.

    public function test_saved_draft_can_be_retrieved(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $notes = array_fill(0, 9, '');
        $notes[2] = 'Observación específica QA.';

        $this->evaluate($teacher, $record, [
            'notas' => $notes,
        ])->assertOk();

        $this->actingAs($teacher)
            ->getJson('/docente/fichas/'.$record->id)
            ->assertOk()
            ->assertJsonPath(
                'data.evaluation.estado', 'borrador'
            )
            ->assertJsonPath(
                'data.evaluation.criterios',
                $this->payload()['criterios']
            )
            ->assertJsonPath(
                'data.evaluation.notas', array_map(fn ($note) => $note === '' ? null : $note, $notes)
            )
            ->assertJsonPath(
                'data.evaluation.retroalimentacion',
                'Retroalimentación ficticia QA.'
            );
    }

    // A03: Actualización sin duplicación.

    public function test_updating_draft_does_not_duplicate_evaluation(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $first = $this->evaluate($teacher, $record)
            ->assertOk();

        $second = $this->evaluate($teacher, $record, [
            'criterios' => array_fill(0, 9, 'si'),
            'retroalimentacion' => 'Borrador actualizado.',
        ])->assertOk();

        $this->assertSame(
            $first->json('data.id'),
            $second->json('data.id')
        );

        $this->assertDatabaseCount('case_evaluations', 1);

        $this->assertDatabaseHas('case_evaluations', [
            'student_case_id' => $record->id,
            'retroalimentacion' => 'Borrador actualizado.',
            'estado' => 'borrador',
        ]);
    }

    // A04: Finalización y recuperación definitiva.

    public function test_finalized_evaluation_persists_after_retrieval(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $this->evaluate($teacher, $record)->assertOk();

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk()
            ->assertJsonPath('data.estado', 'finalizada');

        $evaluation = CaseEvaluation::where(
            'student_case_id', $record->id
        )->firstOrFail();

        $this->assertSame('finalizada', $evaluation->estado);
        $this->assertNotNull($evaluation->finalizada_at);
        $this->assertEquals(73.33, $evaluation->porcentaje);
        $this->assertEquals(5.0, $evaluation->nota);

        $this->actingAs($teacher)
            ->getJson('/docente/fichas/'.$record->id)
            ->assertOk()
            ->assertJsonPath(
                'data.evaluation.estado', 'finalizada'
            );

        $this->assertDatabaseCount('case_evaluations', 1);
    }

    // A05: Criterios pendientes.

    public function test_pending_criteria_prevent_finalization(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $criteria = array_fill(0, 9, 'si');
        $criteria[3] = 'pendiente';

        $this->evaluate($teacher, $record, [
            'criterios' => $criteria,
            'finalizar' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('criterios');

        $this->assertDatabaseCount('case_evaluations', 0);
    }

    // A06: Cantidad incorrecta de criterios.

    public function test_eight_criteria_are_rejected(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $this->evaluate($teacher, $record, [
            'criterios' => array_fill(0, 8, 'si'),
            'finalizar' => true,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('criterios');

        $this->assertDatabaseCount('case_evaluations', 0);
    }

    // A07: Valor inválido.

    public function test_invalid_criterion_value_is_rejected(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $criteria = array_fill(0, 9, 'si');
        $criteria[0] = 'invalido';

        $this->evaluate($teacher, $record, [
            'criterios' => $criteria,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('criterios.0');

        $this->assertDatabaseCount('case_evaluations', 0);
    }

    // A08: El servidor controla la nota.

    public function test_client_cannot_override_calculated_grade(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $this->evaluate($teacher, $record, [
            'criterios' => array_fill(0, 9, 'no'),
            'nota' => 7,
            'porcentaje' => 100,
            'finalizar' => true,
        ])->assertOk();

        $evaluation = CaseEvaluation::where(
            'student_case_id', $record->id
        )->firstOrFail();

        $this->assertEquals(2.0, $evaluation->nota);
        $this->assertEquals(20.0, $evaluation->porcentaje);
    }

    // A09: Inmutabilidad de evaluación definitiva.

    public function test_finalized_evaluation_cannot_be_modified(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk();

        $original = CaseEvaluation::where(
            'student_case_id', $record->id
        )->firstOrFail();

        $before = $original->getAttributes();

        $this->evaluate($teacher, $record, [
            'criterios' => array_fill(0, 9, 'no'),
            'retroalimentacion' => 'Modificación no autorizada.',
            'finalizar' => false,
        ])->assertStatus(409);

        $this->assertSame(
            $before,
            $original->fresh()->getAttributes()
        );

        $this->assertDatabaseCount('case_evaluations', 1);
    }

    // A10: Ficha todavía en desarrollo.

    public function test_active_record_cannot_be_evaluated(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario('4.º medio', [
                'submitted_at' => null,
                'estado' => 'En desarrollo',
            ]);

        $this->evaluate($teacher, $record)
            ->assertStatus(409);

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertStatus(409);

        $this->assertDatabaseCount('case_evaluations', 0);
    }

    // A11: Evaluación de ficha con tiempo agotado.

    public function test_expired_record_can_be_evaluated(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario('4.º medio', [
                'started_at' => now()->subMinutes(91),
                'submitted_at' => null,
                'estado' => 'En desarrollo',
            ]);

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk()
            ->assertJsonPath('data.estado', 'finalizada');

        $this->assertDatabaseHas('case_evaluations', [
            'student_case_id' => $record->id,
            'estado' => 'finalizada',
        ]);
    }

    // A12: Verificación completa de la escala pedagógica.

    public function test_grade_scale_for_all_possible_results(): void
    {
        $expected = [
            [20.00, 2.0],
            [28.89, 2.4],
            [37.78, 2.9],
            [46.67, 3.3],
            [55.56, 3.8],
            [64.44, 4.3],
            [73.33, 5.0],
            [82.22, 5.7],
            [91.11, 6.3],
            [100.00, 7.0],
        ];

        foreach ($expected as $yes => [$percentage, $grade]) {
            $answers = array_merge(
                array_fill(0, $yes, 'si'),
                array_fill(0, 9 - $yes, 'no')
            );

            $result = UrgencyRubric::result($answers);

            $this->assertEquals(
                $percentage,
                $result['porcentaje'],
                "Porcentaje incorrecto para {$yes} criterios."
            );

            $this->assertEquals(
                $grade,
                $result['nota'],
                "Nota incorrecta para {$yes} criterios."
            );

            $this->assertSame(9, $result['total']);
            $this->assertSame($yes, $result['si']);
            $this->assertSame(0, $result['pendientes']);
            $this->assertSame($yes >= 5, $result['aprobado']);
        }
    }

// =========================================================
// BLOQUE B - Rubricas e integridad historica COR-QA-003
// =========================================================

    private function savedEvaluation(
        StudentCase $record
    ): CaseEvaluation {
        return CaseEvaluation::where(
            'student_case_id', $record->id
        )->firstOrFail();
    }

    private function customRubric(
        User $teacher,
        string $level = '4.º medio',
        string $prefix = 'Pauta personalizada QA'
    ): \App\Models\EvaluationRubric {
        $criteria = [];

        for ($i = 1; $i <= 9; $i++) {
            $criteria[] = [
                "{$prefix} - Criterio {$i}",
                "Descripción ficticia del criterio {$i}.",
            ];
        }

        return \App\Models\EvaluationRubric::create([
            'docente_id' => $teacher->id,
            'nombre' => $prefix,
            'nivel' => $level,
            'criterios' => $criteria,
        ]);
    }

    // B01: Pauta predeterminada de Urgencias.

    public function test_b01_default_urgency_rubric_is_saved(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario();

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk();

        $evaluation = $this->savedEvaluation($record);

        $this->assertIsArray(
            $evaluation->rubrica_criterios
        );

        $this->assertCount(
            9, $evaluation->rubrica_criterios
        );
    }

    // B02: Pauta predeterminada de CESFAM.

    public function test_b02_default_cesfam_rubric_is_saved(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario('3.º medio');

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk();

        $evaluation = $this->savedEvaluation($record);

        $this->assertIsArray(
            $evaluation->rubrica_criterios
        );

        $this->assertCount(
            9, $evaluation->rubrica_criterios
        );
    }

    // B03: Correspondencia exacta con la pauta oficial.

    public function test_b03_saved_rubric_matches_official_criteria(): void
    {
        foreach (['3.º medio', '4.º medio'] as $level) {
            $teacher = $this->teacher();

            $assignment = $this->assignment(
                $teacher,
                $level,
                $level === '3.º medio'
                    ? 'CAS-RUBRICA-3'
                    : 'CAS-RUBRICA-4'
            );

            $student = $this->student($level);

            $record = $this->record(
                $assignment, $student
            );

            $this->evaluate($teacher, $record, [
                'finalizar' => true,
            ])->assertOk();

            $expected =
                \App\Support\ClinicalRubricPdf::defaultCriteria(
                    $level
                );

            $this->assertSame(
                $expected,
                $this->savedEvaluation($record)
                    ->rubrica_criterios,
                "Pauta incorrecta para {$level}."
            );
        }
    }

    // B04: Pauta personalizada del caso.

    public function test_b04_custom_case_rubric_is_saved(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);

        $rubric = $this->customRubric($teacher);

        $assignment->clinicalCase->update([
            'rubric_id' => $rubric->id,
        ]);

        $record = $this->record(
            $assignment, $this->student()
        );

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk();

        $this->assertSame(
            $rubric->criterios,
            $this->savedEvaluation($record)
                ->rubrica_criterios
        );
    }

    // B05: Prioridad de pauta por asignacion.

    public function test_b05_assignment_rubric_has_priority(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);

        $caseRubric = $this->customRubric(
            $teacher, '4.º medio', 'Pauta del caso'
        );

        $assignmentRubric = $this->customRubric(
            $teacher, '4.º medio', 'Pauta de asignación'
        );

        $assignment->clinicalCase->update([
            'rubric_id' => $caseRubric->id,
        ]);

        $assignment->update([
            'rubric_id' => $assignmentRubric->id,
        ]);

        $record = $this->record(
            $assignment, $this->student()
        );

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk();

        $saved = $this->savedEvaluation($record)
            ->rubrica_criterios;

        $this->assertSame(
            $assignmentRubric->criterios, $saved
        );

        $this->assertNotSame(
            $caseRubric->criterios, $saved
        );
    }

    // B06: Conservacion historica de criterios.

    public function test_b06_finalized_rubric_preserves_original_criteria(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);

        $rubric = $this->customRubric($teacher);

        $assignment->update([
            'rubric_id' => $rubric->id,
        ]);

        $record = $this->record(
            $assignment, $this->student()
        );

        $original = $rubric->criterios;

        $this->evaluate($teacher, $record, [
            'finalizar' => true,
        ])->assertOk();

        $modified = $original;
        $modified[0] = [
            'Criterio modificado posteriormente',
            'Nueva descripción de prueba.',
        ];

        // Simula un cambio futuro en el catalogo.
        $rubric->update([
            'criterios' => $modified,
        ]);

        $this->assertSame(
            $original,
            $this->savedEvaluation($record)
                ->rubrica_criterios
        );

        $this->actingAs($teacher)
            ->getJson('/docente/fichas/'.$record->id)
            ->assertOk()
            ->assertJsonPath(
                'data.evaluation.rubrica_criterios',
                $original
            );
    }

    // B07: Rechazo de rubrica de otro nivel.

    public function test_b07_incompatible_rubric_level_is_rejected(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $case = $assignment->clinicalCase;

        $rubric = $this->customRubric(
            $teacher, '3.º medio'
        );

        $this->actingAs($teacher)
            ->postJson(
                '/docente/rubricas/casos/'.$case->id,
                ['rubric_id' => $rubric->id]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rubric_id');

        $this->assertNull(
            $case->fresh()->rubric_id
        );
    }

    // B08: Proteccion de fichas iniciadas.

    public function test_b08_rubric_cannot_change_after_record_started(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $case = $assignment->clinicalCase;

        $original = $this->customRubric(
            $teacher, '4.º medio', 'Pauta original'
        );

        $replacement = $this->customRubric(
            $teacher, '4.º medio', 'Pauta nueva'
        );

        $case->update([
            'rubric_id' => $original->id,
        ]);

        $this->record(
            $assignment,
            $this->student(),
            [
                'submitted_at' => null,
                'estado' => 'En desarrollo',
            ]
        );

        $this->actingAs($teacher)
            ->postJson(
                '/docente/rubricas/casos/'.$case->id,
                ['rubric_id' => $replacement->id]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rubric_id');

        $this->assertEquals(
            $original->id,
            $case->fresh()->rubric_id
        );
    }

    // B09: Evaluacion manual sin calificacion.

    public function test_b09_manual_cesfam_requires_final_grade(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario('3.º medio');

        $this->actingAs($teacher)
            ->postJson(
                '/docente/fichas/'.$record->id.'/evaluacion',
                [
                    'retroalimentacion' =>
                        'Evaluación manual ficticia.',
                    'finalizar' => true,
                ]
            )
            ->assertUnprocessable();

        $this->assertDatabaseCount(
            'case_evaluations', 0
        );
    }

    // B10: Coherencia entre nota y porcentaje manual.

    public function test_b10_manual_cesfam_rejects_inconsistent_grade(): void
    {
        [$teacher, $student, $assignment, $record] =
            $this->scenario('3.º medio');

        $this->actingAs($teacher)
            ->postJson(
                '/docente/fichas/'.$record->id.'/evaluacion',
                [
                    'retroalimentacion' =>
                        'Evaluación manual ficticia.',
                    'nota' => 7.0,
                    'porcentaje' => 20.0,
                    'finalizar' => true,
                ]
            )
            ->assertUnprocessable();

        $this->assertDatabaseCount(
            'case_evaluations', 0
        );
    }

    private function manualRequest(User $teacher, StudentCase $record, array $extra = [], bool $traditional = false)
    {
        $data = array_merge([
            'retroalimentacion' => 'QA manual feedback',
            'finalizar' => false,
        ], $extra);
        $this->actingAs($teacher);
        if ($traditional) {
            $url = '/docente/revision-3ro/'.$record->id;
            return $this->from($url)->post($url.'/evaluar', $data);
        }
        return $this->postJson('/docente/fichas/'.$record->id.'/evaluacion', $data);
    }

    public function test_b11_manual_draft_without_grade_is_allowed(): void
    {
        [$teacher, , , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record)->assertOk();
        $saved = $this->savedEvaluation($record);
        $this->assertSame('borrador', $saved->estado);
        $this->assertNull($saved->nota);
        $this->assertNull($saved->porcentaje);
        $this->assertNull($saved->finalizada_at);
    }

    public function test_b12_valid_manual_finalization_is_persisted(): void
    {
        [$teacher, , , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, [
            'nota' => 5.5, 'porcentaje' => 80, 'finalizar' => true,
        ])->assertOk();
        $saved = $this->savedEvaluation($record);
        $this->assertSame('finalizada', $saved->estado);
        $this->assertEquals(5.5, $saved->nota);
        $this->assertEquals(80, $saved->porcentaje);
        $this->assertNotNull($saved->finalizada_at);
        $this->assertDatabaseCount('case_evaluations', 1);
    }

    public function test_b13_manual_finalization_requires_both_fields(): void
    {
        [$teacher, , , $record] = $this->scenario('3.º medio');
        foreach ([['nota' => 4, 'missing' => 'porcentaje'], ['porcentaje' => 60, 'missing' => 'nota']] as $data) {
            $missing = $data['missing'];
            unset($data['missing']);
            $this->manualRequest($teacher, $record, $data + ['finalizar' => true])
                ->assertUnprocessable()->assertJsonValidationErrors($missing);
            $this->assertDatabaseCount('case_evaluations', 0);
        }
    }

    public function test_b14_traditional_finalization_requires_grade(): void
    {
        [$teacher, , , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, ['finalizar' => true], true)
            ->assertRedirect('/docente/revision-3ro/'.$record->id)
            ->assertSessionHasErrors(['nota', 'porcentaje']);
        $this->assertDatabaseCount('case_evaluations', 0);
    }

    public function test_b15_traditional_rejects_inconsistent_grade(): void
    {
        [$teacher, , , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, [
            'nota' => 7, 'porcentaje' => 20, 'finalizar' => true,
        ], true)->assertRedirect('/docente/revision-3ro/'.$record->id)
            ->assertSessionHasErrors('nota');
        $this->assertDatabaseCount('case_evaluations', 0);
    }

    public function test_b16_traditional_valid_finalization_is_persisted(): void
    {
        [$teacher, , , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, [
            'nota' => 4, 'porcentaje' => 60, 'finalizar' => true,
        ], true)->assertRedirect('/docente/revision-3ro/'.$record->id)
            ->assertSessionHas('ok')->assertSessionHasNoErrors();
        $saved = $this->savedEvaluation($record);
        $this->assertSame('finalizada', $saved->estado);
        $this->assertEquals(4, $saved->nota);
        $this->assertEquals(60, $saved->porcentaje);
        $this->assertNotNull($saved->finalizada_at);
    }

    public function test_b17_manual_finalization_is_immutable_across_routes(): void
    {
        [$teacher, , , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, [
            'nota' => 4, 'porcentaje' => 60, 'finalizar' => true,
        ])->assertOk();
        $original = $this->savedEvaluation($record)->getAttributes();
        $change = ['nota' => 7, 'porcentaje' => 100, 'finalizar' => true];
        $this->manualRequest($teacher, $record, $change)->assertStatus(409);
        $this->manualRequest($teacher, $record, $change, true)
            ->assertRedirect('/docente/revision-3ro/'.$record->id)
            ->assertSessionHasErrors('error');
        $this->assertSame($original, $this->savedEvaluation($record)->getAttributes());
        $this->assertDatabaseCount('case_evaluations', 1);
    }

    public function test_b18_manual_default_rubric_is_saved_in_both_routes(): void
    {
        $teacher = $this->teacher();
        foreach ([false, true] as $traditional) {
            $assignment = $this->assignment($teacher, '3.º medio', $traditional ? 'CAS-QA-B18-T' : 'CAS-QA-B18-M');
            $record = $this->record($assignment, $this->student('3.º medio'));
            $response = $this->manualRequest($teacher, $record, [
                'nota' => 7, 'porcentaje' => 100, 'finalizar' => true,
            ], $traditional);
            if ($traditional) {
                $response->assertRedirect('/docente/revision-3ro/'.$record->id)->assertSessionHasNoErrors();
            } else {
                $response->assertOk();
            }
            $this->assertSame(\App\Support\ClinicalRubricPdf::defaultCriteria('3.º medio'), $this->savedEvaluation($record)->rubrica_criterios);
        }
        $this->assertDatabaseCount('case_evaluations', 2);
    }


    private function listedRubric(User $teacher, StudentCase $record): array
    {
        $response = $this->actingAs($teacher)
            ->getJson('/docente/fichas/datos')->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $record->id);
        $this->assertNotNull($row);
        $this->assertIsArray($row['pauta']);
        return $row['pauta'];
    }

    public function test_b19_default_urgency_rubric_is_listed(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->assertSame(
            \App\Support\ClinicalRubricPdf::defaultCriteria($record->assignment->nivel),
            $this->listedRubric($teacher, $record)
        );
    }

    public function test_b20_default_cesfam_rubric_is_listed(): void
    {
        [$teacher, , , $record] = $this->scenario('3.'."\u{00BA}".' medio');
        $this->assertSame(
            \App\Support\ClinicalRubricPdf::defaultCriteria($record->assignment->nivel),
            $this->listedRubric($teacher, $record)
        );
    }

    public function test_b21_custom_case_rubric_is_listed(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario();
        $rubric = $this->customRubric($teacher);
        $assignment->clinicalCase->update(['rubric_id' => $rubric->id]);
        $this->assertSame($rubric->criterios, $this->listedRubric($teacher, $record));
    }

    public function test_b22_assignment_rubric_has_listing_priority(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario();
        $caseRubric = $this->customRubric($teacher);
        $assigned = $this->customRubric($teacher, $assignment->nivel, 'Assigned QA');
        $assignment->clinicalCase->update(['rubric_id' => $caseRubric->id]);
        $assignment->update(['rubric_id' => $assigned->id]);
        $this->assertSame($assigned->criterios, $this->listedRubric($teacher, $record));
    }

    public function test_b23_listed_rubric_matches_saved_rubric(): void
    {
        foreach (['4.'."\u{00BA}".' medio', '3.'."\u{00BA}".' medio'] as $level) {
            $teacher = $this->teacher();
            $assignment = $this->assignment($teacher, $level, 'CAS-B23-'.substr($level, 0, 1));
            $record = $this->record($assignment, $this->student($level));
            $listed = $this->listedRubric($teacher, $record);
            $this->evaluate($teacher, $record, ['finalizar' => true])->assertOk();
            $this->assertSame($listed, $this->savedEvaluation($record)->rubrica_criterios);
        }
    }

    public function test_b24_draft_preserves_original_rubric(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario();
        $rubric = $this->customRubric($teacher);
        $assignment->update(['rubric_id' => $rubric->id]);
        $original = $rubric->criterios;
        $this->evaluate($teacher, $record)->assertOk();
        $this->assertSame($original, $this->savedEvaluation($record)->rubrica_criterios);
        $modified = $original;
        $modified[0] = ['Changed QA criterion', 'Changed QA description'];
        $rubric->update(['criterios' => $modified]);
        $this->evaluate($teacher, $record, ['retroalimentacion' => 'Updated QA draft'])->assertOk();
        $this->assertSame($original, $this->savedEvaluation($record)->rubrica_criterios);
    }


    public function test_b25_manual_draft_preserves_original_rubric(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario('3.'."\u{00BA}".' medio');
        $rubric = $this->customRubric($teacher, $assignment->nivel);
        $assignment->update(['rubric_id' => $rubric->id]);
        $original = $rubric->criterios;
        $this->manualRequest($teacher, $record)->assertOk();
        $this->assertSame($original, $this->savedEvaluation($record)->rubrica_criterios);
        $modified = $original;
        $modified[0] = ['Changed QA criterion', 'Changed QA description'];
        $rubric->update(['criterios' => $modified]);
        $this->manualRequest($teacher, $record, ['retroalimentacion' => 'Updated QA draft'])->assertOk();
        $saved = $this->savedEvaluation($record);
        $this->assertSame($original, $saved->rubrica_criterios);
        $this->assertSame('Updated QA draft', $saved->retroalimentacion);
        $this->assertSame('borrador', $saved->estado);
    }

    public function test_b26_traditional_draft_preserves_original_rubric(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario('3.'."\u{00BA}".' medio');
        $rubric = $this->customRubric($teacher, $assignment->nivel);
        $assignment->update(['rubric_id' => $rubric->id]);
        $original = $rubric->criterios;
        $this->manualRequest($teacher, $record, [], true)
            ->assertRedirect('/docente/revision-3ro/'.$record->id)->assertSessionHas('ok')->assertSessionHasNoErrors();
        $this->assertSame($original, $this->savedEvaluation($record)->rubrica_criterios);
        $modified = $original;
        $modified[0] = ['Changed QA criterion', 'Changed QA description'];
        $rubric->update(['criterios' => $modified]);
        $this->manualRequest($teacher, $record, ['retroalimentacion' => 'Updated QA draft'], true)
            ->assertRedirect('/docente/revision-3ro/'.$record->id)->assertSessionHas('ok')->assertSessionHasNoErrors();
        $saved = $this->savedEvaluation($record);
        $this->assertSame($original, $saved->rubrica_criterios);
        $this->assertSame('Updated QA draft', $saved->retroalimentacion);
        $this->assertSame('borrador', $saved->estado);
    }

    public function test_b27_legacy_draft_without_snapshot_recovers_rubric(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario();
        $this->evaluate($teacher, $record)->assertOk();
        $saved = $this->savedEvaluation($record);
        $saved->update(['rubrica_criterios' => null]);
        $this->assertNull($saved->fresh()->rubrica_criterios);
        $this->evaluate($teacher, $record)->assertOk();
        $this->assertSame(\App\Support\ClinicalRubricPdf::defaultCriteria($assignment->nivel), $saved->fresh()->rubrica_criterios);
        $this->assertSame('borrador', $saved->fresh()->estado);
        $this->assertDatabaseCount('case_evaluations', 1);
    }

    public function test_b28_finalization_preserves_draft_rubric(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario();
        $rubric = $this->customRubric($teacher);
        $assignment->update(['rubric_id' => $rubric->id]);
        $original = $rubric->criterios;
        $this->evaluate($teacher, $record)->assertOk();
        $this->assertSame($original, $this->savedEvaluation($record)->rubrica_criterios);
        $modified = $original;
        $modified[0] = ['Changed QA criterion', 'Changed QA description'];
        $rubric->update(['criterios' => $modified]);
        $this->evaluate($teacher, $record, ['finalizar' => true])->assertOk();
        $saved = $this->savedEvaluation($record);
        $this->assertSame($original, $saved->rubrica_criterios);
        $this->assertSame('finalizada', $saved->estado);
        $this->assertNotNull($saved->finalizada_at);
        $this->assertDatabaseCount('case_evaluations', 1);
    }

    private function qaSection($record, string $key, array $payload): void
    {
        \App\Models\CaseSection::create([
            'student_case_id' => $record->id,
            'clave' => $key,
            'storage_key' => 'qa-'.$key,
            'storage_type' => 'session',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
    }

    public function test_c01_case_esi_is_available_in_detail(): void
    {
        [$teacher, $student, $assignment, $record] = $this->scenario();
        $assignment->clinicalCase->update(['esi' => '3']);
        $response = $this->actingAs($teacher)->getJson('/docente/fichas/'.$record->id)->assertOk();
        $this->assertSame('3', (string) $response->json('data.assignment.clinical_case.esi'));
    }

    public function test_c02_student_esi_is_retrieved(): void
    {
        [$teacher, $student, $assignment, $record] = $this->scenario();
        $this->qaSection($record, 'triage', ['motivo'=>'QA', 'esi'=>'2']);
        $response = $this->actingAs($teacher)->getJson('/docente/fichas/datos')->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $record->id);
        $this->assertSame('2', json_decode($row['secciones']['triage'], true)['esi']);
    }

    public function test_c03_equivalent_esi_formats_allow_presence_check(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $assignment->clinicalCase->update(['esi'=>'3']);
        $this->qaSection($record, 'triage', ['motivo'=>'QA', 'esi'=>'ESI 3']);
        $this->assertSame('si', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][1]);
    }

    public function test_c04_different_esi_requires_teacher_review(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $assignment->clinicalCase->update(['esi'=>'3']);
        $this->qaSection($record, 'triage', ['motivo'=>'QA', 'esi'=>'2']);
        $this->assertSame('pendiente', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][1]);
    }

    public function test_c05_missing_esi_is_not_complete(): void
    {
        [, , , $record] = $this->scenario();
        $this->qaSection($record, 'triage', ['motivo'=>'QA']);
        $this->assertSame('no', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][1]);
    }

    public function test_c06_triage_hgt_is_retrieved(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->qaSection($record, 'triage', ['hemoglucotest'=>'105']);
        $row = collect($this->actingAs($teacher)->getJson('/docente/fichas/datos')->assertOk()->json('data'))->firstWhere('id', $record->id);
        $this->assertSame('105', json_decode($row['secciones']['triage'], true)['hemoglucotest']);
    }

    public function test_c07_vital_signs_hgt_is_retrieved(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->qaSection($record, 'signos-vitales', [['id'=>1,'hgt'=>95]]);
        $row = collect($this->actingAs($teacher)->getJson('/docente/fichas/datos')->assertOk()->json('data'))->firstWhere('id', $record->id);
        $this->assertSame(95, json_decode($row['secciones']['signos-vitales'], true)[0]['hgt']);
    }

    public function test_c08_hgt_measurements_remain_independent(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->qaSection($record, 'triage', ['hemoglucotest'=>'105']);
        $this->qaSection($record, 'signos-vitales', [['id'=>1,'hgt'=>95]]);
        $row = collect($this->actingAs($teacher)->getJson('/docente/fichas/datos')->assertOk()->json('data'))->firstWhere('id', $record->id);
        $this->assertSame('105', json_decode($row['secciones']['triage'], true)['hemoglucotest']);
        $this->assertSame(95, json_decode($row['secciones']['signos-vitales'], true)[0]['hgt']);
    }

    public function test_c09_invalid_esi_is_not_complete(): void
    {
        [, , , $record] = $this->scenario();
        $this->qaSection($record, 'triage', ['motivo'=>'QA','esi'=>'9']);
        $this->assertSame('no', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][1]);
    }

    public function test_c10_procedure_metadata_is_not_complete(): void
    {
        [, , , $record] = $this->scenario();
        $this->qaSection($record, 'procedimientos', [['id'=>1,'tipo'=>'','hora'=>'','responsable'=>'','descripcion'=>'']]);
        $this->assertNotSame('si', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][4]);
    }

    public function test_c11_exam_metadata_is_not_complete(): void
    {
        [, , , $record] = $this->scenario();
        $this->qaSection($record, 'examenes', [['id'=>'qa-1','examen'=>'','fecha'=>'','hora'=>'','materiales'=>[]]]);
        $this->assertNotSame('si', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][6]);
    }

    public function test_c12_cesfam_glasgow_is_optional_for_presence_check(): void
    {
        [, , , $record] = $this->scenario('3.º medio');
        $this->qaSection($record, 'signos-vitales-3ro', ['form'=>['pas'=>120,'pad'=>80,'fc'=>70,'fr'=>16,'temperatura'=>37,'spo2'=>98,'peso'=>70,'talla'=>170,'imc'=>24.2]]);
        $this->assertSame('si', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][1]);
    }

    public function test_c13_equivalent_esi_with_reference(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $assignment->clinicalCase->update(['esi'=>'3']);
        $this->qaSection($record, 'triage', ['motivo'=>'QA','esi'=>'ESI 3']);
        $result = \App\Support\EvaluationAssistance::suggestions($record->fresh());
        $this->assertSame('si', $result['criterios'][1]);
        $this->assertStringNotContainsString('Diferencia', $result['motivos'][1]);
    }

    public function test_c14_missing_reference(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $assignment->clinicalCase->update(['esi'=>null]);
        $this->qaSection($record, 'triage', ['motivo'=>'QA','esi'=>'3']);
        $result = \App\Support\EvaluationAssistance::suggestions($record->fresh());
        $this->assertSame('si', $result['criterios'][1]);
        $this->assertStringContainsString('sin ESI de referencia', $result['motivos'][1]);
    }

    public function test_c15_invalid_reference(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $assignment->clinicalCase->update(['esi'=>'9']);
        $this->qaSection($record, 'triage', ['motivo'=>'QA','esi'=>'3']);
        $result = \App\Support\EvaluationAssistance::suggestions($record->fresh());
        $this->assertSame('si', $result['criterios'][1]);
        $this->assertStringContainsString('sin ESI de referencia', $result['motivos'][1]);
    }

    public function test_c16_complete_procedure(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $this->qaSection($record, 'procedimientos', [['tipo'=>'ECG','fecha'=>'2026-11-30','hora'=>'10:00','responsable'=>'Estudiante QA','descripcion'=>'Registro ficticio']]);
        $this->assertSame('si', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][4]);
    }

    public function test_c17_mixed_procedures(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $this->qaSection($record, 'procedimientos', [['tipo'=>'ECG','fecha'=>'2026-11-30','hora'=>'10:00','responsable'=>'Estudiante QA','descripcion'=>'Registro ficticio'], ['id'=>2]]);
        $this->assertSame('no', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][4]);
    }

    public function test_c18_other_requires_detail(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $this->qaSection($record, 'procedimientos', [array_replace(['tipo'=>'ECG','fecha'=>'2026-11-30','hora'=>'10:00','responsable'=>'Estudiante QA','descripcion'=>'Registro ficticio'], ['tipo'=>'Otro'])]);
        $this->assertSame('no', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][4]);
    }

    public function test_c19_exam_without_attachment(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $this->qaSection($record, 'examenes', [['examen'=>'Hemograma','fecha'=>'2026-11-30','hora'=>'10:00','materiales'=>[]]]);
        $this->assertSame('si', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][6]);
    }

    public function test_c20_mixed_exams(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $this->qaSection($record, 'examenes', [['examen'=>'Hemograma','fecha'=>'2026-11-30','hora'=>'10:00','materiales'=>[]], ['id'=>2]]);
        $this->assertSame('no', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][6]);
    }

    public function test_c21_unexpected_rows(): void
    {
        [, , $assignment, $record] = $this->scenario();
        $this->qaSection($record, 'procedimientos', [null, 'QA', 42]);
        $this->qaSection($record, 'examenes', ['id'=>1, 'examen'=>'QA']);
        $result = \App\Support\EvaluationAssistance::suggestions($record->fresh());
        $this->assertSame('no', $result['criterios'][4]);
        $this->assertSame('no', $result['criterios'][6]);
    }

    public function test_c22_correct_cesfam_sections(): void
    {
        [, , $assignment, $record] = $this->scenario('3.º medio');
        foreach (['antecedentes-3ro','signos-vitales-3ro','examen-fisico-3ro','citaciones-3ro'] as $key) {
            $this->qaSection($record, $key, ['form'=>['observaciones'=>'QA']]);
        }
        $this->assertSame('si', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][8]);
    }

    public function test_c23_incorrect_cesfam_sections(): void
    {
        [, , $assignment, $record] = $this->scenario('3.º medio');
        foreach (['antecedentes-3ro','signos-vitales-3ro','examen-fisico-3ro','triage'] as $key) {
            $this->qaSection($record, $key, ['form'=>['observaciones'=>'QA']]);
        }
        $this->assertSame('no', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][8]);
    }

    public function test_c24_individual_deadline(): void
    {
        [, , $assignment, $record] = $this->scenario('3.º medio');
        $assignment->update(['duracion_minutos'=>5]);
        $this->assertTrue($record->submitted_at->greaterThan($record->started_at->copy()->addMinutes(5)));
        $this->assertTrue($record->submitted_at->lessThan($assignment->termino));
        foreach (['antecedentes-3ro','signos-vitales-3ro','examen-fisico-3ro','citaciones-3ro'] as $key) {
            $this->qaSection($record, $key, ['form'=>['observaciones'=>'QA']]);
        }
        $this->assertSame('no', \App\Support\EvaluationAssistance::suggestions($record->fresh())['criterios'][8]);
    }

    public function test_c25_case_esi_in_list(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario();
        $assignment->clinicalCase->update(['esi'=>'3']);
        $row = collect($this->actingAs($teacher)->getJson('/docente/fichas/datos')->assertOk()->json('data'))->firstWhere('id', $record->id);
        $this->assertIsArray($row);
        $this->assertArrayHasKey('esiCaso', $row);
        $this->assertSame('3', (string) $row['esiCaso']);
    }

    private function pdfRoute(StudentCase $record): string
    {
        return '/evaluaciones/'.$record->id.'/pdf';
    }

    private function pdfScenario(): array
    {
        [$teacher, $student, $assignment, $record] = $this->scenario();
        $this->evaluate($teacher, $record, ['finalizar'=>true, 'retroalimentacion'=>'QA PDF feedback D11'])->assertOk();
        $this->assertSame('finalizada', $this->savedEvaluation($record)->estado);
        return [$teacher, $student, $assignment, $record];
    }

    public function test_d01_final_pdf_is_generated(): void
    {
        [$teacher, , $assignment, $record] = $this->pdfScenario();
        $response = $this->actingAs($teacher)->get($this->pdfRoute($record))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringEndsWith('%%EOF', trim($pdf));
        $this->assertStringContainsString('Pauta_Evaluacion_'.$assignment->clinicalCase->codigo.'_Ficha_'.$record->id.'.pdf', $response->headers->get('Content-Disposition'));
        $this->assertSame((string)strlen($pdf), $response->headers->get('Content-Length'));
    }

    public function test_d02_pending_pdf_is_unavailable(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->actingAs($teacher)->get($this->pdfRoute($record))->assertNotFound();
    }

    public function test_d03_draft_pdf_is_unavailable(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->evaluate($teacher, $record)->assertOk();
        $this->assertSame('borrador', $this->savedEvaluation($record)->estado);
        $this->actingAs($teacher)->get($this->pdfRoute($record))->assertNotFound();
    }

    public function test_d04_both_authorized_teachers_can_download(): void
    {
        [$teacher, , $assignment, $record] = $this->pdfScenario();
        $other = $this->teacher();
        $assignment->update(['docente_id'=>$other->id]);
        $this->actingAs($teacher)->get($this->pdfRoute($record))->assertOk();
        $this->actingAs($other)->get($this->pdfRoute($record))->assertOk();
    }

    public function test_d05_admin_can_download(): void
    {
        [, , , $record] = $this->pdfScenario();
        $admin = User::factory()->create(['activo'=>true]);
        $admin->assignRole('administrador');
        $this->actingAs($admin)->get($this->pdfRoute($record))->assertOk();
    }

    public function test_d06_owner_student_can_download(): void
    {
        [, $student, , $record] = $this->pdfScenario();
        $this->actingAs($student)->get($this->pdfRoute($record))->assertOk();
    }

    public function test_d07_unrelated_teacher_is_forbidden(): void
    {
        [, , , $record] = $this->pdfScenario();
        $this->actingAs($this->teacher())->get($this->pdfRoute($record))->assertForbidden();
    }

    public function test_d08_other_student_is_forbidden(): void
    {
        [, , , $record] = $this->pdfScenario();
        $this->actingAs($this->student())->get($this->pdfRoute($record))->assertForbidden();
    }

    public function test_d09_guest_is_unauthorized(): void
    {
        [, , , $record] = $this->pdfScenario();
        auth()->guard('web')->logout();
        $this->app['auth']->forgetGuards();
        $this->getJson($this->pdfRoute($record))->assertUnauthorized();
    }

    public function test_d10_pdf_has_private_headers(): void
    {
        [$teacher, , , $record] = $this->pdfScenario();
        $response = $this->actingAs($teacher)->get($this->pdfRoute($record))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $headers = $response->baseResponse->headers;
        $this->assertTrue($headers->hasCacheControlDirective('private'));
        $this->assertTrue($headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($headers->hasCacheControlDirective('public'));
        $this->assertSame('0', (string)$headers->getCacheControlDirective('max-age'));
        $this->assertStringStartsWith('attachment;', $headers->get('Content-Disposition'));
    }

    public function test_d11_pdf_matches_saved_grade_and_feedback(): void
    {
        [$teacher, , $assignment, $record] = $this->pdfScenario();
        $saved = $this->savedEvaluation($record);
        $pdf = $this->actingAs($teacher)->get($this->pdfRoute($record))->assertOk()->getContent();
        $this->assertStringContainsString('Porcentaje de logro: '.number_format((float)$saved->porcentaje,1,',','.').'%', $pdf);
        $this->assertStringContainsString('Nota: '.number_format((float)$saved->nota,1,',','.'), $pdf);
        $this->assertStringContainsString('QA PDF feedback D11', $pdf);
        $this->assertStringContainsString($assignment->clinicalCase->codigo, $pdf);
    }

    public function test_d12_pdf_preserves_historical_rubric(): void
    {
        [$teacher, , $assignment, $record] = $this->scenario();
        $rubric = $this->customRubric($teacher);
        $criteria = $rubric->criterios;
        $criteria[0] = ['QA D12 Original', 'Original description'];
        $rubric->update(['criterios'=>$criteria]);
        $assignment->update(['rubric_id'=>$rubric->id]);
        $this->evaluate($teacher, $record, ['finalizar'=>true])->assertOk();
        $criteria[0] = ['QA D12 Modified', 'Modified description'];
        $rubric->update(['criterios'=>$criteria]);
        $pdf = $this->actingAs($teacher)->get($this->pdfRoute($record))->assertOk()->getContent();
        $this->assertStringContainsString('QA D12 Original', $pdf);
        $this->assertStringNotContainsString('QA D12 Modified', $pdf);
    }

    public function test_qa08_a01_traditional_final_notifies_owner(): void
    {
        [$teacher, $student, , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, ['nota'=>4,'porcentaje'=>60,'finalizar'=>true], true)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $student->notifications()->count());
        $this->assertSame('/estudiante/ficha/'.$record->id, $student->notifications()->sole()->data['url']);
    }

    public function test_qa08_a02_traditional_draft_no_notification(): void
    {
        [$teacher, $student, , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, [], true)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('borrador', $record->fresh()->evaluation->estado);
        $this->assertSame(0, $student->notifications()->count());
    }

    public function test_qa08_a03_traditional_duplicate_final(): void
    {
        [$teacher, $student, , $record] = $this->scenario('3.º medio');
        $this->manualRequest($teacher, $record, ['nota'=>4,'porcentaje'=>60,'finalizar'=>true], true)->assertRedirect()->assertSessionHasNoErrors();
        $original = $record->fresh()->evaluation->getAttributes();
        $this->manualRequest($teacher, $record, ['nota'=>7,'porcentaje'=>100,'finalizar'=>true], true)->assertRedirect()->assertSessionHasErrors('error');
        $this->assertSame($original, $record->fresh()->evaluation->getAttributes());
        $this->assertSame(1, $student->notifications()->count());
    }

    public function test_qa08_a04_foreign_teacher_forbidden(): void
    {
        [, $student, , $record] = $this->scenario('3.º medio');
        $foreign = $this->teacher();
        $this->manualRequest($foreign, $record, [], true)->assertForbidden();
        $this->evaluate($foreign, $record)->assertForbidden();
        $this->assertDatabaseCount('case_evaluations', 0);
        $this->assertSame(0, $student->notifications()->count());
    }

    public function test_qa08_a05_traditional_wrong_level(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->manualRequest($teacher, $record, [], true)->assertNotFound();
        $this->assertDatabaseCount('case_evaluations', 0);
    }

    public function test_qa08_a06_traditional_active_draft_policy(): void
    {
        [$teacher, $student, , $record] = $this->scenario('3.º medio', ['submitted_at'=>null,'estado'=>'En desarrollo']);
        $this->manualRequest($teacher, $record, [], true)->assertRedirect()->assertSessionHasErrors('error');
        $this->assertDatabaseCount('case_evaluations', 0);
        $this->assertSame(0, $student->notifications()->count());
    }

    public function test_qa08_b01_associative_criteria_rejected(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $answers = array_fill_keys(array_map(fn($i) => 'criterion_'.$i, range(1,9)), 'si');
        $this->evaluate($teacher, $record, ['criterios'=>$answers])->assertUnprocessable()->assertJsonValidationErrors('criterios');
        $this->assertDatabaseCount('case_evaluations', 0);
    }

    public function test_qa08_b02_discontinuous_criteria_rejected(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $answers = array_fill_keys(range(2,18,2), 'si');
        $this->evaluate($teacher, $record, ['criterios'=>$answers])->assertUnprocessable()->assertJsonValidationErrors('criterios');
        $this->assertDatabaseCount('case_evaluations', 0);
    }

    public function test_qa08_b03_associative_notes_preserve_draft(): void
    {
        [$teacher, , , $record] = $this->scenario();
        $this->evaluate($teacher, $record)->assertOk();
        $original = $record->fresh()->evaluation->getAttributes();
        $notes = array_fill_keys(array_map(fn($i) => 'criterion_'.$i, range(1,9)), 'changed');
        $this->evaluate($teacher, $record, ['notas'=>$notes,'retroalimentacion'=>'changed'])->assertUnprocessable()->assertJsonValidationErrors('notas');
        $this->assertSame($original, $record->fresh()->evaluation->getAttributes());
        $this->assertDatabaseCount('case_evaluations', 1);
    }
}
