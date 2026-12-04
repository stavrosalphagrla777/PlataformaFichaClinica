<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use Tests\TestCase;

class ThirdYearExamCitationIntegrityTest extends TestCase
{
    private const CODE = 'CAS-QA05-C';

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

    private function exam(): array
    {
        return ['form'=>['estado_conciencia'=>'Alerta','marcha'=>'Normal','facie'=>'Normotípica','hidratacion'=>'Adecuada','nutricion'=>'Normal','estado_general'=>'Estable','eva_habilitada'=>false,'eva'=>'','interpretacion_clinica'=>'Registro QA'], 'tables'=>[]];
    }

    private function citation(): array
    {
        return ['form'=>['fecha_hora'=>now()->addDays(7)->format('Y-m-d\TH:i'),'tipo_control'=>'Control QA','periodicidad'=>'Cada 6 meses','estado_citacion'=>'pendiente','indicaciones'=>'Indicaciones QA','educacion_paciente'=>'Educación QA','educacion_confirmada'=>true], 'tables'=>[]];
    }

    private function accept(string $section, array $payload): array
    {
        $assignment = $this->assignment();
        $student = $this->student();
        $record = $this->startRecord($assignment, $student);
        $this->putJson($this->saveUrl($section), $payload)->assertOk();
        $saved = json_decode($record->sections()->where('clave',$section)->firstOrFail()->payload,true,512,JSON_THROW_ON_ERROR);
        if ($section === 'citaciones-3ro') {
            $this->assertSame($student->name,$saved['form']['profesional_asignado']);
        }
        return $saved['form'];
    }

    public function test_c01_invalid_consciousness(): void
    {
        $payload = $this->exam();
        $payload['form']['estado_conciencia'] = 'INVALIDO';
        $this->reject('examen-fisico-3ro', $payload);
    }

    public function test_c02_invalid_gait(): void
    {
        $payload = $this->exam();
        $payload['form']['marcha'] = 'INVALIDO';
        $this->reject('examen-fisico-3ro', $payload);
    }

    public function test_c03_invalid_eva_high(): void
    {
        $payload = $this->exam();
        $payload['form']['eva'] = '11';
        $payload['form']['eva_habilitada'] = true;
        $this->reject('examen-fisico-3ro', $payload);
    }

    public function test_c04_invalid_eva_fraction(): void
    {
        $payload = $this->exam();
        $payload['form']['eva'] = '2.5';
        $payload['form']['eva_habilitada'] = true;
        $this->reject('examen-fisico-3ro', $payload);
    }

    public function test_c05_invalid_eva_negative(): void
    {
        $payload = $this->exam();
        $payload['form']['eva'] = '-1';
        $payload['form']['eva_habilitada'] = true;
        $this->reject('examen-fisico-3ro', $payload);
    }

    public function test_c06_invalid_date(): void
    {
        $payload = $this->citation();
        $payload['form']['fecha_hora'] = '2026-02-30T10:00';
        $this->reject('citaciones-3ro', $payload);
    }

    public function test_c07_invalid_status(): void
    {
        $payload = $this->citation();
        $payload['form']['estado_citacion'] = 'INVALIDO';
        $this->reject('citaciones-3ro', $payload);
    }

    public function test_c08_invalid_education_type(): void
    {
        $payload = $this->citation();
        $payload['form']['educacion_paciente'] = ['texto'];
        $this->reject('citaciones-3ro', $payload);
    }

    public function test_c09_optional_eva(): void
    {
        $saved = $this->accept('examen-fisico-3ro',$this->exam());
        $this->assertFalse($saved['eva_habilitada']);
        $this->assertTrue(in_array($saved['eva'],[null,''],true));
    }

    public function test_c10_eva_zero(): void
    {
        $payload = $this->exam();
        $payload['form']['eva_habilitada'] = true;
        $payload['form']['eva'] = '0';
        $saved = $this->accept('examen-fisico-3ro',$payload);
        $this->assertSame('0',(string)$saved['eva']);
    }

    public function test_c11_professional_is_server_owned(): void
    {
        $payload = $this->citation();
        $payload['form']['profesional_asignado'] = 'Nombre manipulado QA';
        $saved = $this->accept('citaciones-3ro',$payload);
        $this->assertNotSame('Nombre manipulado QA',$saved['profesional_asignado']);
    }

    public function test_c12_citation_persists_education(): void
    {
        $payload = $this->citation();
        $saved = $this->accept('citaciones-3ro',$payload);
        foreach ($payload['form'] as $key => $value) {
            $this->assertSame($value,$saved[$key]);
        }
    }
}
