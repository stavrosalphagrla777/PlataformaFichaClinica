<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExamAttachment extends Model
{
    protected $fillable = [
        'student_case_id',
        'solicitud_id',
        'path',
        'sha256',
        'status',
    ];

    public function studentCase()
    {
        return $this->belongsTo(StudentCase::class);
    }
}
