<?php

namespace App\Http\Controllers\Delivery;

use App\Http\Controllers\Controller;
use App\Models\StudentCase;
use App\Models\CaseSection;
use App\Support\ActivityAudit;
use App\Support\CaseNotifications;
use App\Support\ThirdYear;
use App\Support\FourthYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ThirdYearController extends Controller
{
    private function record(Request $request, string $code, bool $start = true): StudentCase
    {
        $assignment = ThirdYear::assignment($request->user(), $code);

        // QA05 INC064-065: reject stale request context before creating a record.
        $expectedStudent = $request->header('X-Ficha-Student-Id');
        $expectedAssignment = $request->header('X-Ficha-Assignment-Id');
        abort_if($expectedStudent !== null && $expectedStudent !== (string) $request->user()->id,
            409, 'El contexto del estudiante ha cambiado. Recarga la página.');
        abort_if($expectedAssignment !== null && $expectedAssignment !== (string) $assignment->id,
            409, 'La asignación ha cambiado. Recarga la página.');

        $record = StudentCase::with('sections', 'assignment.clinicalCase')
            ->where('case_assignment_id', $assignment->id)
            ->where('estudiante_id', $request->user()->id)
            ->first();

        if (!$record && $start && FourthYear::canStart($assignment)) {
            $record = StudentCase::firstOrCreate(
                [
                    'case_assignment_id' => $assignment->id,
                    'estudiante_id' => $request->user()->id,
                ],
                [
                    'started_at' => now(),
                    'estado' => 'En desarrollo',
                ]
            );

            $record->load('sections', 'assignment.clinicalCase');
        }

        abort_unless($record, 409, 'Esta actividad no está disponible.');

        return $record;
    }

    public function show(Request $request, string $section)
    {
        abort_unless(isset(ThirdYear::SECTIONS[$section]), 404);

        $code = (string) $request->query('caso', '');

        abort_if(!$code, 404, 'Selecciona un caso asignado.');

        // QA05 INC067: resolve explicit records without falling back to the latest assignment.
        $explicit = $request->query('ficha');
        $current = true;
        if ($explicit !== null) {
            abort_unless(is_string($explicit) && ctype_digit($explicit) && (int) $explicit > 0, 404);
            $record = StudentCase::with('sections', 'assignment.clinicalCase')
                ->where('estudiante_id', $request->user()->id)
                ->whereKey($explicit)->firstOrFail();
            $assignment = $record->assignment;
            abort_unless($assignment->nivel === '3.º medio' && $assignment->clinicalCase->codigo === $code, 404);
            abort_unless(ThirdYear::isThirdYear($request->user()) && FourthYear::matchesCourse($request->user()->curso, $assignment->curso), 403);
            $latest = ThirdYear::assignmentsFor($request->user())
                ->whereHas('clinicalCase', fn ($q) => $q->where('codigo', $code))
                ->orderByDesc('inicio')->first();
            $current = $latest && $latest->id === $assignment->id;
        } else {
            $record = $this->record($request, $code);
        }

        $key = 'ficha-tp-3ro:' . $code . ':' . $section;
        $saved = $record->sections->firstWhere('clave', $section);

        $expiresAt = $record->started_at
            ->copy()
            ->addMinutes($record->assignment->effectiveDuration());

        if ($expiresAt->greaterThan($record->assignment->termino)) {
            $expiresAt = $record->assignment->termino;
        }

        $context = [
            'codigo' => $code,
            'section' => $section,
            'editable' => $current && FourthYear::editable($record),
            'status' => FourthYear::status($record, $record->assignment),
            'expires_at' => $expiresAt->toIso8601String(),
            'snapshot' => $saved ? json_decode($saved->payload, true) : null,
            'usuario' => $request->user()->name,
            'student_id' => $request->user()->id,
            'assignment_id' => $record->case_assignment_id,
            'record_id' => $record->id,
        ];

        return view('estudiante.' . $section, [
            'casoId' => $code,
            'thirdYearContext' => $context,
            'segmentario' => $record->assignment->clinicalCase->segmentario ?? [],
        ]);
    }

    public function save(Request $request, string $code, string $section)
    {
        abort_unless(isset(ThirdYear::SECTIONS[$section]), 404);

        $record = $this->record($request, $code);

        FourthYear::requireEditable($record);

        $data = $request->validate([
            'form' => 'required|array',
            'tables' => 'nullable|array',
        ]);

        if ($section === 'antecedentes-3ro') {
            // QA05 INC053-058: validate supplied fields before casting.
            $request->validate([
                'form.motivo_consulta' => 'required|string',
                'form.tiene_patologias' => 'nullable|string|in:si,no,no_informado',
                'form.tiene_alergias' => 'nullable|string|in:si,no,no_informado',
                'form.tiene_medicamentos' => 'nullable|string|in:si,no,no_informado',
            ]);
            $motivo = trim((string) ($data['form']['motivo_consulta'] ?? ''));

            if ($motivo === '') {
                throw ValidationException::withMessages([
                    'motivo_consulta' => 'Debes ingresar el motivo de consulta antes de guardar.',
                ]);
            }

            foreach ([
                'patologias' => 'patologias',
                'alergias' => 'alergias',
                'medicamentos' => 'medicamentos',
            ] as $radio => $table) {
                if (
                    ($data['form']['tiene_' . $radio] ?? '') === 'si'
                    && !collect($data['tables'][$table] ?? [])->contains(
                        fn ($row) => is_array($row)
                            && collect($row)->contains(
                                fn ($value) => is_scalar($value)
                                    && trim((string) $value) !== ''
                            )
                    )
                ) {
                    throw ValidationException::withMessages([
                        $table => 'Seleccionaste «Sí refiere» para ' . $table . '. Añade al menos un registro o cambia la opción.',
                    ]);
                }
            }

            // Las fichas de simulación se vinculan a StudentCase mediante CaseSection.
            // No crear registros clínicos externos con paciente_id fijo o inventado.
        }

        if ($section === 'signos-vitales-3ro') {
            $request->validate([
                'form.pas' => 'nullable|integer|min:1',
                'form.pad' => 'nullable|integer|min:1',
                'form.fc' => 'nullable|integer|min:0',
                'form.fr' => 'nullable|integer|min:0',
                'form.temperatura' => 'nullable|numeric|min:0',
                'form.spo2' => 'nullable|numeric|between:0,100',
                'form.glasgow' => 'nullable|integer|between:3,15',
                'form.peso' => 'nullable|numeric|min:0',
                'form.talla' => 'nullable|numeric|min:0',
                'form.imc' => 'nullable|numeric|between:1,100',
            ]);
            $peso = (float) ($data['form']['peso'] ?? 0);
            $talla = (float) ($data['form']['talla'] ?? 0);
            $imc = $data['form']['imc'] ?? null;

            if (
                $peso > 0
                && $talla > 0
                && (
                    !is_numeric($imc)
                    || abs((float) $imc - $peso / (($talla / 100) ** 2)) > .11
                )
            ) {
                throw ValidationException::withMessages([
                    'imc' => 'El IMC no corresponde al cálculo de peso y talla.',
                ]);
            }

            if (
                !empty($data['form']['glasgow'])
                && (
                    !is_numeric($data['form']['glasgow'])
                    || (int) $data['form']['glasgow'] < 3
                    || (int) $data['form']['glasgow'] > 15
                )
            ) {
                throw ValidationException::withMessages([
                    'glasgow' => 'La escala de Glasgow debe estar entre 3 y 15 o dejarse vacía.',
                ]);
            }
        }

        // QA05 INC059-063: validate exam and citation fields.
        if ($section === 'examen-fisico-3ro') {
            // QA05 INC069: persist only student-owned exam fields.
            $data['form'] = array_intersect_key($data['form'], array_flip([
                'estado_conciencia', 'marcha', 'facie', 'hidratacion',
                'nutricion', 'estado_general', 'eva_habilitada', 'eva',
                'interpretacion_clinica',
            ]));
            $data['tables'] = [];
            $request->validate([
                'form.estado_conciencia' => ['nullable', 'string', \Illuminate\Validation\Rule::in(['Lúcido, orientado', 'Alerta', 'Somnoliento', 'Responde a la voz', 'Responde al dolor', 'No responde', 'No evaluable'])],
                'form.marcha' => ['nullable', 'string', \Illuminate\Validation\Rule::in(['Normal, estable', 'Normal', 'Estable con apoyo', 'Inestable', 'No deambula', 'No evaluable'])],
                'form.eva' => 'nullable|integer|between:0,10',
            ]);
        }

        if ($section === 'citaciones-3ro') {
            $request->validate([
                'form.fecha_hora' => 'nullable|date_format:Y-m-d\TH:i',
                'form.estado_citacion' => 'nullable|string|in:agendada,pendiente,reprogramada,cancelada,realizada',
                'form.educacion_paciente' => 'nullable|string',
            ]);
            $data['form']['profesional_asignado'] = $request->user()->name;
        }

        $payload = json_encode(
            [
                'form' => $data['form'],
                'tables' => $data['tables'] ?? [],
            ],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );

        abort_if(strlen($payload) > 524288, 422, 'Registro demasiado extenso.');

        // QA05 INC066: serialize saving with final submission.
        DB::transaction(function () use ($record, $section, $code, $payload) {
            $locked = StudentCase::with('assignment.clinicalCase')
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            FourthYear::requireEditable($locked);

            CaseSection::updateOrCreate(
                [
                    'student_case_id' => $locked->id,
                    'clave' => $section,
                ],
                [
                    'storage_key' => 'ficha-tp-3ro:' . $code . ':' . $section,
                    'storage_type' => 'local',
                    'payload' => $payload,
                ]
            );

            $locked->touch();
        });

        return response()->json([
            'message' => 'Registro guardado correctamente.',
        ]);
    }

    public function submit(Request $request, string $code)
    {
        $record = $this->record($request, $code, false);

        DB::transaction(function () use ($request, $record) {
            $locked = StudentCase::with('assignment.clinicalCase')
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            FourthYear::requireEditable($locked);

            abort_unless(
                $locked->sections()->where('clave', 'citaciones-3ro')->exists(),
                422,
                'Guarda primero la sección final de Citaciones y próximos controles.'
            );

            $locked->update([
                'estado' => 'Entregada',
                'submitted_at' => now(),
            ]);

            ActivityAudit::submission($request->user(), $locked);

            CaseNotifications::submitted($locked);
        });

        return response()->json([
            'message' => 'Ficha entregada correctamente.',
        ]);
    }
}
