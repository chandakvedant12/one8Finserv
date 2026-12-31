/* Curative Care online: owner and reception sign-in, sync between devices, and attached files kept on the server.
   The app (index.html) works on its own data object. This file loads it from the server (api.php),
   sends changes back, and merges when two devices changed things at the same time, so that one
   device never silently writes over another. */
(function (root) {
'use strict';

/* =================== merging two sets of changes (no screen code here) =================== */
/* fields where a clash does not need a person: bookkeeping and time stamps */
const SILENT = { lastBackup: 1, demo: 1, rlog: 1, told: 1, at: 1, eat: 1, doneAt: 1, arr: 1, by: 1, eby: 1, doneBy: 1, fails: 1, lockUntil: 1, v13: 1 };
/* counters: the larger number is the right one */
const MAXED = { seq: 1, done: 1, doneU: 1, lastBackup: 1, demo: 1, billV7: 1, branchV11: 1, hoursV15: 1 };
/* lists that only make sense as a whole */
const ATOMIC = { phases: 1, items: 1, steps: 1, tx: 1, days: 1 };
/* lists without ids, and what tells two of their entries apart */
const KEYS = {
  rx: r => [r.exId, r.start, r.proto || '', r.phase || ''].join('|'),
  diary: e => String(e.date), sco: e => e.k + '|' + e.date, hol: e => e.date + '|' + e.branch,
  urgent: e => String(e.ts), uploads: e => e.date + '|' + e.name, pkgs: e => String(e.n)
};

function stable(v) {
  if (Array.isArray(v)) return '[' + v.map(stable).join(',') + ']';
  if (v && typeof v === 'object') return '{' + Object.keys(v).sort().filter(k => v[k] !== undefined).map(k => JSON.stringify(k) + ':' + stable(v[k])).join(',') + '}';
  return JSON.stringify(v);
}
const same = (a, b) => a === b || stable(a) === stable(b);
const isObj = v => v !== null && typeof v === 'object' && !Array.isArray(v);

function maxDeep(a, b) {
  if (typeof a === 'number' && typeof b === 'number') return Math.max(a, b);
  if (typeof a === 'string' && typeof b === 'string') return a > b ? a : b;
  if (isObj(a) && isObj(b)) {
    const r = {};
    Object.keys(b).concat(Object.keys(a)).forEach(k => { r[k] = a[k] === undefined ? b[k] : b[k] === undefined ? a[k] : maxDeep(a[k], b[k]); });
    return r;
  }
  return b === undefined ? a : b;
}

function index(list, name) {
  const byId = list.every(x => isObj(x) && typeof x.id === 'string' && x.id);
  const key = byId ? x => x.id : (KEYS[name] && list.every(isObj)) ? KEYS[name] : stable;
  return arr => {
    const m = new Map(), n = new Map();
    arr.forEach(x => { const k = key(x), c = n.get(k) || 0; n.set(k, c + 1); m.set(c ? k + '#' + c : k, x); });
    return m;
  };
}

/* base: what both sides started from. mine: this device. theirs: the server. A true clash keeps theirs and is reported. */
function merge(base, mine, theirs, name, path, out) {
  if (same(mine, theirs)) return mine;
  if (base !== undefined && same(mine, base)) return theirs;
  if (base !== undefined && same(theirs, base)) return mine;
  if (MAXED[name]) return maxDeep(mine, theirs);
  if (isObj(mine) && isObj(theirs)) {
    if (!!mine.deleted !== !!theirs.deleted) return mine.deleted ? mine : theirs; /* an erased patient stays erased */
    const b = isObj(base) ? base : {}, r = {};
    Array.from(new Set(Object.keys(theirs).concat(Object.keys(mine)))).forEach(k => {
      const hm = mine[k] !== undefined, ht = theirs[k] !== undefined, child = (name === 'rlog' || name === 'dl') ? name : k;
      if (hm && ht) r[k] = merge(b[k], mine[k], theirs[k], child, path.concat([{ key: k, parent: theirs }]), out);
      else {
        const v = hm ? mine[k] : theirs[k];
        if (b[k] === undefined || !same(v, b[k])) r[k] = v; /* added, or changed while the other side removed it */
      }
    });
    return r;
  }
  if (Array.isArray(mine) && Array.isArray(theirs) && !ATOMIC[name]) {
    const b = Array.isArray(base) ? base : [], ix = index(b.concat(mine, theirs), name);
    const B = ix(b), M = ix(mine), T = ix(theirs), r = [];
    const kept = item => out.push({ path: path.concat([{ item }]), kept: true });
    T.forEach((t, k) => {
      if (M.has(k)) r.push(merge(B.get(k), M.get(k), t, name, path.concat([{ item: M.get(k) }]), out));
      else if (!B.has(k)) r.push(t);
      else if (!same(t, B.get(k))) { r.push(t); if (!SILENT[name]) kept(t); }
    });
    M.forEach((m, k) => {
      if (T.has(k)) return;
      if (!B.has(k)) r.push(m);
      else if (!same(m, B.get(k))) { r.push(m); if (!SILENT[name]) kept(m); }
    });
    return r;
  }
  if (!SILENT[name]) out.push({ path, mine, theirs });
  return theirs;
}

/* receipt numbers must stay different even when two devices took money at the same moment */
function fixReceipts(state, theirs) {
  const used = new Set(), onServer = new Set((theirs.ledger || []).map(l => l.id)), changed = [];
  (state.voided || []).forEach(v => { if (v.entry && v.entry.receipt) used.add(v.entry.receipt); });
  (state.ledger || []).forEach(l => { if (l.receipt && onServer.has(l.id)) used.add(l.receipt); });
  (state.ledger || []).forEach(l => {
    if (!l.receipt || onServer.has(l.id)) return;
    if (used.has(l.receipt)) {
      const b = state.branches.find(x => x.id === l.branch) || state.branches[0];
      let r;
      do { state.seq[b.code] = (state.seq[b.code] || 0) + 1; r = 'R-' + b.code + '-' + String(state.seq[b.code]).padStart(4, '0'); } while (used.has(r));
      changed.push({ was: l.receipt, now: r });
      l.receipt = r;
    }
    used.add(l.receipt);
  });
  return changed;
}

function mergeState(base, mine, theirs) {
  const clashes = [];
  const state = merge(base, mine, theirs, '', [], clashes);
  const gone = new Set((state.patients || []).filter(p => p.deleted).map(p => p.id));
  state.appts = (state.appts || []).filter(a => !gone.has(a.pid));
  state.wait = (state.wait || []).filter(a => !gone.has(a.pid));
  const receipts = fixReceipts(state, theirs);
  /* visits this device added or moved: the screen checks them for double booking */
  const seen = new Map((theirs.appts || []).map(a => [a.id, a]));
  const moved = state.appts.filter(a => { const t = seen.get(a.id); return !t || t.date !== a.date || t.time !== a.time || t.branch !== a.branch; });
  return { state, clashes, receipts, moved };
}

/* a patient's booking and the clinic's may arrive together: nothing here changes how clinic devices merge */
if (typeof module === 'object' && module.exports) { module.exports = { merge, mergeState, fixReceipts, stable }; return; }

/* =================== the server =================== */
const API = 'api.php';
const PENDING = 'cc-pending', SETUP_TOKEN = 'cc-setup-token', OLD_DATA = 'curative-care-v1';
let app = null, ready = false, rev = 0, base = '', key = '', user = '';
let dirty = false, force = false, pushing = null, pushTimer = 0, pollTimer = 0, retryMs = 4000, polling = false;
let lastInput = Date.now(), reported = 0, notices = [], installEvent = null;
let pat = false, access = {}, clock = null, claude = null;
let staff = '', staffIn = {}, refused = 0, typedName = '';   /* staff: who is signed in at reception, or nothing for the owner */
const files = new Map();

const el = id => document.getElementById(id);
const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const lsGet = k => { try { return localStorage.getItem(k); } catch (e) { return null; } };
const lsSet = (k, v) => { try { localStorage.setItem(k, v); return true; } catch (e) { return false; } };
const lsDel = k => { try { localStorage.removeItem(k); } catch (e) {} };
const hex = buf => Array.from(new Uint8Array(buf), b => b.toString(16).padStart(2, '0')).join('');
const unhex = h => new Uint8Array(h.match(/../g).map(x => parseInt(x, 16)));

async function gzip(text) {
  const s = new Blob([text]).stream().pipeThrough(new CompressionStream('gzip'));
  return new Response(s).blob();
}
async function call(body) {
  if (!pat && body.action !== 'status' && body.action !== 'login' && body.action !== 'setup' && lastInput > reported) { body.active = true; reported = lastInput; }
  const json = JSON.stringify(body), headers = { 'X-CC': '1', 'Content-Type': 'application/json' };
  let payload = json;
  if (json.length > 20000 && window.CompressionStream) { payload = await gzip(json); headers['X-CC-Gzip'] = '1'; }
  let r;
  try { r = await fetch(API, { method: 'POST', headers, body: payload, credentials: 'same-origin', cache: 'no-store' }); }
  catch (e) { throw { kind: 'net' }; }
  let j = null;
  try { j = await r.json(); } catch (e) {}
  if (!j || j.app !== 'cc') throw { kind: 'server', status: r.status };
  if (r.status === 401) throw { kind: 'auth' };
  if (!r.ok) throw { kind: 'refused', code: j.error };
  return j;
}

/* =================== changes kept while they are on their way =================== */
/* Encrypted with a key only the server holds, so nothing is readable on the device after sign out. */
async function cryptoKey() { return crypto.subtle.importKey('raw', unhex(key), 'AES-GCM', false, ['encrypt', 'decrypt']); }
async function writePending(mine) {
  if (!key || !window.crypto || !crypto.subtle) return;
  try {
    const iv = crypto.getRandomValues(new Uint8Array(12));
    const text = JSON.stringify({ base, mine });
    const data = window.CompressionStream ? new Uint8Array(await (await gzip(text)).arrayBuffer()) : new TextEncoder().encode(text);
    const enc = new Uint8Array(await crypto.subtle.encrypt({ name: 'AES-GCM', iv }, await cryptoKey(), data));
    let bin = '';
    for (let i = 0; i < enc.length; i += 32768) bin += String.fromCharCode.apply(null, enc.subarray(i, i + 32768));
    if (!lsSet(PENDING, JSON.stringify({ iv: hex(iv), z: !!window.CompressionStream, d: btoa(bin) }))) lsDel(PENDING);
  } catch (e) {}
}
async function readPending() {
  const raw = lsGet(PENDING);
  if (!raw) return null;
  try {
    const o = JSON.parse(raw), bytes = Uint8Array.from(atob(o.d), c => c.charCodeAt(0));
    const dec = await crypto.subtle.decrypt({ name: 'AES-GCM', iv: unhex(o.iv) }, await cryptoKey(), bytes);
    const text = o.z ? await new Response(new Blob([dec]).stream().pipeThrough(new DecompressionStream('gzip'))).text() : new TextDecoder().decode(dec);
    return JSON.parse(text);
  } catch (e) { return null; }
}

/* =================== attached photos and PDFs travel once, not with every save =================== */
async function extractFiles(state) {
  for (const p of state.patients) {
    for (const u of p.uploads || []) {
      if (typeof u.data === 'string' && u.data.indexOf('data:') === 0) {
        const data = u.data, j = await call({ action: 'putfile', data });
        files.set(j.id, data);
        u.data = 'file:' + j.id;
      }
    }
  }
}
async function getFile(id) {
  if (!files.has(id)) files.set(id, (await call({ action: 'getfile', id })).data);
  return files.get(id);
}
async function fullCopy(state) {
  const copy = JSON.parse(JSON.stringify(state));
  for (const p of copy.patients) for (const u of p.uploads || []) if (/^file:/.test(u.data || '')) u.data = await getFile(u.data.slice(5));
  return copy;
}

/* =================== saving and fetching =================== */
function changed() {
  if (!ready) return;
  dirty = true;
  status('saving');
  clearTimeout(pushTimer);
  pushTimer = setTimeout(push, 500);
}
function push() {
  if (pushing) return pushing;
  if (!ready || !dirty) return Promise.resolve();
  pushing = (async () => {
    try {
      while (dirty && ready) {
        dirty = false;
        await writePending(JSON.stringify(app.get()));
        await extractFiles(app.get());
        const snap = JSON.stringify(app.get()), forced = force;
        if (snap === base && !forced) { lsDel(PENDING); continue; } /* nothing actually changed */
        const j = await call({ action: 'push', baseRev: rev, state: snap, force: forced });
        if (j.conflict) {
          const res = mergeState(JSON.parse(base), app.get(), JSON.parse(j.state));
          rev = j.rev; base = j.state; dirty = true;
          show(res);
        } else {
          if (forced) force = false;
          rev = j.rev; base = snap;
          if (j.state) keepServers(j, snap);
          if (!dirty) lsDel(PENDING);
        }
      }
      retryMs = 4000;
      status('saved');
    } catch (e) {
      dirty = true;
      await writePending(JSON.stringify(app.get()));
      if (e.kind === 'auth') { sessionEnded(); return; }
      status(e.kind === 'net' ? 'offline' : 'error', e.code);
      clearTimeout(pushTimer);
      pushTimer = setTimeout(push, retryMs);
      retryMs = Math.min(retryMs * 2, 60000);
    } finally { pushing = null; }
  })();
  return pushing;
}
/* the server checks what reception sends. Where it kept something else, this device takes over what is on the server. */
function keepServers(j, snap) {
  const now = JSON.stringify(app.get());
  base = j.state;
  if (now === snap) app.set(JSON.parse(j.state));
  else { app.set(mergeState(JSON.parse(snap), JSON.parse(now), JSON.parse(j.state)).state); dirty = true; }
  if (!j.refused) return;
  refused += j.refused;
  app.render(app.busy() ? 1 : undefined);
  flushNotices();
}
async function poll() {
  if (!ready || polling || pushing || dirty || document.hidden) return;
  polling = true;
  try {
    const at = rev, j = await call({ action: 'pull', rev });
    if ((el('plogin') || el('cc-clock') || el('cc-claude')) && j.unchanged && await loadAccess() && !app.busy()) app.render();   /* a patient just used their code */
    status('saved');
    /* apply only when nothing is being typed or open, so a form is never wiped under someone's hands */
    if (!j.unchanged && j.state && ready && !dirty && !pushing && rev === at && !app.busy()) {
      base = j.state; rev = j.rev;
      app.set(JSON.parse(j.state));
      await loadAccess();
      app.render(app.busy() ? 1 : undefined);
    }
  } catch (e) {
    if (e.kind === 'auth') sessionEnded();
    else if (e.kind === 'net') status('offline');
  } finally { polling = false; flushNotices(); }
}
function sessionEnded() {
  ready = false;
  clearInterval(pollTimer);
  /* a fresh page holds nothing about patients */
  location.reload();
}

/* =================== telling the person what happened =================== */
function status(kind, code) {
  let n = el('cc-sync');
  if (!n) { n = document.createElement('div'); n.id = 'cc-sync'; n.setAttribute('role', 'status'); document.body.appendChild(n); }
  clearTimeout(n._t);
  const text = {
    saving: 'Saving…', offline: 'Not saved to the server yet. Check the internet; it will try again.',
    error: code === 'too_big' ? 'Not saved: there is too much data for one save. Remove a large attachment.' : 'Not saved to the server yet. It will try again.'
  }[kind];
  if (kind === 'saved') { n.className = ''; return; }
  n.textContent = text;
  if (kind === 'saving') n._t = setTimeout(() => { n.className = 'on'; }, 1200);
  else n.className = 'on bad';
}
const FIELD = { mobile: 'mobile number', name: 'name', time: 'time', date: 'date', status: 'status', condition: 'condition', history: 'history', note: 'note', S: 'visit note', draft: 'visit note being written', fee: 'visit fee', billed: 'amount billed', paid: 'amount paid', pain: 'pain score' };
function short(v) { const s = typeof v === 'string' || typeof v === 'number' || typeof v === 'boolean' ? String(v) : 'a different version'; return s.length > 120 ? s.slice(0, 120) + '…' : s; }
function describe(c, state) {
  const items = c.path.filter(x => x.item && isObj(x.item)).map(x => x.item);
  const pat = id => (state.patients || []).find(p => p.id === id);
  let who = '';
  for (const it of items) {
    if (it.pid && pat(it.pid)) who = pat(it.pid).name + (it.date ? ', ' + it.date + (it.time ? ' ' + it.time : '') : '');
    else if (it.name && !who) who = it.name;
  }
  const top = c.path.length ? c.path[0].key : '';
  who = who || { settings: 'Clinic settings', clinic: 'Clinic', branches: 'Branches', protocols: 'Protocols', appts: 'A visit', ledger: 'A payment entry', patients: 'A patient' }[top] || 'An entry';
  if (c.kept) return who + ': removed on one device and changed on another. It was kept.';
  const last = c.path.slice().reverse().find(x => x.key);
  const field = last ? (FIELD[last.key] || last.key) : 'entry';
  return who + ': the ' + field + ' was changed on another device. Kept "' + short(c.theirs) + '". Yours was "' + short(c.mine) + '".';
}
function show(res) {
  app.set(res.state);
  const lines = res.clashes.map(c => describe(c, res.state));
  res.receipts.forEach(r => lines.push('Receipt ' + r.was + ' was already used on another device, so yours is now ' + r.now + '.'));
  res.moved.forEach(a => {
    if (a.status === 'Cancelled' || a.status === 'No-show' || a.date < app.today()) return;
    const p = app.get().patients.find(x => x.id === a.pid), clash = app.clash(a);
    if (clash) lines.push('Check this booking: ' + (p ? p.name : 'a patient') + ', ' + a.date + ' ' + a.time + '. ' + clash);
  });
  if (lines.length) notices = notices.concat(lines);
  app.render(app.busy() ? 1 : undefined);
  flushNotices();
}
function flushNotices() {
  if (!ready || app.modalOpen()) return;
  if (refused) {
    refused = 0;
    app.dialog({ title: 'Not everything was saved', sub: 'A reception login cannot make that change, so the clinic\'s records stay as they were. Ask the owner to do it.',
      body: '<button type="button" class="btn primary block" data-act="closem">OK</button>' });
    return;
  }
  if (!notices.length) return;
  const lines = notices.splice(0);
  app.dialog({ title: 'Changed on another device too', sub: 'Please check these. Nothing was written over without telling you.',
    body: '<ul class="steps">' + lines.slice(0, 20).map(l => '<li>' + esc(l) + '</li>').join('') + '</ul>' + (lines.length > 20 ? '<p class="muted">And ' + (lines.length - 20) + ' more.</p>' : '') + '<button type="button" class="btn primary block" data-act="closem">OK</button>' });
}

/* =================== pull down to refresh =================== */
/* An installed app has no reload button. Pulling down at the top of a page brings the newest records, or a newer version of the app. */
const PULL = ['Up to date', 'No connection. Try again.', 'Save what you are typing first, then pull again.'], PULLP = ['pullOk', 'needNetMsg', 'pullType'];
const typing = () => Array.from(document.querySelectorAll('#app form input, #app form textarea, #app form select')).some(x => x.type === 'checkbox' || x.type === 'radio' ? x.checked !== x.defaultChecked : x.tagName === 'SELECT' ? Array.from(x.options).some(o => o.defaultSelected) && !(x.selectedOptions[0] || {}).defaultSelected : x.type !== 'hidden' && x.value !== x.defaultValue);
async function newerApp() {
  try {
    const m = Date.parse((await fetch('./', { method: 'HEAD', cache: 'no-store' })).headers.get('Last-Modified') || '');
    return m > Date.parse(document.lastModified) + 1500;
  } catch (e) { return false; }
}
async function refresh() { /* 0 done, 1 no connection, 2 something is being typed */
  if (!(pat ? ppid : ready)) { location.reload(); return new Promise(() => {}); } /* the sign-in screens */
  if (typing()) return 2;
  const a = document.activeElement; if (a && a !== document.body && a.blur) a.blur();
  try {
    if (pat) {
      if (queue.length) { await flush(); if (queue.length) return 1; }
      const j = await call({ action: 'ppull', tag: ptag });
      if (!j.signedIn) { location.reload(); return new Promise(() => {}); }
      if (j.remind) rem = j.remind;
      if (!queue.length && !flushing) { ptag = j.tag; if (j.state) stale = j.state; }
      if (typing()) return 2;
      if (stale && !queue.length && !flushing && !app.busy()) { const s = stale; stale = null; app.patientIn(JSON.parse(s), true); }
    } else {
      if (dirty || pushing) { await push(); if (dirty) return 1; }
      for (let i = 0; polling && i < 100; i++) await new Promise(r => setTimeout(r, 100));
      const at = rev, j = await call({ action: 'pull', rev });
      await loadAccess();
      if (typing()) return 2;
      if (ready && !dirty && !pushing && !app.busy()) {
        if (!j.unchanged && j.state && rev === at) { base = j.state; rev = j.rev; app.set(JSON.parse(j.state)); }
        app.render();
      }
      status('saved');
    }
    if (await newerApp() && !dirty && !pushing && !typing() && !app.busy()) { location.reload(); return new Promise(() => {}); }
    return 0;
  } catch (e) {
    if (e.kind === 'auth') { if (pat) location.reload(); else sessionEnded(); return new Promise(() => {}); }
    return 1;
  }
}
(() => {
  if (navigator.standalone === false) return; /* Safari itself, not the installed app: it has its own */
  const FAR = 72; let y0 = null, x0 = 0, d = 0, on = false, busy = false, n = null, t = 0;
  const box = () => { if (!n) { n = document.createElement('div'); n.id = 'cc-pull'; n.setAttribute('role', 'status'); document.body.appendChild(n); } return n; };
  const ring = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M19.5 12a7.5 7.5 0 1 1-2.2-5.3" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/><path d="M19.8 2.8v5h-5z" fill="currentColor"/></svg>';
  const put = (y, c) => { const b = box(); b.className = c || ''; b.style.transform = 'translate(-50%,' + y + 'px)'; };
  const away = () => { if (n) { put(-70, 'go'); } };
  const free = e => { /* only at the very top of a page, with nothing open over it */
    if (busy || e.touches.length !== 1 || window.scrollY > 0 || /\b(locked|paneled)\b/.test(document.documentElement.className) || (app && app.modalOpen())) return false;
    for (let x = e.target; x && x !== document.documentElement; x = x.parentElement) if (x.scrollTop > 0 && x !== document.body || x.tagName === 'INPUT' && x.type === 'range') return false;
    return true;
  };
  document.addEventListener('touchstart', e => { on = false; d = 0; y0 = free(e) ? e.touches[0].clientY : null; x0 = e.touches[0].clientX; }, { passive: true });
  document.addEventListener('touchmove', e => {
    if (y0 === null) return;
    const dy = e.touches[0].clientY - y0, dx = Math.abs(e.touches[0].clientX - x0);
    if (e.touches.length > 1 || (!on && (dx > 12 && dx > dy || dy < -8)) || window.scrollY > 0) { y0 = null; if (on) away(); on = false; return; }
    if (!on && dy < 14) return;
    if (!on) { on = true; clearTimeout(t); box().innerHTML = ring; }
    d = Math.max(0, dy - 14) * 0.55; const y = d > FAR ? FAR + (d - FAR) * 0.25 : d;
    put(y - 50, d >= FAR ? 'far' : ''); n.firstChild.style.transform = 'rotate(' + Math.round(d * 3.2) + 'deg)';
  }, { passive: true });
  const end = async e => {
    if (!on) { y0 = null; return; }
    on = false; y0 = null;
    if (e.type === 'touchcancel' || d < FAR) { away(); return; }
    busy = true; n.firstChild.style.transform = ''; put(22, 'go spin');
    const t0 = Date.now(), r = await Promise.race([refresh(), new Promise(k => setTimeout(k, 20000, 1))]);
    await new Promise(k => setTimeout(k, Math.max(0, 500 - (Date.now() - t0))));
    box().textContent = pat && ppid ? app.say(PULLP[r]) : PULL[r]; put(22, 'go words' + (r ? ' bad' : ''));
    busy = false; t = setTimeout(away, r ? 3200 : 1100);
  };
  document.addEventListener('touchend', end, { passive: true }); document.addEventListener('touchcancel', end, { passive: true });
})();

/* =================== the screens before the app =================== */
const iosBrowser = () => /iPhone|iPad|iPod/.test(navigator.userAgent) && !navigator.standalone;
const standalone = () => !!window.CCNative || navigator.standalone || matchMedia('(display-mode: standalone)').matches;
function installHint() {
  if (standalone()) return '';
  if (installEvent) return '<button type="button" class="btn block" id="cc-install">Install on this device</button>';
  if (iosBrowser()) return '<p class="muted small">To install on iPhone: open this page in Safari, tap Share, then Add to Home Screen.</p>';
  return '';
}
function screen(h, sub, body) {
  el('app').innerHTML = app.shell(h, sub, body || '', installHint());
  window.scrollTo(0, 0);
}
function problem(e) {
  if (e && e.kind === 'net') screen('No connection', 'Curative Care keeps your records on your server, so it needs the internet to open.', '<button type="button" class="btn primary block" id="cc-retry">Try again</button>');
  else screen('The server is not ready', 'The sign-in part of Curative Care did not answer. Nothing was saved or lost.', '<p class="muted small">Code ' + esc((e && (e.status || e.code)) || '?') + '</p><button type="button" class="btn primary block" id="cc-retry">Try again</button>');
}
const PWERR = {
  short_password: 'Use at least 10 characters for the password.', long_password: 'That password is too long.',
  weak_password: 'That password is too easy to guess. Choose another.', bad_user: 'Username: 3 to 60 letters, numbers, dot, dash, underscore or @. No spaces.',
  wrong: 'That is not correct. Check both boxes and try again.', locked: 'Too many wrong tries. Wait 15 minutes.',
  staff_off: 'This login is switched off. Ask the clinic owner.',
  not_approved: 'This setup code is not approved yet. Send it in your Curative Care task, wait for the reply, then press the button again.'
};
const fld = (label, attrs) => '<div class="field"><label>' + label + '</label><input ' + attrs + '></div>';
const errLine = '<p class="err" id="cc-err" role="alert" hidden></p>';
function fail(msg) { const n = el('cc-err'); if (n) { n.textContent = msg; n.hidden = false; } }
function loginScreen() {
  screen('Clinic sign in', 'For the owner and reception.',
    '<form id="cc-login" class="stack">' + fld('Username or mobile number', 'name="user" required autocapitalize="none" autocomplete="username"') +
    fld('Password', 'name="pw" type="password" required autocomplete="current-password"') + '<p class="muted small">Reception, first time here? Type your mobile number, and the code from the owner as the password.</p>' + errLine +
    '<button class="btn primary block" type="submit">Sign in</button></form><p><button type="button" class="link" id="cc-forgot">Forgot the password?</button></p><p><button type="button" class="link" id="cc-me">I am a patient</button></p>');
}
function forgotScreen() {
  screen('Forgot the password?', '', '<p><b>Reception:</b> ask the clinic owner for a new code. Then sign in with your mobile number and that code.</p><p><b>Owner:</b> set a new password here.</p>' +
    '<button type="button" class="btn block" id="cc-reset">I am the owner</button><p><button type="button" class="link" id="cc-retry">Back to sign in</button></p>');
}
/* reception, after typing the one-time code */
function ownPasswordScreen(name) {
  screen('Choose your password', 'Welcome, ' + esc(name) + '. From now on you sign in with your mobile number and this password.',
    '<form id="cc-mypw" class="stack">' + (typedName ? '<input name="user" value="' + esc(typedName) + '" autocomplete="username" hidden>' : '') +
    fld('Password, at least 10 characters', 'name="pw" type="password" required autocomplete="new-password"') +
    fld('Type it again', 'name="pw2" type="password" required autocomplete="new-password"') + errLine +
    '<button class="btn primary block" type="submit">Save and open the app</button></form>');
}
async function setupScreen(reset) {
  let token = lsGet(SETUP_TOKEN);
  if (!token) { token = hex(crypto.getRandomValues(new Uint8Array(32))); lsSet(SETUP_TOKEN, token); }
  const code = hex(await crypto.subtle.digest('SHA-256', new TextEncoder().encode(token))).slice(0, 24);
  screen(reset ? 'Set a new password' : 'Set up the owner login',
    'Two steps, so that nobody else can claim your clinic.',
    '<div class="note info"><p><b>1.</b> Send this setup code in your Curative Care task.</p><p class="code" id="cc-code" style="font-size:18px;word-break:break-all;margin:8px 0">' + code.match(/.{4}/g).join(' ') + '</p><button type="button" class="btn sm" id="cc-copy" data-code="' + code + '">Copy code</button></div>' +
    '<p><b>2.</b> When the reply says it is approved, choose your login here. Keep this browser for this step.</p>' +
    '<form id="cc-setup" class="stack">' + fld('Username', 'name="user" required autocapitalize="none" autocomplete="username"') +
    fld('Password, at least 10 characters', 'name="pw" type="password" required autocomplete="new-password"') +
    fld('Type it again', 'name="pw2" type="password" required autocomplete="new-password"') + errLine +
    '<button class="btn primary block" type="submit">Create owner login</button></form>' +
    (reset ? '<p><button type="button" class="link" id="cc-retry">Back to sign in</button></p>' : ''));
}
function passwordDialog() {
  app.dialog({ title: 'Change password', sub: 'Every other device will be signed out.',
    body: '<form id="cc-newpw" class="stack">' + fld('Current password', 'name="old" type="password" required autocomplete="current-password"') +
      fld('New password, at least 10 characters', 'name="pw" type="password" required autocomplete="new-password"') +
      fld('Type the new password again', 'name="pw2" type="password" required autocomplete="new-password"') + errLine +
      '<button class="btn primary block" type="submit">Save password</button></form>' });
}

/* =================== a patient on their own phone =================== */
/* They get a copy of their own data only. Each change goes to the server as a small message, kept on the
   phone until it has arrived. Sending the same message twice does no harm. */
const DOOR = 'cc-door', QUEUE = 'cc-patient-queue', PLANG = 'cc-patient-lang';
if (/[?&]staff\b/.test(location.search)) lsDel(DOOR);   /* the link for reception opens the clinic, also on a phone that opened the patient page before */
const atPatientDoor = () => /[?&]me\b/.test(location.search) || lsGet(DOOR) === 'me';
let ptag = '', ppid = '', queue = [], flushing = null, flushTimer = 0, stale = null;
if (atPatientDoor()) { const m = document.querySelector('link[rel=manifest]'); if (m) m.href = 'patient.webmanifest'; }

async function bootPatient() {
  pat = true; ready = false;
  lsSet(DOOR, 'me');
  try {
    const j = await call({ action: 'ppull', tag: '' });
    if (j.signedIn) patientEnter(j); else app.patientDoor('login');
  } catch (e) { app.patientDoor('net'); }
}
function patientEnter(j) {
  ppid = j.pid; ptag = j.tag; stale = null;
  queue = [];
  try { const q = JSON.parse(lsGet(QUEUE) || 'null'); if (q && q.pid === ppid && Array.isArray(q.ops)) queue = q.ops; else lsDel(QUEUE); } catch (e) { lsDel(QUEUE); }
  if (j.remind) rem = j.remind;
  app.patientIn(JSON.parse(j.state), false);
  window.scrollTo(0, 0);
  remindKeep();
  clearInterval(pollTimer);
  pollTimer = setInterval(patientPoll, 30000);
  if (queue.length) flush();
}
function keepQueue() { if (queue.length) lsSet(QUEUE, JSON.stringify({ pid: ppid, ops: queue })); else lsDel(QUEUE); }
function patientSend(op) { if (!ppid) return; queue.push(op); keepQueue(); flush(); }
function patientShow() { /* new data waits while something is being written */
  if (!stale || queue.length || flushing || app.busy() || app.writing()) return;
  const s = stale; stale = null;
  app.patientIn(JSON.parse(s), true);
}
function flush() {
  if (flushing) return flushing;
  flushing = (async () => {
    try {
      while (queue.length && ppid) {
        const ops = queue.slice(0, 20), j = await call({ action: 'psave', tag: ptag, ops });
        queue.splice(0, ops.length); keepQueue();
        ptag = j.tag; if (j.state) stale = j.state;
        (j.refused || []).forEach(r => {
          const o = ops[r.i] || {};
          app.toast(app.say(r.why === 'taken' ? 'slotGone' : r.why === 'too_many' && o.op === 'book' ? 'tooMany' : 'notTaken'));
        });
      }
      retryMs = 4000; patientNote('');
    } catch (e) {
      if (e.kind === 'auth') { location.reload(); return; }
      if (e.kind === 'refused') { queue.shift(); keepQueue(); app.toast(app.say('notTaken')); if (queue.length) flushTimer = setTimeout(flush, 500); return; }
      patientNote(app.say('savedOff'));
      clearTimeout(flushTimer); flushTimer = setTimeout(flush, retryMs); retryMs = Math.min(retryMs * 2, 60000);
    } finally { flushing = null; }
  })().then(patientShow);
  return flushing;
}
function patientNote(text) {
  if (!text) { status('saved'); return; }
  status('offline'); el('cc-sync').textContent = text;
}
async function patientPoll() {
  if (!ppid || document.hidden) return;
  if (queue.length) { flush(); return; }
  if (flushing || polling) return;
  polling = true;
  try {
    const j = await call({ action: 'ppull', tag: ptag });
    if (!j.signedIn) { location.reload(); return; }
    if (j.remind) rem = j.remind;
    if (!queue.length && !flushing) { ptag = j.tag; if (j.state) stale = j.state; }
  } catch (e) {} finally { polling = false; }
  patientShow();
}
async function patientLogin(mobile, secret) { const j = await call({ action: 'plogin', mobile, secret }); if (j.setpin) return true; patientEnter(j); return false; }
async function patientPin(pin) { patientEnter(await call({ action: 'psetpin', pin })); }
async function patientOut() {
  if (queue.length) await flush();
  if (queue.length && !window.confirm(app.say('savedOff'))) return;
  await remindOff();   /* while still signed in, so the server forgets this phone too */
  try { await call({ action: 'plogout' }); } catch (e) { if (e.kind !== 'auth') { app.toast(app.say('needNetMsg')); return; } }
  ppid = ''; queue = []; lsDel(QUEUE);
  location.reload();
}

/* ---- reminders on this phone. The phone's own notification service delivers them; sw.js shows them ---- */
const REMIND = 'cc-remind', ASKED = 'cc-remind-asked';
let rem = { key: '', clock: false }, said = '';
const isIos = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
const canPush = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window && !window.CCNative;
/* on, can, blocked, ios (needs the Home Screen first) or none (only the calendar) */
function remindState() {
  if (!rem.key || !rem.clock) return 'none';
  if (!canPush()) return isIos() && !standalone() ? 'ios' : 'none';
  if (Notification.permission === 'denied') return 'blocked';
  return lsGet(REMIND) === ppid && Notification.permission === 'granted' ? 'on' : 'can';
}
const unb64 = s => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), c => c.charCodeAt(0));
async function remindNote(note) {
  if (!window.caches) return;
  try { await (await caches.open('curative-care-note')).put('note.json', new Response(JSON.stringify(note))); } catch (e) {}
}
function remindText(title, body) { if (said === title) return; said = title; remindNote({ title, body }); }
async function remindSub(make) {
  const reg = await Promise.race([navigator.serviceWorker.ready, new Promise((ok, no) => setTimeout(() => no(new Error('no worker')), 10000))]);
  let sub = await reg.pushManager.getSubscription();
  if (!make) return sub;
  const mine = unb64(rem.key), has = sub && sub.options && sub.options.applicationServerKey;
  if (sub && has && String(new Uint8Array(has)) !== String(mine)) { await sub.unsubscribe(); sub = null; }
  return sub || reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: mine });
}
async function remindOn(note) {
  try {
    if (await Notification.requestPermission() !== 'granted') return Notification.permission === 'denied' ? 'blocked' : 'no';
    await remindNote(note); said = '';
    const sub = await remindSub(true);
    await call({ action: 'psub', ep: sub.endpoint, hello: true });
    lsSet(REMIND, ppid);
    return 'on';
  } catch (e) { await remindDrop(); return 'no'; }
}
async function remindDrop() {
  lsDel(REMIND);
  if (!canPush()) return;
  try { const s = await remindSub(false); if (s) await s.unsubscribe(); } catch (e) {}
}
async function remindOff() {
  try { const s = canPush() && await remindSub(false); if (s) await call({ action: 'punsub', ep: s.endpoint }); } catch (e) {}
  await remindDrop();
}
/* the service may give this phone a new address, and a new code signs it out, so it is told to the server again at each start */
async function remindKeep() {
  const who = lsGet(REMIND);
  if (!who || !canPush()) return;
  if (who !== ppid || Notification.permission !== 'granted') { await remindDrop(); return; }
  if (!rem.key) return;
  try { const s = await remindSub(true); await call({ action: 'psub', ep: s.endpoint, hello: false }); } catch (e) {}
}

