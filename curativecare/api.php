<?php
/*
 * Curative Care: the owner's and reception's sign-in, the clinic's data, and the patients' own sign-in.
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
        if ($now - $s['seen'] > IDLE_SECONDS || $now - $s['created'] > MAX_SECONDS || (!empty($s['set']) && $now - $s['created'] > 1800)) unset($all[$h]);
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
function start_session($who = array()) {
    $t = bin2hex(random_bytes(32));
    $all = sessions();
    $all[hash('sha256', $t)] = array('created' => time(), 'seen' => time()) + $who;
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
    if ($session && $owner) {
        $all = sessions();
        if (isset($all[$session]['sid'])) {   // reception: their own key, never the owner's
            $sid = $all[$session]['sid'];
            list($d, $st) = load_state();
            $accounts = read_rec('staff.php', array());
            $x = staff_of($st, $sid);
            if (!$x || !isset($accounts[$sid]) || !empty($accounts[$sid]['off'])) $data['signedIn'] = false;
            elseif (!empty($all[$session]['set'])) { $data['signedIn'] = false; $data['setpass'] = $x->name; }
            else { $data['user'] = $x->name; $data['staff'] = $sid; $data['key'] = $accounts[$sid]['key']; }
        } else { $data['user'] = $owner['user']; $data['key'] = $owner['key']; }
    }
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
    $subs = p_subs();   // and no reminders to phones that are signed out
    if (isset($subs[$pid])) { unset($subs[$pid]); write_rec('psubs.php', $subs); }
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
    $me = pick($p, array('id', 'name', 'mobile', 'lang', 'branch', 'consent', 'delReq', 'remindTime', 'remindMore', 'since', 'done'));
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
    $s->v = 2; $s->billV7 = 1; $s->branchV11 = 1; $s->hoursV15 = 1; $s->v13 = $today;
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
    $data = array('ok' => true, 'signedIn' => true, 'pid' => $p->id, 'tag' => $now) + $more + remind_info();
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
        $times = isset($op['times']) && is_array($op['times']) ? array_values($op['times']) : (isset($op['time']) && $op['time'] !== '' ? array($op['time']) : array());
        if (count($times) > 3) return 'bad';
        foreach ($times as $t) if (!is_string($t) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $t)) return 'bad';
        $times = array_values(array_unique($times));
        sort($times);
        $p->remindTime = $times ? $times[0] : '';
        $p->remindMore = array_slice($times, 1);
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

/* ---------- exercise reminders ----------
 * A patient's phone gives us an address at its own notification service (Google, Apple, Mozilla or Microsoft).
 * At the time they chose, an empty message goes to that address: no name, no exercise, nothing about them.
 * The words they read are already on their phone. remind.php is run every few minutes by the web host.
 */
define('PUSH_CONTACT', 'https://one8finserv.com/curativecare/');
define('CLOCK_FRESH', 1800);            // without a run for this long, reminders are not promised to anybody
define('REMIND_LATE', 3600);            // a reminder more than an hour late is not sent
define('P_DEVICES', 5);

