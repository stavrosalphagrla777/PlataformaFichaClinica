<?php

namespace App\Support;

final class UrgencyRubric
{
    // Pauta de cotejo del liceo: Urgencias, 9 criterios.
    // La decision clinica corresponde al docente.
    public const CRITERIA = [
        'Admisión: datos del paciente, previsión, contacto y medicamentos habituales.',
        'Triage: motivo, prioridad ESI y escala de dolor EVA.',
        'Evaluación primaria ABCDE completa.',
        'Anamnesis y examen físico orientados al motivo de urgencia.',
        'Procedimientos TENS con hora y responsable.',
        'Administración de medicamentos: fármaco, dosis, vía, hora y reacciones.',
        'Revisión de exámenes adjuntos, con fecha y hora.',
        'Acciones de enfermería registradas cronológicamente.',
        'Destino y cierre justificados dentro del tiempo establecido.',
    ];

    /**
     * Escala pedagogica compartida.
     * 20% = 2.0; 60% = 4.0; 100% = 7.0.
     */
    public static function gradeFromPercentage(float $percentage): float
    {
        $grade = $percentage < 60
            ? round(2 + (($percentage - 20) / 40) * 2, 1)
            : round(4 + (($percentage - 60) / 40) * 3, 1);

        return min(7.0, $grade);
    }

    public static function result(array $answers): array
    {
        $count = count(self::CRITERIA);

        $yes = count(array_filter(
            $answers,
            fn ($v) => $v === 'si'
        ));

        $pending = $count - count(array_filter(
            $answers,
            fn ($v) => in_array($v, ['si', 'no'], true)
        ));

        $percentage = round(20 + 80 * $yes / $count, 2);

        return [
            'total' => $count,
            'si' => $yes,
            'pendientes' => $pending,
            'porcentaje' => $percentage,
            'nota' => self::gradeFromPercentage($percentage),
            'aprobado' => $percentage >= 60,
        ];
    }
}