/* ---- the clinic's side: giving, renewing and switching off a login ---- */
async function loadAccess() { try { const j = await call({ action: 'paccess' }); const was = JSON.stringify([access, staffIn, claude, clock && clock.ok, clock && clock.on]); access = j.access || {}; staffIn = j.staff || {}; claude = j.claude || null; clock = j.clock || null; return JSON.stringify([access, staffIn, claude, clock && clock.ok, clock && clock.on]) !== was; } catch (e) { return false; } }
/* the owner's side of a reception login */
async function staffCode(sid, mobile) {
  if (dirty || pushing) await push();   /* somebody just added must reach the server first */
  if (dirty) throw { kind: 'net' };
  const j = await call({ action: 'scode', sid, mobile });
  staffIn = j.staff || {};
  return j.code;
}
async function staffBlock(sid, off) { staffIn = (await call({ action: 'sblock', sid, off })).staff || {}; }
/* the owner's side of Claude's connection: '' looks, open, shut, off, key */
async function claudeDo(what) { const j = await call({ action: 'claude', do: what }); claude = j.claude || null; return j.key || ''; }
async function patientCode(pid) {
  if (dirty || pushing) await push();   /* somebody just added must reach the server first */
  if (dirty) throw { kind: 'net' };
  const j = await call({ action: 'pcode', pid });
  access = j.access || {};
  return j.code;
}
async function patientBlock(pid, off) { access = (await call({ action: 'pblock', pid, off })).access || {}; }

