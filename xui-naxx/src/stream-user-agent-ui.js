/* Padrão de identificação das novas fontes; preserva edições e escolhas do usuário. */
(function (global) {
  'use strict';
  if (global.NaxxStreamUserAgent) { global.NaxxStreamUserAgent.enhance(); return; }

  var defaultValue = 'VLC/3.0.20 LibVLC/3.0.20';
  var remembered = new WeakMap();
  var active = null, queued = false;

  function context() {
    var route = /\/(stream|movie|episode|radio|created_channel|stream_mass)(?:\.php)?$/.exec(global.location.pathname);
    if (!route) return null;
    var query = new URLSearchParams(global.location.search);
    if (query.getAll('id').some(function (value) { return value.trim() !== ''; })) return null;
    var input = document.getElementById('user_agent');
    if (!input || input.tagName !== 'INPUT' || input.name !== 'user_agent' || input.readOnly) return null;
    var form = input.closest('form');
    if (!form) return null;
    if (Array.prototype.some.call(form.querySelectorAll('input[type="hidden"][name="id"],input[type="hidden"][name="stream_id"]'), function (field) {
      return field.value.trim() !== '' && field.value.trim() !== '0';
    })) return null;
    return {input: input, form: form, mass: route[1] === 'stream_mass', checkbox: form.querySelector('input[name="c_user_agent"]')};
  }

  function detach() {
    if (!active) return;
    active.input.removeEventListener('input', active.changed);
    active.input.removeEventListener('change', active.changed);
    if (active.checkbox) active.checkbox.removeEventListener('change', active.changed);
    active = null;
  }

  function enhance() {
    var current = context();
    if (active && (!current || active.input !== current.input || active.form !== current.form || active.checkbox !== current.checkbox)) detach();
    if (!current) return;
    var state = remembered.get(current.input);
    if (!state) { state = {touched: false}; remembered.set(current.input, state); }
    if (!active) {
      current.changed = function () { state.touched = true; };
      current.input.addEventListener('input', current.changed);
      current.input.addEventListener('change', current.changed);
      if (current.checkbox) current.checkbox.addEventListener('change', current.changed);
      active = current;
    }
    if (state.touched || current.mass && (!current.input.disabled || current.checkbox && current.checkbox.checked)) return;
    var value = current.input.value.trim();
    if (value === '' || value === 'Mozilla/5.0') current.input.value = defaultValue;
  }

  function schedule() {
    if (queued) return;
    queued = true;
    Promise.resolve().then(function () { queued = false; enhance(); });
  }

  function containsInput(node) {
    return node.nodeType === 1 && (node.id === 'user_agent' || node.querySelector('#user_agent'));
  }

  var observer = new MutationObserver(function (records) {
    if (records.some(function (record) {
      return Array.prototype.some.call(record.addedNodes, containsInput) || active && Array.prototype.some.call(record.removedNodes, function (node) {
        return node === active.input || node.nodeType === 1 && node.contains(active.input);
      });
    })) schedule();
  });
  observer.observe(document.documentElement, {childList: true, subtree: true});
  global.addEventListener('popstate', enhance);
  global.NaxxStreamUserAgent = {enhance: enhance};
  enhance();
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', enhance, {once: true});
}(window));
