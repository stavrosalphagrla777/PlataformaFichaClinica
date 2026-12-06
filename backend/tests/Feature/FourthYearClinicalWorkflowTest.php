<?php
namespace Tests\Feature;

use App\Models\{User, ClinicalCase, CaseAssignment, StudentCase};
use App\Support\FourthYear;
use Tests\TestCase;

class FourthYearClinicalWorkflowTest extends TestCase
{
    private const CODE = 'CAS-QA06-WORKFLOW';
    private User $student;
    private CaseAssignment $assignment;

    protected function setUp(): void
    {
        parent::setUp();
        $teacher = User::factory()->create(['activo'=>true]);
        $teacher->assignRole('docente');
        $case = ClinicalCase::create(['docente_id'=>$teacher->id,'codigo'=>self::CODE,'titulo'=>'QA06 simulacion','descripcion'=>'Datos ficticios','nivel'=>'4.º medio','tipo'=>'Tarea','estado'=>'Publicado','servicio'=>'Servicio de urgencias','duracion'=>90]);
        $this->assignment = CaseAssignment::create(['clinical_case_id'=>$case->id,'docente_id'=>$teacher->id,'nivel'=>'4.º medio','curso'=>'4.º Medio C','inicio'=>now()->subMinutes(10),'termino'=>now()->addDay(),'estado'=>'Activa']);
        $this->student = $this->newStudent();
    }
    private function newStudent(): User
    {
        $u = User::factory()->create(['activo'=>true,'nivel_educativo'=>'4_medio','curso'=>'4.º Medio C']);
        $u->assignRole('estudiante');
        return $u;
    }
    private function url(): string { return '/4to/casos/'.self::CODE; }
    private function headersFor(User $u): array { return ['X-Ficha-Assignment-Id'=>(string)$this->assignment->id,'X-Ficha-Student-Id'=>(string)$u->id]; }
    private function save(string $s, mixed $data, ?User $u=null)
    {
        $u ??= $this->student;
        return $this->actingAs($u)->putJson($this->url().'/secciones/'.$s,['storage_key'=>FourthYear::storageKey($s,self::CODE),'storage_type'=>FourthYear::SECTIONS[$s][2],'payload'=>json_encode($data,JSON_THROW_ON_ERROR)],$this->headersFor($u));
    }
    private function record(User $u): StudentCase { return StudentCase::where('case_assignment_id',$this->assignment->id)->where('estudiante_id',$u->id)->firstOrFail(); }
    private function verify(array $expected, ?User $u=null): void
    {
        $u ??= $this->student;
        $r = $this->record($u);
        $response = $this->actingAs($u)->getJson($this->url().'/secciones',$this->headersFor($u))->assertOk()->assertJsonPath('assignment_id',$this->assignment->id)->assertJsonPath('student_id',$u->id)->assertJsonCount(count($expected),'data');
        $rows = collect($response->json('data'))->keyBy('clave');
        foreach ($expected as $s=>$data) {
            $json = json_encode($data,JSON_THROW_ON_ERROR);
            $this->assertDatabaseHas('case_sections',['student_case_id'=>$r->id,'clave'=>$s,'storage_key'=>FourthYear::storageKey($s,self::CODE),'storage_type'=>FourthYear::SECTIONS[$s][2],'payload'=>$json]);
            $this->assertTrue($rows->has($s));
            $this->assertSame($json,$rows[$s]['payload']);
            $this->assertSame(FourthYear::storageKey($s,self::CODE),$rows[$s]['storage_key']);
            $this->assertSame(FourthYear::SECTIONS[$s][2],$rows[$s]['storage_type']);
        }
    }
    private function fixtures(): array
    {
        $date='2026-12-06'; $iso=$date.'T12:00:00.000Z'; $who=$this->student->name;
        return [
            'admision'=>['nombre'=>'Paciente ficticio QA','rut'=>'TEST-QA','nacimiento'=>'','edad'=>'40','sexo'=>'Femenino','direccion'=>'Direccion ficticia','telefono'=>'000000000','prevision'=>'FONASA','afiliado'=>'','sistema'=>'FONASA B','estado_civil'=>'Soltero/a','contacto_nombre'=>'Contacto ficticio','parentesco'=>'Otro','contacto_telefono'=>'000000000','contacto_direccion'=>'','alergias'=>'','tipo_alergia[]'=>[],'reaccion_refiere'=>'no','reaccion'=>'','morbidos'=>'Sin antecedentes registrados','quirurgicos'=>'','familiares'=>'','medicamentos'=>[]],
            'triage'=>['motivo'=>'Simulacion QA','esi'=>'3','eva'=>'','eva_registrada'=>false,'presion_sistolica'=>'120','presion_diastolica'=>'80','frecuencia_cardiaca'=>'75','frecuencia_respiratoria'=>'16','saturacion'=>'98','temperatura'=>'36.5','hemoglucotest'=>'100','glasgow'=>'15','peso'=>'70','talla'=>'170','observaciones'=>'QA'],
            'signos-vitales'=>[['id'=>1,'fecha'=>'06/12 12:00','fc'=>75,'pas'=>120,'pad'=>80,'fr'=>16,'temp'=>36.5,'spo2'=>98,'hgt'=>100,'peso'=>70,'talla'=>170,'imc'=>24.2,'glasgow'=>null,'observaciones'=>'QA']],
            'abcde'=>[['id'=>'qa-abcde-1','fecha'=>$iso,'data'=>['ocular'=>'4','verbal'=>'5','motora'=>'6','glasgow'=>15,'lesiones'=>[],'observaciones'=>'QA ABCDE']]],
            'anamnesis'=>['casoId'=>self::CODE,'fechaActualizacion'=>$iso,'datos'=>['motivoConsulta'=>'Simulacion QA','enfermedadActual'=>'Registro ficticio inicial']],
            'examen-fisico'=>['casoId'=>self::CODE,'fechaActualizacion'=>$iso,'datos'=>['observacionesGeneral'=>'Registro ficticio inicial','eva'=>'']],
            'procedimientos'=>[['tipo'=>'ECG','fecha'=>$date,'hora'=>'12:00','otro'=>'','responsable'=>$who,'descripcion'=>'Registro QA 1'],['tipo'=>'ECG','fecha'=>$date,'hora'=>'12:05','otro'=>'','responsable'=>$who,'descripcion'=>'Registro QA 2']],
            'medicamentos_4to'=>[['medicamento'=>'Simulado A','dosis'=>'Simulada','via'=>'Oral','otraVia'=>'','fecha'=>$date,'hora'=>'12:00','responsable'=>$who,'observaciones'=>'QA','educacion_confirmada'=>'1'],['medicamento'=>'Simulado B','dosis'=>'Simulada','via'=>'Oral','otraVia'=>'','fecha'=>$date,'hora'=>'12:05','responsable'=>$who,'observaciones'=>'QA','educacion_confirmada'=>'0']],
            'acciones-enfermeria'=>[['id'=>'qa-1','fecha'=>$date,'hora'=>'12:00','responsable'=>$who,'titulo'=>'Control QA','nota'=>'Registro ficticio','observaciones'=>''],['id'=>'qa-2','fecha'=>$date,'hora'=>'12:05','responsable'=>$who,'titulo'=>'Seguimiento QA','nota'=>'Registro ficticio','observaciones'=>'']],
            'destino'=>['diagnostico'=>'Simulacion QA','resumen'=>'Resumen ficticio','destino'=>'Alta','observaciones'=>'Indicaciones simuladas','estado'=>'borrador','actualizadoEn'=>$iso],
        ];
    }
    private function saveGroup(array $keys): array
    {
        $data=array_intersect_key($this->fixtures(),array_flip($keys));
        foreach($data as $s=>$v) $this->save($s,$v)->assertOk()->assertJsonPath('assignment_id',$this->assignment->id)->assertJsonPath('student_id',$this->student->id);
        $this->verify($data);
        return $data;
    }
    public function test_b01_admission_triage(): void { $this->saveGroup(['admision','triage']); }
    public function test_b02_abcde(): void { $this->saveGroup(['abcde']); }
    public function test_b03_valid_imc_optional_glasgow(): void { $this->saveGroup(['signos-vitales']); }
    public function test_b04_invalid_imc_preserves_data(): void { $d=$this->saveGroup(['signos-vitales']); $bad=$d['signos-vitales']; $bad[0]['imc']=99; $this->save('signos-vitales',$bad)->assertStatus(422); $this->verify($d); }
    public function test_b05_edit_anamnesis_exam(): void { $d=$this->saveGroup(['anamnesis','examen-fisico']); $d['anamnesis']['datos']['enfermedadActual']='Editado QA'; $d['examen-fisico']['datos']['observacionesGeneral']='Editado QA'; foreach($d as $s=>$v) $this->save($s,$v)->assertOk(); $this->verify($d); }
    public function test_b06_multiple_records(): void { $this->saveGroup(['procedimientos','medicamentos_4to','acciones-enfermeria']); }
    public function test_b07_destination(): void { $this->saveGroup(['destino']); }
    public function test_b08_integrated_snapshots(): void { $this->saveGroup(array_keys($this->fixtures())); $this->assertDatabaseCount('student_cases',1); $this->assertDatabaseCount('case_sections',10); }
    public function test_b09_student_isolation(): void { $d=$this->saveGroup(array_keys($this->fixtures())); $other=$this->newStudent(); $v=$d['admision']; $v['nombre']='Otro paciente QA'; $this->save('admision',$v,$other)->assertOk(); $this->verify(['admision'=>$v],$other); $this->verify($d); $this->assertDatabaseCount('student_cases',2); }
    public function test_b10_submission_preserves_sections(): void { $d=$this->saveGroup(array_keys($this->fixtures())); $this->actingAs($this->student)->postJson($this->url().'/entregar',[],$this->headersFor($this->student))->assertOk(); $r=$this->record($this->student); $this->assertSame('Entregada',$r->estado); $this->assertNotNull($r->submitted_at); foreach($d as $s=>$v) $this->save($s,$v)->assertStatus(423); $this->verify($d); }
    // Exploratory negative tests: desired rejection, not yet accepted requirements.
    public function test_b11_scalar_admission_rejected(): void { $this->save('admision','invalid shape')->assertStatus(422); $this->assertDatabaseCount('student_cases',0); }
    public function test_b12_non_list_vitals_cannot_bypass_imc(): void { $this->save('signos-vitales',['peso'=>70,'talla'=>170,'imc'=>99])->assertStatus(422); $this->assertDatabaseCount('student_cases',0); }
    public function test_b13_empty_destination_cannot_submit(): void { $this->save('admision',$this->fixtures()['admision'])->assertOk(); $this->save('destino',['diagnostico'=>'','resumen'=>'','destino'=>'','observaciones'=>'','estado'=>'borrador','actualizadoEn'=>'2026-12-06T12:00:00.000Z'])->assertOk(); $this->actingAs($this->student)->postJson($this->url().'/entregar',[],$this->headersFor($this->student))->assertStatus(422); $this->assertNull($this->record($this->student)->submitted_at); }
    public function test_b14_null_admission(): void { $this->save('admision',null)->assertStatus(422); $this->assertDatabaseCount('student_cases',0); }
    public function test_b15_invalid_admission_preserves_data(): void { $v=$this->fixtures()['admision']; $this->save('admision',$v)->assertOk(); $this->save('admision','invalid')->assertStatus(422); $this->verify(['admision'=>$v]); }
    public function test_b16_scalar_measurements(): void { $this->save('signos-vitales',[42])->assertStatus(422); $this->assertDatabaseCount('student_cases',0); }
    public function test_b17_invalid_anthropometry(): void { foreach ([['peso'=>0],['talla'=>251],['peso'=>'abc'],['talla'=>-1]] as $v) { $this->save('signos-vitales',[$v])->assertStatus(422); $this->assertDatabaseCount('student_cases',0); } }
    public function test_b18_invalid_glasgow(): void { foreach ([2,16,'abc'] as $v) { $this->save('signos-vitales',[['glasgow'=>$v]])->assertStatus(422); $this->assertDatabaseCount('student_cases',0); } }
    public function test_b19_optional_measurements(): void { $v=$this->fixtures()['signos-vitales']; foreach (['peso','talla','imc','glasgow'] as $key) $v[0][$key]=null; $this->save('signos-vitales',$v)->assertOk(); $this->verify(['signos-vitales'=>$v]); }
    private function rejectDestination(array $overrides): void { $v=array_replace($this->fixtures()['destino'],$overrides); $this->save('destino',$v)->assertOk(); $this->actingAs($this->student)->postJson($this->url().'/entregar',[],$this->headersFor($this->student))->assertStatus(422); $r=$this->record($this->student); $this->assertNull($r->submitted_at); $this->assertSame('En desarrollo',$r->estado); $this->verify(['destino'=>$v]); }
    public function test_b20_whitespace_destination(): void { $this->rejectDestination(['destino'=>'   ']); }
    public function test_b21_unknown_destination(): void { $this->rejectDestination(['destino'=>'Invalid QA']); }
    public function test_b22_missing_diagnosis(): void { $this->rejectDestination(['diagnostico'=>'']); }
    public function test_b23_missing_summary(): void { $this->rejectDestination(['resumen'=>'']); }
}