async function boot() {
  if (atPatientDoor()) return bootPatient();
  ready = false;
  screen('Curative Care', 'Connecting…');
  try {
    const st = await call({ action: 'status' });
    if (!st.configured) return setupScreen(false);
    if (st.setpass) return ownPasswordScreen(st.setpass);
    if (!st.signedIn) return loginScreen();
    await enter(st);
  } catch (e) { problem(e); }
}
async function enter(st) {
  key = st.key; user = st.user; staff = st.staff || '';
  if (window.CCNative && window.CCNative.flush) window.CCNative.flush();
  lsDel(SETUP_TOKEN);
  const j = await call({ action: 'pull', rev: -1 });
  const older = j.state && !JSON.parse(j.state).hoursV15;   /* saved by an earlier version: the new opening times should reach patients today */
  if (j.state) { app.set(JSON.parse(j.state)); base = j.state; rev = j.rev; }
  else { app.set(app.seed()); base = JSON.stringify(app.get()); rev = j.rev; }
  const pending = await readPending();
  ready = true;
  if (pending && pending.mine) {
    const res = mergeState(JSON.parse(pending.base), JSON.parse(pending.mine), JSON.parse(base));
    dirty = true;
    show(res);
    push();
  } else { app.render(); if (older) changed(); }
  window.scrollTo(0, 0);
  loadAccess().then(c => { if (c && !app.busy()) app.render(); });
  clearInterval(pollTimer);
  pollTimer = setInterval(poll, 8000);
  if (!staff) oldData();
}
async function signOut() {
  if (!ready) return;
  if (dirty || pushing) await push();
  if (dirty && !window.confirm('Some changes are not saved to the server yet. Sign out and lose them?')) return;
  try { await call({ action: 'logout' }); }
  catch (e) { if (e.kind !== 'auth') { app.toast('Could not sign out. Check the internet and try again.'); return; } }
  ready = false; dirty = false;
  clearInterval(pollTimer);
  lsDel(PENDING); lsDel(SETUP_TOKEN);
  location.reload();
}

