<?php

namespace App\Http\Controllers\Delivery;

use App\Http\Controllers\Controller;
use App\Models\CaseSection;
use App\Models\ExamAttachment;
use App\Models\StudentCase;
use App\Support\ActivityAudit;
use App\Support\CaseNotifications;
use App\Support\FourthYear;
use App\Support\ThirdYear;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use League\Flysystem\FilesystemException;

/**
 * Flujo de estudiantes de 4.º medio: acceso a casos, snapshots, persistencia JSON
 * por sección y entrega definitiva. Autorización por usuario, curso, estado y plazo del caso.
 */
class StudentCaseController extends Controller
{
    /** Consulta casos asignados al estudiante y estado de cada ficha. */
    public function index(Request $request)
    {
        $third = ThirdYear::isThirdYear($request->user());

        $assignments = (
            $third
                ? ThirdYear::assignmentsFor($request->user())
                : FourthYear::assignmentsFor($request->user())
        )->orderByDesc('inicio')->get();

        $currentIds = $assignments->unique(fn ($assignment) => $assignment->clinicalCase->codigo)->pluck('id');
        $studentRecords = StudentCase::with('evaluation', 'assignment.clinicalCase')
            ->where('estudiante_id', $request->user()->id)
            ->get()
            ->filter(function ($record) use ($request, $third) {
                $assignment = $record->assignment;
                $level = $third ? '3.º medio' : '4.º medio';
                return $assignment && $assignment->clinicalCase
                    && ($third || FourthYear::isFourthYear($request->user()))
                    && $assignment->nivel === $level
                    && $assignment->clinicalCase->nivel === $level
                    && FourthYear::matchesCourse($request->user()->curso, $assignment->curso);
            })->keyBy('case_assignment_id');

        $assignments = $assignments->filter(fn ($assignment) => $currentIds->contains($assignment->id))
            ->concat($studentRecords->map(fn ($record) => $record->assignment))
            ->unique('id')->sortByDesc('inicio')->values();

        $casosPayload = $assignments->map(function ($assignment) use ($studentRecords, $currentIds) {
            $case = $assignment->clinicalCase;
            $record = $studentRecords->get($assignment->id);
            $historical = !$currentIds->contains($assignment->id);
            $state = FourthYear::status($record, $assignment);
            if ($historical && $state !== 'Entregada') $state = 'Tiempo agotado';

            return [
                'id' => $case->codigo,
                'record_id' => $record?->id,
                'historical' => $historical,
                'esi' => $case->esi ? substr($case->esi, -1) : 'Sin clasificar',
                'name' => $case->titulo,
                'patient' => $case->paciente ?: 'Paciente simulado',
                'type' => $case->tipo === 'Material de apoyo' ? 'Apoyo' : $case->tipo,
                'assigned' => $assignment->inicio->format('d/m/Y H:i'),
                'modified' => $record?->updated_at?->format('d/m/Y H:i') ?: 'Sin modificaciones',
                'status' => $state === 'Entregada'
                    ? 'Finalizado'
                    : (
                        $state === 'Tiempo agotado'
                            ? 'Tiempo agotado'
                            : (
                                now()->lessThan($assignment->inicio)
                                    ? 'Programada'
                                    : $state
                            )
                    ),
                'grade' => $record?->evaluation?->estado === 'finalizada'
                    ? $record->evaluation->nota
                    : null,
                'achievement' => $record?->evaluation?->estado === 'finalizada'
                    ? (int) $record->evaluation->porcentaje
                    : null,
                'description' => strip_tags($case->descripcion),
                'available' => !$historical && FourthYear::canStart($assignment),
                'nivel' => $case->nivel,
            ];
        })->all();

        return view('estudiante.casos', compact('casosPayload'));
    }

