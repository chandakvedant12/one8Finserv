// Drives the Android app on the emulator: real taps where a tap matters, and the page's own tools otherwise.
import { execSync } from 'node:child_process';
import fs from 'node:fs';

const out = process.argv[2];
const PKG = 'com.one8finserv.curativecare';
const sh = c => execSync(c, { encoding: 'utf8', maxBuffer: 64e6 });
const wait = ms => new Promise(r => setTimeout(r, ms));
const shot = n => fs.writeFileSync(`${out}/${n}.png`, execSync('adb exec-out screencap -p', { maxBuffer: 64e6 }));
const top = () => sh('adb shell dumpsys activity activities | grep -E "ResumedActivity" | head -3').trim();
const ui = () => {
  for (let i = 0; ; i++) {
    try { sh('adb shell uiautomator dump /sdcard/ui.xml'); return sh('adb shell cat /sdcard/ui.xml'); }
    catch (e) { if (i >= 5) throw e; execSync('sleep 2'); }   // fails while something on screen is still moving
  }
};
const results = [];
const check = (name, ok, extra = '') => { const line = `${ok ? 'PASS' : 'FAIL'} ${name}${extra ? ' [' + extra + ']' : ''}`; results.push(line); console.log(line); };

let ws, next = 0;
const waiting = new Map();
async function connect() {
  for (let i = 0; i < 60; i++) {
    try {
      const pid = sh(`adb shell pidof ${PKG}`).trim().split(/\s+/)[0];
      sh(`adb forward tcp:9222 localabstract:webview_devtools_remote_${pid}`);
      const list = await (await fetch('http://127.0.0.1:9222/json')).json();
      const page = list.find(x => x.type === 'page' && x.url.includes('curativecare'));
      if (page) {
        ws = new WebSocket(page.webSocketDebuggerUrl);
        await new Promise((ok, no) => { ws.onopen = ok; ws.onerror = no; });
        ws.onmessage = e => { const m = JSON.parse(e.data); if (waiting.has(m.id)) { waiting.get(m.id)(m); waiting.delete(m.id); } };
        return;
      }
    } catch (e) { /* not up yet */ }
    await wait(2000);
  }
  throw new Error('could not reach the web view');
}
const send = (method, params) => new Promise((ok, no) => {
  const id = ++next;
  const timer = setTimeout(() => no(new Error('no answer from the web view')), 60000);
  waiting.set(id, m => { clearTimeout(timer); ok(m); });
  ws.send(JSON.stringify({ id, method, params }));
});
async function js(body) {
  const r = await send('Runtime.evaluate', { expression: `(async()=>{${body}})()`, awaitPromise: true, returnByValue: true });
  if (r.result.exceptionDetails) throw new Error(JSON.stringify(r.result.exceptionDetails).slice(0, 400));
  return r.result.result.value;
}
const until = expr => js(`for(let i=0;i<150;i++){if(${expr})return true;await new Promise(r=>setTimeout(r,200))}return false`);
const find = sel => `Array.from(document.querySelectorAll(${JSON.stringify(sel)})).find(e=>e.offsetParent!==null)`;
async function press(sel) {
  if (!await until(find(sel))) throw new Error('nothing to press: ' + sel);
  await js(`${find(sel)}.click()`);
  await wait(700);
}
async function tap(sel) {
  if (!await until(find(sel))) throw new Error('nothing to tap: ' + sel);
  await js(`${find(sel)}.scrollIntoView({block:'center'})`);
  await wait(1200);
  // a press the page treats as the person's own (history entries and file pickers depend on that)
  const [x, y] = await js(`const b=${find(sel)}.getBoundingClientRect();return [b.x+b.width/2,b.y+b.height/2]`);
  await send('Input.dispatchMouseEvent', { type: 'mousePressed', x, y, button: 'left', clickCount: 1 });
  await send('Input.dispatchMouseEvent', { type: 'mouseReleased', x, y, button: 'left', clickCount: 1 });
  await wait(700);
}
function tapText(pattern) {
  const xml = ui();
  for (const node of xml.split('<node')) {
    const t = node.match(/ text="([^"]*)"/), b = node.match(/bounds="\[(\d+),(\d+)\]\[(\d+),(\d+)\]"/);
    if (t && b && pattern.test(t[1])) { sh(`adb shell input tap ${(+b[1] + +b[3]) >> 1} ${(+b[2] + +b[4]) >> 1}`); return true; }
  }
  return false;
}
const start = () => sh(`adb shell am start -W -n ${PKG}/.MainActivity`);
const cookies = async () => ((await send('Network.getCookies', { urls: ['http://localhost:8123/curativecare/api.php'] })).result.cookies || [])
  .map(c => `${c.name} path=${c.path} session=${c.session} expires=${Math.round(c.expires)} sameSite=${c.sameSite}`).join('; ') || 'none';
const stored = () => { try { return sh(`adb shell "run-as ${PKG} sh -c 'ls -l app_webview/Default/Cookies*'"`).trim().replace(/\s+/g, ' '); } catch (e) { return 'cannot list'; } };
const serverState = () => { const t = fs.readFileSync(process.env.CC_DATA + '/data.php', 'utf8'); return JSON.parse(JSON.parse(t.slice(t.indexOf('\n') + 1)).state); };

