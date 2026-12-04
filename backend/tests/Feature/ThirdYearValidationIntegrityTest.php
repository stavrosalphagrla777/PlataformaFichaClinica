<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use Tests\TestCase;

class ThirdYearValidationIntegrityTest extends TestCase
{
    private const CODE = 'CAS-QA05-B';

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

    private function vitales(): array
    {
        return ['form' => ['pas'=>'120','pad'=>'80','fc'=>'69','fr'=>'16','temperatura'=>'37.1','spo2'=>'95','peso'=>'70','talla'=>'170','imc'=>'24.2','glasgow'=>'','interpretacion'=>'Registro QA'], 'tables'=>[]];
    }

    private function reject(string $section, array $payload): void
    {
        $assignment = $this->assignment();
        $student = $this->student();
        $record = $this->startRecord($assignment, $student);
        $before = $record->sections()->orderBy('id')->get()->map(fn ($s) => $s->getRawOriginal())->all();
        $original = $record->fresh()->getRawOriginal();
        $this->putJson($this->saveUrl($section), $payload)->assertStatus(422);
        $this->assertSame($before, $record->sections()->orderBy('id')->get()->map(fn ($s) => $s->getRawOriginal())->all());
        $this->assertSame($original, $record->fresh()->getRawOriginal());
    }

    public function test_b01_blank_reason(): void
    {
        $payload = $this->antecedentes();
        $payload['form']['motivo_consulta'] = '   ';
        $this->reject('antecedentes-3ro', $payload);
    }

    public function test_b02_invalid_radio(): void
    {
        $payload = $this->antecedentes();
        $payload['form']['tiene_patologias'] = 'invalido';
        $this->reject('antecedentes-3ro', $payload);
    }

    public function test_b03_missing_allergy_rows(): void
    {
        $payload = $this->antecedentes();
        $payload['form']['tiene_alergias'] = 'si';
        $this->reject('antecedentes-3ro', $payload);
    }

    public function test_b04_array_reason(): void
    {
        $payload = $this->antecedentes();
        $payload['form']['motivo_consulta'] = ['texto'];
        $this->reject('antecedentes-3ro', $payload);
    }

    public function test_b05_valid_vitals_optional_glasgow(): void
    {
        $assignment = $this->assignment();
        $record = $this->startRecord($assignment, $this->student());
        $payload = $this->vitales();
        $this->putJson($this->saveUrl('signos-vitales-3ro'), $payload)->assertOk();
        $saved = json_decode($record->sections()->where('clave','signos-vitales-3ro')->firstOrFail()->payload, true);
        $this->assertSame('24.2', $saved['form']['imc']);
        $this->assertEmpty($saved['form']['glasgow']);
    }

    public function test_b06_wrong_imc(): void
    {
        $payload = $this->vitales();
        $payload['form']['imc'] = '30';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b07_zero_glasgow(): void
    {
        $payload = $this->vitales();
        $payload['form']['glasgow'] = '0';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b08_fractional_glasgow(): void
    {
        $payload = $this->vitales();
        $payload['form']['glasgow'] = '15.9';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b09_negative_weight(): void
    {
        $payload = $this->vitales();
        $payload['form']['peso'] = '-70';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b10_negative_height(): void
    {
        $payload = $this->vitales();
        $payload['form']['talla'] = '-170';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b11_spo2_above_max(): void
    {
        $payload = $this->vitales();
        $payload['form']['spo2'] = '101';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b12_negative_heart_rate(): void
    {
        $payload = $this->vitales();
        $payload['form']['fc'] = '-1';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b13_nonnumeric_temperature(): void
    {
        $payload = $this->vitales();
        $payload['form']['temperatura'] = 'texto';
        $this->reject('signos-vitales-3ro', $payload);
    }

    public function test_b14_zero_systolic(): void
    {
        $payload = $this->vitales();
        $payload['form']['pas'] = '0';
        $this->reject('signos-vitales-3ro', $payload);
    }

}