    /** Presenta resumen del caso y evaluación publicada al estudiante autorizado. */
    public function showRecord(Request $request, string $id)
    {
        $record = StudentCase::with('evaluation', 'sections', 'assignment.clinicalCase')
            ->where('estudiante_id', $request->user()->id)
            ->whereKey($id)->firstOrFail();
        $assignment = $record->assignment;
        $third = $assignment->nivel === '3.º medio';
        abort_unless($third ? ThirdYear::isThirdYear($request->user()) : FourthYear::isFourthYear($request->user()), 403);
        abort_unless(FourthYear::matchesCourse($request->user()->curso, $assignment->curso), 403);
        return view($third ? 'estudiante.detalle-caso-tercero' : 'estudiante.detalle-caso-integrado', [
            'case' => $assignment->clinicalCase,
            'assignment' => $assignment,
            'record' => $record,
            'status' => FourthYear::status($record, $assignment),
            'canStart' => false,
            'editable' => false,
            'sections' => $third ? ThirdYear::SECTIONS : FourthYear::SECTIONS,
        ]);
    }

    public function show(Request $request, string $id)
    {
        $third = ThirdYear::isThirdYear($request->user());

        $assignment = $third
            ? ThirdYear::assignment($request->user(), $id)
            : FourthYear::assignment($request->user(), $id);

        $record = StudentCase::with('evaluation', 'sections')
            ->where('case_assignment_id', $assignment->id)
            ->where('estudiante_id', $request->user()->id)
            ->first();

        return view(
            $third
                ? 'estudiante.detalle-caso-tercero'
                : 'estudiante.detalle-caso-integrado',
            [
                'case' => $assignment->clinicalCase,
                'assignment' => $assignment,
                'record' => $record,
                'status' => FourthYear::status($record, $assignment),
                'canStart' => FourthYear::canStart($assignment),
                'editable' => $record
                    ? FourthYear::editable($record)
                    : FourthYear::canStart($assignment),
                'sections' => $third
                    ? ThirdYear::SECTIONS
                    : FourthYear::SECTIONS,
            ]
        );
    }

    /** Obtiene o inicializa la ficha propia dentro del periodo autorizado. */
    private function getStudentRecord(
        Request $request,
        string $code,
        bool $start = false
    ): StudentCase {
        $assignment = FourthYear::assignment($request->user(), $code);

        // OBS-SV-01: comprobar el contexto esperado de la ficha.
        $expectedAssignmentId = $request->header('X-Ficha-Assignment-Id');
        $expectedStudentId = $request->header('X-Ficha-Student-Id');

        abort_if(
            $expectedAssignmentId !== null &&
            $expectedAssignmentId !== (string) $assignment->id,
            409,
            'La asignación de la ficha ha cambiado. Recarga la página.'
        );

        abort_if(
            $expectedStudentId !== null &&
            $expectedStudentId !== (string) $request->user()->id,
            409,
            'El contexto del estudiante ha cambiado. Recarga la página.'
        );

        $record = StudentCase::where('case_assignment_id', $assignment->id)
            ->where('estudiante_id', $request->user()->id)
            ->first();

        if (! $record && $start && FourthYear::canStart($assignment)) {
            $attributes = [
                'case_assignment_id' => $assignment->id,
                'estudiante_id' => $request->user()->id,
            ];

            try {
                $record = StudentCase::firstOrCreate(
                    $attributes,
                    [
                        'started_at' => now(),
                        'estado' => 'En desarrollo',
                    ]
                );
            } catch (UniqueConstraintViolationException $exception) {
                // QA-06 INC-071: recuperar la ficha creada concurrentemente.
                $record = StudentCase::query()
                    ->where($attributes)
                    ->lockForUpdate()
                    ->first();

                if (! $record) {
                    throw $exception;
                }
            } catch (\Illuminate\Database\QueryException $exception) {
                $info = $exception->errorInfo;
                if (($info[0] ?? null) === '23000'
                    && (int) ($info[1] ?? 0) === 1452
                    && str_contains((string) ($info[2] ?? ''), 'CONSTRAINT `student_cases_case_assignment_id_foreign`')) {
                    abort(409, 'La asignación ya no está disponible. Actualiza Mis casos.');
                }
                throw $exception;
            }
        }

        abort_unless(
            $record,
            409,
            'Aún no has iniciado este caso o su periodo está fuera de plazo.'
        );

        $record->load('assignment.clinicalCase');

        return $record;
    }

    /** Entrega al frontend las secciones JSON previamente guardadas. */
    public function snapshots(Request $request, string $code)
    {
        $record = $this->getStudentRecord($request, $code);

        return response()->json([
            'assignment_id' => $record->case_assignment_id,
            'student_id' => $record->estudiante_id,
            'data' => $record->sections()->get([
                'clave',
                'storage_key',
                'storage_type',
                'payload',
                'updated_at',
            ]),
        ]);
    }

