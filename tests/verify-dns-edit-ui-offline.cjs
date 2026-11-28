/* Troca de DNS: DOM/transporte sintéticos, sem painel real ou alterações no catálogo. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {TextEncoder} = require('node:util');
let JSDOM, VirtualConsole;
try {({JSDOM, VirtualConsole} = require(process.env.NAXX_JSDOM || 'jsdom'));}
catch (error) {throw new Error('Instale jsdom ou defina NAXX_JSDOM para a verificação offline.', {cause:error});}
const source = fs.readFileSync(path.join(__dirname,'../xui-naxx/src/dns-edit-ui.js'),'utf8');
const csrf = 'a'.repeat(64), token = 'b'.repeat(64);
const pause = () => new Promise(resolve => setImmediate(resolve));
async function until(check,label) {for(let i=0;i<1500;i++){if(check())return;await pause();}assert.fail(label);}
function deferred(){let resolve,reject;const promise=new Promise((yes,no)=>{resolve=yes;reject=no;});return{promise,resolve,reject};}
function plain(value){return JSON.parse(JSON.stringify(value));}
function json(value,status=200){return{ok:status>=200&&status<300,status,redirected:false,json:async()=>plain(value)};}
function summary(value={}){return Object.assign({scanned:300004,matched:301,links_changed:602,unchanged:299701,invalid:2,applied:0,applied_links:0},value);}
function sample(id=1){return{id:String(id),type:[1,2,5][id%3],name:'<img src=x onerror=alert(1)> Conteúdo '+id,old_sources:['https://user:secret@old.example/live/user/password/1.ts?token=private'],new_sources:['https://next:secret@new.example/live/next/password/1.ts?token=private']};}
function reply(phase,cursor,overrides={}){return Object.assign({ok:true,csrf,token,phase,cursor,next_cursor:cursor,max_id:'1121015',expires_at:Math.floor(Date.now()/1000)+600,summary:summary(),samples:Array.from({length:25},(_,i)=>sample(i+1)),scan_done:phase!=='scan',done:phase==='completed',cache_pending:phase==='completed'},overrides);}
function fixture(options={}){
  const errors=[],calls=[],posts=[],submits=[],delegated=[];
  const virtualConsole=new VirtualConsole();virtualConsole.on('jsdomError',error=>errors.push(error.message));
  const dom=new JSDOM('<!doctype html><div id="basicwizard"><nav><a href="#dns-replacement"><i></i><span>DNS Replacement</span></a><a href="#move-streams">Move Streams</a><a href="#url-decrypt">URL Decrypt</a></nav><form action="#" method="POST" id="dns_form" novalidate><input type="hidden" name="replace_dns"><p class="sub-header">The DNS replacement tool can be used to replace the domain name of a stream with another.</p><label for="old_dns">Old DNS</label><input type="text" id="old_dns" name="old_dns" required value="old.example"><label for="new_dns">New DNS</label><input type="text" id="new_dns" name="new_dns" required value="new.example"><ul class="wizard"><li><input id="replace_dns" name="replace_dns" type="submit" value="Replace DNS"></li></ul></form><form id="move_form"><input name="content_type" value="1"><input name="source_server" value="1"><input name="replacement_server" value="2"><button type="submit">Mover nativo</button></form><form id="decrypt_form"><input type="button" name="url_decrypt" value="URL Decrypt"></form></div>',{url:'https://panel.example/prefix/'+(options.page||'stream_tools'),runScripts:'outside-only',virtualConsole});
  const {window}=dom,document=window.document;
  Object.defineProperty(document,'readyState',{value:'complete',configurable:true});window.TextEncoder=TextEncoder;
  const form=document.getElementById('dns_form');
  document.querySelectorAll('form').forEach(native=>native.addEventListener('submit',event=>{event.preventDefault();submits.push({id:event.target.id,fields:[...new window.FormData(event.target)]});}));
  document.addEventListener('submit',event=>delegated.push(event.target.id));
  function normal(payload){
    if(!payload)return json({ok:true,csrf,limits:{scan_batch:1000,apply_batch:250}});
    if(payload.action==='start')return json(reply('scan','0',{summary:summary({scanned:0,matched:0,links_changed:0,unchanged:0,invalid:0}),samples:[]}));
    if(payload.action==='scan')return json(reply('ready','1121015'));
    if(payload.action==='apply'&&payload.cursor===0)return json(reply('apply',250,{summary:summary({applied:250,applied_links:500})}));
    if(payload.action==='apply'&&payload.cursor===250)return json(reply('completed',301,{summary:summary({applied:301,applied_links:602})}));
    if(payload.action==='discard')return json({ok:true,csrf});
    assert.fail('Ação inesperada '+JSON.stringify(payload));
  }
  window.fetch=async(address,request={})=>{
    const parsed=new URL(address),payload=request.body?JSON.parse(request.body):null;
    assert.equal(parsed.origin,'https://panel.example');assert.equal(parsed.pathname,'/prefix/naxx-update.php');assert.equal(parsed.searchParams.get('feature'),'dns-edit');
    assert.equal(request.credentials,'same-origin');assert.equal(request.cache,'no-store');assert.equal(request.headers['X-Requested-With'],'XMLHttpRequest');
    if(payload){assert.equal(request.method,'POST');assert.equal(request.headers['Content-Type'],'application/json');assert.equal(payload.csrf,csrf);posts.push(payload);}
    const call={payload,request};calls.push(call);
    return (options.respond||normal)(payload,call,h,normal);
  };
  const h={window,document,dom,calls,posts,submits,delegated,errors,
    form,control(key){const value=document.querySelector('[data-naxx-dns="'+key+'"]');assert(value,key+' existe');return value;},
    click(key){h.control(key).click();},submit(){form.requestSubmit(document.getElementById('replace_dns'));},
    set(id,value){const field=document.getElementById(id);field.value=value;field.dispatchEvent(new window.Event('input',{bubbles:true}));},
    status(){return h.control('status').textContent;},async ready(){h.submit();await until(()=>!h.control('apply').hidden,'prévia pronta');},
    mount(){window.eval(source);},close(){window.close();}};
  if(options.mount!==false)h.mount();
  return h;
}
(async()=>{
  {
    const h=fixture({mount:false});
    try{
      h.submit();assert.equal(h.submits.length,1,'o contrato anterior encaminha a troca à mutação nativa');h.submits.length=0;h.delegated.length=0;
      const before=[...new h.window.FormData(h.form)];h.mount();
      assert.equal(h.calls.length,0,'montagem não lê nem escreve catálogo');h.window.NaxxDnsEdit.enhance();h.mount();assert.equal(h.document.querySelectorAll('.naxx-dns-edit').length,1);
      assert.deepEqual([...new h.window.FormData(h.form)],before,'não cria campos com name nem altera os valores nativos');
      assert(h.document.querySelector('label[for="old_dns"]').textContent.includes('DNS atual'));assert(h.document.querySelector('a[href="#move-streams"]').textContent.includes('Mover conteúdos'));
      await h.ready();assert.equal(h.submits.length,0);assert.equal(h.delegated.length,0,'capture bloqueia também handler delegado nativo');
      assert.deepEqual(h.posts.filter(p=>p.action==='start').map(p=>p.operation),[{find:'old.example',replace:'new.example'}]);
      assert.equal(h.posts.filter(p=>p.action==='apply').length,0,'prévia não aplica automaticamente');
      assert(h.control('summary').textContent.includes('300.004'));assert(h.control('warning').textContent.includes('2 conteúdos'));
      assert.equal(h.document.querySelectorAll('.naxx-dns-edit tbody tr').length,25,'DOM limitado mesmo com catálogo >300 mil');
      assert.equal(h.control('box').querySelectorAll('img,iframe,video,audio,a').length,0);assert(!h.control('box').textContent.includes('password'));assert(!h.control('box').textContent.includes('private'));
      h.click('apply');await until(()=>h.status().includes('Aplicação concluída'),'aplicação termina');
      assert.deepEqual(h.posts.filter(p=>p.action==='apply').map(p=>p.cursor),[0,250],'apply reinicia índice0 mesmo após scan ID1121015');
      assert(h.status().includes('301 de 301'));assert(h.status().includes('inválidos'));assert.equal(h.document.getElementById('replace_dns').disabled,false);
      h.document.getElementById('move_form').requestSubmit();assert.equal(h.submits.length,1);assert.equal(h.submits[0].id,'move_form','mover continua nativo');
      assert.deepEqual(h.errors,[]);console.log('PASS: contrato nativo, tradução, catálogo300k, amostra25, máscara e aplicação explícita em250.');
    }finally{h.close();}
  }
  {
    const pending=deferred();let scan=0;
    const h=fixture({respond(payload,call,h,normal){if(payload?.action==='scan'&&++scan===1)return pending.promise;return normal(payload);}});
    try{
      h.submit();await until(()=>h.posts.some(p=>p.action==='scan'),'scan iniciado');h.click('stop');
      const call=h.calls.find(c=>c.payload?.action==='scan');assert.equal(call.request.signal.aborted,false,'pausa aguarda o lote de análise');
      pending.resolve(json(reply('scan','1000',{summary:summary({scanned:1000,matched:1,links_changed:2,unchanged:999,invalid:0}),samples:[sample()]})));
      await until(()=>!h.control('resume').hidden,'pausa de scan termina');assert(h.status().includes('Análise pausada'));
      assert.equal(h.posts.filter(p=>p.action==='scan').length,1);h.click('resume');await until(()=>!h.control('apply').hidden,'scan retomado');
      assert.deepEqual(h.posts.filter(p=>p.action==='scan').map(p=>p.cursor),['0','1000']);
      console.log('PASS: pausa de análise preserva cursor string e retoma a mesma prévia.');
    }finally{h.close();}
  }
  {
    const pending=deferred();let applying=0;
    const h=fixture({respond(payload,call,h,normal){if(payload?.action==='apply'&&++applying===1)return pending.promise;return normal(payload);}});
    try{
      await h.ready();h.click('apply');await until(()=>h.posts.some(p=>p.action==='apply'),'apply iniciado');h.click('stop');
      const call=h.calls.find(c=>c.payload?.action==='apply');assert.equal(call.request.signal,null,'escrita nunca recebe AbortController');
      assert.equal(h.document.getElementById('old_dns').readOnly,true);
      pending.resolve(json(reply('apply',250,{summary:summary({applied:250,applied_links:500})})));
      await until(()=>!h.control('resume').hidden,'apply pausado');assert(h.status().includes('Aplicação pausada'));
      assert.equal(h.document.getElementById('replace_dns').disabled,true,'não inicia outra troca com lote parcial');
      h.submit();assert.equal(h.posts.filter(p=>p.action==='start').length,1);h.click('resume');await until(()=>h.status().includes('Aplicação concluída'),'apply retomado');
      assert.deepEqual(h.posts.filter(p=>p.action==='apply').map(p=>p.cursor),[0,250]);
      console.log('PASS: parar após lote, campos protegidos e retomada sem reenviar páginas anteriores.');
    }finally{h.close();}
  }
  {
    let calls=0;
    const h=fixture({respond(payload,call,h,normal){if(payload?.action==='apply'&&++calls===1)return json({ok:false,message:'Retome o mesmo lote.'},503);return normal(payload);}});
    try{
      await h.ready();h.click('apply');await until(()=>!h.control('resume').hidden,'retry oferecido');assert(h.status().includes('mesmo lote'));
      h.click('resume');await until(()=>h.status().includes('Aplicação concluída'),'retry idempotente termina');
      assert.deepEqual(h.posts.filter(p=>p.action==='apply').map(p=>p.cursor),[0,0,250]);
      console.log('PASS: resposta503 retém token e mesmo cursor para confirmar commit desconhecido.');
    }finally{h.close();}
  }
  {
    for(const status of [403,409,410]){
      const h=fixture({respond(payload,call,h,normal){if(payload?.action==='apply'&&payload.cursor===250)return json({ok:false,message:'A prévia não é mais válida.'},status);return normal(payload);}});
      try{
        await h.ready();h.click('apply');await until(()=>h.status().includes('prévia não é mais válida'),'erro terminal visível');
        assert(h.status().includes('250 conteúdos já estavam confirmados'));assert(h.control('resume').hidden);assert(h.control('apply').hidden);
        assert(h.posts.some(p=>p.action==='discard'));assert.equal(h.submits.length,0);
      }finally{h.close();}
    }
    console.log('PASS: sessão/conflito/expiração não reiniciam escrita nem escondem lotes já confirmados.');
  }
  {
    const pending=deferred();let signal;
    const h=fixture({respond(payload,call,h,normal){if(payload?.action==='scan'){signal=call.request.signal;return new Promise((resolve,reject)=>{pending.promise.then(resolve,reject);signal.addEventListener('abort',()=>reject(Object.assign(new Error('abort'),{name:'AbortError'})));});}return normal(payload);}});
    try{
      h.submit();await until(()=>signal,'scan pendente');h.set('old_dns','outra.example');await until(()=>!h.document.getElementById('replace_dns').disabled,'edição invalida scan');
      assert(signal.aborted);assert(h.status().includes('valores mudaram'));assert(h.control('apply').hidden);assert(h.posts.some(p=>p.action==='discard'));
      pending.resolve(json(reply('ready','1121015')));await pause();assert(h.control('apply').hidden,'resposta tardia não restaura prévia antiga');
      console.log('PASS: mudança de valores descarta prévia, aborta só leitura e ignora resposta tardia.');
    }finally{h.close();}
  }
  {
    const h=fixture();
    try{
      h.set('old_dns','');h.submit();assert.equal(h.calls.length,0);assert(h.status().includes('Preencha'));
      h.set('old_dns','x'.repeat(4097));h.submit();assert.equal(h.calls.length,0);assert(h.status().includes('4.096'));
      h.set('old_dns','old.example');h.set('new_dns','');await h.ready();assert.equal(h.posts.find(p=>p.action==='start').operation.replace,'','remoção literal é suportada pelo servidor');
      h.set('new_dns','new.example');assert(h.control('apply').hidden);
      console.log('PASS: validação literal, limite bytes e remoção sem constraints auxiliares.');
    }finally{h.close();}
  }
  {
    const h=fixture({respond(payload,call,h,normal){if(payload?.action==='scan')return json(reply('ready','1121015',{expires_at:Math.floor(Date.now()/1000)-1}));return normal(payload);}});
    try{await h.ready();h.click('apply');await until(()=>h.status().includes('expirou'),'expiração local');assert.equal(h.posts.filter(p=>p.action==='apply').length,0);}
    finally{h.close();}
  }
  {
    const h=fixture({respond(payload,call,h,normal){if(payload?.action==='scan')return json(reply('completed',0,{summary:summary({matched:0,links_changed:0,applied:0,unchanged:300002}),samples:[]}));return normal(payload);}});
    try{h.submit();await until(()=>h.status().includes('sem alterações'),'sem correspondência');assert(h.status().includes('revisão'));assert(h.control('apply').hidden);assert.equal(h.posts.filter(p=>p.action==='apply').length,0);}
    finally{h.close();}
  }
  {
    const h=fixture();
    try{
      h.window.history.pushState({},'','/prefix/streams');h.window.NaxxDnsEdit.enhance();assert.equal(h.document.querySelectorAll('.naxx-dns-edit').length,0);
      h.submit();assert.equal(h.submits.length,1,'desmontagem remove interceptação');assert.equal(h.document.getElementById('replace_dns').value,'Replace DNS');assert.equal(h.calls.length,0);
      h.window.history.pushState({},'','/prefix/stream_tools');h.window.NaxxDnsEdit.enhance();await h.ready();assert.equal(h.submits.length,1,'nova montagem intercepta apenas uma vez');
      assert.deepEqual(h.errors,[]);console.log('PASS: rota restrita, desmontagem e remontagem SPA sem duplicar eventos.');
    }finally{h.close();}
  }
  console.log('OK: troca global de DNS verificada offline sem HTTP real, alteração de catálogo ou publicação.');
})().catch(error=>{console.error(error);process.exitCode=1;});