/* what the earlier trial version left in this browser. It is never uploaded. */
function oldData() {
  const raw = lsGet(OLD_DATA);
  if (!raw) return;
  let own = 0;
  try { const o = JSON.parse(raw); own = (o.patients || []).filter(p => !p.demo && !p.deleted && !/^p([1-9]|1[0-5])$/.test(p.id)).length; } catch (e) {}
  if (!own) { lsDel(OLD_DATA); return; }
  app.dialog({ title: 'Entries from the trial version', sub: 'This device still has ' + own + (own === 1 ? ' patient' : ' patients') + ' typed into the earlier trial. They were not uploaded.',
    body: '<div class="stack"><button type="button" class="btn" id="cc-old-save">Download a copy</button><button type="button" class="btn warn" id="cc-old-del">Delete them from this device</button><button type="button" class="btn quiet" data-act="closem">Ask me later</button></div>' });
}

/* =================== events =================== */
document.addEventListener('submit', async e => {
  const f = e.target, id = f.id;
  if (id !== 'cc-login' && id !== 'cc-setup' && id !== 'cc-newpw' && id !== 'cc-mypw') return;
  e.preventDefault();
  const fd = new FormData(f), v = n => String(fd.get(n) || ''), b = f.querySelector('button[type=submit]');
  if (fd.has('pw2') && v('pw') !== v('pw2')) return fail('The two passwords are not the same.');
  b.disabled = true;
  lastInput = Date.now();
  try {
    if (id === 'cc-newpw') {
      await call({ action: staff ? 'spass' : 'password', old: v('old'), password: v('pw') });
      app.close(); app.toast('Password changed');
    } else {
      if (id === 'cc-login') { typedName = v('user').trim(); await call({ action: 'login', user: typedName, password: v('pw') }); }
      else if (id === 'cc-mypw') await call({ action: 'spass', password: v('pw') });
      else await call({ action: 'setup', token: lsGet(SETUP_TOKEN) || '', user: v('user').trim(), password: v('pw') });
      const st = await call({ action: 'status' });
      if (st.setpass) return ownPasswordScreen(st.setpass);
      await enter(st);
    }
  } catch (err) {
    if (err.kind === 'refused') fail(id === 'cc-newpw' && err.code === 'wrong' ? 'The current password is not correct.' : PWERR[err.code] || 'The server refused that (' + err.code + ').');
    else if (err.kind === 'auth') sessionEnded();
    else if (err.kind === 'net') fail('No internet. Try again.');
    else fail('The server did not answer. Try again.');
  } finally { b.disabled = false; }
});
document.addEventListener('click', async e => {
  const t = e.target.closest('button');
  if (!t || !t.id) return;
  if (t.id === 'cc-retry') boot();
  else if (t.id === 'cc-me') { lsSet(DOOR, 'me'); location.replace(location.pathname + '?me'); }
  else if (t.id === 'cc-forgot') forgotScreen();
  else if (t.id === 'cc-reset') setupScreen(true);
  else if (t.id === 'cc-copy') {
    try { await navigator.clipboard.writeText(t.dataset.code); app.toast('Copied'); }
    catch (err) { app.toast('Could not copy. Select the code and copy it.'); }
  } else if (t.id === 'cc-install') install();
  else if (t.id === 'cc-old-save') app.download('curative-care-trial-entries.json', lsGet(OLD_DATA) || '', 'application/json');
  else if (t.id === 'cc-old-del') { lsDel(OLD_DATA); app.close(); app.toast('Deleted from this device'); }
});
['pointerdown', 'keydown', 'touchstart'].forEach(n => document.addEventListener(n, () => { lastInput = Date.now(); }, { capture: true, passive: true }));
document.addEventListener('visibilitychange', () => { if (pat) { patientPoll(); return; } if (document.hidden) { if (dirty) push(); } else poll(); });
window.addEventListener('focus', () => { if (pat) patientPoll(); else poll(); });
window.addEventListener('online', () => { if (pat) patientPoll(); else if (dirty) push(); else poll(); });
window.addEventListener('beforeunload', e => { if (ready && (dirty || pushing)) { e.preventDefault(); e.returnValue = ''; } });
window.addEventListener('beforeinstallprompt', e => { e.preventDefault(); installEvent = e; const f = el('app'); if (!ready && f && !el('cc-install')) { const d = f.querySelector('.door .sheet'); if (d) d.insertAdjacentHTML('beforeend', installHint()); } });

