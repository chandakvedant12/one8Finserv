<?php
/*
 * Curative Care: the owner's sign-in and the clinic's data.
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
    $made = snapshot(date('Ymd') . '-day');
    if ($force) $made = snapshot(date('Ymd-His') . '-before-restore') || $made;
    write_rec('data.php', array('rev' => (int) $data['rev'] + 1, 'updated' => time(), 'state' => $state));
    if ($made) { prune_snapshots(); clean_files(); }
    out(200, array('ok' => true, 'rev' => (int) $data['rev'] + 1));
}

if ($action === 'putfile') {
    $body = str_field($req, 'data');
    if (strlen($body) > MAX_FILE) fail(413, 'too_big');
    if (!preg_match('#^data:(image/jpeg|image/png|application/pdf);base64,[A-Za-z0-9+/=]+$#', $body)) fail(400, 'bad_file');
    $id = hash('sha256', $body);
    if (!is_file(data_dir() . '/file-' . $id . '.php')) write_rec('file-' . $id . '.php', array('data' => $body));
    out(200, array('ok' => true, 'id' => $id));
}

if ($action === 'getfile') {
    $id = str_field($req, 'id');
    if (!preg_match('/^[0-9a-f]{64}$/', $id)) fail(400, 'bad_request');
    $file = read_rec('file-' . $id . '.php');
    if (!$file) fail(404, 'missing');
    out(200, array('ok' => true, 'data' => $file['data']));
}

fail(400, 'bad_request');
