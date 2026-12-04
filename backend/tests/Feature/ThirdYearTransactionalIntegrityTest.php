<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use Tests\TestCase;

class ThirdYearTransactionalIntegrityTest extends TestCase
{
    private const CODE = 'CAS-QA05-T';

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

    private function afterValidation(callable $change): void
    {
        $fired = false;
        \Illuminate\Support\Facades\Validator::resolver(
            function ($translator, $data, $rules, $messages, $attributes) use ($change, &$fired) {
                $validator = new \Illuminate\Validation\Validator($translator, $data, $rules, $messages, $attributes);
                $validator->after(function ($validator) use ($change, &$fired) {
                    if (!$fired && array_key_exists('form', $validator->getData()) && $validator->errors()->isEmpty()) {
                        $fired = true;
                        $change();
                    }
                });
                return $validator;
            }
        );
    }

    public function test_d09_submission_during_validation_prevents_save(): void
    {
        $assignment = $this->assignment(90);
        $record = $this->startRecord($assignment, $this->student());
        $before = $this->snapshot($record);
        $this->afterValidation(function () use ($record) {
            StudentCase::whereKey($record->id)->update(['estado' => 'Entregada', 'submitted_at' => now()]);
        });
        $response = $this->putJson($this->saveUrl(), $this->antecedentes('Cambio posterior al cierre'));
        $this->assertNotNull($record->fresh()->submitted_at);
        $response->assertStatus(423);
        $this->assertSame($before, $this->snapshot($record));
    }

    public function test_d10_expiry_during_validation_prevents_save(): void
    {
        $assignment = $this->assignment(90);
        $record = $this->startRecord($assignment, $this->student());
        $before = $this->snapshot($record);
        $this->afterValidation(function () { $this->travel(91)->minutes(); });
        try {
            $this->putJson($this->saveUrl(), $this->antecedentes('Cambio fuera de plazo'))->assertStatus(423);
            $this->assertSame($before, $this->snapshot($record));
        } finally {
            $this->travelBack();
        }
    }

    public function test_d11_valid_save_preserves_single_section(): void
    {
        $assignment = $this->assignment(90);
        $record = $this->startRecord($assignment, $this->student());
        $this->putJson($this->saveUrl(), $this->antecedentes('Actualizacion valida'))->assertOk();
        $this->assertSame(1, $record->sections()->count());
        $payload = json_decode($record->sections()->firstOrFail()->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Actualizacion valida', $payload['form']['motivo_consulta']);
    }
}
