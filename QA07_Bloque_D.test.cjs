const {test}=require('node:test');
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const source=fs.readFileSync('backend/public/js/estudiante/4to-backend-bridge.js','utf8');
const good={message:'Registro guardado correctamente.',assignment_id:42,student_id:4,updated_at:'2026-12-06T22:00:00Z'};
function setup(reply){
 class Storage { constructor(){this.data=new Map()} setItem(k,v){this.data.set(k,String(v))} getItem(k){return this.data.get(k)??null} removeItem(k){this.data.delete(k)} }
 const sessionStorage=new Storage(), localStorage=new Storage(), calls=[];
 const cfg={codigo:'QA07',assignment_id:42,student_id:4,editable:true,expires_at:'2099-01-01'};
 const document={addEventListener(){},querySelectorAll(){return []},body:null};
 const window={__FICHA_4TO:cfg};
 vm.runInNewContext(source,{window,document,Storage,sessionStorage,localStorage,location:{pathname:'/estudiante/examenes'},console:{warn(){},error(){}},fetch:async(u,o)=>{calls.push(o);return reply()},setTimeout,clearTimeout});
 const save=()=>{sessionStorage.setItem('fctp_solicitudes_examenes_v2_QA07','[]');return window.Ficha4toBridge.flush()};
 return {save,calls,cfg,sessionStorage,flush:()=>window.Ficha4toBridge.flush()};
}
const response=(data=good,status=200,redirected=false)=>({ok:status>=200&&status<300,status,redirected,json:async()=>data});
test('D01 valid confirmation and context headers',async()=>{const h=setup(()=>response());await h.save();assert.equal(h.calls[0].headers['X-Ficha-Assignment-Id'],'42');assert.equal(h.calls[0].headers['X-Ficha-Student-Id'],'4')});
test('D02 HTML or redirect rejected',async()=>{for(const reply of [()=>({...response(),json:async()=>{throw Error('HTML')}}),()=>response(good,200,true)]) await assert.rejects(setup(reply).save())});
test('D03 incomplete JSON rejected',async()=>{await assert.rejects(setup(()=>response({})).save())});
test('D04 wrong assignment rejected',async()=>{await assert.rejects(setup(()=>response({...good,assignment_id:99})).save())});
test('D05 wrong student rejected',async()=>{await assert.rejects(setup(()=>response({...good,student_id:99})).save())});
test('D06 network failure rejected',async()=>{await assert.rejects(setup(()=>{throw Error('offline')}).save())});
test('D07 closed record rejected and locked',async()=>{const h=setup(()=>response({},423));await assert.rejects(h.save());assert.equal(h.cfg.editable,false)});
test('D08 association PUT without confirmation rejected',async()=>{const h=setup(()=>response({message:good.message}));h.sessionStorage.setItem('fctp_solicitudes_examenes_v2_QA07',JSON.stringify([{id:'s1',materiales:[{id:'m1',archivoPath:'clinical-exams/1/example.pdf'}]}]));await assert.rejects(h.flush())});