function install() {
  if (installEvent) { installEvent.prompt(); installEvent = null; return; }
  app.dialog({ title: 'Install on this device', body: '<ul class="steps"><li><b>iPhone:</b> in Safari, tap Share, then Add to Home Screen.</li><li><b>Android:</b> in Chrome, open the menu, then Install app or Add to Home screen.</li><li><b>MacBook:</b> in Safari, File, then Add to Dock. In Chrome, use the install button at the end of the address bar.</li></ul>' });
}

/* inside the Android and Mac apps: saving a file and printing go through the app, which a web view cannot do by itself */
if (window.CCNative) {
  window.print = () => window.CCNative.print();
  document.addEventListener('click', e => {
    const a = e.target.closest && e.target.closest('a[download]');
    if (!a || !/^(data|blob):/.test(a.getAttribute('href') || '')) return;
    e.preventDefault();
    const name = a.getAttribute('download') || 'curative-care-file';
    fetch(a.getAttribute('href')).then(r => r.blob()).then(b => new Promise((ok, no) => {
      const fr = new FileReader(); fr.onload = () => ok(fr.result); fr.onerror = no; fr.readAsDataURL(b);
    })).then(data => window.CCNative.save(name, data)).catch(() => app && app.toast('Could not save the file'));
  }, true);
}

