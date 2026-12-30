<?php
/*
 * Curative Care: the owner's sign-in, the clinic's data, and the patients' own sign-in.
 *
 * Nothing here is public. Data lives in a folder above the web root when the host allows it,
 * and every data file starts with an "exit" line, so it shows nothing even if it is requested.
 * No password or secret is stored in this repository.
 */
@ini_set('display_errors', '0');
error_reporting(0);

define('GUARD', "<?php exit; ?>\n");
define('IDLE_SECONDS', 12 * 3600);      // sign in again after 12 hours of no use
define('MAX_SECONDS', 30 * 86400);      // and at least once a month
define('MAX_STATE', 30 * 1024 * 1024);
define('MAX_FILE', 6 * 1024 * 1024);
define('SNAPSHOTS', 14);                // daily copies kept
define('COOKIE', 'cc_session');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, private, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function out($code, $data) {
    http_response_code($code);
    echo json_encode(array('app' => 'cc') + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail($code, $error) { out($code, array('ok' => false, 'error' => $error)); }

function server_var($k) { return isset($_SERVER[$k]) ? (string) $_SERVER[$k] : ''; }
function is_https() {
    return (server_var('HTTPS') !== '' && server_var('HTTPS') !== 'off')
        || server_var('HTTP_X_FORWARDED_PROTO') === 'https'
        || server_var('SERVER_PORT') === '443';
}
function is_local() { return in_array(server_var('REMOTE_ADDR'), array('127.0.0.1', '::1'), true); }

/* ---------- where the data lives ---------- */
function outside_dir() {
    $root = rtrim(server_var('DOCUMENT_ROOT'), '/');
    return $root === '' ? '' : dirname($root) . '/curativecare-data';
}
function data_dir() {
    static $dir = null;
    if ($dir !== null) return $dir;
    $out = outside_dir();
    $in = __DIR__ . '/private-data';
    foreach (array($out, $in) as $d) {
        if ($d !== '' && @is_file($d . '/owner.php')) return $dir = $d;
    }
    if ($out !== '' && (@is_dir($out) || @mkdir($out, 0700, true)) && @is_writable($out)) $dir = $out;
    else {
        if (!is_dir($in) && !@mkdir($in, 0700, true)) fail(500, 'storage');
        $dir = $in;
    }
    if (!is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}
function store_kind() { return data_dir() === outside_dir() ? 'outside' : 'inside'; }

function read_rec($name, $default = null) {
    $file = data_dir() . '/' . $name;
    if (!is_file($file)) return $default;
    $text = file_get_contents($file);
    if ($text === false) fail(500, 'storage');
    $data = json_decode(substr($text, strlen(GUARD)), true);
    if (!is_array($data)) fail(500, 'damaged');   // never treat a damaged file as an empty one
    return $data;
}
function write_rec($name, $data) {
    $file = data_dir() . '/' . $name;
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) fail(400, 'bad_data');
    $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp.php';
    if (file_put_contents($tmp, GUARD . $json) !== strlen(GUARD . $json)) { @unlink($tmp); fail(500, 'storage'); }
    @chmod($tmp, 0600);
    if (!rename($tmp, $file)) { @unlink($tmp); fail(500, 'storage'); }
}

/* ---------- wrong tries ---------- */
function tries() {
    $now = time();
    $list = read_rec('tries.php', array());
    return array_values(array_filter($list, function ($t) use ($now) { return $now - $t[0] < 900; }));
}
function check_tries() {
    $ip = hash('sha256', server_var('REMOTE_ADDR'));
    $list = tries();
    $mine = count(array_filter($list, function ($t) use ($ip) { return $t[1] === $ip; }));
    if ($mine >= 8 || count($list) >= 60) fail(429, 'locked');
}
function add_try() {
    $list = tries();
    $list[] = array(time(), hash('sha256', server_var('REMOTE_ADDR')));
    write_rec('tries.php', $list);
}

/* ---------- sessions ---------- */
function cookie($value, $expires) {
    $path = rtrim(str_replace('\\', '/', dirname(server_var('SCRIPT_NAME'))), '/') . '/';
    setcookie(COOKIE, $value, array('expires' => $expires, 'path' => $path, 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict'));
}
function sessions() {
    $now = time();
    $all = read_rec('sessions.php', array());
    foreach ($all as $h => $s) {
        if ($now - $s['seen'] > IDLE_SECONDS || $now - $s['created'] > MAX_SECONDS) unset($all[$h]);
    }
    return $all;
}
function current_session($active) {
    $t = isset($_COOKIE[COOKIE]) ? (string) $_COOKIE[COOKIE] : '';
    if ($t === '') return null;
    $h = hash('sha256', $t);
    $all = sessions();
    if (empty($all[$h])) return null;
    // only real use keeps a session alive: the app's own background checks do not
    if ($active && time() - $all[$h]['seen'] > 60) { $all[$h]['seen'] = time(); write_rec('sessions.php', $all); }
    return $h;
}
function start_session() {
    $t = bin2hex(random_bytes(32));
    $all = sessions();
    $all[hash('sha256', $t)] = array('created' => time(), 'seen' => time());
    if (count($all) > 40) { uasort($all, function ($a, $b) { return $b['seen'] - $a['seen']; }); $all = array_slice($all, 0, 40, true); }
    write_rec('sessions.php', $all);
    cookie($t, time() + MAX_SECONDS);
    $_COOKIE[COOKIE] = $t;
}

/* ---------- owner ---------- */
function approval() {
    $f = __DIR__ . '/setup-approval.json';
    if (!is_file($f)) return null;
    $a = json_decode((string) file_get_contents($f), true);
    if (!is_array($a) || empty($a['code']) || empty($a['expires']) || time() > (int) $a['expires']) return null;
    return $a;
}
function password_problem($pw, $user) {
    if (strlen($pw) < 10) return 'short_password';
    if (strlen($pw) > 200) return 'long_password';
    $low = strtolower($pw);
    if ($low === strtolower($user) || preg_match('/^(.)\1+$/', $pw)) return 'weak_password';
    if (in_array($low, array('1234567890', 'password123', 'qwertyuiop', 'curativecare', 'curative123', 'physiotherapy', 'clinic1234', 'admin12345'), true)) return 'weak_password';
    return '';
}
function status_reply($session) {
    $owner = read_rec('owner.php');
    $data = array('ok' => true, 'configured' => (bool) $owner, 'signedIn' => (bool) $session, 'store' => store_kind());
    if ($session && $owner) { $data['user'] = $owner['user']; $data['key'] = $owner['key']; }
    out(200, $data);
}

/* ---------- daily copies and attached files ---------- */
function snapshot($label) {
    $src = data_dir() . '/data.php';
    if (!is_file($src)) return false;
    $dst = data_dir() . '/snap-' . $label . '.php';
    if (is_file($dst)) return false;
    if (!@copy($src, $dst)) fail(500, 'storage');
    @chmod($dst, 0600);
    return true;
}
function prune_snapshots() {
    $all = glob(data_dir() . '/snap-*.php');
    if (!$all) return;
    rsort($all);   // names start with the date, so the newest come first
    foreach (array_slice($all, SNAPSHOTS) as $f) @unlink($f);
}
/* files nobody refers to any more, in the current data or in any daily copy, are removed */
function clean_files() {
    $dir = data_dir();
    $used = array();
    $sources = glob($dir . '/snap-*.php');
    $sources[] = $dir . '/data.php';
    foreach ($sources as $f) {
        if (is_file($f) && preg_match_all('/file:([0-9a-f]{64})/', (string) file_get_contents($f), $m)) {
            foreach ($m[1] as $id) $used[$id] = true;
        }
    }
    foreach (glob($dir . '/file-*.php') ?: array() as $f) {
        if (preg_match('/file-([0-9a-f]{64})\.php$/', $f, $m) && !isset($used[$m[1]]) && time() - filemtime($f) > 86400) @unlink($f);
    }
}

/* ---------- patients: their own sign-in, and only their own data ----------
 * A patient never gets the clinic's records. project() copies out what their own screens show, and
 * apply_op() rebuilds every change from checked values, so nothing a phone sends is stored as it came.
 */
define('PCOOKIE', 'cc_patient');
define('P_IDLE', 45 * 86400);
define('P_MAX', 180 * 86400);
define('P_CODE_LIFE', 48 * 3600);
define('P_LOCK', 900);
define('P_TRIES', 5);                   // wrong tries before a 15 minute wait
define('P_GIVE_UP', 20);                // wrong tries in all before the login stops and needs a new code
define('P_IP_TRIES', 40);               // many phones can share one address, so this is generous
define('P_ALPHA', 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789');

function clinic_day($shift = 0) {
    $d = new DateTime('now', new DateTimeZone('Asia/Kolkata'));
    if ($shift) $d->modify(($shift > 0 ? '+' : '') . $shift . ' days');
    return $d->format('Y-m-d');
}
/* wrong tries by patients are counted apart, so they can never lock the owner out */
function p_tries() {
    $now = time();
    return array_values(array_filter(read_rec('ptries.php', array()), function ($t) use ($now) { return $now - $t[0] < 900; }));
}
function p_check_tries() {
    $ip = hash('sha256', server_var('REMOTE_ADDR'));
    if (count(array_filter(p_tries(), function ($t) use ($ip) { return $t[1] === $ip; })) >= P_IP_TRIES) fail(429, 'locked');
}
function p_add_try() {
    $list = array_slice(p_tries(), -3000);
    $list[] = array(time(), hash('sha256', server_var('REMOTE_ADDR')));
    write_rec('ptries.php', $list);
}
function p_cookie($value, $expires) {
    $path = rtrim(str_replace('\\', '/', dirname(server_var('SCRIPT_NAME'))), '/') . '/';
    setcookie(PCOOKIE, $value, array('expires' => $expires, 'path' => $path, 'secure' => is_https(), 'httponly' => true, 'samesite' => 'Strict'));
}
function p_sessions() {
    $now = time();
    $all = read_rec('psessions.php', array());
    foreach ($all as $h => $s) {
        if ($now - $s['seen'] > P_IDLE || $now - $s['created'] > P_MAX || (!empty($s['set']) && $now - $s['created'] > 1800)) unset($all[$h]);
    }
    return $all;
}
function p_start($pid, $set) {
    $t = bin2hex(random_bytes(32));
    $all = p_sessions();
    $all[hash('sha256', $t)] = array('pid' => $pid, 'created' => time(), 'seen' => time(), 'set' => $set ? 1 : 0);
    write_rec('psessions.php', $all);
    p_cookie($t, $set ? 0 : time() + P_MAX);
}
function p_end_all($pid) {
    $all = p_sessions();
    foreach ($all as $h => $s) if ($s['pid'] === $pid) unset($all[$h]);
    write_rec('psessions.php', $all);
}
function load_state() {
    $data = read_rec('data.php', array('rev' => 0, 'state' => null));
    $st = $data['state'] ? json_decode($data['state']) : null;
    if ($data['state'] && (!is_object($st) || !isset($st->patients) || !is_array($st->patients))) fail(500, 'damaged');
    return array($data, $st);
}
function store_state($data, $state, $force) {
    if (!is_string($state) || strlen($state) > MAX_STATE) fail(413, 'too_big');
    $made = snapshot(date('Ymd') . '-day');
    if ($force) $made = snapshot(date('Ymd-His') . '-before-restore') || $made;
    write_rec('data.php', array('rev' => (int) $data['rev'] + 1, 'updated' => time(), 'state' => $state));
    if ($made) { prune_snapshots(); clean_files(); }
    return (int) $data['rev'] + 1;
}
function store_file($body, $max) {
    if (strlen($body) > $max) fail(413, 'too_big');
    if (!preg_match('#^data:(image/jpeg|image/png|application/pdf);base64,[A-Za-z0-9+/=]+$#', $body)) fail(400, 'bad_file');
    $id = hash('sha256', $body);
    if (!is_file(data_dir() . '/file-' . $id . '.php')) write_rec('file-' . $id . '.php', array('data' => $body));
    return $id;
}
function find_patient($st, $pid) {
    if ($st) foreach ($st->patients as $p) if (isset($p->id) && $p->id === $pid) return empty($p->deleted) ? $p : null;
    return null;
}
/* who is asking. Checked again on every request, so switching a login off works at once. */
function p_session($st, $accounts, $setting) {
    $t = isset($_COOKIE[PCOOKIE]) ? (string) $_COOKIE[PCOOKIE] : '';
    if ($t === '') return null;
    $h = hash('sha256', $t);
    $all = p_sessions();
    if (empty($all[$h])) return null;
    $s = $all[$h];
    if ((bool) $s['set'] !== $setting) return null;
    $a = isset($accounts[$s['pid']]) ? $accounts[$s['pid']] : null;
    if (!$a || !empty($a['off']) || (!$setting && $a['pin'] === '')) return null;
    if (!find_patient($st, $s['pid'])) return null;
    if (time() - $s['seen'] > 3600) { $all[$h]['seen'] = time(); write_rec('psessions.php', $all); }
    return array($h, $s['pid']);
}

function get_list($o, $k) { return isset($o->$k) && is_array($o->$k) ? $o->$k : array(); }
function pick($o, $keys) {
    $r = new stdClass();
    foreach ($keys as $k) if (isset($o->$k)) $r->$k = $o->$k;
    return $r;
}
function pick_each($list, $keys) { return array_map(function ($x) use ($keys) { return pick($x, $keys); }, array_values($list)); }
function pick_map($o, $ids) {
    $r = new stdClass();
    foreach ($ids as $id) if (is_object($o) && isset($o->$id)) $r->$id = $o->$id;
    return $r;
}
function project($st, $p) {
    $today = clinic_day();
    $reviewed = get_list($st, 'reviewed');
    $rx = array_filter(get_list($p, 'rx'), function ($r) use ($reviewed) { return in_array($r->exId, $reviewed, true); });
    $ids = array_values(array_unique(array_map(function ($r) { return $r->exId; }, $rx)));
    $me = pick($p, array('id', 'name', 'mobile', 'lang', 'branch', 'consent', 'delReq', 'remindTime', 'since', 'done'));
    if (!isset($me->done) || !is_object($me->done)) $me->done = new stdClass();
    $me->rx = pick_each($rx, array('exId', 'start', 'days', 'sets', 'reps', 'hold', 'perDay', 'note', 'noteHi', 'noteMr'));
    $me->diary = pick_each(get_list($p, 'diary'), array('date', 'pain', 'note'));
    $me->uploads = pick_each(array_filter(get_list($p, 'uploads'), function ($u) { return empty($u->by); }), array('date', 'name'));
    foreach (array('notes', 'fb', 'urgent', 'sc', 'sco') as $k) $me->$k = array();
    foreach (array('acks', 'doneU') as $k) $me->$k = new stdClass();
    foreach (array('age', 'condition', 'history') as $k) $me->$k = '';
    $appts = array();
    $n = 0;
    foreach (get_list($st, 'appts') as $a) {
        if ($a->pid === $p->id) $appts[] = pick($a, array('id', 'pid', 'branch', 'date', 'time', 'mode', 'status', 'replaces'));
        elseif ($a->date >= $today && $a->status !== 'Cancelled' && $a->status !== 'No-show') {
            // times that are taken, without saying by whom
            $b = pick($a, array('branch', 'date', 'time'));
            $b->id = 'busy' . (++$n); $b->pid = '-'; $b->mode = 'Clinic'; $b->status = 'Confirmed';
            $appts[] = $b;
        }
    }
    $ledger = array_filter(get_list($st, 'ledger'), function ($l) use ($p) { return $l->pid === $p->id; });
    $settings = new stdClass();
    $settings->showDraft = !empty($st->settings->showDraft);
    $s = new stdClass();
    $s->v = 2; $s->billV7 = 1; $s->branchV11 = 1; $s->v13 = $today;
    $s->clinic = pick($st->clinic, array('name'));
    $s->branches = pick_each(get_list($st, 'branches'), array('id', 'name', 'code', 'whatsapp', 'meet', 'slots', 'days', 'beds', 'mins'));
    $s->hol = pick_each(get_list($st, 'hol'), array('date', 'branch'));
    $s->settings = $settings;
    $s->reviewed = $ids;
    $s->revInfo = new stdClass();
    $s->trOk = pick_map(isset($st->trOk) ? $st->trOk : null, $ids);
    $s->trEdit = pick_map(isset($st->trEdit) ? $st->trEdit : null, $ids);
    $s->staff = array(); $s->protocols = array(); $s->wait = array(); $s->voided = array();
    $s->seq = new stdClass(); $s->rlog = new stdClass(); $s->dl = new stdClass();
    $s->patients = array($me);
    $s->appts = $appts;
    $s->ledger = pick_each($ledger, array('id', 'pid', 'branch', 'date', 'type', 'desc', 'sessions', 'billed', 'paid', 'mode', 'receipt', 'apId'));
    return $s;
}
function p_reply($st, $p, $tag, $more = array()) {
    $view = json_encode(project($st, $p), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($view === false) fail(500, 'damaged');
    $now = md5($view);
    $data = array('ok' => true, 'signedIn' => true, 'pid' => $p->id, 'tag' => $now) + $more;
    if ($now === $tag) $data['unchanged'] = true; else $data['state'] = $view;
    out(200, $data);
}

/* ---- the same booking rules as the app ---- */
function to_min($t) { $x = explode(':', (string) $t); return (int) $x[0] * 60 + (isset($x[1]) ? (int) $x[1] : 0); }
function branch_of($st, $id) { foreach (get_list($st, 'branches') as $b) if ($b->id === $id) return $b; return null; }
function visit_len($st, $a) { $b = branch_of($st, $a->branch); return $b && !empty($b->mins) ? (int) $b->mins : 45; }
function time_taken($st, $pid, $b, $date, $time, $except) {
    $s = to_min($time);
    $len = !empty($b->mins) ? (int) $b->mins : 45;
    $here = array();
    foreach (get_list($st, 'appts') as $a) {
        if ($a->date !== $date || $a->id === $except || $a->status === 'Cancelled' || $a->status === 'No-show') continue;
        $from = to_min($a->time);
        $to = $from + visit_len($st, $a);
        if ($from >= $s + $len || $s >= $to) continue;
        if ($a->pid === $pid) return true;
        if ($a->branch === $b->id) $here[] = array($from, $to);
    }
    $most = 0;
    foreach (array_merge(array(array($s, 0)), $here) as $m) {
        if ($m[0] < $s) continue;
        $most = max($most, count(array_filter($here, function ($h) use ($m) { return $h[0] <= $m[0] && $m[0] < $h[1]; })));
    }
    return $most >= (!empty($b->beds) ? (int) $b->beds : 1);
}
function open_time($st, $b, $date, $time) {
    if (!in_array((int) date('w', strtotime($date . ' 12:00:00')), get_list($b, 'days'), false)) return false;
    foreach (get_list($st, 'hol') as $h) if ($h->date === $date && ($h->branch === 'all' || $h->branch === $b->id)) return false;
    foreach (explode(',', (string) $b->slots) as $t) if (trim($t) !== '' && to_min(trim($t)) === to_min($time)) return true;
    return false;
}
function op_text($op, $k, $max) {
    $s = isset($op[$k]) && is_string($op[$k]) ? $op[$k] : '';
    $s = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s));
    if (preg_match_all('/./us', $s, $m) > $max) $s = implode('', array_slice($m[0], 0, $max));
    return $s;
}
function op_int($op, $k, $min, $max) { return isset($op[$k]) && is_int($op[$k]) && $op[$k] >= $min && $op[$k] <= $max ? $op[$k] : null; }
/* one change by the patient. Returns '' or the reason it was refused. Sending the same one twice changes nothing. */
function apply_op($st, $p, $op) {
    $kind = isset($op['op']) && is_string($op['op']) ? $op['op'] : '';
    $today = clinic_day();
    $date = isset($op['date']) && is_string($op['date']) && preg_match('/^\d{4}-\d\d-\d\d$/', $op['date']) ? $op['date'] : '';
    $recent = $date !== '' && $date >= clinic_day(-14) && $date <= clinic_day(1);
    foreach (array('rx', 'diary', 'fb', 'urgent', 'uploads') as $k) if (!isset($p->$k) || !is_array($p->$k)) $p->$k = array();
    $ex = isset($op['ex']) && is_string($op['ex']) ? $op['ex'] : '';
    $given = $ex !== '' && count(array_filter($p->rx, function ($r) use ($ex) { return $r->exId === $ex; })) > 0;
    $ts = op_int($op, 'ts', 1600000000000, (time() + 86400) * 1000);

    if ($kind === 'done') {
        $n = op_int($op, 'n', 0, 30);
        if (!$recent || !$given || $n === null) return 'bad';
        if (!isset($p->done) || !is_object($p->done)) $p->done = new stdClass();
        if (!isset($p->done->$date) || !is_object($p->done->$date)) $p->done->$date = new stdClass();
        if ($n) $p->done->$date->$ex = $n; else unset($p->done->$date->$ex);
        return '';
    }
    if ($kind === 'fb') {
        $pain = op_int($op, 'pain', 0, 3);
        if (!$recent || !$given || $pain === null || $ts === null) return 'bad';
        foreach ($p->fb as $f) if (isset($f->ts) && $f->ts === $ts) return '';
        $p->fb[] = (object) array('date' => $date, 'exId' => $ex, 'pain' => $pain, 'diff' => op_int($op, 'diff', 0, 2), 'swell' => !empty($op['swell']), 'ts' => $ts);
        return '';
    }
    if ($kind === 'diary') {
        $pain = op_int($op, 'pain', 0, 10);
        if (!$recent || $pain === null) return 'bad';
        $note = op_text($op, 'note', 2000);
        foreach ($p->diary as $e) if ($e->date === $date) { $e->pain = $pain; $e->note = $note; return ''; }
        $p->diary[] = (object) array('date' => $date, 'pain' => $pain, 'note' => $note);
        return '';
    }
    if ($kind === 'urgent') {
        $items = isset($op['items']) && is_array($op['items']) ? array_values(array_intersect(array('u1', 'u2', 'u3', 'u4', 'u5'), $op['items'])) : array();
        if (!$recent || !$items || $ts === null) return 'bad';
        foreach ($p->urgent as $u) if ($u->ts === $ts) return '';
        $p->urgent[] = (object) array('ts' => $ts, 'date' => $date, 'items' => $items);
        return '';
    }
    if ($kind === 'remind') {
        $time = isset($op['time']) && is_string($op['time']) ? $op['time'] : 'x';
        if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) return 'bad';
        $p->remindTime = $time;
        return '';
    }
    if ($kind === 'consent') { $p->consent = true; return ''; }
    if ($kind === 'delreq') { $p->delReq = true; return ''; }
    if ($kind === 'file') {
        if (!$recent) return 'bad';
        $mine = count(array_filter($p->uploads, function ($u) { return empty($u->by); }));
        if ($mine >= 60) return 'too_many';
        $name = op_text($op, 'name', 120);
        $id = store_file(isset($op['data']) && is_string($op['data']) ? $op['data'] : '', 2 * 1024 * 1024);
        foreach ($p->uploads as $u) if (isset($u->data) && $u->data === 'file:' . $id && $u->date === $date) return '';
        $p->uploads[] = (object) array('date' => $date, 'name' => $name === '' ? 'File' : $name, 'data' => 'file:' . $id);
        return '';
    }
    if ($kind === 'cancel') {
        $id = isset($op['appt']) && is_string($op['appt']) ? $op['appt'] : '';
        foreach ($st->appts as $a) {
            if ($a->id !== $id || $a->pid !== $p->id) continue;
            if ($a->status === 'Cancelled') return '';
            if (($a->status !== 'Requested' && $a->status !== 'Confirmed') || $a->date < $today) return 'late';
            $a->status = 'Cancelled'; $a->note = 'Cancelled by patient'; $a->byPatient = $today;
            foreach ($st->appts as $z) if (isset($z->replaces) && $z->replaces === $id && $z->status === 'Requested') unset($z->replaces);
            return '';
        }
        return 'bad';
    }
    if ($kind === 'book') {
        $id = isset($op['appt']) && is_string($op['appt']) && preg_match('/^a[A-Za-z0-9]{4,30}$/', $op['appt']) ? $op['appt'] : '';
        $b = branch_of($st, isset($op['branch']) && is_string($op['branch']) ? $op['branch'] : '');
        $time = isset($op['time']) && is_string($op['time']) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $op['time']) ? $op['time'] : '';
        $move = isset($op['move']) && is_string($op['move']) ? $op['move'] : '';
        if ($id === '' || !$b || $time === '' || $date === '') return 'bad';
        $old = null; $waiting = 0;
        foreach ($st->appts as $a) {
            if ($a->id === $id) return $a->pid === $p->id ? '' : 'bad';
            if ($a->pid !== $p->id) continue;
            if ($a->id === $move && ($a->status === 'Requested' || $a->status === 'Confirmed')) $old = $a;
            if ($a->status === 'Requested' && $a->date >= $today && $a->id !== $move) $waiting++;
        }
        if ($move !== '' && !$old) return 'bad';
        if ($waiting >= 3) return 'too_many';
        if ($date <= $today || $date > clinic_day(30) || !open_time($st, $b, $date, $time)) return 'taken';
        if (time_taken($st, $p->id, $b, $date, $time, $old ? $old->id : '')) return 'taken';
        $new = (object) array('id' => $id, 'pid' => $p->id, 'branch' => $b->id, 'date' => $date, 'time' => $time,
            'mode' => isset($op['mode']) && $op['mode'] === 'Video' ? 'Video' : 'Clinic', 'status' => 'Requested', 'note' => '', 'at' => time() * 1000);
        if ($old) {
            foreach ($st->appts as $z) if (isset($z->replaces) && $z->replaces === $old->id && $z->status === 'Requested') { $z->status = 'Cancelled'; $z->note = 'Replaced by a newer request'; }
            if ($old->status === 'Confirmed') {
                $new->replaces = $old->id;
                $new->note = 'Wants to move from ' . date('j M', strtotime($old->date . ' 12:00:00')) . ' ' . $old->time . '. The old time is kept until you confirm.';
            } else {
                if (isset($old->replaces)) $new->replaces = $old->replaces;
                $old->status = 'Cancelled'; $old->note = 'Rescheduled by patient'; $new->note = 'Reschedule request';
            }
        }
        $st->appts[] = $new;
        return '';
    }
    return 'bad';
}
function pin_weak($pin) {
    return !preg_match('/^\d{4,6}$/', $pin) || preg_match('/^(\d)\1+$/', $pin)
        || strpos('0123456789012', $pin) !== false || strpos('9876543210987', $pin) !== false;
}

/* ---------- requests ---------- */
if (server_var('REQUEST_METHOD') === 'GET') {
    out(200, array('ok' => true, 'configured' => (bool) read_rec('owner.php'), 'approvalOpen' => (bool) approval(), 'store' => store_kind()));
}
if (server_var('REQUEST_METHOD') !== 'POST') fail(405, 'method');
if (!is_https() && !is_local()) fail(403, 'https');
if (server_var('HTTP_X_CC') !== '1') fail(403, 'refused');
$origin = server_var('HTTP_ORIGIN');
if ($origin !== '') {
    $o = parse_url($origin);
    $oh = isset($o['host']) ? $o['host'] . (isset($o['port']) ? ':' . $o['port'] : '') : '';
    if (strcasecmp($oh, server_var('HTTP_HOST')) !== 0) fail(403, 'refused');
}
$raw = file_get_contents('php://input', false, null, 0, MAX_STATE * 2);
if (server_var('HTTP_X_CC_GZIP') === '1') {
    $raw = function_exists('gzdecode') ? @gzdecode($raw, MAX_STATE * 2) : false;
    if ($raw === false) fail(400, 'bad_request');
}
$req = json_decode((string) $raw, true);
unset($raw);
if (!is_array($req) || empty($req['action'])) fail(400, 'bad_request');
$action = (string) $req['action'];
function str_field($req, $k) { return isset($req[$k]) && is_string($req[$k]) ? $req[$k] : ''; }

// one request at a time, so two devices can never write over each other
$lock = fopen(data_dir() . '/lock', 'c');
if (!$lock || !flock($lock, LOCK_EX)) fail(500, 'storage');

if ($action === 'status') status_reply(current_session(false));

if ($action === 'setup') {
    check_tries();
    $owner = read_rec('owner.php');
    $a = approval();
    $token = str_field($req, 'token');
    $ok = $a && strlen($token) >= 32 && hash_equals((string) $a['code'], substr(hash('sha256', $token), 0, 24))
        && !($owner && $owner['used'] === $a['code']);   // an approval works once
    if (!$ok) { add_try(); fail(403, 'not_approved'); }
    $user = trim(str_field($req, 'user'));
    $pw = str_field($req, 'password');
    if (!preg_match('/^[A-Za-z0-9._@-]{3,60}$/', $user)) fail(400, 'bad_user');
    $problem = password_problem($pw, $user);
    if ($problem !== '') fail(400, $problem);
    write_rec('owner.php', array(
        'user' => $user,
        'hash' => password_hash($pw, PASSWORD_DEFAULT),
        'used' => $a['code'],
        'key' => $owner ? $owner['key'] : bin2hex(random_bytes(32)),
        'created' => time(),
    ));
    write_rec('sessions.php', array());   // a new password signs every other device out
    start_session();
    out(200, array('ok' => true));
}

if ($action === 'login') {
    check_tries();
    $owner = read_rec('owner.php');
    $user = trim(str_field($req, 'user'));
    $pw = str_field($req, 'password');
    if (!$owner || strcasecmp($user, $owner['user']) !== 0 || !password_verify($pw, $owner['hash'])) { add_try(); fail(403, 'wrong'); }
    start_session();
    out(200, array('ok' => true));
}

/* ---------- what a patient's phone may ask for ---------- */
if (in_array($action, array('plogin', 'psetpin', 'ppull', 'psave', 'plogout'), true)) {
    list($data, $st) = load_state();
    $accounts = read_rec('patients.php', array());

    if ($action === 'plogin') {
        p_check_tries();
        $mobile = str_field($req, 'mobile');
        $secret = preg_replace('/\s/', '', str_field($req, 'secret'));
        $code = preg_replace('/[^A-Z0-9]/', '', strtoupper($secret));
        $is_pin = (bool) preg_match('/^\d{4,6}$/', $secret);
        $family = array();   // people who share a phone: the PIN or the code says which of them it is
        if ($st && preg_match('/^\d{10}$/', $mobile)) {
            foreach ($st->patients as $p) if (empty($p->deleted) && isset($p->mobile) && $p->mobile === $mobile && isset($accounts[$p->id])) $family[] = $p->id;
        }
        foreach ($family as $pid) if ($accounts[$pid]['lock'] > time()) fail(429, 'locked');
        $hit = '';
        $checked = 0;
        foreach ($family as $pid) {
            $a = $accounts[$pid];
            $hash = $is_pin ? $a['pin'] : ($a['exp'] > time() && strlen($code) === 8 ? $a['code'] : '');
            if ($hash === '') continue;
            $checked++;
            if (password_verify($is_pin ? $secret : $code, $hash)) { $hit = $pid; break; }
        }
        if (!$checked) password_verify($secret, '$2y$10$abcdefghijklmnopqrstuuW1mZ8f3m8b8m0n0m0m0m0m0m0m0m0m0');   // takes as long as a real check
        if ($hit === '') {
            p_add_try();
            $locked = false;
            foreach ($family as $pid) {
                $n = ++$accounts[$pid]['fails'];
                if ($n % P_TRIES === 0) { $accounts[$pid]['lock'] = time() + P_LOCK; $locked = true; }
                if ($n >= P_GIVE_UP) { $accounts[$pid]['pin'] = ''; $accounts[$pid]['code'] = ''; $accounts[$pid]['dead'] = 1; p_end_all($pid); }
            }
            if ($family) write_rec('patients.php', $accounts);
            fail($locked ? 429 : 403, $locked ? 'locked' : 'wrong');
        }
        if (!empty($accounts[$hit]['off'])) fail(403, 'blocked');
        $accounts[$hit]['fails'] = 0;
        $accounts[$hit]['seen'] = time();
        write_rec('patients.php', $accounts);
        p_start($hit, !$is_pin);
        if (!$is_pin) out(200, array('ok' => true, 'setpin' => true));
        p_reply($st, find_patient($st, $hit), '');
    }

    if ($action === 'psetpin') {
        $s = p_session($st, $accounts, true);
        if (!$s) fail(401, 'signed_out');
        $pid = $s[1];
        $pin = str_field($req, 'pin');
        if (pin_weak($pin)) fail(400, 'weak_pin');
        $p = find_patient($st, $pid);
        foreach ($st->patients as $o) {
            if ($o->id !== $pid && empty($o->deleted) && $o->mobile === $p->mobile && isset($accounts[$o->id]) && $accounts[$o->id]['pin'] !== ''
                && password_verify($pin, $accounts[$o->id]['pin'])) fail(400, 'pin_taken');
        }
        $accounts[$pid] = array('pin' => password_hash($pin, PASSWORD_DEFAULT), 'code' => '', 'exp' => 0, 'fails' => 0, 'lock' => 0, 'seen' => time()) + $accounts[$pid];
        write_rec('patients.php', $accounts);
        p_end_all($pid);
        p_start($pid, false);
        p_reply($st, $p, '');
    }

    $s = p_session($st, $accounts, false);
    if ($action === 'plogout') {
        if ($s) { $all = p_sessions(); unset($all[$s[0]]); write_rec('psessions.php', $all); }
        p_cookie('', time() - 3600);
        out(200, array('ok' => true));
    }
    if ($action === 'ppull') {
        if (!$s) out(200, array('ok' => true, 'signedIn' => false));
        if (time() - (int) $accounts[$s[1]]['seen'] > 3600) { $accounts[$s[1]]['seen'] = time(); write_rec('patients.php', $accounts); }
        p_reply($st, find_patient($st, $s[1]), str_field($req, 'tag'));
    }
    if (!$s) fail(401, 'signed_out');
    // psave
    $ops = isset($req['ops']) && is_array($req['ops']) ? array_values($req['ops']) : array();
    if (!$ops || count($ops) > 50) fail(400, 'bad_request');
    $p = find_patient($st, $s[1]);
    $before = json_encode($st);
    $refused = array();
    foreach ($ops as $i => $op) {
        $why = is_array($op) ? apply_op($st, $p, $op) : 'bad';
        if ($why !== '') $refused[] = array('i' => $i, 'why' => $why);
    }
    if (json_encode($st) !== $before) {
        $text = json_encode($st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($text === false) fail(400, 'bad_data');
        store_state($data, $text, false);
    }
    p_reply($st, $p, str_field($req, 'tag'), array('refused' => $refused));
}

$session = current_session(!empty($req['active']));
if (!$session) fail(401, 'signed_out');

if ($action === 'logout') {
    $all = sessions();
    unset($all[$session]);
    write_rec('sessions.php', $all);
    cookie('', time() - 3600);
    out(200, array('ok' => true));
}

if ($action === 'password') {
    check_tries();
    $owner = read_rec('owner.php');
    if (!password_verify(str_field($req, 'old'), $owner['hash'])) { add_try(); fail(403, 'wrong'); }
    $pw = str_field($req, 'password');
    $problem = password_problem($pw, $owner['user']);
    if ($problem !== '') fail(400, $problem);
    $owner['hash'] = password_hash($pw, PASSWORD_DEFAULT);
    write_rec('owner.php', $owner);
    $all = sessions();
    write_rec('sessions.php', isset($all[$session]) ? array($session => $all[$session]) : array());
    out(200, array('ok' => true));
}

/* ---------- the owner gives, renews and switches off patient logins ---------- */
if (in_array($action, array('paccess', 'pcode', 'pblock'), true)) {
    list($data, $st) = load_state();
    $accounts = read_rec('patients.php', array());
    if ($action !== 'paccess') {
        $pid = str_field($req, 'pid');
        $p = find_patient($st, $pid);
        if (!$p) fail(404, 'missing');
        if ($action === 'pcode') {
            if (!isset($p->mobile) || !preg_match('/^\d{10}$/', $p->mobile)) fail(400, 'no_mobile');
            $code = '';
            for ($i = 0; $i < 8; $i++) $code .= substr(P_ALPHA, random_int(0, strlen(P_ALPHA) - 1), 1);
            // a new code replaces the old PIN and signs their phones out
            $accounts[$pid] = array('code' => password_hash($code, PASSWORD_DEFAULT), 'exp' => time() + P_CODE_LIFE, 'pin' => '',
                'fails' => 0, 'lock' => 0, 'off' => 0, 'at' => time(), 'seen' => isset($accounts[$pid]) ? $accounts[$pid]['seen'] : 0);
            p_end_all($pid);
        } else {
            if (!isset($accounts[$pid])) fail(404, 'missing');
            $accounts[$pid]['off'] = !empty($req['off']) ? 1 : 0;
            if (!empty($req['off'])) p_end_all($pid);
        }
        write_rec('patients.php', $accounts);
    }
    $list = new stdClass();
    $kept = $accounts;
    foreach ($accounts as $id => $a) {
        $id = (string) $id;
        if (!find_patient($st, $id)) { unset($kept[$id]); continue; }   // an erased patient has no login
        $list->$id = array('pin' => $a['pin'] !== '', 'exp' => $a['code'] !== '' ? (int) $a['exp'] : 0, 'off' => !empty($a['off']), 'dead' => !empty($a['dead']), 'at' => (int) $a['at'], 'seen' => (int) $a['seen']);
    }
    if (count($kept) !== count($accounts)) write_rec('patients.php', $kept);
    out(200, array('ok' => true, 'access' => $list) + ($action === 'pcode' ? array('code' => $code) : array()));
}

if ($action === 'pull') {
    $data = read_rec('data.php', array('rev' => 0, 'state' => null));
    if (isset($req['rev']) && (int) $req['rev'] === (int) $data['rev']) out(200, array('ok' => true, 'unchanged' => true, 'rev' => (int) $data['rev']));
    out(200, array('ok' => true, 'rev' => (int) $data['rev'], 'state' => $data['state']));
}

if ($action === 'push') {
    $state = str_field($req, 'state');
    if ($state === '' || !isset($req['baseRev'])) fail(400, 'bad_request');
    if (strlen($state) > MAX_STATE) fail(413, 'too_big');
    $check = json_decode($state, true);
    if (!is_array($check) || !isset($check['v']) || $check['v'] !== 2 || !isset($check['patients']) || !is_array($check['patients'])) fail(400, 'bad_data');
    unset($check);
    $data = read_rec('data.php', array('rev' => 0, 'state' => null));
    $force = !empty($req['force']);
    if (!$force && (int) $req['baseRev'] !== (int) $data['rev']) {
        out(200, array('ok' => false, 'conflict' => true, 'rev' => (int) $data['rev'], 'state' => $data['state']));
    }
    out(200, array('ok' => true, 'rev' => store_state($data, $state, $force)));
}

if ($action === 'putfile') {
    out(200, array('ok' => true, 'id' => store_file(str_field($req, 'data'), MAX_FILE)));
}

if ($action === 'getfile') {
    $id = str_field($req, 'id');
    if (!preg_match('/^[0-9a-f]{64}$/', $id)) fail(400, 'bad_request');
    $file = read_rec('file-' . $id . '.php');
    if (!$file) fail(404, 'missing');
    out(200, array('ok' => true, 'data' => $file['data']));
}

fail(400, 'bad_request');
