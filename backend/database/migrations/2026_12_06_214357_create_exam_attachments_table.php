<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('exam_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_case_id')->constrained('student_cases')->cascadeOnDelete();
            $table->string('solicitud_id', 160)->nullable();
            $table->string('path', 255)->unique();
            $table->char('sha256', 64);
            $table->string('status', 20)->default('pending');
            $table->timestamps();
            $table->index(['student_case_id', 'solicitud_id', 'sha256'], 'exam_attachment_context_index');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exam_attachments');
    }
};
