/* Padrão do User Agent em formulários sintéticos; sem HTTP ou gravação no painel. */
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
let JSDOM;
try {({JSDOM} = require(process.env.NAXX_JSDOM || 'jsdom'));}
catch (error) {throw new Error('Instale jsdom ou defina NAXX_JSDOM para esta verificação offline.', {cause:error});}
const source = fs.readFileSync(path.join(__dirname, '../xui-naxx/src/stream-user-agent-ui.js'), 'utf8');
const expected = 'VLC/3.0.20 LibVLC/3.0.20';
let checks = 0;
function check(value, message) {checks++; assert.ok(value, message);}
function form(value, options = {}) {
  const escape = text => String(text).replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');
  return '<form><input name="server_tree_data" value="preservado">' +
    (options.hidden ? '<input type="hidden" name="' + options.hidden + '" value="42">' : '') +
    (options.mass ? '<input type="checkbox" name="c_user_agent"' + (options.checked ? ' checked' : '') + '>' : '') +
    '<input id="user_agent" name="user_agent" value="' + escape(value) + '"' +
    (options.disabled ? ' disabled' : '') + (options.readOnly ? ' readonly' : '') + '><button type="submit">Salvar</button></form>';
}
function fixture(route, value = '', options = {}) {
  const dom = new JSDOM('<!doctype html><html><body>' + form(value, options) + '</body></html>', {url:'https://panel.example.test/admin/' + route, runScripts:'outside-only'});
  const {window} = dom;
  const input = window.document.getElementById('user_agent'), nativeForm = input.form;
  let submit = 0, changes = 0, inputs = 0, observers = 0, pops = 0;
  let added = {}, removed = {};
  const nativeAdd = input.addEventListener.bind(input), nativeRemove = input.removeEventListener.bind(input);
  input.addEventListener = (type, ...args) => {added[type] = (added[type] || 0) + 1; return nativeAdd(type, ...args);};
  input.removeEventListener = (type, ...args) => {removed[type] = (removed[type] || 0) + 1; return nativeRemove(type, ...args);};
  nativeForm.addEventListener('submit', event => {submit++; event.preventDefault();});
  nativeForm.addEventListener('change', () => changes++);
  nativeForm.addEventListener('input', () => inputs++);
  const NativeObserver = window.MutationObserver;
  window.MutationObserver = class extends NativeObserver {constructor(callback) {super(callback); observers++;}};
  const nativeWindowAdd = window.addEventListener.bind(window);
  window.addEventListener = (type, ...args) => {if (type === 'popstate') pops++; return nativeWindowAdd(type, ...args);};
  window.fetch = () => assert.fail('O padrão de User Agent não pode fazer requisições.');
  window.eval(source);
  return {dom, window, input, nativeForm, stats:() => ({submit, changes, inputs, observers, pops, added, removed}), close:() => window.close()};
}
const flush = () => new Promise(resolve => setImmediate(resolve));