function b64u($s) { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
/* only the real notification services, so nobody can make this server call an address of their choice */
function push_ok($url) {
    if (!is_string($url) || strlen($url) > 1000 || !preg_match('#^https://([a-z0-9.-]+)/[\x21-\x7e]+$#D', $url, $m)) return false;
    return (bool) preg_match('/^(fcm\.googleapis\.com|updates\.push\.services\.mozilla\.com|([a-z0-9-]+\.)+push\.apple\.com|([a-z0-9-]+\.)+notify\.windows\.com)$/', $m[1]);
}
/* the clinic's own key for sending, made once and kept with the other records */
function vapid() {
    $v = read_rec('vapid.php');
    if ($v) return $v;
    if (!function_exists('openssl_pkey_new') || !function_exists('curl_init') || !function_exists('curl_exec')) return null;
    $k = @openssl_pkey_new(array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'));
    if (!$k || !@openssl_pkey_export($k, $pem)) return null;
    $d = openssl_pkey_get_details($k);
    $v = array('pem' => $pem, 'pub' => b64u("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT)));
    write_rec('vapid.php', $v);
    return $v;
}
function vapid_token($v, $url) {
    static $made = array();   // one for each service is enough for a whole run
    $u = parse_url($url);
    if (isset($made[$u['host']])) return $made[$u['host']];
    $text = b64u('{"typ":"JWT","alg":"ES256"}') . '.' . b64u(json_encode(array('aud' => $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : ''), 'exp' => time() + 43200, 'sub' => PUSH_CONTACT), JSON_UNESCAPED_SLASHES));
    if (!openssl_sign($text, $der, $v['pem'], OPENSSL_ALGO_SHA256)) return '';
    // the signature comes as two numbers of varying length and is sent as two of 32 bytes
    $at = 2; $raw = '';
    for ($i = 0; $i < 2; $i++) {
        $n = ord($der[$at + 1]);
        $raw .= str_pad(ltrim(substr($der, $at + 2, $n), "\0"), 32, "\0", STR_PAD_LEFT);
        $at += 2 + $n;
    }
    return $made[$u['host']] = $text . '.' . b64u($raw);
}
/* returns the answer for each address: 201 is accepted, 404 and 410 mean the phone no longer wants them */
function push_send($v, $urls) {
    $codes = array();
    $together = function_exists('curl_multi_exec') && function_exists('curl_multi_init');   // some hosts allow only one at a time
    foreach (array_chunk(array_values(array_unique($urls)), 20) as $some) {
        $all = $together ? curl_multi_init() : null; $hs = array();
        foreach ($some as $url) {
            $h = curl_init($url);
            curl_setopt_array($h, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
                CURLOPT_HTTPHEADER => array('Authorization: vapid t=' . vapid_token($v, $url) . ', k=' . $v['pub'], 'TTL: 3600', 'Urgency: high', 'Content-Length: 0', 'Content-Type:', 'Expect:')));
            if ($together) { curl_multi_add_handle($all, $h); $hs[$url] = $h; continue; }
            curl_exec($h); $codes[$url] = (int) curl_getinfo($h, CURLINFO_HTTP_CODE); curl_close($h);
        }
        if (!$together) continue;
        do { $state = curl_multi_exec($all, $busy); if ($busy) curl_multi_select($all, 1); } while ($busy && $state === CURLM_OK);
        foreach ($hs as $url => $h) { $codes[$url] = (int) curl_getinfo($h, CURLINFO_HTTP_CODE); curl_multi_remove_handle($all, $h); curl_close($h); }
        curl_multi_close($all);
    }
    return $codes;
}
function p_subs() { return read_rec('psubs.php', array()); }
/* a phone belongs to one patient at a time */
function p_unsub($subs, $url) {
    foreach ($subs as $pid => $s) {
        $subs[$pid]['devs'] = array_values(array_filter($s['devs'], function ($d) use ($url) { return $d['ep'] !== $url; }));
        if (!$subs[$pid]['devs']) unset($subs[$pid]);
    }
    return $subs;
}
function clock_at() { $c = read_rec('clock.php'); return $c ? (int) $c['at'] : 0; }
function remind_info() {
    $v = vapid();
    return array('remind' => array('key' => $v ? $v['pub'] : '', 'clock' => time() - clock_at() < CLOCK_FRESH));
}
function remind_times($p) {
    $l = array_merge(array(isset($p->remindTime) ? $p->remindTime : ''), get_list($p, 'remindMore'));
    $l = array_values(array_unique(array_filter($l, function ($t) { return is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t); })));
    sort($l);
    return array_slice($l, 0, 3);
}
/* the same rule as finished() in the app: a visit after that day starts the treatment again */
function p_finished($st, $p) {
    if (empty($p->discharged)) return false;
    $today = clinic_day();
    foreach (get_list($st, 'appts') as $a) {
        if ($a->pid !== $p->id) continue;
        if ($a->status === 'Done' ? $a->date > $p->discharged : ($a->status !== 'Cancelled' && $a->status !== 'No-show' && $a->date >= $p->discharged && $a->date >= $today)) return false;
    }
    return true;
}
/* are there exercises on this day that they can see and have not finished? */
function exercises_left($st, $p, $day) {
    $reviewed = get_list($st, 'reviewed'); $need = array();
    foreach (get_list($p, 'rx') as $r) {
        if (!in_array($r->exId, $reviewed, true) || $r->start > $day) continue;
        if ($day > date('Y-m-d', strtotime($r->start . ' 12:00:00 +' . ((int) $r->days - 1) . ' days'))) continue;
        $need[$r->exId] = (int) $r->perDay;   // given twice for the same days: the newest one counts
    }
    foreach ($need as $ex => $n) if ((isset($p->done->$day->$ex) ? (int) $p->done->$day->$ex : 0) < $n) return true;
    return false;
}
/* the newest reminder that is due now, as a time stamp, or 0 */
function remind_due($st, $p, $s, $now) {
    $best = 0;
    foreach (array(clinic_day(), clinic_day(-1)) as $day) {
        foreach (remind_times($p) as $t) {
            $at = (new DateTime($day . ' ' . $t, new DateTimeZone('Asia/Kolkata')))->getTimestamp();
            if ($at <= $now && $now - $at < REMIND_LATE && $at > $s['from'] && $at > $s['last'] && $at > $best && exercises_left($st, $p, $day)) $best = $at;
        }
    }
    return $best;
}
function run_reminders() {
    $lock = fopen(data_dir() . '/lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) fail(500, 'storage');
    $now = time();
    write_rec('clock.php', array('at' => $now));
    list($data, $st) = load_state();
    $accounts = read_rec('patients.php', array());
    $subs = p_subs(); $was = $subs; $go = array();
    foreach ($subs as $pid => $s) {
        $p = find_patient($st, (string) $pid);
        if (!$p || empty($accounts[$pid]) || !empty($accounts[$pid]['off']) || $accounts[$pid]['pin'] === '') { unset($subs[$pid]); continue; }
        if (empty($p->consent) || p_finished($st, $p)) continue;
        $at = remind_due($st, $p, $s, $now);
        if (!$at) continue;
        $subs[$pid]['last'] = $at;             // noted before sending, so a second run can never send it twice
        foreach ($s['devs'] as $d) $go[] = $d['ep'];
    }
    if ($subs !== $was) write_rec('psubs.php', $subs);
    flock($lock, LOCK_UN);                     // the clinic can work while the messages go out
    $v = $go ? vapid() : null;
    $codes = $v ? push_send($v, $go) : array();
    // one more try for those the service was too busy for
    $again = array_keys(array_filter($codes, function ($c) { return $c === 0 || $c === 429 || $c >= 500; }));
    if ($again) { sleep(2); $codes = push_send($v, $again) + $codes; }
    $gone = array_keys(array_filter($codes, function ($c) { return $c === 404 || $c === 410; }));
    if ($gone) {
        flock($lock, LOCK_EX);
        $subs = p_subs();
        foreach ($gone as $url) $subs = p_unsub($subs, $url);
        write_rec('psubs.php', $subs);
        flock($lock, LOCK_UN);
    }
    $sent = count(array_filter($codes, function ($c) { return $c >= 200 && $c < 300; }));
    echo 'Reminders checked. Sent: ' . $sent . '. Not accepted: ' . (count($go) - $sent) . ".\n";
}
if (defined('CC_TIMER')) { run_reminders(); exit; }

/* ---------- reception: their own sign-in, and only what reception needs ----------
 * The clinic's records say who works at reception (state.staff). The logins are kept apart, in staff.php.
 * staff_view() copies out what reception may see: no medical notes, scores, exercises, files or settings.
 * staff_merge() takes in what they changed, one checked value at a time. Everything else stays as it is here.
 */
define('S_TRIES', 5);
define('S_IP_TRIES', 20);

function s_tries() {
    $now = time();
    return array_values(array_filter(read_rec('stries.php', array()), function ($t) use ($now) { return $now - $t[0] < 900; }));
}
function s_check_tries() {   // counted apart from the owner's, so reception can never lock the owner out
    $ip = hash('sha256', server_var('REMOTE_ADDR'));
    if (count(array_filter(s_tries(), function ($t) use ($ip) { return $t[1] === $ip; })) >= S_IP_TRIES) fail(429, 'locked');
}
function s_add_try() {
    $list = array_slice(s_tries(), -1000);
    $list[] = array(time(), hash('sha256', server_var('REMOTE_ADDR')));
    write_rec('stries.php', $list);
}
function s_mobile($t) {
    $d = preg_replace('/\D/', '', $t);
    $d = preg_replace('/^(91|0)(?=\d{10}$)/', '', $d);
    return preg_match('/^\d{10}$/', $d) && preg_match('/^[\d\s+()-]+$/', $t) ? $d : '';
}
/* somebody at reception who still works here, or null */
function staff_of($st, $sid) {
    if ($st) foreach (get_list($st, 'staff') as $x) {
        if (is_object($x) && isset($x->id) && $x->id === $sid) return isset($x->role) && $x->role === 'reception' && empty($x->off) ? $x : null;
    }
    return null;
}
function s_end_all($sid) {
    $all = sessions();
    foreach ($all as $h => $s) if (isset($s['sid']) && $s['sid'] === $sid) unset($all[$h]);
    write_rec('sessions.php', $all);
}
function staff_logins($st) {
    $list = new stdClass();
    foreach (read_rec('staff.php', array()) as $id => $a) {
        $id = (string) $id;
        if (!staff_of($st, $id)) continue;
        $list->$id = array('mobile' => $a['mobile'], 'set' => $a['hash'] !== '', 'exp' => $a['code'] !== '' ? (int) $a['exp'] : 0, 'off' => !empty($a['off']), 'at' => (int) $a['at'], 'seen' => (int) $a['seen']);
    }
    return $list;
}

/* the last day of an exercise plan that is running now: it says "in treatment" without saying which exercises */
function plan_to($p) {
    $today = clinic_day(); $last = '';
    foreach (get_list($p, 'rx') as $r) {
        if (!isset($r->start, $r->days) || $r->start > $today) continue;
        $end = date('Y-m-d', strtotime($r->start . ' 12:00:00 +' . ((int) $r->days - 1) . ' days'));
        if ($end >= $today && $end > $last) $last = $end;
    }
    return $last;
}
function staff_view($st) {
    $s = new stdClass();
    $s->v = 2; $s->billV7 = 1; $s->branchV11 = 1; $s->hoursV15 = 1; $s->v13 = isset($st->v13) ? $st->v13 : clinic_day();
    $s->clinic = pick($st->clinic, array('name'));
    $s->branches = get_list($st, 'branches');
    $s->hol = get_list($st, 'hol');
    $s->settings = pick(isset($st->settings) && is_object($st->settings) ? $st->settings : new stdClass(), array('fee', 'pkgs', 'discMax', 'showDraft'));
    if (!isset($s->settings->showDraft)) $s->settings->showDraft = false;
    $s->settings->tourOff = 1;
    $s->staff = pick_each(get_list($st, 'staff'), array('id', 'name', 'role', 'branch', 'off'));
    foreach (array('reviewed', 'protocols', 'voided') as $k) $s->$k = array();
    foreach (array('revInfo', 'trOk', 'trEdit', 'dl') as $k) $s->$k = new stdClass();
    $s->seq = isset($st->seq) && is_object($st->seq) ? $st->seq : new stdClass();
    $s->rlog = isset($st->rlog) && is_object($st->rlog) ? $st->rlog : new stdClass();
    $s->wait = pick_each(get_list($st, 'wait'), array('id', 'pid', 'branch', 'date', 'note', 'by'));
    $s->patients = array(); $demo = 0;
    foreach ($st->patients as $p) {
        $q = pick($p, array('id', 'name', 'mobile', 'age', 'lang', 'branch', 'ref', 'consent', 'delReq', 'since', 'demo', 'discharged', 'deleted', 'remindTime', 'remindMore'));
        $q->condition = ''; $q->history = '';
        foreach (array('notes', 'rx', 'diary', 'fb', 'urgent', 'uploads', 'sc', 'sco') as $k) $q->$k = array();
        foreach (array('acks', 'done', 'doneU') as $k) $q->$k = new stdClass();
        $plan = plan_to($p);
        if ($plan !== '') $q->planTo = $plan;
        if (!empty($p->demo)) $demo = 1;
        $s->patients[] = $q;
    }
    $s->demo = $demo;
    $s->appts = pick_each(get_list($st, 'appts'), array('id', 'pid', 'branch', 'date', 'time', 'mode', 'status', 'note', 'walk', 'by', 'at', 'arr', 'told', 'free', 'doneAt', 'doneBy', 'prev', 'legacy', 'replaces', 'byPatient', 'th'));
    $s->ledger = pick_each(get_list($st, 'ledger'), array('id', 'pid', 'branch', 'date', 'type', 'desc', 'sessions', 'billed', 'paid', 'mode', 'receipt', 'by', 'apId', 'old', 'of', 'nodate', 'hist'));
    return $s;
}
function to_text($data) {
    $t = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($t === false) fail(500, 'damaged');
    return $t;
}

/* each check gives back the value to keep, or null when it is not acceptable */
function is_id($v) { return is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $v) ? $v : null; }
function is_day($v) { return is_string($v) && preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $v, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null; }
function is_time($v) { return is_string($v) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $v) ? $v : null; }
function is_ms($v) { return is_int($v) && $v > 1600000000000 && $v < (time() + 2 * 86400) * 1000 ? $v : null; }
function is_money($v) { return (is_int($v) || is_float($v)) && abs($v) <= 10000000 ? $v : null; }
function is_words($v, $max) {
    if (!is_string($v) || !preg_match('//u', $v)) return null;
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
    return preg_match_all('/./us', $v) <= $max ? $v : null;
}
function same($a, $b) { return json_encode($a) === json_encode($b); }

