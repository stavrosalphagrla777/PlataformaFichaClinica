<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use App\Support\FourthYear;
use Tests\TestCase;

class FourthYearDeliveryTest extends TestCase
{
    private function teacher(string $email = 'docente@prueba.cl'): User
    {
        $user = User::factory()->create([
            'email' => $email,
            'activo' => true,
        ]);

        $user->assignRole('docente');

        return $user;
    }

    private function student(string $course = '4° A'): User
    {
        $user = User::factory()->create([
            'nivel_educativo' => '4_medio',
            'curso' => $course,
            'activo' => true,
        ]);

        $user->assignRole('estudiante');

        return $user;
    }

    private function assignment(
        User $teacher,
        string $course = '4.º Medio A'
    ): CaseAssignment {
        $case = ClinicalCase::create([
            'docente_id' => $teacher->id,
            'codigo' => 'CAS-INTEGRACION-4',
            'titulo' => 'Simulación controlada de urgencias',
            'descripcion' => 'Caso de prueba automatizado sin datos clínicos reales.',
            'nivel' => '4.º medio',
            'tipo' => 'Tarea',
            'estado' => 'Publicado',
            'servicio' => 'Servicio de urgencias',
            'duracion' => 90,
        ]);

        return CaseAssignment::create([
            'clinical_case_id' => $case->id,
            'docente_id' => $teacher->id,
            'nivel' => '4.º medio',
            'curso' => $course,
            'inicio' => now()->subMinutes(10),
            'termino' => now()->addDay(),
            'estado' => 'Activa',
        ]);
    }

    public function test_only_an_assigned_student_can_open_and_save_case_data(): void
    {
        $teacher = $this->teacher();
        $this->assignment($teacher);

        $wrongCourse = $this->student('4° B');

        $this->actingAs($wrongCourse)
            ->get('/estudiante/admision?caso=CAS-INTEGRACION-4')
            ->assertNotFound();

        $rightCourse = $this->student('4° A');

        $this->actingAs($rightCourse)
            ->get('/estudiante/admision?caso=CAS-INTEGRACION-4')
            ->assertOk();

        $this->actingAs($rightCourse)
            ->putJson('/4to/casos/CAS-INTEGRACION-4/secciones/admision', [
                'storage_key' => FourthYear::storageKey(
                    'admision',
                    'CAS-INTEGRACION-4'
                ),
                'storage_type' => 'local',
                'payload' => json_encode([
                    'motivo' => 'Simulación educativa',
                ]),
            ])
            ->assertOk();

        $this->assertDatabaseHas('case_sections', [
            'clave' => 'admision',
            'storage_type' => 'local',
        ]);
    }

    public function test_submission_locks_the_student_record_and_the_teacher_can_evaluate_it(): void
    {
        $teacher = $this->teacher();

        $this->assignment($teacher);

        $student = $this->student();

        $this->actingAs($student)
            ->get('/estudiante/triage?caso=CAS-INTEGRACION-4')
            ->assertOk();

        // Guardar sección Triage.
        $triagePayload = [
            'storage_key' => FourthYear::storageKey(
                'triage',
                'CAS-INTEGRACION-4'
            ),
            'storage_type' => 'local',
            'payload' => json_encode([
                ['esi' => 3],
            ]),
        ];

        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/triage',
                $triagePayload
            )
            ->assertOk();