    /** Valida clave y JSON y guarda sección si la ficha está editable. */
    public function saveSection(
        Request $request,
        string $code,
        string $section
    ) {
        // QA-06 INC-070: revertir la creacion de la ficha si falla el guardado.
        return DB::transaction(function () use ($request, $code, $section) {
            abort_unless(isset(FourthYear::SECTIONS[$section]), 404);

            $record = $this->getStudentRecord($request, $code, true);

            FourthYear::requireEditable($record);

            $data = $request->validate([
                'storage_key' => 'required|string|max:160',
                'storage_type' => ['required', Rule::in(['session', 'local'])],
                'payload' => 'required|string|max:524288',
            ]);

            abort_unless(
                $data['storage_key'] === FourthYear::storageKey($section, $code)
                && $data['storage_type'] === FourthYear::SECTIONS[$section][2],
                422,
                'La clave del registro no corresponde al caso y sección.'
            );

            try {
                $decoded = json_decode(
                    $data['payload'],
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
            } catch (\JsonException $exception) {
                abort(422, 'El registro debe estar codificado como JSON válido.');
            }

            // QA-06 INC-072: validar la estructura de admision.
            if ($section === 'admision') {
                abort_unless(is_object(json_decode($data['payload'])), 422, 'El registro de admision debe ser un objeto JSON.');
            }

            // COR-QA-002 INC-008, INC-009 e INC-010:
            // Validar propiedad, existencia, URL y unicidad de los adjuntos.
            if ($section === 'examenes') {
                abort_unless(
                    is_array($decoded) && array_is_list($decoded),
                    422,
                    'El registro de exámenes no tiene un formato válido.'
                );

                // QA-07: serialize historical comparison with other section saves.
                $record = StudentCase::with('assignment.clinicalCase')->whereKey($record->id)->lockForUpdate()->firstOrFail();
                FourthYear::requireEditable($record);
                $previous = CaseSection::where('student_case_id', $record->id)->where('clave', 'examenes')->lockForUpdate()->first();
                $historical = json_decode($previous?->payload ?? '[]', true);
                // QA-07 INC-076: unique request identifiers.
                $seenRequestIds = [];
                foreach ($decoded as $item) {
                    $id = is_array($item) ? ($item['id'] ?? null) : null;
                    abort_unless(is_string($id) && trim($id) !== '' && mb_strlen($id) <= 160, 422, 'Identificador de solicitud no valido.');
                    $key = 'request:'.$id;
                    abort_if(isset($seenRequestIds[$key]), 422, 'Identificador de solicitud repetido.');
                    $seenRequestIds[$key] = true;
                }
                $usedAttachmentPaths = [];

                foreach ($decoded as $solicitudIndex => $solicitud) {
                    abort_unless(
                        is_array($solicitud),
                        422,
                        'La solicitud de examen no es válida.'
                    );

                    $materiales = $solicitud['materiales'] ?? [];

                    abort_unless(
                        is_array($materiales),
                        422,
                        'Los materiales de examen no son válidos.'
                    );

                    $usedContentHashes = [];
                    $historicalPaths = [];
                    $requestId = $solicitud['id'] ?? null;
                    if (is_string($requestId) && $requestId !== '') {
                        foreach ((array) $historical as $oldRequest) {
                            if (($oldRequest['id'] ?? null) !== $requestId) continue;
                            foreach ((array) ($oldRequest['materiales'] ?? []) as $oldMaterial) {
                                $oldPath = $oldMaterial['archivoPath'] ?? null;
                                if (is_string($oldPath)) $historicalPaths[$oldPath] = true;
                            }
                        }
                    }

                    foreach ($materiales as $materialIndex => $material) {
                        abort_unless(
                            is_array($material),
                            422,
                            'El material de examen no es válido.'
                        );

                        $path = $material['archivoPath'] ?? null;
                        $url = $material['archivoUrl'] ?? null;

                        // Se permiten resultados sin archivo adjunto.
                        if ($path === null && $url === null) {
                            continue;
                        }

                        $prefix = "clinical-exams/{$record->id}/";

                        // INC-008: validar propiedad del archivo.
                        abort_unless(
                            is_string($path) &&
                            str_starts_with($path, $prefix),
                            422,
                            'El archivo no pertenece a esta ficha clínica.'
                        );

                        $filename = substr($path, strlen($prefix));

                        abort_unless(
                            preg_match(
                                '/^[A-Za-z0-9]{40}\.(?:jpg|jpeg|png|pdf)$/i',
                                $filename
                            ) === 1,
                            422,
                            'El nombre del archivo adjunto no es válido.'
                        );

                        // INC-009: comprobar existencia física.
                        abort_unless(
                            \Storage::disk('local')->exists($path),
                            422,
                            'El archivo adjunto no existe.'
                        );

                        // INC-010: impedir duplicación entre solicitudes.
                        abort_if(
                            isset($usedAttachmentPaths[$path]),
                            422,
                            'El archivo adjunto ya está asociado a una solicitud de examen.'
                        );

                        $usedAttachmentPaths[$path] = true;

                        // QA-07 INC-075: reject identical content within one exam request.
                        $contentHash = @hash_file('sha256', \Storage::disk('local')->path($path));
                        abort_unless(is_string($contentHash), 503, 'No fue posible verificar el archivo adjunto.');
                        $isHistorical = isset($historicalPaths[$path]);
                        $attachment = ExamAttachment::where('path', $path)->lockForUpdate()->first();
                        if ($attachment) {
                            abort_unless((int) $attachment->student_case_id === (int) $record->id
                                && hash_equals($attachment->sha256, $contentHash)
                                && ($attachment->solicitud_id === null || $attachment->solicitud_id === $requestId),
                                422, 'El adjunto no corresponde a esta solicitud.');
                            $attachment->update(['solicitud_id' => $requestId, 'status' => 'associated']);
                        }
                        abort_if(isset($usedContentHashes[$contentHash]) && (!$isHistorical || !$usedContentHashes[$contentHash]), 422, 'El contenido del archivo ya esta asociado a esta solicitud de examen.');
                        $usedContentHashes[$contentHash] = $isHistorical;

                        // COR-QA-002 INC-013 a INC-016: ruta canónica independiente del dominio.
                        $parameters = ['code' => $code, 'filename' => $filename];
                        $relativeUrl = route('delivery.student.file', $parameters, false);
                        $absoluteUrl = route('delivery.student.file', $parameters);
                        $allowedUrls = [$relativeUrl, $absoluteUrl];

                        foreach ((array) config('app.legacy_attachment_origins', []) as $origin) {
                            if (is_string($origin) && preg_match('~^https?://[a-zA-Z0-9.-]+(?::[0-9]+)?/?$~D', $origin)) {
                                $allowedUrls[] = rtrim($origin, '/').$relativeUrl;
                            }
                        }

                        abort_unless(
                            is_string($url) && in_array($url, $allowedUrls, true),
                            422,
                            'La URL del archivo adjunto no es válida.'
                        );

                        $decoded[$solicitudIndex]['materiales'][$materialIndex]['archivoUrl'] = $relativeUrl;
                    }
                }
            }

            if ($section === 'examenes') {
                $data['payload'] = json_encode($decoded, JSON_THROW_ON_ERROR);
            }

            // Verifica que el IMC coincida con el peso y la talla registrados.
            if ($section === 'signos-vitales') {
                // QA-06 INC-073: impedir la evasion de la validacion del IMC.
                $measurements = json_decode($data['payload']);
                abort_unless(is_array($measurements), 422, 'Los signos vitales deben ser una lista de mediciones.');
                foreach ($measurements as $measurement) {
                    abort_unless(is_object($measurement), 422, 'La medicion de signos vitales no es valida.');
                }
                foreach ($decoded as $measure) {
                    foreach (['pas'=>[1,300], 'pad'=>[1,200], 'fc'=>[20,250], 'fr'=>[5,60], 'spo2'=>[50,100], 'temp'=>[30,43], 'hgt'=>[20,600], 'glasgow'=>[3,15], 'peso'=>[1,350], 'talla'=>[30,250], 'imc'=>[1,100]] as $field => [$min,$max]) {
                        $value = $measure[$field] ?? null;
                        abort_if($value !== null && (!is_numeric($value) || $value < $min || $value > $max), 422, 'Valor fuera de rango: '.$field);
                    }
                    abort_if(isset($measure['pas'], $measure['pad']) && $measure['pas'] <= $measure['pad'], 422, 'Presion arterial no valida.');
                    if (! is_array($measure)) {
                        continue;
                    }

                    $peso = (float) ($measure['peso'] ?? 0);
                    $talla = (float) ($measure['talla'] ?? 0);
                    $imc = $measure['imc'] ?? null;

                    if (
                        $peso > 0 &&
                        $talla > 0 &&
                        (
                            ! is_numeric($imc) ||
                            abs(
                                (float) $imc -
                                $peso / (($talla / 100) ** 2)
                            ) > .11
                        )
                    ) {
                        abort(
                            422,
                            'El IMC registrado no coincide con peso y talla.'
                        );
                    }
                }
            }

            // COR-QA-002 INC-021: serializar el guardado con la entrega definitiva.
            $saved = DB::transaction(function () use ($record, $section, $data) {
                $locked = StudentCase::with('assignment.clinicalCase')
                    ->whereKey($record->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                FourthYear::requireEditable($locked);

                $saved = CaseSection::updateOrCreate([
                    'student_case_id' => $locked->id,
                    'clave' => $section,
                ], $data);

                $locked->touch();

                return $saved;
            });

            return response()->json([
                'message' => 'Registro guardado correctamente.',
                'assignment_id' => $record->case_assignment_id,
                'student_id' => $record->estudiante_id,
                'updated_at' => $saved->updated_at->toIso8601String(),
            ]);
        });
    }

    /** Cierra definitivamente una ficha de 4.º y audita una sola entrega. */
    public function submit(Request $request, string $code)
    {
        $record = $this->getStudentRecord($request, $code);

        $submitted = DB::transaction(function () use ($request, $record) {
            // Bloqueo de fila: dos clics simultáneos no generan dos eventos de entrega.
            $locked = StudentCase::with('assignment.clinicalCase')
                ->whereKey($record->id)
                ->lockForUpdate()
                ->firstOrFail();

            FourthYear::requireEditable($locked);

            if (! $locked->sections()->where('clave', 'destino')->exists()) {
                abort(
                    422,
                    'Guarda primero la sección final Destino y cierre.'
                );
            }

            // QA-06 INC-074: validar destino antes de cerrar la ficha.
            $destination = $locked->sections()->where('clave', 'destino')->firstOrFail();
            $destinationData = json_decode($destination->payload, true);
            abort_unless(is_array($destinationData), 422, 'Destino no valido.');
            foreach (['diagnostico'=>3000, 'resumen'=>4000] as $field => $max) {
                $value = $destinationData[$field] ?? null;
                abort_unless(is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max, 422, 'Completa el campo '.$field.' antes de entregar.');
            }
            abort_unless(in_array($destinationData['destino'] ?? null, ['Alta', "Observaci\u{00F3}n", "Hospitalizaci\u{00F3}n", "Pabell\u{00F3}n", "Derivaci\u{00F3}n", 'UCI', 'Fallecimiento'], true), 422, 'Selecciona un destino valido.');
            $observations = $destinationData['observaciones'] ?? '';
            abort_unless(is_string($observations) && mb_strlen($observations) <= 3000, 422, 'Observaciones no validas.');

            $locked->update([
                'estado' => 'Entregada',
                'submitted_at' => now(),
            ]);

            ActivityAudit::submission($request->user(), $locked);

            // Notifica al estudiante que su ficha fue entregada.
            CaseNotifications::submitted($locked);

            return $locked;
        });

        return response()->json([
            'message' => 'Ficha entregada. Ya no puede modificarse.',
            'submitted_at' => $submitted->submitted_at->toIso8601String(),
        ]);
    }

    public function uploadExamFile(
        Request $request,
        string $code,
        string $section
    ) {
        abort_unless($section === 'examenes', 404);

        $storedPath = null;

        $operation = function () use (
            $request,
            $code,
            &$storedPath
        ) {
            $record = $this->getStudentRecord(
                $request,
                $code,
                true
            );

            FourthYear::requireEditable($record);

            $request->validate([
                'archivo' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
                'solicitud_id' => 'sometimes|required|string|max:160',
            ]);

            $file = $request->file('archivo');
            // QA-07 INC-077/078: lock the same parent as saveSection and submit.
            $record = StudentCase::with('assignment.clinicalCase')->whereKey($record->id)->lockForUpdate()->firstOrFail();
            FourthYear::requireEditable($record);
            $context = $request->input('solicitud_id');
            $incomingHash = @hash_file('sha256', $file->getRealPath());
            abort_unless(is_string($incomingHash), 503, 'No fue posible verificar el archivo adjunto.');
            $snapshot = CaseSection::where('student_case_id', $record->id)->where('clave', 'examenes')->lockForUpdate()->first();
            $requests = json_decode($snapshot?->payload ?? '[]', true);
            $matches = array_values(array_filter((array) $requests, fn ($item) => ($item['id'] ?? null) === $context));
            if ($context !== null) {
                abort_unless(count($matches) === 1, 422, 'La solicitud de examen no existe en esta ficha.');
                $pending = ExamAttachment::where('student_case_id', $record->id)->where('solicitud_id', $context)
                    ->where('sha256', $incomingHash)->where('status', 'pending')->lockForUpdate()->first();
            }
            foreach ($context === null ? (array) $requests : $matches as $item) {
                foreach ((array) ($item['materiales'] ?? []) as $material) {
                    $oldPath = $material['archivoPath'] ?? null;
                    if ($oldPath === null) continue;
                    abort_unless(is_string($oldPath) && preg_match('~^clinical-exams/'.$record->id.'/[A-Za-z0-9]{40}\.(?:jpg|jpeg|png|pdf)$~iD', $oldPath), 422, 'El archivo no pertenece a esta ficha clinica.');
                    $oldHash = @hash_file('sha256', \Storage::disk('local')->path($oldPath));
                    abort_unless(is_string($oldHash), 503, 'No fue posible verificar el archivo adjunto.');
                    abort_if($incomingHash === $oldHash, 422, 'El contenido del archivo ya esta asociado.');
                }
            }
            // QA-07 INC-079: recover a valid pending upload without writing again.
            if (isset($pending)) {
                $path = $pending->path;
                abort_unless(is_string($path) && preg_match('~^clinical-exams/'.$record->id.'/[A-Za-z0-9]{40}\.(?:jpg|jpeg|png|pdf)$~iD', $path), 422, 'El adjunto no corresponde a esta ficha.');
                $disk = \Storage::disk('local');
                try {
                    $existingHash = $disk->exists($path) ? @hash_file('sha256', $disk->path($path)) : false;
                } catch (\League\Flysystem\FilesystemException $exception) {
                    report($exception);
                    abort(503, 'No fue posible verificar el archivo adjunto.');
                }
                abort_unless(is_string($existingHash) && hash_equals($incomingHash, $existingHash), 503, 'No fue posible verificar el archivo adjunto.');
                FourthYear::requireEditable($record);
                return response()->json([
                    'message' => 'Archivo subido correctamente.',
                    'path' => $path,
                    'url' => route('delivery.student.file', ['code' => $code, 'filename' => basename($path)], false),
                    'name' => $file->getClientOriginalName(),
                    'mime' => $file->getMimeType(),
                    'size' => $file->getSize(),
                ]);
            }
            $filename = $file->hashName();

            // QA-06 INC-070: limpiar escrituras parciales.
            $expectedPath = "clinical-exams/{$record->id}/{$filename}";

            // Evitar sobrescribir un archivo preexistente.
            // QA-06 INC-070: controlar excepciones de exists().
            try {
                $pathExists = \Storage::disk('local')->exists($expectedPath);
            } catch (\League\Flysystem\FilesystemException $exception) {
                report($exception);

                abort(
                    503,
                    'No fue posible almacenar el archivo adjunto. Intente nuevamente.'
                );
            }

            abort_if(
                $pathExists,
                503,
                'No fue posible almacenar el archivo adjunto. Intente nuevamente.'
            );

            // Registrar la ruta antes de iniciar la escritura.
            $storedPath = $expectedPath;

            // COR-QA-002 INC-020: controlar errores de escritura del disco.
            try {
                $path = $file->storeAs(
                    "clinical-exams/{$record->id}",
                    $filename,
                    'local'
                );
            } catch (FilesystemException $exception) {
                report($exception);

                abort(
                    503,
                    'No fue posible almacenar el archivo adjunto. Intente nuevamente.'
                );
            }

            abort_if(
                $path === false,
                503,
                'No fue posible almacenar el archivo adjunto. Intente nuevamente.'
            );

            $storedPath = $path;

            // COR-QA-002 INC-017 a INC-019:
            // comprobar el estado actualizado despues de escribir.
            DB::transaction(function () use ($record) {
                $locked = StudentCase::with('assignment.clinicalCase')
                    ->whereKey($record->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                FourthYear::requireEditable($locked);
            });

            ExamAttachment::create([
                'student_case_id' => $record->id,
                'solicitud_id' => $context,
                'path' => $path,
                'sha256' => $incomingHash,
                'status' => 'pending',
            ]);

            return response()->json([
                'message' => 'Archivo subido correctamente.',
                'path' => $path,
                'url' => route('delivery.student.file', [
                    'code' => $code,
                    'filename' => $filename,
                ], false),
                'name' => $file->getClientOriginalName(),
                'mime' => $file->getMimeType(),
                'size' => $file->getSize(),
            ]);
        };

        try {
            return DB::transaction($operation);
        } catch (\Throwable $exception) {
            // El almacenamiento fisico no participa en el rollback.
            // Limpiar exclusivamente el archivo de esta solicitud.
            if ($storedPath !== null) {
                try {
                    $disk = \Storage::disk('local');

                    if ($disk->exists($storedPath) && ! $disk->delete($storedPath)) {
                        report(new \RuntimeException(
                            'No fue posible limpiar un adjunto rechazado.'
                        ));
                    }
                } catch (\Throwable $cleanupException) {
                    report($cleanupException);
                }
            }

            throw $exception;
        }
    }


    /** Entrega archivo únicamente al estudiante dueño de la ficha. */
    public function downloadExamFile(
        Request $request,
        string $code,
        string $filename
    ) {
        abort_unless(
            preg_match(
                '/^[A-Za-z0-9]{40}\.(?:jpg|jpeg|png|pdf)$/i',
                $filename
            ) === 1,
            404
        );

        // QA09 INC087: retain current uploads and resolve associated historical files.
        $user = $request->user();
        abort_unless(FourthYear::isFourthYear($user), 404);
        $records = StudentCase::with(['assignment.clinicalCase', 'sections'])
            ->where('estudiante_id', $user->id)
            ->whereHas('assignment.clinicalCase', fn ($q) => $q->where('codigo', $code))
            ->get();
        $current = FourthYear::assignmentsFor($user)
            ->whereHas('clinicalCase', fn ($q) => $q->where('codigo', $code))
            ->orderByDesc('inicio')->first();
        $paths = [];
        foreach ($records as $record) {
            $assignment = $record->assignment;
            if ($assignment->nivel !== '4.º medio' || $assignment->clinicalCase->nivel !== '4.º medio'
                || !FourthYear::matchesCourse($user->curso, $assignment->curso)) continue;
            $candidate = "clinical-exams/{$record->id}/{$filename}";
            if (!\Storage::disk('local')->exists($candidate)) continue;
            if ($current && $current->id === $assignment->id) {
                $paths[] = $candidate;
                continue;
            }
            foreach ($record->sections->where('clave', 'examenes') as $section) {
                $exams = json_decode($section->payload ?? '', true);
                if (!is_array($exams) || !array_is_list($exams)) continue;
                foreach ($exams as $exam) {
                    if (!is_array($exam) || !is_array($exam['materiales'] ?? null)) continue;
                    foreach ($exam['materiales'] as $material) {
                        if (is_array($material) && ($material['archivoPath'] ?? null) === $candidate) {
                            $paths[] = $candidate;
                            break 3;
                        }
                    }
                }
            }
        }
        abort_unless(count($paths) === 1, 404);
        $path = $paths[0];

        abort_unless(
            \Storage::disk('local')->exists($path),
            404
        );

        $response = response()->file(
            \Storage::disk('local')->path($path),
            [
                'X-Content-Type-Options' => 'nosniff',
                'Content-Disposition' => 'inline',
            ]
        );

        // COR-QA-002 INC-007: impedir almacenamiento en cachés públicas.
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->setMaxAge(0);

        return $response;
    }
}