function staff_merge($st, $new, $sid) {
    $refused = 0;
    $branches = array_map(function ($b) { return $b->id; }, get_list($st, 'branches'));
    $people = array_map(function ($x) { return $x->id; }, get_list($st, 'staff'));
    $one = function ($list) { return function ($v) use ($list) { return in_array($v, $list, true) ? $v : null; }; };
    $words = function ($max) { return function ($v) use ($max) { return is_words($v, $max); }; };
    $me = function () use ($sid) { return $sid; };
    $states = array('Requested', 'Confirmed', 'Done', 'Cancelled', 'No-show');
    /* takes over the changed values that pass their check. $drop: values that may also be taken away */
    $take = function ($to, $from, $rules, $drop) use (&$refused) {
        foreach ($rules as $k => $check) {
            if (!isset($from->$k)) {
                if (isset($to->$k)) { if (in_array($k, $drop, true)) unset($to->$k); else $refused++; }
                continue;
            }
            if (isset($to->$k) && same($to->$k, $from->$k)) continue;
            $v = $check === null ? null : $check($from->$k);
            if ($v === null) $refused++; else $to->$k = $v;
        }
    };
    $byId = function ($list) { $m = array(); foreach ($list as $x) if (is_object($x) && isset($x->id) && is_id($x->id) !== null) $m[' ' . $x->id] = $x; return $m; };

    /* ---- patients: contact details only. Nobody can be removed. ---- */
    $rules = array(
        'name' => function ($v) { $v = is_words($v, 120); return $v !== null && trim($v) !== '' ? $v : null; },
        'mobile' => function ($v) { return is_string($v) && preg_match('/^\d{10}$/D', $v) ? $v : null; },
        'age' => function ($v) { return is_string($v) && preg_match('/^\d{0,3}$/D', $v) ? $v : null; },
        'lang' => $one(array('en', 'hi', 'mr')), 'branch' => $one($branches), 'ref' => $words(200),
        'discharged' => null,
    );
    $known = array();
    $in = $byId(get_list($new, 'patients'));
    foreach ($st->patients as $p) {
        $known[' ' . $p->id] = true;
        if (!empty($p->deleted)) continue;
        if (!isset($in[' ' . $p->id])) { $refused++; continue; }
        if (!empty($in[' ' . $p->id]->deleted)) $refused++;
        else $take($p, $in[' ' . $p->id], $rules, array('discharged', 'ref'));
    }
    foreach ($in as $k => $q) {
        if (isset($known[$k])) continue;
        $p = new stdClass();
        $p->id = $q->id;
        foreach (array('name' => '', 'mobile' => '', 'age' => '', 'lang' => 'en', 'branch' => isset($branches[0]) ? $branches[0] : '') as $f => $v) $p->$f = $v;
        unset($q->discharged);
        $take($p, $q, $rules, array());
        if ($p->name === '' || $p->mobile === '') { $refused++; continue; }
        $cond = isset($q->condition) ? is_words($q->condition, 1000) : '';
        $p->condition = $cond === null ? '' : $cond;
        $p->history = ''; $p->consent = false; $p->delReq = false; $p->remindTime = '08:00'; $p->since = clinic_day();
        foreach (array('notes', 'rx', 'diary', 'fb', 'urgent', 'uploads', 'sc', 'sco') as $f) $p->$f = array();
        foreach (array('acks', 'done', 'doneU') as $f) $p->$f = new stdClass();
        $st->patients[] = $p;
        $known[$k] = true;
    }
    $live = array(); $person = array();
    foreach ($st->patients as $p) if (empty($p->deleted)) { $live[] = $p->id; $person[$p->id] = $p; }

    /* ---- visits: book, move, cancel, finish, undo. A visit is never removed. ---- */
    $rules = array(
        'branch' => $one($branches), 'date' => 'is_day', 'time' => 'is_time', 'mode' => $one(array('Clinic', 'Video')), 'status' => $one($states),
        'note' => $words(500), 'walk' => $one(array(1)), 'by' => $me, 'at' => 'is_ms', 'arr' => 'is_ms', 'told' => 'is_ms',
        'free' => function ($v) use ($sid) {
            $why = is_object($v) && isset($v->reason) ? is_words($v->reason, 300) : null;
            return $why === null ? null : (object) array('reason' => $why, 'date' => clinic_day(), 'by' => $sid);
        },
        'doneAt' => 'is_ms', 'doneBy' => $me, 'prev' => $one($states), 'replaces' => null, 'byPatient' => null, 'legacy' => null, 'th' => $one($people),
    );
    $drop = array('arr', 'told', 'free', 'doneAt', 'doneBy', 'prev', 'replaces', 'byPatient', 'th');
    if (!isset($st->appts)) $st->appts = array();
    $in = $byId(get_list($new, 'appts'));
    $visits = array();
    foreach ($st->appts as $a) {
        $visits[$a->id] = $a;
        if (!isset($in[' ' . $a->id])) { $refused++; continue; }
        $n = $in[' ' . $a->id];
        $was = $a->status;
        if (!isset($n->pid) || $n->pid !== $a->pid) { $refused++; continue; }
        $take($a, $n, $rules, $drop);
        $p = isset($person[$a->pid]) ? $person[$a->pid] : null;
        if ($was === 'Done' && $a->status !== 'Done') reopen_note($p, $a);
        if ($was !== 'Done' && $a->status === 'Done') close_note($p, $a, $sid);
    }
    foreach ($in as $k => $n) {
        if (isset($visits[$n->id])) continue;
        $a = new stdClass();
        $a->id = $n->id;
        if (!isset($n->pid) || !in_array($n->pid, $live, true)) { $refused++; continue; }
        $a->pid = $n->pid;
        $take($a, $n, $rules, array());
        if (!isset($a->branch, $a->date, $a->time, $a->mode, $a->status)) { $refused++; continue; }
        if (!isset($a->note)) $a->note = '';
        $a->by = $sid;
        $st->appts[] = $a;
        $visits[$a->id] = $a;
    }

    /* ---- the waiting list ---- */
    $old = $byId(get_list($st, 'wait'));
    $wait = array();
    foreach ($byId(get_list($new, 'wait')) as $k => $w) {
        if (isset($old[$k])) { $wait[] = $old[$k]; continue; }
        $note = isset($w->note) ? is_words($w->note, 500) : '';
        if (!isset($w->pid, $w->branch, $w->date) || !in_array($w->pid, $live, true) || !in_array($w->branch, $branches, true) || is_day($w->date) === null || $note === null) { $refused++; continue; }
        $wait[] = (object) array('id' => $w->id, 'pid' => $w->pid, 'branch' => $w->branch, 'date' => $w->date, 'note' => $note, 'by' => $sid);
    }
    $st->wait = $wait;

    /* ---- payments. Only the owner can delete an entry, change an amount, or give money back. ---- */
    if (!isset($st->ledger)) $st->ledger = array();
    $in = $byId(get_list($new, 'ledger'));
    $keep = array(); $have = array(); $adjusted = array();
    $name = 'Reception';
    foreach (get_list($st, 'staff') as $x) if ($x->id === $sid) $name = $x->name;
    foreach ($st->ledger as $l) {
        $have[' ' . $l->id] = true;
        if (!isset($in[' ' . $l->id])) {
            // undoing a finished visit gives back its session or takes off its fee. Nothing else can go.
            $undone = ($l->type === 'session' || $l->type === 'bill') && isset($l->apId) && isset($visits[$l->apId]) && $visits[$l->apId]->status !== 'Done';
            if ($undone) continue;
            $refused++; $keep[] = $l; continue;
        }
        $n = $in[' ' . $l->id];
        foreach (array('pid', 'branch', 'type', 'sessions', 'billed', 'paid', 'mode', 'receipt', 'apId', 'old', 'of') as $k) {
            $x = isset($l->$k) ? $l->$k : null; $y = isset($n->$k) ? $n->$k : null;
            if (!same($x, $y) && !(is_numeric($x) && is_numeric($y) && (float) $x === (float) $y)) { $refused++; break; }
        }
        $date = isset($n->date) ? is_day($n->date) : null; $desc = isset($n->desc) ? is_words($n->desc, 300) : null;
        $moved = $date !== null && $date !== $l->date; $worded = $desc !== null && $desc !== (isset($l->desc) ? $l->desc : '');
        if ($moved || $worded) {
            if ($l->type === 'payment' || $l->type === 'refund') $refused++;
            else {
                $l->hist = get_list($l, 'hist');
                $l->hist[] = (object) array('by' => $name, 'at' => clinic_day(), 'date' => $l->date, 'billed' => $l->billed, 'paid' => $l->paid, 'sessions' => $l->sessions, 'mode' => $l->mode, 'desc' => isset($l->desc) ? $l->desc : '');
                if ($moved) { $l->date = $date; unset($l->nodate); }
                if ($worded) $l->desc = $desc;
            }
        }
        $keep[] = $l;
    }
    $receipts = array();   // a receipt number is used once, also when its payment was deleted later
    foreach ($keep as $l) if (!empty($l->receipt)) $receipts[$l->receipt] = true;
    foreach (get_list($st, 'voided') as $v) if (!empty($v->entry->receipt)) $receipts[$v->entry->receipt] = true;
    foreach ($in as $k => $n) {
        if (isset($have[$k])) continue;
        $type = isset($n->type) && is_string($n->type) ? $n->type : '';
        $num = array();
        foreach (array('sessions', 'billed', 'paid') as $f) $num[$f] = isset($n->$f) ? is_money($n->$f) : 0;
        $text = array('desc' => isset($n->desc) ? is_words($n->desc, 300) : '', 'mode' => isset($n->mode) ? is_words($n->mode, 30) : '', 'receipt' => isset($n->receipt) ? $n->receipt : '');
        $fits = !in_array(null, $num, true) && !in_array(null, $text, true) && isset($n->pid, $n->branch, $n->date) && in_array($n->pid, $live, true)
            && in_array($n->branch, $branches, true) && is_day($n->date) !== null && is_string($text['receipt'])
            && !isset($receipts[$text['receipt']]) && ($type === 'payment' ? (bool) preg_match('/^R-[A-Za-z0-9]{1,6}-\d{4,9}$/D', $text['receipt']) : $text['receipt'] === '');
        if ($fits) {
            $s = $num['sessions']; $b = $num['billed']; $p = $num['paid'];
            $fits = $type === 'payment' ? $p > 0 && $b == 0 && $s == 0
                : ($type === 'package' ? $s >= 1 && $s <= 200 && $s == floor($s) && $b >= 0 && $p == 0
                : ($type === 'bill' ? $b >= 0 && $s == 0 && $p == 0
                : ($type === 'session' ? $s <= -1 && $s >= -200 && $s == floor($s) && $b == 0 && $p == 0
                : ($type === 'adjust' ? $b < 0 && $s == 0 && $p == 0 : false))));
        }
        if (!$fits) { $refused++; continue; }
        $l = (object) (array('id' => $n->id, 'pid' => $n->pid, 'branch' => $n->branch, 'date' => $n->date, 'type' => $type) + $num + $text + array('by' => $sid));
        foreach (array('apId', 'of') as $f) if (isset($n->$f) && is_id($n->$f) !== null) $l->$f = $n->$f;
        foreach (array('old', 'nodate') as $f) if (!empty($n->$f)) $l->$f = 1;
        if ($type === 'payment') $receipts[$l->receipt] = true;
        if ($type === 'adjust') $adjusted[$n->pid] = true;
        $keep[] = $l;
        $have[$k] = 2;
    }
    /* a discount over the largest one staff may give is not taken */
    $lim = isset($st->settings->discMax) ? (float) $st->settings->discMax : 10;
    foreach ($adjusted as $pid => $x) {
        $full = 0; $off = 0;
        foreach ($keep as $l) if ($l->pid === (string) $pid) { $full += max(0, $l->billed); $off -= min(0, $l->billed); }
        if ($off <= $full * $lim / 100 + 0.01) continue;
        $keep = array_values(array_filter($keep, function ($l) use ($pid, $have) { return !($l->pid === (string) $pid && $l->type === 'adjust' && $have[' ' . $l->id] === 2); }));
        $refused++;
    }
    $st->ledger = $keep;

    /* ---- receipt numbers only go up, and messages that were sent are ticked off ---- */
    if (!isset($st->seq) || !is_object($st->seq)) $st->seq = new stdClass();
    foreach (get_list($st, 'branches') as $b) {
        $c = $b->code; $n = isset($new->seq->$c) ? $new->seq->$c : 0; $was = isset($st->seq->$c) ? (int) $st->seq->$c : 0;
        if (is_int($n) && $n > $was && $n <= $was + 1000) $st->seq->$c = $n;
    }
    if (!isset($st->rlog) || !is_object($st->rlog)) $st->rlog = new stdClass();
    if (isset($new->rlog) && is_object($new->rlog)) foreach ($new->rlog as $k => $v) {
        $k = (string) $k;
        if (!isset($st->rlog->$k) && preg_match('/^(ap|due|low|ex|cb|nn):[A-Za-z0-9_:.-]{1,100}$/D', $k)) $st->rlog->$k = $name;
    }
    return $refused;
}
/* reception undid a finished visit: what the physiotherapist wrote becomes a draft again, as it does in the app */
function reopen_note($p, $a) {
    $note = null;
    if ($p) foreach (get_list($p, 'notes') as $n) if (isset($n->apId) && $n->apId === $a->id) { $note = $n; break; }
    if ($note || isset($a->pain) || !empty($a->tx)) {
        $a->draft = (object) array('pain' => isset($a->pain) ? $a->pain : null, 'tx' => get_list($a, 'tx'));
        if (isset($a->th)) $a->draft->th = $a->th;
        if ($note) {
            foreach (array('S', 'O', 'A', 'P', 'hist', 'by') as $k) if (isset($note->$k)) $a->draft->$k = $note->$k;
            $p->notes = array_values(array_filter($p->notes, function ($n) use ($note) { return $n !== $note; }));
        }
    }
    unset($a->pain, $a->tx, $a->doneAt);
}

