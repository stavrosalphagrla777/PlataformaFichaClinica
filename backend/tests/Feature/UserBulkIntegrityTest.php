<?php
namespace Tests\Feature;
use App\Models\User;
use App\Models\AuditEvent;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;
class UserBulkIntegrityTest extends TestCase {
 use RefreshDatabase;
 private User $admin;
 protected function setUp(): void { parent::setUp(); $this->seed(RoleSeeder::class); $this->admin=$this->account('administrador'); $this->actingAs($this->admin); }
 private function account(string $role='docente', array $extra=[]): User { $u=User::factory()->create($extra); $u->assignRole($role); return $u; }
 private function row(int $i=1,array $extra=[]): array { return array_replace(['nombre'=>'Estudiante QA '.$i,'usuario'=>'csvqa'.$i,'correo'=>'csvqa'.$i.'@example.org','contrasena'=>'ClaveSegura2026','rol'=>'estudiante','nivel'=>'3_medio','curso'=>'3.º Medio D','activo'=>'1'],$extra); }
 private function upload(array $rows,string $delimiter=';',bool $bom=false,bool $badHeader=false) { $h=fopen('php://temp','w+'); if($bom) fwrite($h,"\xEF\xBB\xBF"); $header=array_keys($this->row()); if($badHeader) $header[0]='incorrecto'; fputcsv($h,$header,$delimiter,'"',''); foreach($rows as $row) fputcsv($h,array_values($row),$delimiter,'"',''); rewind($h); $content=stream_get_contents($h); fclose($h); return $this->post('/admin/usuarios/importar',['archivo'=>UploadedFile::fake()->createWithContent('usuarios.csv',$content)],['Accept'=>'application/json']); }
 private function accepted(array $rows,string $delimiter=';',bool $bom=false): void { $this->upload($rows,$delimiter,$bom)->assertRedirect('/admin/usuarios')->assertSessionHasNoErrors(); foreach($rows as $r){ $u=User::where('email',$r['correo'])->firstOrFail(); $this->assertSame($r['usuario'],$u->username); $this->assertSame($r['curso'],$u->curso); $this->assertTrue($u->hasRole($r['rol'])); $this->assertTrue(Hash::check($r['contrasena'],$u->password)); $this->audit($u,'importar_usuario'); } }
 private function rejected(array $rows,bool $badHeader=false): void { $count=User::count(); $audit=AuditEvent::count(); $response=$this->upload($rows,';',false,$badHeader); $this->assertSame($count,User::count()); $this->assertSame($audit,AuditEvent::count()); $response->assertUnprocessable()->assertJsonValidationErrors('archivo'); }
 private function audit(User $u,string $action): void { $this->assertSame(1,AuditEvent::where('actor_id',$this->admin->id)->where('target_id',$u->id)->where('action',$action)->count()); }
 private function bulkStatusRequest(array $users,bool $active) { return $this->postJson('/admin/usuarios/lote',['ids'=>array_map(fn($u)=>$u->id,$users),'activo'=>$active]); }
 private function roles(array $users,array $extra=[]) { return $this->postJson('/admin/roles-niveles/lote',array_replace(['ids'=>array_map(fn($u)=>$u->id,$users),'rol'=>'estudiante','nivel_educativo'=>'3_medio','curso'=>'3.º Medio D'],$extra)); }
 public function test_c01_day(): void {$this->accepted([$this->row()]);}
 public function test_c02_evening(): void {$this->accepted([$this->row(1,['curso'=>'V3ro']),$this->row(2,['nivel'=>'4_medio','curso'=>'V4to'])]);}
 public function test_c03_semicolon(): void {$this->accepted([$this->row(1,['nombre'=>'QA; nombre']),$this->row(2)]);}
 public function test_c04_comma(): void {$this->accepted([$this->row(1,['nombre'=>'QA, nombre'])],',');}
 public function test_c05_bom(): void {$this->accepted([$this->row()],';',true);}
 public function test_c06_header(): void {$this->rejected([$this->row()],true);}
 public function test_c07_course(): void {$this->rejected([$this->row(1,['curso'=>'V4to'])]);}
 public function test_c08_existing_email(): void {$this->account('docente',['email'=>'csvqa1@example.org']);$this->rejected([$this->row()]);}
 public function test_c09_existing_username(): void {$this->account('docente',['username'=>'csvqa1']);$this->rejected([$this->row()]);}
 public function test_c10_duplicate_email(): void {$this->rejected([$this->row(),$this->row(2,['correo'=>'csvqa1@example.org'])]);}
 public function test_c11_duplicate_username(): void {$this->rejected([$this->row(),$this->row(2,['usuario'=>'csvqa1'])]);}
 public function test_c12_atomic(): void {$this->rejected([$this->row(),$this->row(2,['curso'=>'V4to'])]);}
 public function test_c13_limit(): void {$this->rejected(array_map(fn($i)=>$this->row($i),range(1,101)));}
 public function test_c14_disable(): void {$a=$this->account();$b=$this->account();$this->bulkStatusRequest([$a,$b],false)->assertRedirect('/admin/usuarios');foreach([$a,$b] as $u){$this->assertFalse($u->fresh()->activo);$this->audit($u,'desactivar_usuario');}}
 public function test_c15_enable(): void {$a=$this->account('docente',['activo'=>false]);$b=$this->account('docente',['activo'=>false]);$this->bulkStatusRequest([$a,$b],true)->assertRedirect('/admin/usuarios');foreach([$a,$b] as $u){$this->assertTrue($u->fresh()->activo);$this->audit($u,'activar_usuario');}}
 public function test_c16_self_disable(): void {$u=$this->account();$this->bulkStatusRequest([$u,$this->admin],false)->assertUnprocessable()->assertJsonValidationErrors('usuarios');$this->assertTrue($u->fresh()->activo);$this->assertTrue($this->admin->fresh()->activo);$this->assertSame(0,AuditEvent::count());}
 public function test_c17_self_demote(): void {$u=$this->account();$this->roles([$u,$this->admin])->assertUnprocessable()->assertJsonValidationErrors('usuarios');$this->assertTrue($u->fresh()->hasRole('docente'));$this->assertTrue($this->admin->fresh()->hasRole('administrador'));$this->assertSame(0,AuditEvent::count());}
 public function test_c18_roles(): void {$a=$this->account();$b=$this->account();$this->roles([$a,$b],['curso'=>'V4to'])->assertUnprocessable()->assertJsonValidationErrors('curso');foreach([$a,$b] as $u)$this->assertTrue($u->fresh()->hasRole('docente'));$this->assertSame(0,AuditEvent::count());$this->roles([$a,$b])->assertRedirect('/admin/roles-niveles');foreach([$a,$b] as $u){$this->assertTrue($u->fresh()->hasRole('estudiante'));$this->assertSame('3_medio',$u->fresh()->nivel_educativo);$this->assertSame('3.º Medio D',$u->fresh()->curso);$this->audit($u,'actualizar_roles_y_niveles');}}
 public function test_c19_tokens(): void {$u=$this->account();$other=$this->account();$u->createToken('qa');$other->createToken('qa');$this->bulkStatusRequest([$u],false)->assertRedirect('/admin/usuarios');$this->assertSame(0,$u->tokens()->count());$this->assertSame(1,$other->tokens()->count());}
 public function test_c20_audit(): void {$this->accepted([$this->row()]);$u=User::where('username','csvqa1')->firstOrFail();$this->bulkStatusRequest([$u],false)->assertRedirect('/admin/usuarios');$this->bulkStatusRequest([$u],false)->assertRedirect('/admin/usuarios');$this->audit($u,'desactivar_usuario');$this->bulkStatusRequest([$u],true)->assertRedirect('/admin/usuarios');$this->audit($u,'activar_usuario');$this->roles([$u],['rol'=>'docente'])->assertRedirect('/admin/roles-niveles');$this->audit($u,'actualizar_roles_y_niveles');$this->assertSame(4,AuditEvent::where('target_id',$u->id)->count());foreach(AuditEvent::where('target_id',$u->id)->get() as $e)$this->assertStringNotContainsString('ClaveSegura2026',$e->description);}

 public function test_email09_csv_rejects_reserved_domain_in_production(): void {
     $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
     $this->app->instance('env', 'production');
     $this->rejected([$this->row(1, ['correo' => 'csvqa1@FICHA.TEST'])]);
 }

 public function test_email10_csv_reserved_domain_rejects_entire_batch(): void {
     $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class);
     $this->app->instance('env', 'production');
     $this->rejected([$this->row(1), $this->row(2, ['correo' => 'csvqa2@ficha.test'])]);
 }

 public function test_email11_csv_allows_reserved_domain_in_testing(): void {
     $this->accepted([$this->row(1, ['correo' => 'csvqa1@ficha.test'])]);
 }

}
