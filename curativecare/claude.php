<?php
/*
 * Curative Care for Claude: a connector (MCP over HTTP), so the owner can ask Claude to book, bill and look things up.
 *
 * - The owner opens the door in Settings for 30 minutes, adds the address in Claude, and approves it here with the owner login.
 *   Claude gets a token of its own, never the password. Disconnecting in Settings ends it at once.
 * - Each action below checks its values and follows the same rules as the app. Money is saved only on a second call, with the
 *   code that the first call gave back together with a summary to read to the owner.
 * - There is no action to delete, refund, change a payment, erase a patient or change a setting.
 * .htaccess sends /claude, /claude/authorize, /claude/token, /claude/register, /claude/resource and
 * /.well-known/openid-configuration to this file.
 */
define('CC_CLAUDE', 1);
require __DIR__ . '/api.php';

define('CL_CODE_LIFE', 120);
define('CL_TOKEN_LIFE', 3600);
define('CL_REFRESH_LIFE', 60 * 86400);
define('CL_CONFIRM_LIFE', 900);
define('CL_CLIENT', 'claude-curative-care');
define('CL_ID', 'claude');              // what the records show as "by"

class Say extends Exception {}          // something Claude should tell the owner or put right

/* ---------- small helpers ---------- */
function cl_json($code, $data) {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function cl_base() {
    $host = server_var('HTTP_HOST');
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/D', $host)) fail(400, 'bad_request');
    return (is_https() ? 'https://' : 'http://') . strtolower($host) . rtrim(str_replace('\\', '/', dirname(server_var('SCRIPT_NAME'))), '/');
}
function cl_url() { return cl_base() . '/claude'; }
function cl_callback($u) { return in_array($u, array('https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'), true); }
function cl_lock() {
    global $lock;
    $lock = fopen(data_dir() . '/lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) fail(500, 'storage');
}
function cl_field($a, $k) { return isset($a[$k]) && is_string($a[$k]) ? $a[$k] : ''; }

if (!is_https() && !is_local()) fail(403, 'https');
$do = cl_field($_GET, 'do');
$method = server_var('REQUEST_METHOD');

/* ---------- where to sign in ---------- */
if ($do === 'resource') cl_json(200, array('resource' => cl_url(), 'authorization_servers' => array(cl_base()), 'scopes_supported' => array('clinic'), 'bearer_methods_supported' => array('header'), 'resource_name' => 'Curative Care'));
if ($do === 'server') cl_json(200, array(
    'issuer' => cl_base(),
    'authorization_endpoint' => cl_url() . '/authorize', 'token_endpoint' => cl_url() . '/token', 'registration_endpoint' => cl_url() . '/register',
    'scopes_supported' => array('clinic', 'offline_access'), 'response_types_supported' => array('code'), 'response_modes_supported' => array('query'),
    'grant_types_supported' => array('authorization_code', 'refresh_token'), 'token_endpoint_auth_methods_supported' => array('none'),
    'code_challenge_methods_supported' => array('S256'), 'authorization_response_iss_parameter_supported' => true,
));
/* registering keeps nothing: every client is Claude, and the answer can only go back to Claude's own address */
if ($do === 'register') {
    if ($method !== 'POST') cl_json(405, array('error' => 'invalid_request'));
    $r = json_decode((string) file_get_contents('php://input', false, null, 0, 20000), true);
    $u = is_array($r) && isset($r['redirect_uris']) && is_array($r['redirect_uris']) ? array_values($r['redirect_uris']) : array();
    if (!$u || count(array_filter($u, 'cl_callback')) !== count($u)) cl_json(400, array('error' => 'invalid_redirect_uri', 'error_description' => 'Only Claude can connect here.'));
    cl_json(201, array('client_id' => CL_CLIENT, 'client_id_issued_at' => time(), 'client_name' => 'Claude', 'redirect_uris' => $u,
        'grant_types' => array('authorization_code', 'refresh_token'), 'response_types' => array('code'), 'token_endpoint_auth_method' => 'none', 'scope' => 'clinic offline_access'));
}

/* ---------- the owner approves ---------- */
function cl_page($title, $body, $code = 200) {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self'; form-action 'self' https://claude.ai https://claude.com; frame-ancestors 'none'; base-uri 'none'");
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $title . '</title><style>'
        . ':root{color-scheme:light dark;--bg:#E9EEF2;--card:#fff;--ink:#17293A;--ink2:#4A5C6C;--line:#CFD9E1;--pri:#1F5D8F;--bad:#9B2C2C}@media(prefers-color-scheme:dark){:root{--bg:#101A23;--card:#1A2733;--ink:#E8EEF3;--ink2:#A9B8C5;--line:#3A4B5A;--pri:#2F78B3;--bad:#FF9C94}}'
        . '*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif;padding:24px 16px}main{max-width:430px;margin:0 auto;background:var(--card);border-radius:14px;padding:28px}'
        . 'h1{font-size:24px;line-height:1.25;margin:0 0 10px}p{margin:0 0 14px}ul{margin:0 0 16px;padding-left:20px}li{margin:4px 0}label{display:block;font-weight:600;margin:14px 0 6px}input{width:100%;font:inherit;color:inherit;background:transparent;padding:11px 12px;border:1.5px solid var(--line);border-radius:9px}'
        . 'button{width:100%;font:inherit;font-weight:700;color:#fff;background:var(--pri);border:0;border-radius:9px;padding:13px;margin-top:20px;cursor:pointer}a{color:inherit}.m{color:var(--ink2)}.e{color:var(--bad);font-weight:600}:focus-visible{outline:3px solid var(--pri);outline-offset:2px}</style></head><body><main>' . $body . '</main></body></html>';
    exit;
}
function h($s) { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
if ($do === 'authorize') {
    if ($method !== 'GET' && $method !== 'POST') fail(405, 'method');
    $q = $method === 'POST' ? $_POST : $_GET;
    $back = cl_field($q, 'redirect_uri');
    if (cl_field($q, 'client_id') !== CL_CLIENT || !cl_callback($back)) cl_page('Not possible', '<h1>This request did not come from Claude</h1><p>Nothing was shared. Start again from Connectors in Claude.</p>', 400);
    $state = cl_field($q, 'state');
    $go = function ($more) use ($back, $state) {
        header('Location: ' . $back . '?' . http_build_query($more + ($state !== '' ? array('state' => $state) : array()) + array('iss' => cl_base())), true, 302);
        exit;
    };
    $pk = cl_field($q, 'code_challenge');
    if (cl_field($q, 'response_type') !== 'code') $go(array('error' => 'unsupported_response_type'));
    if (cl_field($q, 'code_challenge_method') !== 'S256' || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $pk)) $go(array('error' => 'invalid_request'));
    if (isset($q['resource']) && rtrim(cl_field($q, 'resource'), '/') !== cl_url()) $go(array('error' => 'invalid_target'));
    cl_lock();
    $rec = cl_rec();
    if ($rec['open'] < time()) cl_page('Open it in the app first', '<h1>Open it in the app first</h1><p>In Curative Care, go to <b>Clinic, Settings, Claude</b> and press <b>Connect Claude</b>. Then connect again from Claude.</p><p class="m">This keeps anybody else from asking for your approval. If you did not start this, close the page. Nothing was shared.</p>', 403);
    $err = '';
    if ($method === 'POST') {
        $owner = read_rec('owner.php');
        $ip = hash('sha256', server_var('REMOTE_ADDR'));
        $list = tries();
        if (count($list) >= 60 || count(array_filter($list, function ($t) use ($ip) { return $t[1] === $ip; })) >= 8) $err = 'Too many wrong tries. Wait 15 minutes.';
        elseif (!$owner || !password_verify(cl_field($q, 'password'), $owner['hash']) || strcasecmp(trim(cl_field($q, 'user')), $owner['user']) !== 0) { add_try(); $err = 'That is not correct. Check both boxes and try again.'; }
        else {
            $code = bin2hex(random_bytes(32));
            $rec['codes'] = array(hash('sha256', $code) => array('exp' => time() + CL_CODE_LIFE, 'pk' => $pk, 'back' => $back));
            $rec['open'] = 0;   // one approval each time the door is opened
            write_rec('claude.php', $rec);
            $go(array('code' => $code));
        }
    }
    $hide = '';
    foreach (array('client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'response_type', 'resource') as $k) if (isset($q[$k])) $hide .= '<input type="hidden" name="' . $k . '" value="' . h(cl_field($q, $k)) . '">';
    cl_page('Connect Claude', '<h1>Let Claude work in Curative Care?</h1><p>Claude will be able to:</p><ul><li>see patients, visits, notes and accounts</li><li>add patients, and book, move, cancel and finish visits</li><li>sell packages and record payments, after your yes</li></ul><p class="m">It cannot delete, refund, erase a patient or change settings. You can disconnect it in Settings at any time.</p><p class="m">Continue only if you started this yourself, in your own Claude.</p>'
        . '<form method="post" action="' . h(cl_url() . '/authorize') . '">' . $hide . '<label for="u">Your owner username</label><input id="u" name="user" required autocapitalize="none" autocomplete="username"><label for="p">Password</label><input id="p" name="password" type="password" required autocomplete="current-password">'
        . ($err !== '' ? '<p class="e" role="alert" style="margin-top:14px">' . $err . '</p>' : '') . '<button type="submit">Allow Claude</button></form><p style="margin:16px 0 0"><a href="' . h($back . '?' . http_build_query(array('error' => 'access_denied', 'state' => $state))) . '">Do not allow</a></p>', $err !== '' ? 403 : 200);
}

/* ---------- tokens ---------- */
function cl_grant($rec, $id) {
    $a = bin2hex(random_bytes(32)); $r = bin2hex(random_bytes(32)); $now = time();
    $g = $rec['grants'][$id];
    $g['old'] = isset($g['refresh']) ? $g['refresh'] : '';
    $g['oldAt'] = $now;
    $g['olda'] = isset($g['access']) ? $g['access'] : '';
    $g['access'] = hash('sha256', $a); $g['exp'] = $now + CL_TOKEN_LIFE;
    $g['refresh'] = hash('sha256', $r); $g['rexp'] = $now + CL_REFRESH_LIFE;
    $rec['grants'][$id] = $g;
    write_rec('claude.php', $rec);
    cl_json(200, array('access_token' => $a, 'token_type' => 'Bearer', 'expires_in' => CL_TOKEN_LIFE, 'refresh_token' => $r, 'scope' => 'clinic offline_access'));
}
if ($do === 'token') {
    if ($method !== 'POST') cl_json(405, array('error' => 'invalid_request'));
    if (cl_field($_POST, 'client_id') !== '' && cl_field($_POST, 'client_id') !== CL_CLIENT) cl_json(401, array('error' => 'invalid_client'));
    if (isset($_POST['resource']) && rtrim(cl_field($_POST, 'resource'), '/') !== cl_url()) cl_json(400, array('error' => 'invalid_target'));
    cl_lock();
    $rec = cl_rec();
    $type = cl_field($_POST, 'grant_type');
    if ($type === 'authorization_code') {
        $h = hash('sha256', cl_field($_POST, 'code'));
        $c = isset($rec['codes'][$h]) ? $rec['codes'][$h] : null;
        if (!$c) {   // a code used twice may have been stolen: what it gave is taken back
            foreach ($rec['grants'] as $id => $g) if (isset($g['code']) && $g['code'] === $h) { unset($rec['grants'][$id]); write_rec('claude.php', $rec); }
            cl_json(400, array('error' => 'invalid_grant'));
        }
        unset($rec['codes'][$h]);
        $v = cl_field($_POST, 'code_verifier');
        if ($c['exp'] < time() || cl_field($_POST, 'redirect_uri') !== $c['back'] || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/D', $v) || !hash_equals($c['pk'], b64u(hash('sha256', $v, true)))) {
            write_rec('claude.php', $rec);
            cl_json(400, array('error' => 'invalid_grant'));
        }
        $id = bin2hex(random_bytes(8));
        $rec['grants'] = array_slice($rec['grants'], -4, null, true);   // five connections at most
        $rec['grants'][$id] = array('kind' => 'claude', 'at' => time(), 'seen' => 0, 'code' => $h);
        cl_grant($rec, $id);
    }
    if ($type === 'refresh_token') {
        $h = hash('sha256', cl_field($_POST, 'refresh_token'));
        foreach ($rec['grants'] as $id => $g) {
            if (!isset($g['refresh'])) continue;
            if ($g['refresh'] === $h && $g['rexp'] > time()) cl_grant($rec, $id);
            if ($g['old'] === $h) {
                if (time() - $g['oldAt'] <= 120) cl_grant($rec, $id);   // the answer to the last renewal got lost on the way
                unset($rec['grants'][$id]);                              // an old one used later: somebody has a copy
                write_rec('claude.php', $rec);
            }
        }
        cl_json(400, array('error' => 'invalid_grant'));
    }
    cl_json(400, array('error' => 'unsupported_grant_type'));
}
if ($do !== '') fail(404, 'missing');

/* ---------- Claude is asking ---------- */
$origin = server_var('HTTP_ORIGIN');
if ($origin !== '' && !in_array($origin, array('https://claude.ai', 'https://claude.com'), true)) fail(403, 'refused');
$auth = server_var('HTTP_AUTHORIZATION') !== '' ? server_var('HTTP_AUTHORIZATION') : server_var('REDIRECT_HTTP_AUTHORIZATION');
$token = preg_match('/^Bearer ([A-Za-z0-9_-]{20,200})$/Di', trim($auth), $m) ? $m[1] : '';
cl_lock();
$rec = cl_rec();
$grant = null;
if ($token !== '') {
    $h = hash('sha256', $token);
    foreach ($rec['grants'] as $id => $g) if (hash_equals($g['access'], $h) && ($g['exp'] === 0 || $g['exp'] > time())) $grant = $id;
}
if ($grant === null) {
    header('WWW-Authenticate: Bearer resource_metadata="' . cl_url() . '/resource", scope="clinic"' . ($token !== '' ? ', error="invalid_token"' : ''));
    cl_json(401, array('error' => $token !== '' ? 'invalid_token' : 'unauthorized'));
}
if ($method !== 'POST') { header('Allow: POST'); cl_json(405, array('error' => 'method')); }
$versions = array('2025-11-25', '2025-06-18', '2025-03-26');
$body = json_decode((string) file_get_contents('php://input', false, null, 0, 262144), true);
$rpc_error = function ($id, $code, $text) { return array('jsonrpc' => '2.0', 'id' => $id, 'error' => array('code' => $code, 'message' => $text)); };
if (!is_array($body) || !$body) cl_json(400, $rpc_error(null, -32700, 'Not JSON'));
$many = isset($body[0]);
$list = $many ? $body : array($body);
if (count($list) > 20) cl_json(400, $rpc_error(null, -32600, 'Too many at once'));
$pv = server_var('HTTP_MCP_PROTOCOL_VERSION');
if ($pv !== '' && !in_array($pv, $versions, true) && cl_field($list[0], 'method') !== 'initialize') cl_json(400, $rpc_error(isset($list[0]['id']) ? $list[0]['id'] : null, -32600, 'Unsupported protocol version'));

if (time() - $rec['grants'][$grant]['seen'] > 60) { $rec['grants'][$grant]['seen'] = time(); write_rec('claude.php', $rec); }
require __DIR__ . '/claude-actions.php';
$answers = array();
foreach ($list as $r) {
    if (!is_array($r) || !isset($r['method']) || !is_string($r['method'])) { if (!isset($r['result']) && !isset($r['error'])) $answers[] = $rpc_error(null, -32600, 'Bad request'); continue; }
    if (!array_key_exists('id', $r)) continue;   // a notice, nothing to answer
    $p = isset($r['params']) && is_array($r['params']) ? $r['params'] : array();
    $ok = function ($x) use ($r) { return array('jsonrpc' => '2.0', 'id' => $r['id'], 'result' => $x); };
    if ($r['method'] === 'initialize') {
        $v = cl_field($p, 'protocolVersion');
        $answers[] = $ok(array('protocolVersion' => in_array($v, $versions, true) ? $v : $versions[0], 'capabilities' => array('tools' => new stdClass()),
            'serverInfo' => array('name' => 'curative-care', 'title' => 'Curative Care', 'version' => '20'), 'instructions' => cl_instructions()));
    } elseif ($r['method'] === 'ping') $answers[] = $ok(new stdClass());
    elseif ($r['method'] === 'tools/list') $answers[] = $ok(array('tools' => cl_tools()));
    elseif ($r['method'] === 'tools/call') {
        $name = cl_field($p, 'name');
        if (!in_array($name, cl_names(), true)) { $answers[] = $rpc_error($r['id'], -32602, 'Unknown tool'); continue; }
        $args = isset($p['arguments']) && is_array($p['arguments']) ? $p['arguments'] : array();
        try { $x = cl_run($name, $args); $answers[] = $ok(array('content' => array(array('type' => 'text', 'text' => to_text($x))), 'isError' => false)); }
        catch (Say $e) { $answers[] = $ok(array('content' => array(array('type' => 'text', 'text' => $e->getMessage())), 'isError' => true)); }
    } else $answers[] = $rpc_error($r['id'], -32601, 'Not available');
}
if (!$answers) { http_response_code(202); exit; }
cl_json(200, $many ? $answers : $answers[0]);