        // Guardar sección obligatoria Destino y cierre.
        // Esta sección utiliza almacenamiento session según FourthYear::SECTIONS.
        $destinoPayload = [
            'storage_key' => FourthYear::storageKey(
                'destino',
                'CAS-INTEGRACION-4'
            ),
            'storage_type' => 'session',
            'payload' => json_encode([
                'destino' => 'Alta', 'diagnostico' => 'Diagnostico QA', 'resumen' => 'Resumen QA',
            ]),
        ];

        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/destino',
                $destinoPayload
            )
            ->assertOk();

        // Entregar la ficha.
        $this->actingAs($student)
            ->postJson('/4to/casos/CAS-INTEGRACION-4/entregar')
            ->assertOk();

        // Comprobar que ya no se puede modificar.
        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/triage',
                $triagePayload
            )
            ->assertStatus(423);

        // El docente evalúa la ficha entregada.
        $record = StudentCase::where('estudiante_id', $student->id)
            ->firstOrFail();

        $this->actingAs($teacher)
            ->postJson(
                '/docente/fichas/'.$record->id.'/evaluacion',
                [
                    'criterios' => [
                        'si', 'si', 'si',
                        'si', 'si', 'si',
                        'no', 'no', 'no',
                    ],
                    'notas' => array_fill(0, 9, ''),
                    'retroalimentacion' => 'Revisión de prueba.',
                    'finalizar' => true,
                ]
            )
            ->assertOk()
            ->assertJsonPath('data.estado', 'finalizada');

        $this->assertDatabaseHas('case_evaluations', [
            'student_case_id' => $record->id,
            'estado' => 'finalizada',
        ]);
    }

    public function test_teacher_can_review_and_evaluate_another_teachers_students(): void
    {
        $owner = $this->teacher();

        $assignment = $this->assignment($owner);

        $student = $this->student();

        $record = StudentCase::create([
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
            'started_at' => now()->subMinutes(4),
            'submitted_at' => now(),
            'estado' => 'Entregada',
        ]);

        $otherTeacher = $this->teacher('otrodocente@prueba.cl');

        $this->actingAs($otherTeacher)->getJson('/docente/fichas/datos')->assertOk()->assertJsonFragment(['id'=>$record->id]);
        $this->actingAs($otherTeacher)
            ->get('/docente/fichas/'.$record->id)
            ->assertOk();

        $this->actingAs($otherTeacher)
            ->postJson(
                '/docente/fichas/'.$record->id.'/evaluacion',
                [
                    'criterios' => array_fill(0, 9, 'si'),
                    'finalizar' => true,
                ]
            )
            ->assertOk();
    }

    public function test_case_cannot_be_started_after_assignment_deadline(): void
    {
        $teacher = $this->teacher();

        $assignment = $this->assignment($teacher);

        $assignment->update([
            'inicio' => now()->subDays(2),
            'termino' => now()->subDay(),
        ]);

        $student = $this->student();

        $this->actingAs($student)
            ->get('/estudiante/admision?caso=CAS-INTEGRACION-4')
            ->assertRedirect(route('preview.estudiante.casos'));

        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/admision',
                [
                    'storage_key' => FourthYear::storageKey(
                        'admision',
                        'CAS-INTEGRACION-4'
                    ),
                    'storage_type' => 'local',
                    'payload' => '{}',
                ]
            )
            ->assertStatus(409);
    }
    public function test_vital_signs_save_and_snapshot_confirm_correct_identity(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $student = $this->student();

        $payload = json_encode([
            [
                'id' => 1,
                'fc' => 75,
                'pas' => 120,
                'pad' => 80,
                'fr' => 16,
                'temp' => 36.5,
                'spo2' => 98,
            ],
        ]);

        $section = [
            'storage_key' => FourthYear::storageKey(
                'signos-vitales',
                'CAS-INTEGRACION-4'
            ),
            'storage_type' => 'session',
            'payload' => $payload,
        ];

        $headers = [
            'X-Ficha-Assignment-Id' => (string) $assignment->id,
            'X-Ficha-Student-Id' => (string) $student->id,
        ];

        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/signos-vitales',
                $section,
                $headers
            )
            ->assertOk()
            ->assertJsonPath('assignment_id', $assignment->id)
            ->assertJsonPath('student_id', $student->id)
            ->assertJsonStructure([
                'message',
                'assignment_id',
                'student_id',
                'updated_at',
            ]);

        $record = StudentCase::where(
            'case_assignment_id',
            $assignment->id
        )->where(
            'estudiante_id',
            $student->id
        )->firstOrFail();

        $this->assertDatabaseHas('case_sections', [
            'student_case_id' => $record->id,
            'clave' => 'signos-vitales',
            'payload' => $payload,
        ]);

        $this->actingAs($student)
            ->getJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones',
                $headers
            )
            ->assertOk()
            ->assertJsonPath('assignment_id', $assignment->id)
            ->assertJsonPath('student_id', $student->id)
            ->assertJsonFragment([
                'clave' => 'signos-vitales',
                'storage_key' => $section['storage_key'],
                'storage_type' => 'session',
                'payload' => $payload,
            ]);

        $this->assertDatabaseCount('case_sections', 1);
    }

    public function test_vital_signs_reject_incorrect_student_identity(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $student = $this->student();
        $otherStudent = $this->student();

        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/signos-vitales',
                [
                    'storage_key' => FourthYear::storageKey(
                        'signos-vitales',
                        'CAS-INTEGRACION-4'
                    ),
                    'storage_type' => 'session',
                    'payload' => json_encode([
                        ['id' => 1, 'fc' => 75],
                    ]),
                ],
                [
                    'X-Ficha-Assignment-Id' => (string) $assignment->id,
                    'X-Ficha-Student-Id' => (string) $otherStudent->id,
                ]
            )
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'El contexto del estudiante ha cambiado. Recarga la página.'
            );

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);
    }

    public function test_vital_signs_reject_incorrect_assignment_identity(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $student = $this->student();

        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/signos-vitales',
                [
                    'storage_key' => FourthYear::storageKey(
                        'signos-vitales',
                        'CAS-INTEGRACION-4'
                    ),
                    'storage_type' => 'session',
                    'payload' => json_encode([
                        ['id' => 1, 'fc' => 75],
                    ]),
                ],
                [
                    'X-Ficha-Assignment-Id' => (string) ($assignment->id + 1),
                    'X-Ficha-Student-Id' => (string) $student->id,
                ]
            )
            ->assertStatus(409)
            ->assertJsonPath(
                'message',
                'La asignación de la ficha ha cambiado. Recarga la página.'
            );

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);
    }
    public function test_vital_signs_remain_compatible_without_identity_headers(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $student = $this->student();

        $payload = json_encode([
            ['id' => 1, 'fc' => 75],
        ]);

        $this->actingAs($student)
            ->putJson(
                '/4to/casos/CAS-INTEGRACION-4/secciones/signos-vitales',
                [
                    'storage_key' => FourthYear::storageKey(
                        'signos-vitales',
                        'CAS-INTEGRACION-4'
                    ),
                    'storage_type' => 'session',
                    'payload' => $payload,
                ]
            )
            ->assertOk()
            ->assertJsonPath('assignment_id', $assignment->id)
            ->assertJsonPath('student_id', $student->id);

        $record = StudentCase::where(
            'case_assignment_id',
            $assignment->id
        )->where(
            'estudiante_id',
            $student->id
        )->firstOrFail();

        $this->assertDatabaseHas('case_sections', [
            'student_case_id' => $record->id,
            'clave' => 'signos-vitales',
            'payload' => $payload,
        ]);

        $this->actingAs($student)
            ->getJson('/4to/casos/CAS-INTEGRACION-4/secciones')
            ->assertOk()
            ->assertJsonPath('assignment_id', $assignment->id)
            ->assertJsonPath('student_id', $student->id)
            ->assertJsonFragment([
                'clave' => 'signos-vitales',
                'payload' => $payload,
            ]);
    }
    public function test_vital_signs_preserve_saved_data_after_identity_rejection(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $student = $this->student();
        $otherStudent = $this->student();

        $url = '/4to/casos/CAS-INTEGRACION-4/secciones/signos-vitales';

        $originalPayload = json_encode([
            ['id' => 1, 'fc' => 75],
        ]);

        $modifiedPayload = json_encode([
            ['id' => 1, 'fc' => 95],
        ]);

        $section = [
            'storage_key' => FourthYear::storageKey(
                'signos-vitales',
                'CAS-INTEGRACION-4'
            ),
            'storage_type' => 'session',
            'payload' => $originalPayload,
        ];

        $headers = [
            'X-Ficha-Assignment-Id' => (string) $assignment->id,
            'X-Ficha-Student-Id' => (string) $student->id,
        ];

        // Guardar correctamente el registro original.
        $this->actingAs($student)
            ->putJson($url, $section, $headers)
            ->assertOk();

        $record = StudentCase::where(
            'case_assignment_id',
            $assignment->id
        )->where(
            'estudiante_id',
            $student->id
        )->firstOrFail();

        $section['payload'] = $modifiedPayload;

        // Intentar modificar con identidad de estudiante incorrecta.
        $this->actingAs($student)
            ->putJson($url, $section, [
                'X-Ficha-Assignment-Id' => (string) $assignment->id,
                'X-Ficha-Student-Id' => (string) $otherStudent->id,
            ])
            ->assertStatus(409);

        // Intentar modificar con identidad de asignación incorrecta.
        $this->actingAs($student)
            ->putJson($url, $section, [
                'X-Ficha-Assignment-Id' => (string) ($assignment->id + 1),
                'X-Ficha-Student-Id' => (string) $student->id,
            ])
            ->assertStatus(409);

        // Comprobar que el registro original permanece intacto.
        $this->assertDatabaseHas('case_sections', [
            'student_case_id' => $record->id,
            'clave' => 'signos-vitales',
            'payload' => $originalPayload,
        ]);

        $this->assertDatabaseMissing('case_sections', [
            'student_case_id' => $record->id,
            'clave' => 'signos-vitales',
            'payload' => $modifiedPayload,
        ]);

        $this->assertDatabaseCount('student_cases', 1);
        $this->assertDatabaseCount('case_sections', 1);
    }
    public function test_vital_signs_reject_save_after_individual_deadline(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $student = $this->student();

        $assignment->update([
            'duracion_minutos' => 30,
        ]);

        $url = '/4to/casos/CAS-INTEGRACION-4/secciones/signos-vitales';

        $originalPayload = json_encode([
            ['id' => 1, 'fc' => 75],
        ]);

        $modifiedPayload = json_encode([
            ['id' => 1, 'fc' => 95],
        ]);

        $section = [
            'storage_key' => FourthYear::storageKey(
                'signos-vitales',
                'CAS-INTEGRACION-4'
            ),
            'storage_type' => 'session',
            'payload' => $originalPayload,
        ];

        $headers = [
            'X-Ficha-Assignment-Id' => (string) $assignment->id,
            'X-Ficha-Student-Id' => (string) $student->id,
        ];

        // Guardar mientras la ficha está vigente.
        $this->actingAs($student)
            ->putJson($url, $section, $headers)
            ->assertOk();

        $record = StudentCase::where(
            'case_assignment_id',
            $assignment->id
        )->where(
            'estudiante_id',
            $student->id
        )->firstOrFail();

        // Simular el transcurso de 31 minutos.
        $this->travel(31)->minutes();

        try {
            $this->assertTrue(
                FourthYear::canStart($assignment->fresh())
            );

            $this->assertFalse(
                FourthYear::editable($record->fresh())
            );

            $section['payload'] = $modifiedPayload;

            $this->actingAs($student)
                ->putJson($url, $section, $headers)
                ->assertStatus(423);

            $this->assertDatabaseHas('case_sections', [
                'student_case_id' => $record->id,
                'clave' => 'signos-vitales',
                'payload' => $originalPayload,
            ]);

            $this->assertDatabaseMissing('case_sections', [
                'student_case_id' => $record->id,
                'clave' => 'signos-vitales',
                'payload' => $modifiedPayload,
            ]);

            $this->assertDatabaseCount('case_sections', 1);
        } finally {
            $this->travelBack();
        }
    }
    public function test_vital_signs_reject_save_after_assignment_deadline(): void
    {
        $teacher = $this->teacher();
        $assignment = $this->assignment($teacher);
        $student = $this->student();

        $assignment->update([
            'duracion_minutos' => 90,
            'termino' => now()->addMinutes(10),
        ]);

        $url = '/4to/casos/CAS-INTEGRACION-4/secciones/signos-vitales';

        $originalPayload = json_encode([
            ['id' => 1, 'fc' => 75],
        ]);

        $modifiedPayload = json_encode([
            ['id' => 1, 'fc' => 95],
        ]);

        $section = [
            'storage_key' => FourthYear::storageKey(
                'signos-vitales',
                'CAS-INTEGRACION-4'
            ),
            'storage_type' => 'session',
            'payload' => $originalPayload,
        ];

        $headers = [
            'X-Ficha-Assignment-Id' => (string) $assignment->id,
            'X-Ficha-Student-Id' => (string) $student->id,
        ];

        // Guardar antes del vencimiento de la asignación.
        $this->actingAs($student)
            ->putJson($url, $section, $headers)
            ->assertOk();

        $record = StudentCase::where(
            'case_assignment_id',
            $assignment->id
        )->where(
            'estudiante_id',
            $student->id
        )->firstOrFail();

        // Simular el vencimiento de la asignación.
        $this->travel(11)->minutes();

        try {
            $this->assertFalse(
                FourthYear::canStart($assignment->fresh())
            );

            $this->assertTrue(
                now()->lessThan(
                    $record->started_at->copy()->addMinutes(90)
                )
            );

            $this->assertFalse(
                FourthYear::editable($record->fresh())
            );

            $section['payload'] = $modifiedPayload;

            $this->actingAs($student)
                ->putJson($url, $section, $headers)
                ->assertStatus(423);

            $this->assertDatabaseHas('case_sections', [
                'student_case_id' => $record->id,
                'clave' => 'signos-vitales',
                'payload' => $originalPayload,
            ]);

            $this->assertDatabaseMissing('case_sections', [
                'student_case_id' => $record->id,
                'clave' => 'signos-vitales',
                'payload' => $modifiedPayload,
            ]);

            $this->assertDatabaseCount('case_sections', 1);
        } finally {
            $this->travelBack();
        }
    }
}
