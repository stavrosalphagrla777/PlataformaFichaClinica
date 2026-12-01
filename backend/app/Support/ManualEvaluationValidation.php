<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

final class ManualEvaluationValidation
{
    public static function validate(array $data): void
    {
        $finalize = (bool) ($data['finalizar'] ?? false);
        $grade = $data['nota'] ?? null;
        $percentage = $data['porcentaje'] ?? null;

        $errors = [];

        if ($finalize && $grade === null) {
            $errors['nota'] =
                'Debes ingresar una nota para finalizar la evaluación.';
        }

        if ($finalize && $percentage === null) {
            $errors['porcentaje'] =
                'Debes ingresar el porcentaje para finalizar la evaluación.';
        }

        if ($grade !== null && $percentage !== null) {
            $expectedGrade = UrgencyRubric::gradeFromPercentage(
                (float) $percentage
            );

            if (abs((float) $grade - $expectedGrade) > 0.00001) {
                $errors['nota'] =
                    'La nota no corresponde al porcentaje de logro. '
                    .'La nota esperada es '
                    .number_format($expectedGrade, 1, ',', '')
                    .'.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