const style = document.createElement('style');
style.textContent = '#cc-sync{position:fixed;left:50%;transform:translateX(-50%);top:calc(env(safe-area-inset-top,0px) + 6px);z-index:200;max-width:92vw;padding:6px 12px;border-radius:999px;font-size:12.5px;background:#17293A;color:#fff;display:none;text-align:center}#cc-sync.on{display:block}#cc-sync.bad{background:#9B2C2C;border-radius:10px}';
document.head.appendChild(style);
if ('serviceWorker' in navigator) window.addEventListener('load', () => { navigator.serviceWorker.register('sw.js').catch(() => {}); });

root.CCCloud = {
  start(api) {
    app = api;
    if (location.protocol === 'http:' && !/^(localhost|127\.)/.test(location.hostname)) { location.replace('https:' + location.href.slice(5)); return; }
    boot();
  },
  ready: () => ready,
  patient: () => pat,
  patientSend, patientLogin, patientPin, patientOut, patientCode, patientBlock, staffCode, staffBlock,
  staff: () => staff,
  staffLogins: () => staffIn,
  access: () => access,
  clock: () => clock,
  claude: () => claude, claudeDo,
  remind: remindState, remindOn, remindOff, remindText,
  remindAsked(v) { if (v) lsSet(ASKED, '1'); return !!lsGet(ASKED); },
  lang(l) { if (l) lsSet(PLANG, l); return lsGet(PLANG); },
  toClinic() { lsDel(DOOR); location.replace(location.pathname); },
  changed,
  signOut,
  changePassword: passwordDialog,
  install,
  installed: standalone,
  getFile,
  fullCopy,
  replaceAll() { force = true; changed(); },
  user: () => user
};
})(typeof window === 'object' ? window : this);
