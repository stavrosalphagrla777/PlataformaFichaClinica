<?php

namespace Tests\Feature;

use App\Models\CaseAssignment;
use App\Models\ClinicalCase;
use App\Models\StudentCase;
use App\Models\User;
use App\Support\FourthYear;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExamAttachmentSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function student(string $course = '4° A'): User
    {
        $user = User::factory()->create([
            'nivel_educativo' => '4_medio', 'curso' => $course, 'activo' => true,
        ]);
        $user->assignRole('estudiante');
        return $user;
    }

    private function assignment(string $code = 'CAS-ADJ-QA'): CaseAssignment
    {
        $teacher = User::factory()->create(['activo' => true]);
        $teacher->assignRole('docente');
        $case = ClinicalCase::create([
            'docente_id' => $teacher->id, 'codigo' => $code,
            'titulo' => 'Exámenes QA', 'descripcion' => 'Datos ficticios de prueba.',
            'nivel' => '4.º medio', 'tipo' => 'Tarea', 'estado' => 'Publicado',
            'servicio' => 'Servicio de urgencias', 'duracion' => 90,
        ]);
        return CaseAssignment::create([
            'clinical_case_id' => $case->id, 'docente_id' => $teacher->id,
            'nivel' => '4.º medio', 'curso' => '4.º Medio A',
            'inicio' => now()->subMinutes(10), 'termino' => now()->addDay(),
            'estado' => 'Activa',
        ]);
    }

    private function record(User $student, CaseAssignment $assignment, array $extra = []): StudentCase
    {
        return StudentCase::create(array_merge([
            'case_assignment_id' => $assignment->id, 'estudiante_id' => $student->id,
            'started_at' => now(), 'estado' => 'En desarrollo',
        ], $extra));
    }

    private function upload(User $student, string $code = 'CAS-ADJ-QA', ?UploadedFile $file = null, array $headers = [])
    {
        return $this->actingAs($student)->post("/4to/casos/{$code}/secciones/examenes/upload", [
            'archivo' => $file ?? UploadedFile::fake()->create('resultado.pdf', 20, 'application/pdf'),
        ], array_merge(['Accept' => 'application/json'], $headers));
    }

    public function test_qa09_inc087_historical_attachment_after_renewal(): void
    {
        $a = $this->assignment();
        $s = $this->student();
        $r = $this->record($s, $a);
        $upload = $this->upload($s)->assertOk();
        $path = $upload->json('path');
        $url = $upload->json('url');
        $this->saveReference($s, $path, $url)->assertOk();
        $original = Storage::disk('local')->get($path);
        $pending = $this->upload($s, file: UploadedFile::fake()->createWithContent('pendiente.pdf', Storage::disk('local')->get($path).chr(10).'QA09-PENDIENTE-INC087'))->assertOk();
        $a->update(['estado' => 'Inactiva']);
        $renewed = $a->replicate();
        $renewed->fill(['estado' => 'Activa', 'inicio' => now()->subMinute(), 'termino' => now()->addDay()]);
        $renewed->save();
        $new = $this->record($s, $renewed);
        $download = $this->actingAs($s)->get($url)->assertOk();
        $download->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertSame($original, file_get_contents($download->baseResponse->getFile()->getPathname()));
        $this->actingAs($s)->get($pending->json('url'))->assertNotFound();
        $other = $this->student();
        $this->record($other, $renewed);
        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($s)->get('/4to/casos/CAS-OTRO/archivos/'.basename($path))->assertNotFound();
        $s->update(['curso' => '4° B']);
        $this->actingAs($s)->get($url)->assertNotFound();
        $s->update(['curso' => '4° A']);
        $collision = "clinical-exams/{$new->id}/".basename($path);
        Storage::disk('local')->put($collision, 'collision');
        $this->actingAs($s)->get($url)->assertNotFound();
        Storage::disk('local')->delete($collision);
        $renewed->update(['estado' => 'Inactiva']);
        $this->actingAs($s)->get($url)->assertOk();
        $this->assertSame($original, Storage::disk('local')->get($path));
    }


    public function test_valid_pdf_is_stored_in_own_record_directory(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $response = $this->upload($s)->assertOk();
        $path = $response->json('path');
        $this->assertStringStartsWith("clinical-exams/{$r->id}/", $path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_valid_png_is_accepted(): void
    {
        $this->assignment(); $s = $this->student();
        $response = $this->upload($s, file: UploadedFile::fake()->image('resultado.png'))->assertOk();
        Storage::disk('local')->assertExists($response->json('path'));
    }

    public function test_invalid_format_is_rejected(): void
    {
        $this->assignment();
        $this->upload($this->student(), file: UploadedFile::fake()->create('archivo.txt', 1, 'text/plain'))->assertUnprocessable();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_file_over_ten_megabytes_is_rejected(): void
    {
        $this->assignment();
        $this->upload($this->student(), file: UploadedFile::fake()->create('grande.pdf', 10241, 'application/pdf'))->assertUnprocessable();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_submitted_record_rejects_upload(): void
    {
        $a = $this->assignment(); $s = $this->student();
        $this->record($s, $a, ['submitted_at' => now(), 'estado' => 'Entregada']);
        $this->upload($s)->assertStatus(423);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_expired_record_rejects_upload(): void
    {
        $a = $this->assignment(); $s = $this->student();
        $this->record($s, $a, ['started_at' => now()->subMinutes(91)]);
        $this->upload($s)->assertStatus(423);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_owner_can_download_with_private_headers(): void
    {
        $this->assignment(); $s = $this->student();
        $response = $this->upload($s)->assertOk();
        $download = $this->actingAs($s)->get($response->json('url'))->assertOk();
        $download->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $download->headers->get('Cache-Control'));
    }

    public function test_other_student_cannot_download_attachment(): void
    {
        config(['app.debug' => false]);
        $a = $this->assignment(); $owner = $this->student(); $other = $this->student();
        $this->record($other, $a);
        $response = $this->upload($owner)->assertOk();
        $denied = $this->actingAs($other)->get($response->json('url'))->assertNotFound();
        $this->assertQa07PrivateDenial($denied, $response->json('path'));
    }

    public function test_attachment_cannot_be_downloaded_through_another_case(): void
    {
        config(['app.debug' => false]);
        $this->assignment(); $b = $this->assignment('CAS-ADJ-OTRO'); $s = $this->student();
        $this->record($s, $b);
        $response = $this->upload($s)->assertOk();
        $denied = $this->actingAs($s)->get('/4to/casos/CAS-ADJ-OTRO/archivos/'.basename($response->json('path')))->assertNotFound();
        $this->assertQa07PrivateDenial($denied, $response->json('path'));
    }

    public function test_guest_cannot_download_attachment(): void
    {
        config(['app.debug' => false]);
        $this->assignment(); $s = $this->student();
        $response = $this->upload($s)->assertOk();
        $this->app['auth']->guard('web')->logout();
        $denied = $this->getJson($response->json('url'))->assertUnauthorized();
        $this->assertQa07PrivateDenial($denied, $response->json('path'));
    }

    public function test_invalid_filename_is_rejected(): void
    {
        config(['app.debug' => false]);
        $a = $this->assignment(); $s = $this->student(); $this->record($s, $a);
        $denied = $this->actingAs($s)->get('/4to/casos/CAS-ADJ-QA/archivos/invalido.txt')->assertNotFound();
        $this->assertQa07PrivateDenial($denied, null);
    }

    public function test_wrong_course_cannot_upload(): void
    {
        $this->assignment();
        $this->upload($this->student('4° B'))->assertNotFound();
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_upload_rejects_wrong_student_context(): void
    {
        $this->assignment(); $s = $this->student(); $other = $this->student();
        $this->upload($s, headers: ['X-Ficha-Student-Id' => (string) $other->id])->assertStatus(409);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_upload_rejects_wrong_assignment_context(): void
    {
        $a = $this->assignment(); $s = $this->student();
        $this->upload($s, headers: ['X-Ficha-Assignment-Id' => (string) ($a->id + 999)])->assertStatus(409);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    private function saveReference(User $student, string $path, string $url)
    {
        return $this->actingAs($student)->putJson('/4to/casos/CAS-ADJ-QA/secciones/examenes', [
            'storage_key' => FourthYear::storageKey('examenes', 'CAS-ADJ-QA'),
            'storage_type' => 'session',
            'payload' => json_encode([['id' => 'sol-qa', 'materiales' => [[
                'id' => 'mat-qa', 'archivoPath' => $path, 'archivoUrl' => $url,
                'archivoNombre' => 'resultado.pdf', 'mime' => 'application/pdf',
            ]]]]),
        ]);
    }

    public function test_own_attachment_reference_can_be_saved(): void
    {
        $this->assignment(); $s = $this->student();
        $response = $this->upload($s)->assertOk();
        $this->saveReference($s, $response->json('path'), $response->json('url'))->assertOk();
    }

    public function test_foreign_attachment_reference_is_rejected(): void
    {
        $a = $this->assignment(); $owner = $this->student(); $other = $this->student();
        $r = $this->record($other, $a);
        $response = $this->upload($owner)->assertOk();
        $this->saveReference($other, $response->json('path'), $response->json('url'))->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    public function test_nonexistent_attachment_reference_is_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $filename = str_repeat('a', 40).'.pdf';
        $this->saveReference($s, "clinical-exams/{$r->id}/{$filename}", url("/4to/casos/CAS-ADJ-QA/archivos/{$filename}"))->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    private function saveIntegrityPayload(User $student, array $payload)
    {
        return $this->actingAs($student)->putJson('/4to/casos/CAS-ADJ-QA/secciones/examenes', [
            'storage_key' => FourthYear::storageKey('examenes', 'CAS-ADJ-QA'),
            'storage_type' => 'session',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
        ]);
    }

    private function integrityMaterial($response, string $id): array
    {
        return ['id' => $id, 'archivoPath' => $response->json('path'),
            'archivoUrl' => $response->json('url'), 'archivoNombre' => 'resultado.pdf',
            'mime' => 'application/pdf'];
    }

    public function test_integrity_distinct_attachments_remain_independent(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $first = $this->integrityMaterial($this->upload($s)->assertOk(), 'mat-1');
        $second = $this->integrityMaterial($this->upload($s)->assertOk(), 'mat-2');
        $this->assertNotSame($first['archivoPath'], $second['archivoPath']);
        $payload = [['id' => 'sol-1', 'materiales' => [$first]], ['id' => 'sol-2', 'materiales' => [$second]]];
        $this->saveIntegrityPayload($s, $payload)->assertOk();
        $stored = \Illuminate\Support\Facades\DB::table('case_sections')->where('student_case_id', $r->id)->where('clave', 'examenes')->value('payload');
        $this->assertSame($payload, json_decode($stored, true));
    }

    public function test_integrity_duplicate_attachment_across_requests_is_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $first = $this->integrityMaterial($this->upload($s)->assertOk(), 'mat-1');
        $second = array_replace($first, ['id' => 'mat-2']);
        $this->saveIntegrityPayload($s, [['id' => 'sol-1', 'materiales' => [$first]], ['id' => 'sol-2', 'materiales' => [$second]]])->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    public function test_integrity_wrong_url_is_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $this->saveReference($s, $file->json('path'), 'https://example.invalid/archivo.pdf')->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    public function test_integrity_traversal_path_is_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $this->saveReference($s, "clinical-exams/{$r->id}/../{$r->id}/".basename($file->json('path')), $file->json('url'))->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    public function test_integrity_result_without_attachment_is_allowed(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $payload = [['id' => 'sol-1', 'materiales' => [['id' => 'mat-1', 'archivoPath' => null, 'archivoUrl' => null, 'descripcion' => 'Resultado ficticio']]]];
        $this->saveIntegrityPayload($s, $payload)->assertOk();
        $this->assertDatabaseHas('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    // QA-07 INC-075: duplicate content within one exam request.
    private function qa07Material(User $student, string $id, string $name, string $content): array
    {
        $file = UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% {$content}\n%%EOF\n");
        $material = $this->integrityMaterial($this->upload($student, file: $file)->assertOk(), $id);
        $material['archivoNombre'] = $name;
        return $material;
    }

    public function test_qa07_inc075_a01_same_content_same_request_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $one = $this->qa07Material($s, 'm1', 'resultado.pdf', 'same');
        $two = $this->qa07Material($s, 'm2', 'resultado.pdf', 'same');
        $this->assertNotSame($one['archivoPath'], $two['archivoPath']);
        $this->assertSame(Storage::disk('local')->get($one['archivoPath']), Storage::disk('local')->get($two['archivoPath']));
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one,$two]]])->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id'=>$r->id,'clave'=>'examenes']);
    }

    public function test_qa07_inc075_a02_renamed_duplicate_rejected(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'same');
        $two = $this->qa07Material($s, 'm2', 'b.pdf', 'same');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one,$two]]])->assertUnprocessable();
    }

    public function test_qa07_inc075_a03_same_name_different_content_allowed(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'first');
        $two = $this->qa07Material($s, 'm2', 'a.pdf', 'second');
        $this->assertNotSame(Storage::disk('local')->get($one['archivoPath']), Storage::disk('local')->get($two['archivoPath']));
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one,$two]]])->assertOk();
    }

    public function test_qa07_inc075_a04_same_content_distinct_requests_allowed(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'same');
        $two = $this->qa07Material($s, 'm2', 'a.pdf', 'same');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one]],['id'=>'s2','materiales'=>[$two]]])->assertOk();
    }

    public function test_qa07_inc075_a05_rejection_preserves_original(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'same');
        $two = $this->qa07Material($s, 'm2', 'a.pdf', 'same');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one]]])->assertOk();
        $query = \Illuminate\Support\Facades\DB::table('case_sections')->where('student_case_id',$r->id)->where('clave','examenes');
        $before = $query->value('payload');
        $bytes = Storage::disk('local')->get($one['archivoPath']);
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one,$two]]])->assertUnprocessable();
        $this->assertSame($before, $query->value('payload'));
        $this->assertSame($bytes, Storage::disk('local')->get($one['archivoPath']));
    }

    public function test_qa07_inc075_a06_result_without_file_allowed(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'first');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one,['id'=>'m2','archivoPath'=>null,'archivoUrl'=>null]]]])->assertOk();
    }

    private function qa07ContextUpload(User $s, string $requestId, string $name, string $content)
    {
        return $this->actingAs($s)->post('/4to/casos/CAS-ADJ-QA/secciones/examenes/upload', [
            'solicitud_id' => $requestId,
            'archivo' => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n% {$content}\n%%EOF\n"),
        ], ['Accept'=>'application/json']);
    }

    public function test_qa07_inc075_a07_duplicate_upload_creates_no_file(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'same');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one]]])->assertOk();
        $before = Storage::disk('local')->allFiles();
        $this->qa07ContextUpload($s, 's1', 'a.pdf', 'same')->assertUnprocessable();
        $this->assertSame($before, Storage::disk('local')->allFiles());
    }

    public function test_qa07_inc075_a08_renamed_upload_creates_no_file(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'same');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one]]])->assertOk();
        $before = Storage::disk('local')->allFiles();
        $this->qa07ContextUpload($s, 's1', 'b.pdf', 'same')->assertUnprocessable();
        $this->assertSame($before, Storage::disk('local')->allFiles());
    }

    public function test_qa07_inc075_a09_different_content_upload_allowed(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'first');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one]]])->assertOk();
        $two = $this->qa07ContextUpload($s, 's1', 'a.pdf', 'second')->assertOk();
        Storage::disk('local')->assertExists($two->json('path'));
    }

    public function test_qa07_inc075_a10_distinct_request_upload_allowed(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'same');
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[$one]],['id'=>'s2','materiales'=>[]]])->assertOk();
        $two = $this->qa07ContextUpload($s, 's2', 'a.pdf', 'same')->assertOk();
        Storage::disk('local')->assertExists($two->json('path'));
    }

    private function qa07HistoricalFixture(User $s, $r): array
    {
        $one = $this->qa07Material($s, 'm1', 'a.pdf', 'same');
        $two = $this->qa07Material($s, 'm2', 'b.pdf', 'same');
        $payload = [['id'=>'s1','materiales'=>[$one]]];
        $this->saveIntegrityPayload($s, $payload)->assertOk();
        $payload[0]['materiales'][] = $two;
        \Illuminate\Support\Facades\DB::table('case_sections')->where('student_case_id',$r->id)->where('clave','examenes')->update(['payload'=>json_encode($payload)]);
        return $payload;
    }

    public function test_qa07_inc075_a11_historical_duplicates_can_be_preserved(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s,$a);
        $payload = $this->qa07HistoricalFixture($s,$r);
        $this->saveIntegrityPayload($s,$payload)->assertOk();
        foreach ($payload[0]['materiales'] as $m) Storage::disk('local')->assertExists($m['archivoPath']);
    }

    public function test_qa07_inc075_a12_historical_duplicates_cannot_increase(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s,$a);
        $three = $this->qa07Material($s,'m3','c.pdf','same');
        $payload = $this->qa07HistoricalFixture($s,$r);
        $query = \Illuminate\Support\Facades\DB::table('case_sections')->where('student_case_id',$r->id)->where('clave','examenes');
        $before = $query->value('payload');
        $originals = [];
        foreach ($payload[0]['materiales'] as $m) {
            $originals[$m['archivoPath']] = Storage::disk('local')->get($m['archivoPath']);
        }
        $payload[0]['materiales'][] = $three;
        $this->saveIntegrityPayload($s,$payload)->assertUnprocessable();
        $this->assertSame($before, $query->value('payload'));
        foreach ($originals as $path => $bytes) {
            Storage::disk('local')->assertExists($path);
            $this->assertSame($bytes, Storage::disk('local')->get($path));
        }
    }

    public function test_qa07_inc075_a13_unknown_request_upload_rejected(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $before = Storage::disk('local')->allFiles();
        $this->qa07ContextUpload($s,'unknown','a.pdf','same')->assertUnprocessable();
        $this->assertSame($before,Storage::disk('local')->allFiles());
    }

    public function test_qa07_inc075_a14_rejected_upload_preserves_originals(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s,$a);
        $payload = $this->qa07HistoricalFixture($s,$r);
        $q = \Illuminate\Support\Facades\DB::table('case_sections')->where('student_case_id',$r->id)->where('clave','examenes');
        $before = $q->value('payload');
        $files = [];
        foreach ($payload[0]['materiales'] as $m) $files[$m['archivoPath']] = Storage::disk('local')->get($m['archivoPath']);
        $this->qa07ContextUpload($s,'s1','c.pdf','same')->assertUnprocessable();
        $this->assertSame($before,$q->value('payload'));
        foreach ($files as $path=>$bytes) $this->assertSame($bytes,Storage::disk('local')->get($path));
    }

    public function test_integrity_storage_failure_returns_controlled_error(): void
    {
        $this->assignment(); $s = $this->student();
        $real = Storage::disk('local');
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        // QA-06 INC-070: comprobar existencia en el disco simulado.
        $disk->shouldReceive('exists')
            ->twice()
            ->andReturnUsing(function ($path) use ($real) {
                return $real->exists($path);
            });

        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->upload($s)->assertStatus(503)->assertJsonStructure(['message']);
    }

    public function test_integrity_expired_record_rejects_reference_save(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $r->update(['started_at' => now()->subMinutes(91)]);
        $this->saveReference($s, $file->json('path'), $file->json('url'))->assertStatus(423);
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    public function test_integrity_submitted_record_rejects_reference_save(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $r->update(['submitted_at' => now(), 'estado' => 'Entregada']);
        $this->saveReference($s, $file->json('path'), $file->json('url'))->assertStatus(423);
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    private function portabilityRoute(string $path): string
    {
        return route('delivery.student.file', [
            'code' => 'CAS-ADJ-QA',
            'filename' => basename($path),
        ], false);
    }

    private function portabilityStoredUrl(StudentCase $record): string
    {
        $payload = \Illuminate\Support\Facades\DB::table('case_sections')
            ->where('student_case_id', $record->id)->where('clave', 'examenes')->value('payload');
        return json_decode($payload, true, 512, JSON_THROW_ON_ERROR)[0]['materiales'][0]['archivoUrl'];
    }

    public function test_portability_relative_reference_is_accepted(): void
    {
        $this->assignment(); $s = $this->student();
        $file = $this->upload($s)->assertOk();
        $this->saveReference($s, $file->json('path'), $this->portabilityRoute($file->json('path')))->assertOk();
    }

    public function test_portability_authorized_legacy_origin_is_normalized(): void
    {
        config(['app.legacy_attachment_origins' => ['https://legacy.example.invalid']]);
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $relative = $this->portabilityRoute($file->json('path'));
        $this->saveReference($s, $file->json('path'), 'https://legacy.example.invalid'.$relative)->assertOk();
        $this->assertSame($relative, $this->portabilityStoredUrl($r));
    }

    public function test_portability_external_origin_with_valid_path_is_rejected(): void
    {
        config(['app.legacy_attachment_origins' => ['https://legacy.example.invalid']]);
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $relative = $this->portabilityRoute($file->json('path'));
        $this->saveReference($s, $file->json('path'), 'https://external.example.invalid'.$relative)->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    public function test_portability_url_of_another_file_is_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $first = $this->upload($s)->assertOk();
        $second = $this->upload($s)->assertOk();
        $this->saveReference($s, $first->json('path'), $second->json('url'))->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    public function test_portability_upload_returns_relative_download_route(): void
    {
        $this->assignment(); $s = $this->student();
        $file = $this->upload($s)->assertOk();
        $this->assertSame($this->portabilityRoute($file->json('path')), $file->json('url'));
        $this->actingAs($s)->get($file->json('url'))->assertOk();
    }

    public function test_portability_persisted_reference_is_domain_independent(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $relative = $this->portabilityRoute($file->json('path'));
        $absolute = route('delivery.student.file', ['code' => 'CAS-ADJ-QA', 'filename' => basename($file->json('path'))]);
        $this->saveReference($s, $file->json('path'), $absolute)->assertOk();
        $this->assertSame($relative, $this->portabilityStoredUrl($r));
        $snapshot = $this->actingAs($s)->getJson('/4to/casos/CAS-ADJ-QA/secciones')->assertOk();
        $section = collect($snapshot->json('data'))->firstWhere('clave', 'examenes');
        $this->assertNotNull($section);
        $this->assertSame($relative, json_decode($section['payload'], true, 512, JSON_THROW_ON_ERROR)[0]['materiales'][0]['archivoUrl']);
    }

    private function concurrencyDiskAfterWrite(callable $change): void
    {
        $real = Storage::disk('local');
        $disk = \Mockery::mock($real)->makePartial();
        $disk->shouldReceive('putFileAs')->once()->andReturnUsing(function (...$args) use ($real, $change) {
            $path = $real->putFileAs(...$args);
            $change();
            return $path;
        });
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
    }

    public function test_concurrency_expiry_during_upload_is_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $this->concurrencyDiskAfterWrite(fn () => $r->update(['started_at' => now()->subMinutes(91)]));
        $this->upload($s)->assertStatus(423);
    }

    public function test_concurrency_submission_during_upload_is_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $this->concurrencyDiskAfterWrite(fn () => $r->update(['submitted_at' => now(), 'estado' => 'Entregada']));
        $this->upload($s)->assertStatus(423);
    }

    public function test_concurrency_rejected_upload_leaves_no_residual_file(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $real = Storage::disk('local');
        $this->concurrencyDiskAfterWrite(fn () => $r->update(['started_at' => now()->subMinutes(91)]));
        $this->upload($s);
        $this->assertSame([], $real->allFiles());
    }

    public function test_concurrency_storage_exception_returns_controlled_error(): void
    {
        $this->assignment(); $s = $this->student();
        $real = Storage::disk('local');
        $disk = \Mockery::mock(\Illuminate\Filesystem\FilesystemAdapter::class);
        // QA-06 INC-070: comprobar existencia en el disco simulado.
        $disk->shouldReceive('exists')
            ->twice()
            ->andReturnUsing(function ($path) use ($real) {
                return $real->exists($path);
            });

        $disk->shouldReceive('putFileAs')->once()->andThrow(\League\Flysystem\UnableToWriteFile::atLocation('qa.pdf', 'Simulated write failure'));
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->upload($s)->assertStatus(503)->assertJsonStructure(['message']);
    }

    public function test_concurrency_two_uploads_in_same_record_remain_independent(): void
    {
        $this->assignment(); $s = $this->student();
        $first = $this->upload($s)->assertOk();
        $second = $this->upload($s)->assertOk();
        $this->assertNotSame($first->json('path'), $second->json('path'));
        Storage::disk('local')->assertExists([$first->json('path'), $second->json('path')]);
    }

    public function test_concurrency_expiry_during_reference_validation_prevents_save(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $file = $this->upload($s)->assertOk();
        $real = Storage::disk('local');
        $disk = \Mockery::mock($real)->makePartial();
        $disk->shouldReceive('exists')->once()->with($file->json('path'))->andReturnUsing(function ($path) use ($real, $r) {
            $exists = $real->exists($path);
            $r->update(['started_at' => now()->subMinutes(91)]);
            return $exists;
        });
        Storage::shouldReceive('disk')->with('local')->andReturn($disk);
        $this->saveReference($s, $file->json('path'), $file->json('url'))->assertStatus(423);
        $this->assertDatabaseMissing('case_sections', ['student_case_id' => $r->id, 'clave' => 'examenes']);
    }

    private function qaTeacherAttachment(bool $associated = true, bool $png = false): array
    {
        $a = $this->assignment();
        $s = $this->student();
        $r = $this->record($s, $a);
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n";
        $second = strpos($pdf, "2 0 obj");
        $xref = strlen($pdf);
        $pdf .= sprintf("xref\n0 3\n0000000000 65535 f \n0000000009 00000 n \n%010d 00000 n \ntrailer\n<< /Size 3 /Root 1 0 R >>\nstartxref\n{$xref}\n%%%%EOF\n", $second);
        $file = $this->upload($s, file: $png ? UploadedFile::fake()->image('resultado.png') : UploadedFile::fake()->createWithContent('resultado.pdf', $pdf))->assertOk();
        if ($associated) {
            $this->saveReference($s, $file->json('path'), $file->json('url'))->assertOk();
        }
        $r->update(['submitted_at' => now(), 'estado' => 'Entregada']);
        return [$a, $s, $r, $file->json('path')];
    }

    private function qaTeacherFileUrl(StudentCase $r, string $path): string
    {
        return '/docente/fichas/'.$r->id.'/archivos/'.basename($path);
    }

    public function test_c26_case_owner_can_read_pdf(): void
    {
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $other = User::factory()->create(['activo' => true]);
        $other->assignRole('docente');
        $a->update(['docente_id' => $other->id]);
        $this->actingAs(User::findOrFail($a->clinicalCase->docente_id))->getJson($this->qaTeacherFileUrl($r, $path))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_c27_case_owner_can_read_png(): void
    {
        [$a, $s, $r, $path] = $this->qaTeacherAttachment(png: true);
        $this->actingAs(User::findOrFail($a->docente_id))->getJson($this->qaTeacherFileUrl($r, $path))->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_c28_assignment_teacher_can_read(): void
    {
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $teacher = User::factory()->create(['activo' => true]);
        $teacher->assignRole('docente');
        $a->update(['docente_id' => $teacher->id]);
        $this->actingAs($teacher)->getJson($this->qaTeacherFileUrl($r, $path))->assertOk();
    }

    public function test_c29_admin_can_read(): void
    {
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $admin = User::factory()->create(['activo' => true]);
        $admin->assignRole('administrador');
        $this->actingAs($admin)->getJson($this->qaTeacherFileUrl($r, $path))->assertOk();
    }

    public function test_c30_unrelated_teacher_is_forbidden(): void
    {
        config(['app.debug' => false]);
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $teacher = User::factory()->create(['activo' => true]);
        $teacher->assignRole('docente');
        $denied = $this->actingAs($teacher)->getJson($this->qaTeacherFileUrl($r, $path))->assertForbidden();
        $this->assertQa07PrivateDenial($denied, $path);
    }

    public function test_c31_student_is_forbidden(): void
    {
        config(['app.debug' => false]);
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $denied = $this->actingAs($s)->getJson($this->qaTeacherFileUrl($r, $path))->assertForbidden();
        $this->assertQa07PrivateDenial($denied, $path);
    }

    public function test_c32_guest_is_unauthorized(): void
    {
        config(['app.debug' => false]);
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $this->app['auth']->guard('web')->logout();
        $denied = $this->getJson($this->qaTeacherFileUrl($r, $path))->assertUnauthorized();
        $this->assertQa07PrivateDenial($denied, $path);
    }

    public function test_c33_missing_file_is_not_found(): void
    {
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        Storage::disk('local')->delete($path);
        $this->actingAs(User::findOrFail($a->docente_id))->getJson($this->qaTeacherFileUrl($r, $path))->assertNotFound();
    }

    public function test_c34_other_record_file_is_not_found(): void
    {
        config(['app.debug' => false]);
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $other = $this->record($this->student(), $a);
        $denied = $this->actingAs(User::findOrFail($a->docente_id))->getJson($this->qaTeacherFileUrl($other, $path))->assertNotFound();
        $this->assertQa07PrivateDenial($denied, $path);
    }

    public function test_c35_invalid_filename_is_not_found(): void
    {
        config(['app.debug' => false]);
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $denied = $this->actingAs(User::findOrFail($a->docente_id))->getJson($this->qaTeacherFileUrl($r, 'invalid.txt'))->assertNotFound();
        $this->assertQa07PrivateDenial($denied, $path);
    }

    public function test_c36_unassociated_file_is_not_found(): void
    {
        config(['app.debug' => false]);
        [$a, $s, $r, $path] = $this->qaTeacherAttachment(associated: false);
        $denied = $this->actingAs(User::findOrFail($a->docente_id))->getJson($this->qaTeacherFileUrl($r, $path))->assertNotFound();
        $this->assertQa07PrivateDenial($denied, $path);
    }

    public function test_c37_teacher_file_has_private_headers(): void
    {
        [$a, $s, $r, $path] = $this->qaTeacherAttachment();
        $response = $this->actingAs(User::findOrFail($a->docente_id))->getJson($this->qaTeacherFileUrl($r, $path))->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }


    // QA-06 INC-070: integridad de la ficha durante la carga de adjuntos.

    public function test_a08_7_missing_upload_does_not_create_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $this->actingAs($s)
            ->postJson('/4to/casos/CAS-ADJ-QA/secciones/examenes/upload', [])
            ->assertUnprocessable();

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a08_8_invalid_upload_format_does_not_create_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $file = UploadedFile::fake()->create(
            'archivo.txt',
            1,
            'text/plain'
        );

        $this->upload($s, file: $file)
            ->assertUnprocessable();

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a08_9_oversized_upload_does_not_create_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $file = UploadedFile::fake()->create(
            'grande.pdf',
            10241,
            'application/pdf'
        );

        $this->upload($s, file: $file)
            ->assertUnprocessable();

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_a08_10_storage_failure_does_not_create_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $real = Storage::disk('local');

        $disk = \Mockery::mock(
            \Illuminate\Filesystem\FilesystemAdapter::class
        );

        // QA-06 INC-070: comprobar existencia en el disco simulado.
        $disk->shouldReceive('exists')
            ->twice()
            ->andReturnUsing(function ($path) use ($real) {
                return $real->exists($path);
            });

        $disk->shouldReceive('putFileAs')
            ->once()
            ->andReturn(false);

        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($disk);

        $this->upload($s)
            ->assertStatus(503)
            ->assertJsonStructure(['message']);

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('case_sections', 0);
        $this->assertSame([], $real->allFiles());
    }

    public function test_a08_11_valid_first_upload_creates_record_and_file(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $this->assertDatabaseCount('student_cases', 0);

        $response = $this->upload($s)
            ->assertOk()
            ->assertJsonStructure([
                'message',
                'path',
                'url',
                'name',
                'mime',
                'size',
            ]);

        $record = StudentCase::where(
            'case_assignment_id',
            $a->id
        )->where(
            'estudiante_id',
            $s->id
        )->firstOrFail();

        $this->assertSame('En desarrollo', $record->estado);
        $this->assertNotNull($record->started_at);
        $this->assertNull($record->submitted_at);

        $this->assertDatabaseCount('student_cases', 1);

        $path = $response->json('path');

        $this->assertStringStartsWith(
            "clinical-exams/{$record->id}/",
            $path
        );

        Storage::disk('local')->assertExists($path);

        $this->assertCount(
            1,
            Storage::disk('local')->allFiles()
        );

        // La carga no debe crear una seccion antes de guardar su referencia.
        $this->assertDatabaseCount('case_sections', 0);

        $this->saveReference(
            $s,
            $path,
            $response->json('url')
        )->assertOk();

        $this->assertDatabaseHas('case_sections', [
            'student_case_id' => $record->id,
            'clave' => 'examenes',
        ]);

        $this->assertDatabaseCount('case_sections', 1);
    }

    public function test_a08_12_invalid_upload_preserves_existing_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $response = $this->upload($s)->assertOk();

        $originalPath = $response->json('path');

        $this->saveReference(
            $s,
            $originalPath,
            $response->json('url')
        )->assertOk();

        $record = StudentCase::where(
            'case_assignment_id',
            $a->id
        )->where(
            'estudiante_id',
            $s->id
        )->firstOrFail();

        $originalStartedAt = $record->started_at->toIso8601String();

        $originalSection = $record->sections()
            ->where('clave', 'examenes')
            ->firstOrFail();

        $originalPayload = $originalSection->payload;

        $originalFiles = Storage::disk('local')->allFiles();

        $invalidFile = UploadedFile::fake()->create(
            'archivo.txt',
            1,
            'text/plain'
        );

        $this->upload($s, file: $invalidFile)
            ->assertUnprocessable();

        $record->refresh();
        $originalSection->refresh();

        $this->assertSame(
            $originalStartedAt,
            $record->started_at->toIso8601String()
        );

        $this->assertSame('En desarrollo', $record->estado);
        $this->assertNull($record->submitted_at);

        $this->assertSame(
            $originalPayload,
            $originalSection->payload
        );

        $this->assertDatabaseCount('student_cases', 1);
        $this->assertDatabaseCount('case_sections', 1);

        Storage::disk('local')->assertExists($originalPath);

        $this->assertSame(
            $originalFiles,
            Storage::disk('local')->allFiles()
        );
    }


    public function test_a08_13_storage_exception_does_not_create_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $realDisk = Storage::disk('local');

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $disk = \Mockery::mock(
            \Illuminate\Filesystem\FilesystemAdapter::class
        );

        // QA-06 INC-070: comprobar existencia en el disco simulado.
        $disk->shouldReceive('exists')
            ->twice()
            ->andReturnUsing(function ($path) use ($realDisk) {
                return $realDisk->exists($path);
            });

        $disk->shouldReceive('putFileAs')
            ->once()
            ->andThrow(
                \League\Flysystem\UnableToWriteFile::atLocation(
                    'qa-a08-13.pdf',
                    'Simulated storage exception during first upload'
                )
            );

        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($disk);

        $this->upload($s)
            ->assertStatus(503)
            ->assertJsonStructure(['message']);

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );
    }



    public function test_a08_14_partial_upload_failure_cleans_file_and_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $realDisk = Storage::disk('local');
        $partialPath = null;

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );

        $disk = \Mockery::mock(
            \Illuminate\Filesystem\FilesystemAdapter::class
        );

        $disk->shouldReceive('putFileAs')
            ->once()
            ->andReturnUsing(
                function (
                    $directory,
                    $file,
                    $filename,
                    $options = []
                ) use (
                    $realDisk,
                    &$partialPath
                ) {
                    $partialPath = rtrim($directory, '/')
                        . '/'
                        . $filename;

                    $realDisk->put(
                        $partialPath,
                        'SIMULATED PARTIAL PDF CONTENT'
                    );

                    $realDisk->assertExists($partialPath);

                    throw \League\Flysystem\UnableToWriteFile::atLocation(
                        $partialPath,
                        'Simulated failure after partial file write'
                    );
                }
            );

        $disk->shouldReceive('delete')
            ->zeroOrMoreTimes()
            ->andReturnUsing(
                function ($path) use ($realDisk) {
                    return $realDisk->delete($path);
                }
            );

        $disk->shouldReceive('exists')
            ->zeroOrMoreTimes()
            ->andReturnUsing(
                function ($path) use ($realDisk) {
                    return $realDisk->exists($path);
                }
            );

        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($disk);

        $this->upload($s)
            ->assertStatus(503)
            ->assertJsonStructure(['message']);

        $this->assertNotNull(
            $partialPath,
            'The simulated partial write must have occurred.'
        );

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $realDisk->assertMissing($partialPath);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );
    }



    public function test_a08_15_partial_upload_false_cleans_file_and_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $realDisk = Storage::disk('local');
        $partialPath = null;

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );

        $disk = \Mockery::mock(
            \Illuminate\Filesystem\FilesystemAdapter::class
        );

        $disk->shouldReceive('exists')
            ->twice()
            ->andReturnUsing(function ($path) use ($realDisk) {
                return $realDisk->exists($path);
            });

        $disk->shouldReceive('putFileAs')
            ->once()
            ->andReturnUsing(
                function ($directory, $file, $filename, $options = [])
                    use ($realDisk, &$partialPath) {

                    $partialPath = rtrim($directory, '/') . '/' . $filename;

                    $realDisk->put(
                        $partialPath,
                        'SIMULATED PARTIAL PDF CONTENT'
                    );

                    $realDisk->assertExists($partialPath);

                    return false;
                }
            );

        $disk->shouldReceive('delete')
            ->once()
            ->andReturnUsing(function ($path) use ($realDisk, &$partialPath) {
                $this->assertSame($partialPath, $path);

                return $realDisk->delete($path);
            });

        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($disk);

        $this->upload($s)
            ->assertStatus(503)
            ->assertJsonStructure(['message']);

        $this->assertNotNull(
            $partialPath,
            'The simulated partial write must have occurred.'
        );

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $realDisk->assertMissing($partialPath);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );
    }



    public function test_a08_16_existing_attachment_is_not_overwritten_or_deleted(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $realDisk = Storage::disk('local');

        $existingPath = null;
        $originalContent = 'ORIGINAL PROTECTED PDF CONTENT';

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );

        $disk = \Mockery::mock(
            \Illuminate\Filesystem\FilesystemAdapter::class
        );

        $disk->shouldReceive('exists')
            ->once()
            ->andReturnUsing(
                function ($path) use (
                    $realDisk,
                    &$existingPath,
                    $originalContent
                ) {
                    $existingPath = $path;

                    $this->assertMatchesRegularExpression(
                        '#^clinical-exams/[0-9]+/[a-zA-Z0-9]{40}\.pdf$#',
                        $existingPath
                    );

                    $this->assertFalse(
                        $realDisk->exists($existingPath)
                    );

                    $this->assertTrue(
                        $realDisk->put(
                            $existingPath,
                            $originalContent
                        )
                    );

                    return $realDisk->exists($existingPath);
                }
            );

        $disk->shouldReceive('putFileAs')->never();
        $disk->shouldReceive('delete')->never();

        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($disk);

        $this->upload($s)
            ->assertStatus(503)
            ->assertJsonStructure(['message']);

        $this->assertNotNull(
            $existingPath,
            'The simulated filename collision must have occurred.'
        );

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $realDisk->assertExists($existingPath);

        $this->assertSame(
            $originalContent,
            $realDisk->get($existingPath)
        );

        $this->assertSame(
            [$existingPath],
            $realDisk->allFiles('clinical-exams')
        );
    }



    public function test_a08_17_storage_exists_exception_does_not_create_record(): void
    {
        $a = $this->assignment();
        $s = $this->student();

        $realDisk = Storage::disk('local');

        $checkedPath = null;

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );

        $disk = \Mockery::mock(
            \Illuminate\Filesystem\FilesystemAdapter::class
        );

        $disk->shouldReceive('exists')
            ->once()
            ->andReturnUsing(
                function ($path) use (&$checkedPath) {
                    $checkedPath = $path;

                    $this->assertMatchesRegularExpression(
                        '#^clinical-exams/[0-9]+/[a-zA-Z0-9]{40}\.pdf$#',
                        $checkedPath
                    );

                    throw \League\Flysystem\UnableToCheckFileExistence::forLocation(
                        $checkedPath
                    );
                }
            );

        $disk->shouldReceive('putFileAs')->never();
        $disk->shouldReceive('delete')->never();

        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($disk);

        $response = $this->upload($s);

        $this->assertNotNull(
            $checkedPath,
            'The simulated storage existence check must have occurred.'
        );

        $this->assertDatabaseMissing('student_cases', [
            'case_assignment_id' => $a->id,
            'estudiante_id' => $s->id,
        ]);

        $this->assertDatabaseCount('student_cases', 0);
        $this->assertDatabaseCount('case_sections', 0);

        $this->assertSame(
            [],
            $realDisk->allFiles('clinical-exams')
        );

        $response
            ->assertStatus(503)
            ->assertJson([
                'message' => 'No fue posible almacenar el archivo adjunto. Intente nuevamente.',
            ]);
    }


    public function test_qa07_ab_a15_duplicate_request_ids_rejected(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s, $a);
        $this->saveIntegrityPayload($s, [['id'=>'s1','materiales'=>[]],['id'=>'s1','materiales'=>[]]])->assertUnprocessable();
        $this->assertDatabaseMissing('case_sections',['student_case_id'=>$r->id,'clave'=>'examenes']);
    }

    public function test_qa07_ab_a16_duplicate_ids_cannot_bypass_content_check(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s,'m1','a.pdf','same');
        $two = $this->qa07Material($s,'m2','b.pdf','same');
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[$one]],['id'=>'s1','materiales'=>[$two]]])->assertUnprocessable();
    }

    public function test_qa07_ab_a17_invalid_duplicate_ids_preserve_snapshot(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s,$a);
        $one = $this->qa07Material($s,'m1','a.pdf','original');
        $payload = [['id'=>'s1','materiales'=>[$one]]];
        $this->saveIntegrityPayload($s,$payload)->assertOk();
        $q = \Illuminate\Support\Facades\DB::table('case_sections')->where('student_case_id',$r->id)->where('clave','examenes');
        $before = $q->value('payload');
        $bytes = Storage::disk('local')->get($one['archivoPath']);
        $payload[] = ['id'=>'s1','materiales'=>[]];
        $response = $this->saveIntegrityPayload($s,$payload);
        $this->assertSame($before,$q->value('payload'));
        $this->assertSame($bytes,Storage::disk('local')->get($one['archivoPath']));
        $response->assertUnprocessable();
    }

    public function test_qa07_ab_a18_contextless_duplicate_upload_rejected(): void
    {
        $this->assignment(); $s = $this->student();
        $one = $this->qa07Material($s,'m1','a.pdf','same');
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[$one]]])->assertOk();
        $before = Storage::disk('local')->allFiles();
        $response = $this->upload($s,file: UploadedFile::fake()->createWithContent('b.pdf',"%PDF-1.4\n% same\n%%EOF\n"));
        $response->assertUnprocessable();
        $this->assertSame($before,Storage::disk('local')->allFiles());
    }

    public function test_qa07_ab_a19_contextual_upload_cannot_be_associated_to_wrong_request(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]],['id'=>'s2','materiales'=>[]]])->assertOk();
        $file = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $m = $this->integrityMaterial($file,'m1');
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]],['id'=>'s2','materiales'=>[$m]]])->assertUnprocessable();
    }

    private function assertQa07PrivateDenial($response, ?string $path): void
    {
        // Explicitly exercise production-style error rendering in these tests.
        $this->assertFalse((bool) config('app.debug'));
        $body = (string) $response->getContent();
        foreach (['clinical-exams/', '/var/www/html/', 'storage/app/private', 'Stack trace:', 'SQLSTATE[', '%PDF-'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertFalse($response->headers->has('Content-Disposition'));
        if ($path !== null) {
            $this->assertStringNotContainsString(basename($path), $body);
            if (Storage::disk('local')->exists($path)) {
                $bytes = Storage::disk('local')->get($path);
                if (is_string($bytes) && strlen($bytes) >= 16) {
                    $this->assertStringNotContainsString($bytes, $body);
                }
            }
        }
        if (str_contains((string) $response->headers->get('Content-Type'), 'application/json')) {
            $json = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            foreach (['exception', 'trace', 'file', 'line'] as $key) {
                $this->assertArrayNotHasKey($key, $json);
            }
        }
    }

    public function test_qa07_b01_pending_metadata(): void
    {
        $a = $this->assignment(); $s = $this->student(); $r = $this->record($s,$a);
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $path = $f->json('path');
        $this->assertDatabaseHas('exam_attachments',['student_case_id'=>$r->id,'solicitud_id'=>'s1','path'=>$path,'sha256'=>hash('sha256',Storage::disk('local')->get($path)),'status'=>'pending']);
    }

    public function test_qa07_b02_association_updates_metadata(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[$this->integrityMaterial($f,'m1')]]])->assertOk();
        $this->assertDatabaseHas('exam_attachments',['path'=>$f->json('path'),'solicitud_id'=>'s1','status'=>'associated']);
    }

    public function test_qa07_b03_rejected_save_rolls_back_metadata(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $m = $this->integrityMaterial($f,'m1');
        $bad = $m; $bad['id']='m2'; $bad['archivoUrl']='https://invalid.example/file.pdf';
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[$m,$bad]]])->assertUnprocessable();
        $this->assertDatabaseHas('exam_attachments',['path'=>$f->json('path'),'status'=>'pending']);
        Storage::disk('local')->assertExists($f->json('path'));
    }

    public function test_qa07_b04_pending_retry_creates_no_duplicate(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $before = Storage::disk('local')->allFiles();
        $response = $this->qa07ContextUpload($s,'s1','a.pdf','first');
        $this->assertContains($response->status(),[200,422]);
        $this->assertSame($before,Storage::disk('local')->allFiles());
        $this->assertDatabaseCount('exam_attachments',1);
    }

    public function test_qa07_b05_abandoned_upload_can_be_recovered(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $retry = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $this->assertSame($f->json('path'),$retry->json('path'));
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[$this->integrityMaterial($retry,'m1')]]])->assertOk();
        $this->assertDatabaseCount('exam_attachments',1);
    }

    public function test_qa07_b06_legacy_file_without_metadata_preserved(): void
    {
        $this->assignment(); $s = $this->student();
        $m = $this->qa07Material($s,'m1','a.pdf','legacy');
        $payload = [['id'=>'s1','materiales'=>[$m]]];
        $this->saveIntegrityPayload($s,$payload)->assertOk();
        \App\Models\ExamAttachment::where('path',$m['archivoPath'])->delete();
        $bytes = Storage::disk('local')->get($m['archivoPath']);
        $this->saveIntegrityPayload($s,$payload)->assertOk();
        $this->assertSame($bytes,Storage::disk('local')->get($m['archivoPath']));
    }

    public function test_qa07_b07_rejected_upload_leaves_no_metadata(): void
    {
        $this->assignment(); $s = $this->student();
        $this->upload($s,file: UploadedFile::fake()->create('bad.txt',1,'text/plain'))->assertUnprocessable();
        $this->assertDatabaseCount('exam_attachments',0);
        $this->assertSame([],Storage::disk('local')->allFiles());
    }

    public function test_qa07_b08_modified_content_rejected(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        Storage::disk('local')->put($f->json('path'),'%PDF-1.4 altered');
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[$this->integrityMaterial($f,'m1')]]])->assertUnprocessable();
        $this->assertDatabaseHas('exam_attachments',['path'=>$f->json('path'),'status'=>'pending']);
    }

    public function test_qa07_b09_missing_pending_file_rejected(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $path = $f->json('path');
        $disk = Storage::disk('local');
        $disk->delete($path);
        $before = $disk->allFiles();
        $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertStatus(503);
        $this->assertSame($before,$disk->allFiles());
        $this->assertDatabaseCount('exam_attachments',1);
        $this->assertDatabaseHas('exam_attachments',['path'=>$path,'status'=>'pending']);
    }

    public function test_qa07_b10_corrupt_pending_file_not_overwritten(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $path = $f->json('path');
        $disk = Storage::disk('local');
        $disk->put($path,'altered synthetic content');
        $before = $disk->allFiles();
        $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertStatus(503);
        $this->assertSame('altered synthetic content',$disk->get($path));
        $this->assertSame($before,$disk->allFiles());
        $this->assertDatabaseCount('exam_attachments',1);
        $this->assertDatabaseHas('exam_attachments',['path'=>$path,'status'=>'pending']);
    }

    public function test_qa07_b11_removed_reference_preserves_file(): void
    {
        $this->assignment(); $s = $this->student();
        $empty = [['id'=>'s1','materiales'=>[]]];
        $this->saveIntegrityPayload($s,$empty)->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $path = $f->json('path');
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[$this->integrityMaterial($f,'m1')]]])->assertOk();
        $bytes = Storage::disk('local')->get($path);
        $this->saveIntegrityPayload($s,$empty)->assertOk();
        $this->assertSame($bytes,Storage::disk('local')->get($path));
        $this->assertDatabaseCount('exam_attachments',1);
        $this->assertDatabaseHas('exam_attachments',['path'=>$path]);
        $r = \App\Models\ExamAttachment::where('path',$path)->firstOrFail();
        $stored = \Illuminate\Support\Facades\DB::table('case_sections')->where('student_case_id',$r->student_case_id)->where('clave','examenes')->value('payload');
        $this->assertSame($empty,json_decode($stored,true));
    }

    public function test_qa07_b12_closed_record_pending_recovery_rejected(): void
    {
        $this->assignment(); $s = $this->student();
        $this->saveIntegrityPayload($s,[['id'=>'s1','materiales'=>[]]])->assertOk();
        $f = $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertOk();
        $path = $f->json('path');
        $r = \App\Models\ExamAttachment::where('path',$path)->firstOrFail();
        \App\Models\StudentCase::findOrFail($r->student_case_id)->update(['estado'=>'Entregada','submitted_at'=>now()]);
        $disk = Storage::disk('local');
        $before = $disk->allFiles(); $bytes = $disk->get($path);
        $this->qa07ContextUpload($s,'s1','a.pdf','first')->assertStatus(423);
        $this->assertSame($before,$disk->allFiles());
        $this->assertSame($bytes,$disk->get($path));
        $this->assertDatabaseCount('exam_attachments',1);
        $this->assertDatabaseHas('exam_attachments',['path'=>$path,'status'=>'pending']);
    }
}