(async function () {
  for (const route of ['stream', 'movie', 'episode', 'radio', 'created_channel']) {
    for (const [value, wanted] of [['', expected], ['Mozilla/5.0', expected], ['MyPlayer/2.0', 'MyPlayer/2.0']]) {
      const f = fixture(route + '?import=1', value);
      check(f.input.value === wanted, route + ' respeita o padrão e o valor personalizado');
      check(f.stats().submit === 0 && f.stats().changes === 0 && f.stats().inputs === 0, route + ' não dispara ações nativas');
      check(new f.window.FormData(f.nativeForm).get('server_tree_data') === 'preservado', route + ' preserva os demais campos');
      f.close();
    }
  }
  for (const route of ['stream.php?import=1', 'movie.php', 'episode?series_id=4', 'radio', 'created_channel']) {
    const f = fixture(route, ' Mozilla/5.0 ');
    check(f.input.value === expected && !f.input.value.includes('#'), route + ' aceita o padrão sem cerquilha');
    f.close();
  }
  for (const route of ['stream?id=1', 'movie?import=1&id=22', 'episode?id=3', 'radio?id=4', 'created_channel?id=5', 'stream?id=&id=6', 'stream?id=0']) {
    const f = fixture(route, 'Mozilla/5.0');
    check(f.input.value === 'Mozilla/5.0', route + ' não altera um registro existente');
    check(!f.stats().added.input && !f.stats().added.change, route + ' não vincula eventos a um registro existente');
    f.close();
  }
  for (const hidden of ['id', 'stream_id']) {
    const f = fixture('stream', '', {hidden});
    check(f.input.value === '', 'ID existente oculto preservado: ' + hidden);
    f.close();
  }
  for (const route of ['streams', 'stream_tools', 'edit_profile', 'serie', 'line', 'episode_mass', 'movie_mass']) {
    const f = fixture(route, 'Mozilla/5.0');
    check(f.input.value === 'Mozilla/5.0', 'Rota fora do escopo: ' + route);
    f.close();
  }
  {
    const f = fixture('stream', '', {readOnly:true});
    check(f.input.value === '', 'Campo somente leitura preservado');
    f.close();
  }
  {
    const f = fixture('stream', 'Personalizado/1.0 "&<á>');
    check(f.input.value === 'Personalizado/1.0 "&<á>', 'User Agent personalizado preservado sem reescrever conteúdo');
    check(new f.window.FormData(f.nativeForm).get('user_agent') === f.input.value, 'Payload nativo usa o valor intacto');
    f.close();
  }
  {
    const f = fixture('stream_mass', 'Mozilla/5.0', {mass:true, disabled:true});
    const checkbox = f.nativeForm.querySelector('[name="c_user_agent"]');
    check(f.input.value === expected && f.input.disabled, 'Edição em massa recebe o padrão mantendo o campo desativado');
    check(!checkbox.checked && !checkbox.disabled, 'Checkbox nativo não é ativado nem bloqueado');
    const data = new f.window.FormData(f.nativeForm);
    check(!data.has('user_agent') && !data.has('c_user_agent'), 'Padrão inativo não passa a integrar a alteração em massa');
    check(f.stats().submit === 0 && f.stats().changes === 0, 'Edição em massa não dispara mudança ou salvamento');
    checkbox.checked = true; f.input.disabled = false; checkbox.dispatchEvent(new f.window.Event('change', {bubbles:true}));
    f.input.value = 'Mozilla/5.0'; f.input.dispatchEvent(new f.window.Event('input', {bubbles:true}));
    checkbox.checked = false; f.input.disabled = true; checkbox.dispatchEvent(new f.window.Event('change', {bubbles:true}));
    f.window.NaxxStreamUserAgent.enhance();
    check(f.input.value === 'Mozilla/5.0', 'Escolha do usuário permanece após ativar e desativar o campo em massa');
    f.close();
  }
  for (const options of [{mass:true}, {mass:true, disabled:true, checked:true}, {mass:true, disabled:true, value:'Custom/3'}]) {
    const value = options.value || 'Mozilla/5.0';
    const f = fixture('stream_mass', value, options);
    check(f.input.value === value, 'Campo em massa já ativado ou personalizado permanece intacto');
    f.close();
  }
  {
    const f = fixture('stream', 'Mozilla/5.0');
    f.input.value = ''; f.input.dispatchEvent(new f.window.Event('input', {bubbles:true}));
    f.window.NaxxStreamUserAgent.enhance(); f.window.eval(source);
    check(f.input.value === '', 'Limpeza digitada pelo usuário não é preenchida novamente');
    check(f.stats().added.input === 1 && f.stats().added.change === 1, 'Uma única vinculação por campo');
    check(f.stats().observers === 1 && f.stats().pops === 1, 'Reexecução do módulo não duplica observadores ou eventos');
    f.close();
  }
  {
    const f = fixture('stream?id=9', 'Mozilla/5.0');
    f.window.history.pushState(null, '', '/admin/stream?import=1');
    f.window.dispatchEvent(new f.window.PopStateEvent('popstate'));
    check(f.input.value === expected, 'Navegação para novo formulário atualiza o padrão');
    f.window.history.pushState(null, '', '/admin/stream_tools');
    f.window.document.body.innerHTML = '<p>Ferramentas</p>';
    await flush(); await flush();
    check(f.stats().removed.input === 1 && f.stats().removed.change === 1, 'Navegação SPA remove eventos do formulário anterior');
    f.window.history.pushState(null, '', '/admin/movie?import=1');
    f.window.document.body.innerHTML = form('Mozilla/5.0');
    await flush(); await flush();
    check(f.window.document.getElementById('user_agent').value === expected, 'Novo formulário SPA é detectado sem polling');
    f.window.history.pushState(null, '', '/admin/movie?id=88');
    f.window.document.body.innerHTML = form('Mozilla/5.0');
    await flush(); await flush();
    check(f.window.document.getElementById('user_agent').value === 'Mozilla/5.0', 'Formulário de edição SPA permanece intacto');
    f.close();
  }
  console.log(JSON.stringify({ok:true, checks, real_http_requests:0, real_catalog_writes:0}));
}()).catch(error => {console.error(error); process.exitCode = 1;});