/* reception finished a visit: what the physiotherapist had already written is kept, in their name */
function close_note($p, $a, $sid) {
    if (!isset($a->draft) || !is_object($a->draft)) return;
    $z = $a->draft;
    unset($a->draft);
    if (isset($z->pain)) $a->pain = $z->pain;
    if (!empty($z->tx)) $a->tx = $z->tx;
    if (isset($z->th)) $a->th = $z->th;
    $words = array();
    foreach (array('S', 'O', 'A', 'P') as $k) $words[$k] = isset($z->$k) && is_string($z->$k) ? trim($z->$k) : '';
    if (!$p || implode('', $words) === '') return;
    foreach (get_list($p, 'notes') as $n) if (isset($n->apId) && $n->apId === $a->id) return;
    $n = array('id' => 'n' . bin2hex(random_bytes(6)), 'date' => $a->date, 'branch' => $a->branch, 'by' => isset($z->by) ? $z->by : $sid, 'at' => time() * 1000, 'apId' => $a->id);
    if (!empty($z->hist)) $n['hist'] = $z->hist;
    if (!isset($p->notes) || !is_array($p->notes)) $p->notes = array();
    $p->notes[] = (object) ($n + $words);
}

/* ---------- Claude, connected by the owner. claude.php does the work; the owner opens, watches and closes it here ---------- */
function cl_rec() {
    $r = read_rec('claude.php', array()) + array('open' => 0, 'codes' => array(), 'grants' => array(), 'ask' => array(), 'log' => array());
    $now = time();
    foreach ($r['codes'] as $k => $c) if ($c['exp'] < $now) unset($r['codes'][$k]);
    foreach ($r['grants'] as $k => $g) if ($g['kind'] !== 'key' && $g['rexp'] < $now) unset($r['grants'][$k]);
    return $r;
}
function cl_info() {
    $r = cl_rec(); $at = 0; $seen = 0; $key = false;
    foreach ($r['grants'] as $g) { $at = $at ? min($at, $g['at']) : $g['at']; $seen = max($seen, $g['seen']); $key = $key || $g['kind'] === 'key'; }
    return array('open' => $r['open'] > time() ? $r['open'] : 0, 'on' => count($r['grants']), 'at' => $at, 'seen' => $seen, 'key' => $key, 'log' => array_reverse(array_slice($r['log'], -50)));
}
function cl_close() { $r = cl_rec(); $r['open'] = 0; $r['codes'] = $r['grants'] = $r['ask'] = array(); write_rec('claude.php', $r); }
if (defined('CC_CLAUDE')) return;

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
    cl_close();                           // and disconnects Claude
    start_session();
    out(200, array('ok' => true));
}

