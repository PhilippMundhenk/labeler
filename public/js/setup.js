// The setup assistant (#154): sets up computers with a printer over SSH, from the interface.
import { getSetup, setupPost, getSetupJob } from './api.js';
import { t } from './i18n.js';

const $ = (sel) => document.querySelector(sel);
const esc = (s) => String(s).replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);
const KINDS = { ptouch: 'P-touch', ql: 'Brother QL' };

// the computer being set up; the password stays in this page only while the dialog is open
let ctx = {};
let changed = false;
let hooks = { refresh: () => {} };

function error(message) {
  $('#setup-error').hidden = !message;
  $('#setup-error').textContent = message || '';
}

function show(step) {
  for (const el of document.querySelectorAll('#setup-dialog .setup-step')) el.hidden = el.id !== `setup-${step}`;
}

function busy(on) {
  for (const b of document.querySelectorAll('#setup-dialog button')) b.disabled = on;
}

/** Runs a request; shows its error, returns its data or null. */
async function ask(promise) {
  busy(true);
  error('');
  try {
    const res = await promise;
    if (!res.ok) {
      error(res.data.error || `HTTP ${res.status}`);
      return null;
    }
    return res.data;
  } finally {
    busy(false);
  }
}

export async function openSetup() {
  ctx = {};
  changed = false;
  if (!$('#setup-dialog').open) $('#setup-dialog').showModal();
  await start();
}

async function start() {
  show('none');
  const data = await ask(getSetup());
  if (!data) return;
  if (!data.password) {
    show('password');
    $('#setup-new-password').focus();
    return;
  }
  $('#setup-host-list').innerHTML = data.hosts.map((h, i) => `<li><span data-no-i18n><strong>${esc(h.host)}</strong> · ${esc(h.drivers.map((d) => KINDS[d] || d).join(', '))} · ${esc(h.version)}</span>
    <span><button type="button" class="secondary" data-check="${i}">Check again</button> <button type="button" class="secondary" data-forget="${i}">Forget</button></span></li>`).join('');
  ctx.hosts = data.hosts;
  show('hosts');
  if (!data.hosts.length) connectForm();
}

function connectForm(host) {
  ctx = { hosts: ctx.hosts, ...host };
  $('#setup-host').value = (host && host.host) || '';
  $('#setup-port').value = String((host && host.port) || 22);
  $('#setup-user').value = (host && host.user) || 'pi';
  $('#setup-pass').value = '';
  $('#setup-fingerprint').hidden = true;
  $('#setup-connect-go').textContent = 'Connect';
  show('connect');
  $('#setup-host').focus();
}

async function onConnect(e) {
  e.preventDefault();
  const target = { host: $('#setup-host').value.trim(), port: Number($('#setup-port').value) || 22, user: $('#setup-user').value.trim() };
  if (!ctx.fingerprint || target.host !== ctx.host || target.port !== ctx.port) {
    const scan = await ask(setupPost('setup-scan', target));
    if (!scan) return;
    Object.assign(ctx, target, { fingerprint: scan.known ? '' : scan.fingerprint });
    if (!scan.known) {
      $('#setup-fingerprint-value').textContent = scan.fingerprint;
      $('#setup-fingerprint').hidden = false;
      $('#setup-connect-go').textContent = 'Trust it and connect';
      return;
    }
  }
  Object.assign(ctx, target, { password: $('#setup-pass').value });
  await probe(null, true);
}

