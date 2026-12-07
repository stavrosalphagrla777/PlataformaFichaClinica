const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync('backend/public/js/docente/evaluaciones.js','utf8');
const start=source.indexOf('    async function saveThird(finalizar)');
const end=source.indexOf("    ['evalSearch'",start);
assert.ok(start>=0 && end>start,'Save functions not found');
const code=source.slice(start,end);
function setup(third=false){
 const a={id:41,nivel:third?'3.º medio':'4.º medio',evaluacion:null}, b={id:42,nivel:a.nivel,evaluacion:null};
 const nodes=new Map(); let resolve; const pending=new Promise(r=>resolve=r); let calls=0;
 const $=id=>{if(!nodes.has(id))nodes.set(id,{value:id==='evalThirdGrade'?'4':id==='evalThirdPercent'?'60':'QA feedback',textContent:'',disabled:false});return nodes.get(id)};
 const ctx=vm.createContext({active:a,$,answers:Array(9).fill('si'),notes:Array(9).fill(''),score:()=>({pending:0}),renderList:()=>{},open:()=>{},openThird:()=>{},window:{DocenteAPI:{send:()=>{calls++;return pending}}}});
 vm.runInContext(code,ctx);
 return {a,b,ctx,$,resolve,run:()=>ctx[third?'saveThird':'save'](false),message:()=>$(third?'evalThirdMessage':'evalMessage').textContent,calls:()=>calls};
}
for(const third of [false,true]){
 const label=third?'manual':'criteria';
 test(label+' valid confirmation',async()=>{const x=setup(third);const p=x.run();const data={student_case_id:41,estado:'borrador'};x.resolve({data});await p;assert.equal(x.a.evaluacion,data)});
 test(label+' switch record while saving',async()=>{const x=setup(third);const p=x.run();x.ctx.active=x.b;const data={student_case_id:41,estado:'borrador'};x.resolve({data});await p;assert.equal(x.a.evaluacion,data);assert.equal(x.b.evaluacion,null);});
 test(label+' missing confirmation',async()=>{const x=setup(third);const p=x.run();x.resolve({});await p;assert.equal(x.a.evaluacion,null);assert.ok(x.message());assert.doesNotMatch(x.message(),/guardad[oa]/i);});
 test(label+' wrong record confirmation',async()=>{const x=setup(third);const p=x.run();x.resolve({data:{student_case_id:42,estado:'borrador'}});await p;assert.equal(x.a.evaluacion,null);});
 test(label+' wrong state confirmation',async()=>{const x=setup(third);const p=x.run();x.resolve({data:{student_case_id:41,estado:'finalizada'}});await p;assert.equal(x.a.evaluacion,null);});
}
