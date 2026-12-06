<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use App\Support\FourthYear;
use Tests\TestCase;

class FourthYearAccessIntegrityTest extends TestCase
{
    private function teacher(): User
    {
        $user = User::factory()->create([
            'activo' => true,
        ]);

        $user->assignRole('docente');

        return $user;
    }

    private function student(string $course = '4.º Medio C'): User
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
        array $overrides = []
    ): CaseAssignment {
        $case = ClinicalCase::create([
            'docente_id' => $teacher->id,
            'codigo' => 'CAS-QA06-ACCESS',
            'titulo' => 'Simulación QA-06 Urgencias',
            'descripcion' => 'Caso automatizado sin datos clínicos reales.',
            'nivel' => '4.º medio',
            'tipo' => 'Tarea',
            'estado' => 'Publicado',
            'servicio' => 'Servicio de urgencias',
            'duracion' => 90,
        ]);

        return CaseAssignment::create(array_merge([
            'clinical_case_id' => $case->id,
            'docente_id' => $teacher->id,
            'nivel' => '4.º medio',
            'curso' => '4.º Medio C',
            'inicio' => now()->subMinutes(10),
            'termino' => now()->addDay(),
            'estado' => 'Activa',
        ], $overrides));
    }

    public function test_a01_assigned_student_can_open_case(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student();

        $this->actingAs($student)
            ->get('/estudiante/admision?caso=CAS-QA06-ACCESS')
            ->assertOk();

        $this->assertDatabaseHas('student_cases', [
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
            'estado' => 'En desarrollo',
        ]);
    }

    public function test_a02_night_student_cannot_open_day_assignment(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student('V4to');

        $this->actingAs($student)
            ->get('/estudiante/admision?caso=CAS-QA06-ACCESS')
            ->assertNotFound();

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
        ]);
    }

    public function test_a03_future_assignment_cannot_be_started(): void
    {
        $assignment = $this->assignment($this->teacher(), [
            'inicio' => now()->addDay(),
            'termino' => now()->addDays(2),
            'estado' => 'Programada',
        ]);

        $student = $this->student();

        $this->actingAs($student)
            ->get('/estudiante/admision?caso=CAS-QA06-ACCESS')
            ->assertRedirect(route('preview.estudiante.casos'));

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
        ]);
    }

    public function test_a08_invalid_save_does_not_create_student_record(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student();

        $this->actingAs($student)
            ->putJson('/4to/casos/CAS-QA06-ACCESS/secciones/admision', [
                'storage_key' => FourthYear::storageKey(
                    'admision',
                    'CAS-QA06-ACCESS'
                ),
                'storage_type' => 'local',
                'payload' => '{JSON_INVALIDO',
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
    }

    // QA-06 INC-070: pruebas complementarias.

    public function test_a08_2_invalid_storage_key_does_not_create_record(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student();

        $this->actingAs($student)
            ->putJson('/4to/casos/CAS-QA06-ACCESS/secciones/admision', [
                'storage_key' => 'clave-incorrecta',
                'storage_type' => 'local',
                'payload' => json_encode([
                    'motivo' => 'Prueba automatizada',
                ]),
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
    }

    public function test_a08_3_invalid_storage_type_does_not_create_record(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student();

        $this->actingAs($student)
            ->putJson('/4to/casos/CAS-QA06-ACCESS/secciones/admision', [
                'storage_key' => FourthYear::storageKey(
                    'admision',
                    'CAS-QA06-ACCESS'
                ),
                'storage_type' => 'session',
                'payload' => json_encode([
                    'motivo' => 'Prueba automatizada',
                ]),
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
    }

    public function test_a08_4_invalid_imc_does_not_create_record(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student();

        $this->actingAs($student)
            ->putJson('/4to/casos/CAS-QA06-ACCESS/secciones/signos-vitales', [
                'storage_key' => FourthYear::storageKey(
                    'signos-vitales',
                    'CAS-QA06-ACCESS'
                ),
                'storage_type' => 'session',
                'payload' => json_encode([
                    [
                        'peso' => 70,
                        'talla' => 170,
                        'imc' => 99,
                    ],
                ]),
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $assignment->id,
            'estudiante_id' => $student->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
    }

    public function test_a08_5_valid_first_save_creates_record_and_section(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student();

        $payload = json_encode([
            'motivo' => 'Primer guardado valido QA-06',
        ]);

        $storageKey = FourthYear::storageKey(
            'admision',
            'CAS-QA06-ACCESS'
        );

        $this->assertDatabaseCount('student_cases', 0);

        $this->actingAs($student)
            ->putJson('/4to/casos/CAS-QA06-ACCESS/secciones/admision', [
                'storage_key' => $storageKey,
                'storage_type' => 'local',
                'payload' => $payload,
            ])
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

        $this->assertSame('En desarrollo', $record->estado);
        $this->assertNotNull($record->started_at);

        $this->assertDatabaseCount('student_cases', 1);
        $this->assertDatabaseCount('case_sections', 1);

        $this->assertDatabaseHas('case_sections', [
            'student_case_id' => $record->id,
            'clave' => 'admision',
            'storage_key' => $storageKey,
            'storage_type' => 'local',
            'payload' => $payload,
        ]);
    }

    public function test_a08_6_invalid_save_preserves_existing_record(): void
    {
        $assignment = $this->assignment($this->teacher());
        $student = $this->student();

        $storageKey = FourthYear::storageKey(
            'admision',
            'CAS-QA06-ACCESS'
        );

        $originalPayload = json_encode([
            'motivo' => 'Registro original protegido QA-06',
        ]);

        $this->actingAs($student)
            ->putJson('/4to/casos/CAS-QA06-ACCESS/secciones/admision', [
                'storage_key' => $storageKey,
                'storage_type' => 'local',
                'payload' => $originalPayload,
            ])
            ->assertOk();

        $record = StudentCase::where(
            'case_assignment_id',
            $assignment->id
        )->where(
            'estudiante_id',
            $student->id
        )->firstOrFail();

        $originalStartedAt = $record->started_at->toIso8601String();

        $this->actingAs($student)
            ->putJson('/4to/casos/CAS-QA06-ACCESS/secciones/admision', [
                'storage_key' => $storageKey,
                'storage_type' => 'local',
                'payload' => '{JSON_INVALIDO',
            ])
            ->assertStatus(422);

        $record->refresh();

        $this->assertSame(
            $originalStartedAt,
            $record->started_at->toIso8601String()
        );

        $this->assertSame('En desarrollo', $record->estado);
        $this->assertNull($record->submitted_at);

        $this->assertDatabaseCount('student_cases', 1);
        $this->assertDatabaseCount('case_sections', 1);

        $this->assertDatabaseHas('case_sections', [
            'student_case_id' => $record->id,
            'clave' => 'admision',
            'storage_key' => $storageKey,
            'storage_type' => 'local',
            'payload' => $originalPayload,
        ]);
    }
}
