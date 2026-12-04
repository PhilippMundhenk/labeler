// Calls to api.php. Every call resolves to {ok, status, data}; network errors included.

// USB serial number of the chosen printer when several are attached; empty: the default one
let serial = '';
export const setSerial = (value) => {
  serial = value || '';
};

// id of the chosen printer when the server has several (#147); empty: its first one
let printer = '';
export const setPrinter = (value) => {
  printer = value || '';
};
export const currentPrinter = () => printer;

async function call(action, options = {}, target = printer, extra = '') {
  const query = `action=${encodeURIComponent(action)}${target ? `&printer=${encodeURIComponent(target)}` : ''}${serial ? `&serial=${encodeURIComponent(serial)}` : ''}${extra}`;
  try {
    const res = await fetch(`api.php?${query}`, { cache: 'no-store', ...options });
    let data = {};
    try {
      data = await res.json();
    } catch {
      data = { error: `unexpected answer from the server (HTTP ${res.status})` };
    }
    if (res.status === 401 && data.login && action !== 'login') window.dispatchEvent(new CustomEvent('labeler:login'));
    return { ok: res.ok, status: res.status, data };
  } catch (e) {
    return { ok: false, status: 0, data: { error: 'the server cannot be reached' } };
  }
}

export const getStatus = () => call('status');
export const getFonts = () => call('fonts');
export const getLog = () => call('log');
export const getPrinters = () => call('printers');
export const getOverview = () => call('overview');
const post = (action, body) => call(action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
export const login = (password) => post('login', { password });
export const getLabels = () => call('labels');
export const saveLabel = (name, label) => post('label-save', { name, label });
export const deleteLabel = (name) => post('label-delete', { name });
export const logout = () => post('logout', {});
// setup assistant (#154)
export const getSetup = () => call('setup', {}, '');
export const setupPost = (action, body) => call(action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) }, '');
export const getSetupJob = (id) => call('setup-job', {}, '', `&job=${encodeURIComponent(id)}`);
export const fontUrl = (file) => `api.php?action=font&file=${encodeURIComponent(file)}`;

/** Prints on `target`, the printer the job was started on, even if another is chosen meanwhile. */
export function printLabel(png, options, target = printer) {
  return call('print', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ png, ...options }),
  }, target);
}