async function main() {
  start();
  await connect();
  check('sign-in screen opens', await until('document.querySelector("#cc-login")'));
  check('app bridge is there', await js('return !!window.CCNative'));
  check('no "install on this device" button inside the app', await js('return !document.querySelector("#cc-install")'));
  await js(`document.querySelector('#cc-login [name=user]').value='owner';document.querySelector('#cc-login [name=pw]').value=${JSON.stringify(process.env.CC_PASS)};document.querySelector('#cc-login button[type=submit]').click()`);
  check('owner signs in', await until('document.querySelector("header.top")'));
  await wait(1500); shot('2-signed-in');

  await press('button[data-act="tab"][data-t="patients"]');
  await press('[data-act="addpt"]');
  await until('document.querySelector("[data-form=addp]")');
  await js(`const f=document.querySelector('[data-form=addp]');f.querySelector('[name=name]').value='Android Test Person';f.querySelector('[name=mobile]').value='9812345670';f.querySelector('button[type=submit]').click()`);
  await wait(3000);
  check('a patient added on the phone reaches the server', serverState().patients.some(p => p.name === 'Android Test Person'));

  // signed in still, after the app is closed and opened again
  console.log('cookies before closing:', await cookies());
  ws.close(); sh('adb shell input keyevent KEYCODE_HOME'); await wait(2500); sh(`adb shell am force-stop ${PKG}`); await wait(2000); start(); await connect();
  const back = await until('document.querySelector("header.top") || document.querySelector("#cc-login")') && await js('return !!document.querySelector("header.top")');
  console.log('cookies after reopening:', await cookies(), '| files:', stored());
  check('still signed in after closing and reopening', back);

  // the phone's Back button moves inside the app
  await tap('button[data-act="tab"][data-t="patients"]');
  const before = await js('return String(history.state && history.state.tab)');
  sh('adb shell input keyevent KEYCODE_BACK'); await wait(1500);
  const after = await js('return String(history.state && history.state.tab)');
  check('Back goes to the page before', top().includes(PKG) && before === 'patients' && after === 'today', `${before} -> ${after}`);

  // saving a backup opens Android's "save" screen and writes the file
  await press('button[data-act="tab"][data-t="reports"]');
  await press('button[data-act="tab"][data-t="settings"]');
  await press('[data-act="backup"]');
  await wait(5000);
  const saveScreen = top();
  shot('3-save');
  check('saving opens the file screen', /documentsui/i.test(saveScreen), saveScreen.slice(0, 160));
  tapText(/^save$/i);
  await wait(4000);
  const files = sh('adb shell ls /sdcard/Download || true');
  const saved = /curative-care-backup/.test(files) && sh('adb shell "cat /sdcard/Download/curative-care-backup-*"').includes('Android Test Person');
  check('the backup file is saved with the records in it', saved, sh('adb shell ls -l /sdcard/Download || true').replace(/\s+/g, ' ').slice(0, 200));
  if (!saved) console.log('start of the saved file:', sh('adb shell "head -c 300 /sdcard/Download/curative-care-backup-* || true"'));
  if (!top().includes(PKG)) { start(); await wait(1500); }

  // choosing a file (restore from a backup) opens the file picker
  await tap('label[for="impf"]');
  await wait(4000);
  shot('4-choose');
  check('choosing a file opens the file picker', !top().includes(PKG + '/.MainActivity') || /documentsui/i.test(top()), top().slice(0, 160));
  sh('adb shell input keyevent KEYCODE_BACK'); await wait(1500);
  if (!top().includes(PKG)) { start(); await wait(1500); }

  // printing opens Android's print screen
  await js('window.print()');
  await wait(7000);
  shot('5-print');
  check('printing opens the print screen', /printspooler/i.test(top()), top().slice(0, 160));
  sh('adb shell input keyevent KEYCODE_BACK'); await wait(2000);
  if (!top().includes(PKG)) { start(); await wait(1500); }

  // a WhatsApp link leaves the app instead of loading inside it
  // the same kind of link the app uses, pressed like a person would
  await js(`const a=document.createElement('a');a.id='cc-test-link';a.href='https://wa.me/919812345670?text=test';a.target='_blank';a.rel='noopener';a.textContent='Test link';a.style.cssText='position:absolute;left:24px;z-index:99999;background:#fff;padding:24px;top:'+(window.scrollY+220)+'px';document.body.appendChild(a)`);
  await tap('#cc-test-link');
  await wait(6000);
  shot('6-link');
  check('outside links open outside the app', !top().split('\n')[0].includes(PKG), top().slice(0, 160));
  start(); await wait(2000);
  check('the app is still where it was', await until('document.querySelector("header.top")'));
}

try { await main(); }
catch (e) { check('test run', false, e.message.slice(0, 300)); shot('9-failed'); }
fs.writeFileSync(`${out}/results.txt`, results.join('\n') + '\n');
ws && ws.close();
process.exit(results.some(r => r.startsWith('FAIL')) ? 1 : 0);
