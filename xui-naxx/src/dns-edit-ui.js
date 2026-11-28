/* Troca global de fontes: prévia paginada e aplicação explícita na ferramenta nativa. */
(function () {
  'use strict';
  if (window.NaxxDnsEdit && typeof window.NaxxDnsEdit.enhance === 'function') {window.NaxxDnsEdit.enhance(); return;}
  var active = null, scheduled = false;
  function node(tag, className, text) {
    var result = document.createElement(tag);
    if (className) result.className = className;
    if (text !== undefined) result.textContent = text;
    return result;
  }
  function button(parent, key, text, primary) {
    var result = node('button', 'btn ' + (primary ? 'btn-primary' : 'btn-light') + ' mr-2 mb-2', text);
    result.type = 'button'; result.dataset.naxxDns = key; parent.appendChild(result); return result;
  }
  function isRoute() {return /\/stream_tools(?:\.php)?$/.test(window.location.pathname);}
  function current(state) {return active === state && state.form.isConnected && isRoute();}
  function signature(state) {return JSON.stringify([state.old.value, state.next.value]);}
  function count(value) {return Number.isSafeInteger(value) && value >= 0;}
  function number(value) {return Number(value || 0).toLocaleString('pt-BR');}
  function message(state, text, error) {
    state.status.textContent = text; state.status.classList.toggle('text-danger', Boolean(error));
  }
  function errorText(error) {
    if (error && error.userMessage) return error.userMessage;
    return ({fields:'Preencha o texto atual. A troca é literal; deixe o novo texto vazio somente para remover o trecho.',
      same:'O texto atual e o novo texto são iguais. Informe uma alteração.',
      limit:'Cada campo aceita até 4.096 bytes. Reduza o texto e tente novamente.',
      invalid:'O painel retornou uma resposta incompleta. Retome a mesma operação.',
      permission:'A sessão expirou ou não tem permissão. Entre novamente no painel.',
      expired:'A prévia expirou. Gere outra prévia antes de aplicar.',
      conflict:'Alguns conteúdos mudaram desde a prévia. Gere outra prévia para revisar os valores atuais.',
      network:'Não foi possível concluir a solicitação. Retome a mesma operação para confirmar o último lote.'})[error && error.message] || 'Não foi possível concluir. Retome a mesma operação ou gere outra prévia.';
  }
  function controls(state) {
    var busy = Boolean(state.running), job = state.job;
    state.submit.disabled = busy || Boolean(job && job.phase === 'apply');
    state.submit.value = job ? 'Gerar nova prévia' : 'Gerar prévia';
    state.apply.hidden = !job || job.phase !== 'ready';
    state.apply.disabled = busy || !job || !job.summary.matched;
    state.resume.hidden = busy || !job || (job.phase !== 'scan' && job.phase !== 'apply');
    state.resume.textContent = job && job.phase === 'apply' ? 'Retomar aplicação' : 'Retomar análise';
    state.stop.hidden = !busy;
    state.stop.disabled = state.stopRequested;
    state.stop.textContent = state.running === 'apply' ? 'Parar após este lote' : 'Parar análise';
    state.old.readOnly = state.savedOldReadOnly || state.running === 'apply' || Boolean(job && job.phase === 'apply');
    state.next.readOnly = state.savedNextReadOnly || state.running === 'apply' || Boolean(job && job.phase === 'apply');
    state.box.setAttribute('aria-busy', busy ? 'true' : 'false');
  }
  function safeSource(value) {
    try {var address = new URL(String(value)); return address.protocol + '//' + address.host + '/…';}
    catch (_) {return '[link protegido]';}
  }
  function render(state) {
    var job = state.job;
    if (!job) {state.result.hidden = true; controls(state); return;}
    state.result.hidden = false;
    var s = job.summary;
    state.summary.textContent = number(s.scanned) + ' conteúdos verificados · ' + number(s.matched) +
      ' com alteração · ' + number(s.links_changed) + ' links a trocar · ' + number(s.unchanged) +
      ' sem alteração · ' + number(s.applied) + ' atualizados';
    state.warning.hidden = !s.invalid;
    state.warning.textContent = number(s.invalid) + ' conteúdos com fontes inválidas não serão alterados. Revise esses itens antes de considerar a troca completa.';
    state.rows.replaceChildren();
    job.samples.slice(0, 25).forEach(function (sample) {
      var row = node('tr');
      [String(sample.id), String(sample.name || ('Conteúdo #' + sample.id)),
        ({1:'Canal', 2:'Filme', 4:'Rádio', 5:'Episódio'})[sample.type] || 'Conteúdo',
        sample.old_sources.slice(0, 8).map(safeSource).join('\n'), sample.new_sources.slice(0, 8).map(safeSource).join('\n')]
        .forEach(function (text) {var cell = node('td', '', text); cell.style.whiteSpace = 'pre-wrap'; row.appendChild(cell);});
      state.rows.appendChild(row);
    });
    state.table.hidden = !job.samples.length;
    state.sampleNote.hidden = !job.samples.length;
    controls(state);
  }
  async function request(state, payload, signal) {
    var options = {credentials:'same-origin', cache:'no-store', signal:signal,
      headers:{'X-Requested-With':'XMLHttpRequest', 'Accept':'application/json'}};
    if (payload) {
      options.method = 'POST'; options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(Object.assign({csrf:state.csrf}, payload));
    }
    var response;
    try {response = await window.fetch(new URL('naxx-update.php?feature=dns-edit', window.location.href).href, options);}
    catch (error) {if (error && error.name === 'AbortError') throw error; throw new Error('network');}
    if (response.redirected) throw new Error('permission');
    var result;
    try {result = await response.json();} catch (_) {throw new Error('invalid');}
    if (!response.ok || !result || result.ok !== true) {
      var error = new Error(response.status === 401 || response.status === 403 ? 'permission' : response.status === 409 ? 'conflict' : response.status === 410 ? 'expired' : 'network');
      error.status = response.status;
      if (result && typeof result.message === 'string') error.userMessage = result.message.slice(0, 500);
      throw error;
    }
    if (typeof result.csrf === 'string' && /^[a-f0-9]{64}$/.test(result.csrf)) state.csrf = result.csrf;
    return result;
  }
  function discard(state, job) {
    if (!job || !state.csrf) return;
    request(state, {action:'discard', token:job.token}).catch(function () {});
  }
  function invalidatesJob(error) {return error && (error.status === 401 || error.status === 403 || error.status === 409 || error.status === 410);}
  function accept(state, result, expectedToken) {
    if (!result || !/^[a-f0-9]{64}$/.test(result.token || '') || expectedToken && result.token !== expectedToken ||
        !['scan','ready','apply','completed'].includes(result.phase) || !result.summary ||
        !['scanned','matched','links_changed','unchanged','invalid','applied'].every(function (key) {return count(result.summary[key]);}) ||
        !count(result.expires_at) || !Array.isArray(result.samples) || result.samples.length > 25) throw new Error('invalid');
    var next = result.next_cursor === undefined ? result.cursor : result.next_cursor;
    if (result.phase === 'scan' || result.phase === 'ready') {if (!/^(?:0|[1-9]\d*)$/.test(String(next))) throw new Error('invalid');}
    else if (!count(next)) throw new Error('invalid');
    var samples = result.samples.map(function (sample) {
      if (!sample || !/^[1-9]\d*$/.test(String(sample.id)) || typeof sample.name !== 'string' ||
          !Array.isArray(sample.old_sources) || !Array.isArray(sample.new_sources) ||
          sample.old_sources.length > 64 || sample.new_sources.length > 64 ||
          sample.old_sources.concat(sample.new_sources).some(function (value) {return typeof value !== 'string' || value.length > 16384;})) throw new Error('invalid');
      return sample;
    });
    state.job = {token:result.token, phase:result.phase, cursor:next, summary:result.summary,
      samples:samples, expiresAt:result.expires_at, signature:state.operationSignature};
    render(state);
  }
  function completed(state) {
    var summary = state.job.summary;
    if (!summary.matched) message(state, 'A análise terminou sem alterações para aplicar. ' + (summary.invalid ? number(summary.invalid) + ' conteúdos precisam de revisão.' : 'Nenhuma fonte corresponde ao texto atual.'));
    else message(state, 'Aplicação concluída: ' + number(summary.applied) + ' de ' + number(summary.matched) +
      ' conteúdos atualizados. O cache do painel será renovado nos próximos minutos.' +
      (summary.invalid ? ' Há ' + number(summary.invalid) + ' conteúdos inválidos que precisam de revisão.' : ''));
  }
  async function run(state, kind) {
    if (!current(state) || state.running || !state.job) return;
    if (signature(state) !== state.operationSignature) {changed(state); return;}
    if (Math.floor(Date.now() / 1000) >= state.job.expiresAt) {discard(state,state.job); state.job = null; render(state); message(state,errorText(new Error('expired')),true); return;}
    state.running = kind; state.stopRequested = false; var generation = state.generation; controls(state);
    try {
      while (current(state) && state.job && !state.stopRequested) {
        var before = state.job.cursor, token = state.job.token;
        state.controller = kind === 'scan' ? new AbortController() : null;
        var result = await request(state, {action:kind, token:token, cursor:before}, state.controller && state.controller.signal);
        state.controller = null;
        if (!current(state) || generation !== state.generation) return;
        if (state.invalidated || signature(state) !== state.operationSignature) {
          discard(state,state.job); state.job = null; state.invalidated = false; render(state);
          message(state, 'Os valores mudaram. Gere outra prévia; lotes já confirmados permanecem aplicados.', true); return;
        }
        if (kind === 'scan' && !['scan','ready','completed'].includes(result.phase) || kind === 'apply' && !['apply','completed'].includes(result.phase)) throw new Error('invalid');
        accept(state,result,token);
        if (state.job.phase === 'completed') {completed(state); return;}
        if (kind === 'scan' && state.job.phase === 'ready') {
          state.job.cursor = 0;
          message(state, 'Prévia pronta. Revise os totais e confirme em “Aplicar troca revisada”. Nenhum link foi alterado nesta análise.'); return;
        }
        if (String(state.job.cursor) === String(before)) throw new Error('invalid');
        message(state, kind === 'scan' ? 'Analisando o catálogo: ' + number(state.job.summary.scanned) + ' conteúdos verificados.' :
          'Aplicando: ' + number(state.job.summary.applied) + ' de ' + number(state.job.summary.matched) + ' conteúdos confirmados.');
      }
      if (current(state) && state.job) message(state, kind === 'scan' ? 'Análise pausada. Use “Retomar análise” para continuar a mesma prévia.' : 'Aplicação pausada após o último lote confirmado. Use “Retomar aplicação” para continuar.');
    } catch (error) {
      if (!current(state) || generation !== state.generation) return;
      var applied = state.job && state.job.summary.applied || 0;
      if (invalidatesJob(error)) {discard(state,state.job); state.job = null;}
      else if (state.job && kind === 'apply') state.job.phase = 'apply';
      message(state, errorText(error) + (kind === 'apply' && applied ? ' ' + number(applied) + ' conteúdos já estavam confirmados e permanecem atualizados.' : ''), true);
    } finally {
      state.running = null; state.controller = null; state.stopRequested = false;
      if (current(state)) render(state);
    }
  }
  async function preview(state) {
    if (!current(state) || state.running) return;
    if (state.job && state.job.phase === 'apply') {message(state,'Retome a aplicação atual para confirmar os lotes pendentes antes de iniciar outra troca.'); return;}
    var old = state.old.value, next = state.next.value;
    if (!old) {message(state,errorText(new Error('fields')),true); return;}
    if (old === next) {message(state,errorText(new Error('same')),true); return;}
    var encoder = new TextEncoder();
    if (encoder.encode(old).length > 4096 || encoder.encode(next).length > 4096) {message(state,errorText(new Error('limit')),true); return;}
    discard(state,state.job); state.job = null; state.running = 'start'; state.stopRequested = false;
    state.operationSignature = signature(state); state.invalidated = false; var generation = ++state.generation;
    render(state); message(state,'Preparando a prévia de todos os canais, filmes e episódios…');
    try {
      state.controller = new AbortController();
      if (!state.csrf) await request(state,null,state.controller.signal);
      if (!/^[a-f0-9]{64}$/.test(state.csrf || '')) throw new Error('permission');
      if (!current(state) || generation !== state.generation || state.stopRequested) return;
      var result = await request(state,{action:'start',operation:{find:old,replace:next}},state.controller.signal);
      if (!current(state) || generation !== state.generation || signature(state) !== state.operationSignature) {if (result.token) discard(state,result); return;}
      accept(state,result);
      if (state.job.phase !== 'scan' && state.job.phase !== 'completed') throw new Error('invalid');
    } catch (error) {
      if (current(state) && generation === state.generation) message(state,error && error.name === 'AbortError' ? 'Análise cancelada. Gere uma nova prévia.' : errorText(error),true);
    } finally {
      state.running = null; state.controller = null;
      if (current(state)) {
        render(state);
        if (state.job && state.job.phase === 'scan' && !state.stopRequested) run(state,'scan');
        else if (state.job && state.job.phase === 'completed') completed(state);
        else if (!state.job && state.stopRequested && generation === state.generation) message(state,'Análise cancelada. Gere uma nova prévia.');
      }
    }
  }
  function changed(state) {
    if (!state.job && !state.running) return;
    if (state.running === 'apply') {state.invalidated = true; state.stopRequested = true; controls(state); return;}
    state.generation++;
    if (state.controller) state.controller.abort();
    discard(state,state.job); state.job = null; state.stopRequested = true; render(state);
    message(state,'Os valores mudaram. Gere outra prévia antes de aplicar.');
  }
  function fixedText(root, values) {
    var walker = document.createTreeWalker(root, 4), text;
    while ((text = walker.nextNode())) {
      var key = text.nodeValue.trim();
      if (Object.prototype.hasOwnProperty.call(values,key)) text.nodeValue = text.nodeValue.replace(key,values[key]);
    }
  }
  function mount(form, old, next, submit) {
    var box = node('section','naxx-dns-edit border rounded p-3 mt-3 mb-3'); box.dataset.naxxDns = 'box';
    var heading = node('h5','','Troca de links em todo o catálogo'); box.appendChild(heading);
    var status = node('p','mb-2','Gere uma prévia para conferir quantos conteúdos e links serão alterados.'); status.dataset.naxxDns = 'status'; status.setAttribute('role','status'); box.appendChild(status);
    var result = node('div'); result.hidden = true; box.appendChild(result);
    var summary = node('p','font-weight-bold mb-2'); summary.dataset.naxxDns = 'summary'; result.appendChild(summary);
    var warning = node('p','alert alert-warning'); warning.dataset.naxxDns = 'warning'; warning.hidden = true; result.appendChild(warning);
    var responsive = node('div','table-responsive'); result.appendChild(responsive);
    var table = node('table','table table-sm mb-2'), head = node('thead'), header = node('tr'), rows = node('tbody');
    ['ID','Nome','Tipo','Fonte atual','Nova fonte'].forEach(function (text) {header.appendChild(node('th','',text));});
    head.appendChild(header); table.appendChild(head); table.appendChild(rows); responsive.appendChild(table);
    var note = node('p','text-muted small','Amostra de até 25 conteúdos. Os caminhos e credenciais dos links ficam protegidos. Todas as fontes de cada conteúdo, inclusive reservas, participam da troca.'); result.appendChild(note);
    var actions = node('div','mt-2'); box.appendChild(actions);
    var apply = button(actions,'apply','Aplicar troca revisada',true), resume = button(actions,'resume','Retomar análise'), stop = button(actions,'stop','Parar análise');
    var footer = form.querySelector('ul.wizard'); if (footer) footer.before(box); else form.appendChild(box);
    var state = {form:form,old:old,next:next,submit:submit,box:box,status:status,result:result,summary:summary,warning:warning,
      table:table,rows:rows,sampleNote:note,apply:apply,resume:resume,stop:stop,job:null,running:null,stopRequested:false,generation:0,
      csrf:null,controller:null,operationSignature:null,invalidated:false,savedSubmitValue:submit.value,savedSubmitDisabled:submit.disabled,
      savedOldReadOnly:old.readOnly,savedNextReadOnly:next.readOnly};
    active = state;
    state.submitHandler = function (event) {event.preventDefault(); event.stopImmediatePropagation(); preview(state);};
    state.inputHandler = function () {changed(state);};
    state.unloadHandler = function (event) {if (state.running === 'apply') {event.preventDefault(); event.returnValue = '';}};
    form.addEventListener('submit',state.submitHandler,true);
    old.addEventListener('input',state.inputHandler); old.addEventListener('change',state.inputHandler);
    next.addEventListener('input',state.inputHandler); next.addEventListener('change',state.inputHandler);
    window.addEventListener('beforeunload',state.unloadHandler);
    apply.addEventListener('click',function () {if (state.job && state.job.phase === 'ready') run(state,'apply');});
    resume.addEventListener('click',function () {if (state.job) run(state,state.job.phase === 'apply' ? 'apply' : 'scan');});
    stop.addEventListener('click',function () {state.stopRequested = true; controls(state); message(state,state.running === 'apply' ? 'Aguardando o lote atual terminar para parar com segurança…' : 'Aguardando a análise atual terminar para pausar…');});
    fixedText(form,{'Old DNS':'DNS atual','New DNS':'Novo DNS'});
    var paragraph = form.querySelector('p.sub-header');
    if (paragraph) paragraph.textContent = 'Substitua um texto dos links em todos os canais, filmes e episódios. A busca é literal: diferenças como http:// e https:// precisam coincidir. O novo texto vazio remove o trecho. A prévia analisa as fontes completas e as reservas antes de permitir a aplicação.';
    document.querySelectorAll('a[href="#dns-replacement"],a[href="#move-streams"],a[href="#url-decrypt"]').forEach(function (link) {fixedText(link,{'DNS Replacement':'Trocar links e DNS','Move Streams':'Mover conteúdos','URL Decrypt':'Decodificar URL'});});
    render(state);
  }
  function destroy(state) {
    state.generation++; state.stopRequested = true;
    if (state.controller && state.running !== 'apply') state.controller.abort();
    state.form.removeEventListener('submit',state.submitHandler,true);
    state.old.removeEventListener('input',state.inputHandler); state.old.removeEventListener('change',state.inputHandler);
    state.next.removeEventListener('input',state.inputHandler); state.next.removeEventListener('change',state.inputHandler);
    window.removeEventListener('beforeunload',state.unloadHandler);
    state.submit.value = state.savedSubmitValue; state.submit.disabled = state.savedSubmitDisabled;
    state.old.readOnly = state.savedOldReadOnly; state.next.readOnly = state.savedNextReadOnly;
    if (state.running !== 'apply') discard(state,state.job);
    state.box.remove();
  }
  function enhance() {
    var form = isRoute() ? document.getElementById('dns_form') : null;
    if (active && (active.form !== form || !form || !form.isConnected)) {destroy(active); active = null;}
    if (!form || active) return;
    var old = form.querySelector('#old_dns'), next = form.querySelector('#new_dns'), submit = form.querySelector('#replace_dns[type="submit"]');
    if (old && next && submit) mount(form,old,next,submit);
  }
  function schedule() {if (scheduled) return; scheduled = true; Promise.resolve().then(function () {scheduled = false; enhance();});}
  window.NaxxDnsEdit = {enhance:enhance};
  enhance();
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded',enhance,{once:true});
  window.addEventListener('popstate',enhance);
  if (typeof MutationObserver !== 'undefined') new MutationObserver(schedule).observe(document.documentElement,{childList:true,subtree:true});
}());
