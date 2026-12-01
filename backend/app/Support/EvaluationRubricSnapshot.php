<?php

namespace App\Support;

use App\Models\CaseEvaluation;
use App\Models\StudentCase;

final class EvaluationRubricSnapshot
{
    public static function resolve(StudentCase $record): array
    {
        $existing = CaseEvaluation::where(
            'student_case_id',
            $record->id
        )->first();

        $snapshot = $existing?->rubrica_criterios;

        if (is_array($snapshot) && count($snapshot) === 9) {
            return $snapshot;
        }

        return (
            $record->assignment->rubric
            ?? $record->assignment->clinicalCase->rubric
        )?->criterios
            ?? ClinicalRubricPdf::defaultCriteria(
                $record->assignment->nivel
            );
    }
}