/** Looks at the computer (with the password and the fingerprint once), shows the plan. */
async function probe(drivers, first) {
  const body = { host: ctx.host, port: ctx.port, user: ctx.user };
  if (first) Object.assign(body, { password: ctx.password, fingerprint: ctx.fingerprint });
  if (drivers) body.drivers = drivers;
  const data = await ask(setupPost('setup-probe', body));
  if (!data) return;
  ctx.fingerprint = '';
  ctx.probe = data.probe;
  ctx.plan = data.plan;
  const p = data.probe;
  // what the computer says stays as it is; Labeler's own words are translated
  const missing = t('not installed');
  const attached = p.usb.length ? p.usb.map((u) => `${u.name || 'Brother'}${u.serial ? ` (${u.serial})` : ''}`).join(', ') : t('none found');
  const facts = [
    ['Computer', `${ctx.host} · ${p.os} · ${p.arch}`],
    ['PHP', p.php || missing],
    ['Printer agent', p.agent_version ? `${p.agent_version} · ${p.service}` : missing],
    ['ptouch-print', p.ptouch_print || missing],
    ['Printers plugged in', attached],
  ];
  $('#setup-facts').innerHTML = facts.map(([k, v]) => `<dt>${k}</dt><dd data-no-i18n>${esc(v)}</dd>`).join('');
  for (const box of document.querySelectorAll('#setup-plan input[name="driver"]')) box.checked = data.plan.drivers.includes(box.value);
  $('#setup-actions').innerHTML = data.plan.ok
    ? '<li class="ok">Everything is set up as it should be.</li>'
    : data.plan.actions.map((a) => `<li>${esc(a.text)}</li>`).join('');
  $('#setup-apply').textContent = data.plan.ok ? 'Set up again' : 'Apply';
  $('#setup-sudo').hidden = p.sudo;
  $('#setup-sudo-pass').value = ctx.password || '';
  show('plan');
}

async function onApply(e) {
  e.preventDefault();
  const drivers = [...document.querySelectorAll('#setup-plan input[name="driver"]:checked')].map((b) => b.value);
  const data = await ask(setupPost('setup-apply', { host: ctx.host, port: ctx.port, user: ctx.user, drivers, sudo_password: $('#setup-sudo-pass').value }));
  if (!data) return;
  changed = true;
  ctx.password = '';
  $('#setup-log').textContent = '';
  $('#setup-run-state').textContent = 'Working…';
  show('run');
  $('#setup-done').disabled = true;
  await follow(data.job);
}

/** Shows the job's log until it is done. */
async function follow(id) {
  for (;;) {
    const res = await getSetupJob(id);
    if (res.ok) {
      $('#setup-log').textContent = res.data.log.join('\n');
      $('#setup-log').scrollTop = $('#setup-log').scrollHeight;
      if (res.data.state === 'done' || res.data.state === 'failed') {
        $('#setup-run-state').textContent = res.data.state === 'done'
          ? `${t('Done:')} ${res.data.result.printers.map((p) => p.name).join(', ')}`
          : `${t('It did not work:')} ${t(res.data.result.error)}`;
        $('#setup-done').disabled = false;
        $('#setup-done').focus();
        return;
      }
    }
    await new Promise((r) => setTimeout(r, 1000));
  }
}

function close() {
  ctx = {};
  $('#setup-dialog').close();
  if (changed) hooks.refresh();
}

export function initSetup(options) {
  hooks = { ...hooks, ...options };
  $('#setup-password').addEventListener('submit', async (e) => {
    e.preventDefault();
    if ($('#setup-new-password').value !== $('#setup-new-password2').value) {
      error('The two passwords are not the same');
      return;
    }
    if (await ask(setupPost('setup-password', { password: $('#setup-new-password').value }))) {
      changed = true;
      await start();
    }
  });
  $('#setup-add').addEventListener('click', () => connectForm());
  $('#setup-host-list').addEventListener('click', async (e) => {
    const check = e.target.closest('[data-check]');
    const forget = e.target.closest('[data-forget]');
    if (check) {
      const h = ctx.hosts[Number(check.dataset.check)];
      ctx = { hosts: ctx.hosts, host: h.host, port: h.port, user: h.user };
      await probe(null, false);
    } else if (forget) {
      const h = ctx.hosts[Number(forget.dataset.forget)];
      if (await ask(setupPost('setup-forget', { host_id: h.id }))) {
        changed = true;
        await start();
      }
    }
  });
  $('#setup-connect').addEventListener('submit', onConnect);
  $('#setup-plan').addEventListener('submit', onApply);
  $('#setup-plan').addEventListener('change', (e) => {
    if (e.target.name !== 'driver') return;
    const drivers = [...document.querySelectorAll('#setup-plan input[name="driver"]:checked')].map((b) => b.value);
    if (drivers.length) probe(drivers, false);
  });
  for (const back of document.querySelectorAll('[data-setup-back]')) back.addEventListener('click', start);
  $('#setup-done').addEventListener('click', close);
  $('#setup-close').addEventListener('click', close);
  $('#setup-dialog').addEventListener('close', () => {
    ctx = {};
  });
}