if ($action === 'login') {
    $owner = read_rec('owner.php');
    $user = trim(str_field($req, 'user'));
    $pw = str_field($req, 'password');
    $mobile = s_mobile($user);
    if ($mobile !== '' && !($owner && strcasecmp($user, $owner['user']) === 0)) {
        s_check_tries();
        list($d, $st) = load_state();
        $accounts = read_rec('staff.php', array());
        $sid = '';
        foreach ($accounts as $id => $a) if ($a['mobile'] === $mobile && staff_of($st, (string) $id)) $sid = (string) $id;
        if ($sid !== '' && $accounts[$sid]['lock'] > time()) fail(429, 'locked');
        $code = preg_replace('/[^A-Z0-9]/', '', strtoupper($pw));
        $a = $sid !== '' ? $accounts[$sid] : null;
        $by_code = $a && $a['code'] !== '';   // a code is waiting, so there is no password yet
        $hash = $a ? ($by_code ? ($a['exp'] > time() && strlen($code) === 8 ? $a['code'] : '') : $a['hash']) : '';
        $good = password_verify($by_code ? $code : $pw, $hash !== '' ? $hash : '$2y$10$abcdefghijklmnopqrstuuW1mZ8f3m8b8m0n0m0m0m0m0m0m0m0m0') && $hash !== '';
        if (!$good) {
            s_add_try();
            $locked = false;
            if ($a) {
                if (++$accounts[$sid]['fails'] % S_TRIES === 0) { $accounts[$sid]['lock'] = time() + 900; $locked = true; }
                write_rec('staff.php', $accounts);
            }
            fail($locked ? 429 : 403, $locked ? 'locked' : 'wrong');
        }
        if (!empty($a['off'])) fail(403, 'staff_off');
        $accounts[$sid]['fails'] = 0;
        $accounts[$sid]['seen'] = time();
        write_rec('staff.php', $accounts);
        start_session($by_code ? array('sid' => $sid, 'set' => 1) : array('sid' => $sid));
        out(200, array('ok' => true));
    }
    check_tries();
    if (!$owner || strcasecmp($user, $owner['user']) !== 0 || !password_verify($pw, $owner['hash'])) { add_try(); fail(403, 'wrong'); }
    start_session();
    out(200, array('ok' => true));
}

