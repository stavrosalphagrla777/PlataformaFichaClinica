<?php

namespace App\Support;

use App\Models\StudentCase;

/**
 * Comprobaciones mecánicas de datos presentes. No emite juicios clínicos:
 * la revisión docente confirma o modifica cada resultado propuesto.
 */
final class EvaluationAssistance
{
    public const CESFAM = [
        ['Registro y antecedentes','Motivo de consulta y antecedentes registrados.'],
        ['Signos vitales y antropometría','Presión arterial, FC, FR, temperatura, saturación, peso, talla e IMC.'],
        ['Interpretación de signos','Pertinencia de la interpretación clínica del estudiante.'],
        ['Examen físico general','Calidad de la valoración y la interpretación segmentaria.'],
        ['Prestaciones o acciones TENS','Pertinencia de las intervenciones registradas.'],
        ['Educación al paciente','Claridad y adecuación de la educación entregada.'],
        ['Confirmación de educación','Constancia de confirmación de educación al paciente.'],
        ['Citaciones y controles','Fecha, control, periodicidad, profesional e indicaciones.'],
        ['Cierre y cumplimiento','Cuatro secciones registradas y entrega dentro del plazo.'],
    ];
    public const URGENCIAS = [
        ['Admisión','Datos identificatorios, previsión y contacto de emergencia.'],
        ['Triage','Motivo de consulta, prioridad ESI y EVA cuando corresponda.'],
        ['Evaluación ABCDE','Calidad y pertinencia de evaluación primaria.'],
        ['Anamnesis y examen físico','Evaluación orientada al motivo de consulta.'],
        ['Procedimientos TENS','Procedimientos realizados y registro cronológico.'],
        ['Medicamentos','Corrección de dosis, vía, frecuencia y reacciones.'],
        ['Revisión de exámenes','Solicitudes o exámenes y datos de identificación.'],
        ['Acciones de enfermería','Pertinencia de las acciones y su seguimiento.'],
        ['Destino y cierre','Justificación clínica y continuidad de cuidados.'],
    ];
    private static function isFilled(mixed $v): bool
    {
        if (is_array($v)) return (bool) array_filter($v, fn ($item) => self::isFilled($item));
        if (is_bool($v)) return $v;
        return $v !== null && trim((string)$v) !== '';
    }
    public static function suggestions(StudentCase $record): array
    {
        $snapshots = $record->sections->mapWithKeys(function ($section) {
            $data = json_decode($section->payload, true);
            return [$section->clave => is_array($data) ? $data : []];
        })->all();
        $third = $record->assignment->nivel === '3.º medio';
        $answers = array_fill(0,9,'pendiente');
        $reasons = array_fill(0,9,'Requiere revisión docente de calidad y pertinencia clínica.');
        $sources = array_fill(0,9,'docente');
        $check = function(int $i, bool $passed, string $reason) use (&$answers, &$reasons, &$sources) {
            $answers[$i] = $passed ? 'si' : 'no';
            $reasons[$i] = $reason;
            $sources[$i] = 'automatica';
        };
        if ($third) {
            $ant = $snapshots['antecedentes-3ro'] ?? [];
            $f = $ant['form'] ?? [];
            $tables = $ant['tables'] ?? [];
            $validTables = true;
            foreach (['patologias','alergias','medicamentos'] as $name) {
                if (($f['tiene_'.$name] ?? '') === 'si' && !self::isFilled($tables[$name] ?? [])) $validTables = false;
            }
            $check(0, self::isFilled($f['motivo_consulta'] ?? null) && $validTables,
                'Comprobación de presencia del motivo de consulta y coherencia de las tablas «Sí refiere». No evalúa exactitud clínica.');
            $v = ($snapshots['signos-vitales-3ro']['form'] ?? []);
            // Peso, talla e IMC son opcionales. Si se registran, el IMC se verifica al guardar.
            $fields=['pas','pad','fc','fr','temperatura','spo2'];
            $missing = array_values(array_filter($fields, fn ($key) => !self::isFilled($v[$key] ?? null)));
            $check(1, !count($missing), $missing ? 'Faltan datos de: '.implode(', ',$missing) : 'Todos los parámetros verificables están registrados.');
            $c = ($snapshots['citaciones-3ro']['form'] ?? []);
            $check(6, filter_var($c['educacion_confirmada'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'Comprueba únicamente que el estudiante marcó la confirmación de educación; no su calidad.');
            $missing = array_values(array_filter(['fecha_hora','tipo_control','periodicidad','profesional_asignado','indicaciones'], fn($key) => !self::isFilled($c[$key] ?? null)));
            $check(7, !count($missing), $missing ? 'Datos de citación faltantes: '.implode(', ',$missing) : 'Campos de citación verificables completos.');
            $requiredSections = array_keys(ThirdYear::SECTIONS);
            $missingSections = array_diff($requiredSections, array_keys($snapshots));
            $assignment = $record->assignment;
            $submitted = $record->submitted_at;
            $started = $record->started_at;
            $withinDeadline = $submitted !== null && $started !== null
                && $assignment->termino !== null
                && $submitted->greaterThanOrEqualTo($started)
                && $submitted->lessThanOrEqualTo($assignment->termino)
                && $submitted->lessThan($started->copy()->addMinutes($assignment->effectiveDuration()));
            $check(8, !$missingSections && $withinDeadline,
                $missingSections ? 'Secciones CESFAM faltantes: '.implode(', ', $missingSections)
                    : ($withinDeadline ? 'Cuatro secciones requeridas registradas y entrega dentro de ambos plazos.'
                        : 'Entrega ausente o fuera del plazo individual o general.'));
        } else {
            $a = $snapshots['admision'] ?? [];
            $missing = array_values(array_filter(['nombre','rut','prevision','contacto_nombre','contacto_telefono'],fn($key)=>!self::isFilled($a[$key]??null)));
            $check(0,!count($missing),$missing?'Faltan datos de admisión: '.implode(', ',$missing):'Campos identificatorios y contacto de admisión registrados.');
            $t = $snapshots['triage'] ?? [];
            $normalizeEsi = static function (mixed $value): ?int {
                if (!is_string($value) && !is_int($value)) return null;
                return preg_match('/^(?:ESI\s*)?([1-5])$/i', trim((string) $value), $match)
                    ? (int) $match[1] : null;
            };
            $studentEsi = $normalizeEsi($t['esi'] ?? null);
            $caseEsi = $normalizeEsi($record->assignment->clinicalCase->esi ?? null);
            $fields = ['motivo'];
            if (filter_var($t['eva_registrada'] ?? false, FILTER_VALIDATE_BOOLEAN)) $fields[] = 'eva';
            $missing = array_values(array_filter($fields, fn ($key) => !self::isFilled($t[$key] ?? null)));
            if ($studentEsi === null) $missing[] = 'esi (nivel válido de 1 a 5)';
            $check(1, !count($missing), $missing ? 'Campos de Triage faltantes o inválidos: '.implode(', ', $missing)
                : ($caseEsi === null ? 'Campos mecánicos completos; sin ESI de referencia válido. Requiere revisión docente.'
                    : 'Campos mecánicos completos. La pertinencia clínica requiere revisión docente.'));
            if (!$missing && $caseEsi !== null && $studentEsi !== $caseEsi) {
                $answers[1] = 'pendiente';
                $reasons[1] = 'ESI del caso: '.$caseEsi.'. ESI del estudiante: '.$studentEsi.'. Diferencia que requiere revisión docente.';
                $sources[1] = 'docente';
            }
            $hasFields = static function (mixed $row, array $fields): bool {
                if (!is_array($row)) return false;
                foreach ($fields as $key) {
                    $value = $row[$key] ?? null;
                    if (!is_string($value) || trim($value) === '') return false;
                }
                return true;
            };
            $p = $snapshots['procedimientos'] ?? [];
            $validProcedures = array_filter($p, fn ($row) => $hasFields($row, ['tipo','fecha','hora','responsable','descripcion'])
                && ($row['tipo'] !== 'Otro' || $hasFields($row, ['otro'])));
            $check(4, count($validProcedures) > 0 && count($validProcedures) === count($p),
                'Comprueba campos de procedimientos registrados, no su pertinencia clínica.');
            $e = $snapshots['examenes'] ?? [];
            $validExams = array_filter($e, fn ($row) => $hasFields($row, ['examen','fecha','hora']));
            $check(6, count($validExams) > 0 && count($validExams) === count($e),
                'Comprueba campos de solicitudes de exámenes, no su validez clínica ni la revisión de resultados.');
        }
        return ['criterios'=>$answers, 'motivos'=>$reasons, 'origen'=>$sources];
    }
}