/* ---------- what a patient's phone may ask for ---------- */
if (in_array($action, array('plogin', 'psetpin', 'ppull', 'psave', 'plogout', 'psub', 'punsub'), true)) {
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
    if ($action === 'psub' || $action === 'punsub') {
        $ep = str_field($req, 'ep');
        if (!push_ok($ep)) fail(400, 'bad_address');
        $pid = $s[1];
        $subs = p_subs();
        if ($action === 'punsub') {   // only their own phones
            if (isset($subs[$pid])) {
                $subs[$pid]['devs'] = array_values(array_filter($subs[$pid]['devs'], function ($d) use ($ep) { return $d['ep'] !== $ep; }));
                if (!$subs[$pid]['devs']) unset($subs[$pid]);
                write_rec('psubs.php', $subs);
            }
            out(200, array('ok' => true));
        }
        $hello = !empty($req['hello']);
        $mine = isset($subs[$pid]) ? $subs[$pid] : array('from' => time(), 'last' => 0, 'hi' => 0, 'devs' => array());
        if ($hello && time() - $mine['hi'] < 5) fail(429, 'locked');
        if ($hello) $mine['hi'] = time();
        $known = false;
        foreach ($mine['devs'] as $d) if ($d['ep'] === $ep) $known = true;
        if (!$known) {
            $subs = p_unsub($subs, $ep);
            $mine['devs'][] = array('ep' => $ep, 'at' => time());
            $mine['devs'] = array_slice($mine['devs'], -P_DEVICES);
        }
        $subs[$pid] = $mine;
        write_rec('psubs.php', $subs);
        if (!$hello) out(200, array('ok' => true));
        // the first message proves that it works, before the patient relies on it
        $v = vapid();
        flock($lock, LOCK_UN);
        $code = $v ? current(push_send($v, array($ep))) : 0;
        if ($code >= 200 && $code < 300) out(200, array('ok' => true));
        flock($lock, LOCK_EX);
        write_rec('psubs.php', p_unsub(p_subs(), $ep));
        fail(502, 'not_sent');
    }
    // psave
    $ops = isset($req['ops']) && is_array($req['ops']) ? array_values($req['ops']) : array();
    if (!$ops || count($ops) > 50) fail(400, 'bad_request');
    $p = find_patient($st, $s[1]);
    $before = json_encode($st);
    $refused = array();
    foreach ($ops as $i => $op) {
        $why = is_array($op) ? apply_op($st, $p, $op) : 'bad';
        if ($why !== '') $refused[] = array('i' => $i, 'why' => $why);
        elseif ($op['op'] === 'remind') {   // a time that has already passed today starts tomorrow
            $subs = p_subs();
            if (isset($subs[$s[1]])) { $subs[$s[1]]['from'] = time(); write_rec('psubs.php', $subs); }
        }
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
$who = sessions();
$sid = isset($who[$session]['sid']) ? $who[$session]['sid'] : null;   // null is the owner
$setting = !empty($who[$session]['set']);

/* ---------- what reception may ask for. Checked on every request, so switching a login off works at once. ---------- */
if ($sid !== null && $action !== 'logout') {
    list($data, $st) = load_state();
    $accounts = read_rec('staff.php', array());
    if (!staff_of($st, $sid) || !isset($accounts[$sid]) || !empty($accounts[$sid]['off'])) fail(401, 'signed_out');
    if ($action === 'spass') {
        s_check_tries();
        if (!$setting && !password_verify(str_field($req, 'old'), $accounts[$sid]['hash'])) { s_add_try(); fail(403, 'wrong'); }
        $pw = str_field($req, 'password');
        $problem = password_problem($pw, $accounts[$sid]['mobile']);
        if ($problem !== '') fail(400, $problem);
        $accounts[$sid] = array('hash' => password_hash($pw, PASSWORD_DEFAULT), 'code' => '', 'exp' => 0, 'fails' => 0, 'lock' => 0, 'seen' => time()) + $accounts[$sid];
        write_rec('staff.php', $accounts);
        s_end_all($sid);
        start_session(array('sid' => $sid));
        out(200, array('ok' => true));
    }
    if ($setting) fail(401, 'signed_out');   // a code alone opens nothing but the choice of a password
    if (time() - (int) $accounts[$sid]['seen'] > 3600 && !empty($req['active'])) { $accounts[$sid]['seen'] = time(); write_rec('staff.php', $accounts); }
    if ($action === 'pull') {
        if (isset($req['rev']) && (int) $req['rev'] === (int) $data['rev']) out(200, array('ok' => true, 'unchanged' => true, 'rev' => (int) $data['rev']));
        out(200, array('ok' => true, 'rev' => (int) $data['rev'], 'state' => to_text(staff_view($st))));
    }
    if ($action === 'push') {
        $text = str_field($req, 'state');
        if (!empty($req['force'])) fail(403, 'not_allowed');
        if ($text === '' || !isset($req['baseRev'])) fail(400, 'bad_request');
        if (strlen($text) > MAX_STATE) fail(413, 'too_big');
        $new = json_decode($text);
        if (!is_object($new) || !isset($new->patients, $new->appts, $new->ledger) || !is_array($new->patients) || !is_array($new->appts) || !is_array($new->ledger)) fail(400, 'bad_data');
        if ((int) $req['baseRev'] !== (int) $data['rev']) {
            out(200, array('ok' => false, 'conflict' => true, 'rev' => (int) $data['rev'], 'state' => to_text(staff_view($st))));
        }
        $before = to_text($st);
        $refused = staff_merge($st, $new, $sid);
        $after = to_text($st);
        $rev = $after === $before ? (int) $data['rev'] : store_state($data, $after, false);
        $view = to_text(staff_view($st));
        $reply = array('ok' => true, 'rev' => $rev);
        if ($refused) $reply['refused'] = $refused;
        // where the server kept something else than what was sent, their screen gets the real records back
        if ($refused || json_decode($view, true) != json_decode($text, true)) $reply['state'] = $view;
        out(200, $reply);
    }
    if (!in_array($action, array('paccess', 'pcode', 'pblock'), true)) fail(403, 'not_allowed');
}

/* ---------- the owner connects and disconnects Claude ---------- */
if ($action === 'claude') {
    $do = str_field($req, 'do');
    $more = array();
    if ($do === 'open' || $do === 'shut') { $r = cl_rec(); $r['open'] = $do === 'open' ? time() + 1800 : 0; write_rec('claude.php', $r); }
    elseif ($do === 'off') cl_close();
    elseif ($do === 'key') {   // for when Claude cannot use the sign-in page: shown once, one at a time
        $r = cl_rec();
        $key = 'cc_' . bin2hex(random_bytes(32));
        foreach ($r['grants'] as $k => $g) if ($g['kind'] === 'key') unset($r['grants'][$k]);
        $r['grants']['key'] = array('kind' => 'key', 'at' => time(), 'seen' => 0, 'access' => hash('sha256', $key), 'exp' => 0, 'rexp' => 0);
        $r['open'] = 0;
        write_rec('claude.php', $r);
        $more['key'] = $key;
    } elseif ($do !== '') fail(400, 'bad_request');
    out(200, array('ok' => true, 'claude' => cl_info()) + $more);
}

/* ---------- the owner gives, renews and switches off reception logins ---------- */
if ($action === 'scode' || $action === 'sblock') {
    list($data, $st) = load_state();
    $accounts = read_rec('staff.php', array());
    $id = str_field($req, 'sid');
    $x = staff_of($st, $id);
    if (!$x) fail(404, 'missing');
    $more = array();
    if ($action === 'scode') {
        $mobile = s_mobile(str_field($req, 'mobile'));
        if ($mobile === '') fail(400, 'no_mobile');
        $owner = read_rec('owner.php');
        if (s_mobile($owner['user']) === $mobile) fail(400, 'mobile_taken');
        foreach ($accounts as $o => $a) if ((string) $o !== $id && $a['mobile'] === $mobile && staff_of($st, (string) $o)) fail(400, 'mobile_taken');
        $code = '';
        for ($i = 0; $i < 8; $i++) $code .= substr(P_ALPHA, random_int(0, strlen(P_ALPHA) - 1), 1);
        // a new code replaces the old password and signs their devices out
        $accounts[$id] = array('mobile' => $mobile, 'code' => password_hash($code, PASSWORD_DEFAULT), 'exp' => time() + P_CODE_LIFE, 'hash' => '', 'fails' => 0, 'lock' => 0, 'off' => 0,
            'at' => time(), 'seen' => isset($accounts[$id]) ? $accounts[$id]['seen'] : 0, 'key' => isset($accounts[$id]) ? $accounts[$id]['key'] : bin2hex(random_bytes(32)));
        $more['code'] = $code;
        s_end_all($id);
    } else {
        if (!isset($accounts[$id])) fail(404, 'missing');
        $accounts[$id]['off'] = !empty($req['off']) ? 1 : 0;
        if (!empty($req['off'])) s_end_all($id);
    }
    write_rec('staff.php', $accounts);
    out(200, array('ok' => true, 'staff' => staff_logins($st)) + $more);
}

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
    cl_close();
    $all = sessions();
    // the owner's other devices are signed out. Reception has its own logins and stays signed in.
    write_rec('sessions.php', array_filter($all, function ($s, $h) use ($session) { return $h === $session || isset($s['sid']); }, ARRAY_FILTER_USE_BOTH));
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
    $subs = p_subs();
    foreach ($accounts as $id => $a) {
        $id = (string) $id;
        if (!find_patient($st, $id)) { unset($kept[$id]); continue; }   // an erased patient has no login
        $list->$id = array('pin' => $a['pin'] !== '', 'exp' => $a['code'] !== '' ? (int) $a['exp'] : 0, 'off' => !empty($a['off']), 'dead' => !empty($a['dead']), 'at' => (int) $a['at'], 'seen' => (int) $a['seen'], 'rem' => !empty($subs[$id]['devs']));
    }
    if (count($kept) !== count($accounts)) write_rec('patients.php', $kept);
    $clock = array('ok' => time() - clock_at() < CLOCK_FRESH, 'at' => clock_at(), 'on' => count($subs), 'file' => __DIR__ . '/remind.php');
    if ($sid !== null) unset($clock['file']);
    out(200, array('ok' => true, 'access' => $list, 'clock' => $clock) + ($sid === null ? array('staff' => staff_logins($st), 'claude' => cl_info()) : array()) + ($action === 'pcode' ? array('code' => $code) : array()));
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
