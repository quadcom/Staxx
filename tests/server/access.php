<?php
/* StaXX — incoming calls (PLAN_265, include/Access.php and
 * scripts/access-listener): the pure decision, whole calls against a fake
 * docker, the restart worker, the call log, and the listener on a real socket.
 *
 * Copyright 2026, StaXX contributors. GPL-2.0.
 *
 * Runs ON THE SERVER, through tests/server/run-with-store.sh:
 *
 *     pscp tests/server/run-with-store.sh tests/server/access.php root@<box>:/tmp/
 *     plink … 'bash /tmp/run-with-store.sh /tmp/staxx-access-store /tmp/access.php'
 *
 * Nothing real is touched: docker is a stub script (STAXX_DOCKER_BIN), and the
 * token, restart record, call log, update state and /proc are all under /tmp.
 * The listener is started on a free high port with Restart off. The one thing
 * that cannot be moved is Appdata Backup's marker file, so the suite refuses to
 * run while a backup does, and "busy because of a backup" is not covered here.
 *
 * Restart workers: staxx_access_handle() starts a detached one. The suite waits
 * for it to write its outcome and for every process naming its call id to end,
 * before changing any fixture, and again on every exit path, so none is left to
 * read the real store once run-with-store.sh has put it back.
 */

$dir = '/tmp/staxx-access-test';
foreach (['STAXX_ACCESS_DIR' => $dir.'/run', 'STAXX_DOCKER_BIN' => $dir.'/docker', 'STAXX_ACCESS_PROC' => $dir.'/proc',
          'STAXX_ACCESS_SETTLE_SECS' => '1', 'STAXX_ACCESS_HEALTH_SECS' => '3', 'STAXX_UPDATE_STATE' => $dir.'/updates.json'] as $k => $v) {
  putenv($k.'='.$v);
}
require_once '/usr/local/emhttp/plugins/staxx/include/Access.php';

$store = staxx_store_root();
if (strncmp($store, '/tmp/', 5) !== 0 || strpos($store, '..') !== false) {
  fwrite(STDERR, "refusing: the store is not under /tmp; run this through run-with-store.sh\n");
  exit(2);
}
if (staxx_webhook_backup_running()) {
  fwrite(STDERR, "refusing: Appdata Backup is running; try again when it has finished\n");
  exit(2);
}

$listeners = [];
$workers   = [];
function procs_naming(string $needle): array {
  $out = [];
  foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $f) {
    if (strpos((string)@file_get_contents($f), $needle) !== false) $out[] = (int)basename(dirname($f));
  }
  return $out;
}
/** Wait for one detached worker to end; after $secs, kill it by the pids naming its id. */
function await_worker(string $id, float $secs = 15): bool {
  $until = microtime(true) + $secs;
  while (microtime(true) < $until) {
    $rec = array_filter(staxx_access_restarts(), fn($r) => ($r['id'] ?? '') === $id);
    if ($rec && reset($rec)['state'] !== 'working' && !procs_naming($id)) return true;
    usleep(100000);
  }
  foreach (procs_naming($id) as $pid) staxx_sh('kill -9 '.$pid, 5);
  return false;
}
function cleanup(): void {
  global $listeners, $workers, $dir, $store;
  foreach ($listeners as $p) if (is_resource($p)) { if (proc_get_status($p)['running']) proc_terminate($p, 9); proc_close($p); }
  foreach ($workers as $id) await_worker($id);
  foreach (['staxx.cfg', 'access-token.json', 'access-restarts.json'] as $f) @unlink($store.'/config/'.$f);
  @exec('rm -rf '.escapeshellarg($dir));
}
register_shutdown_function('cleanup');
if (function_exists('pcntl_signal')) {
  pcntl_async_signals(true);
  foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) pcntl_signal($sig, function () { exit(130); });
}

@exec('rm -rf '.escapeshellarg($dir));
mkdir($dir.'/run', 0700, true);
mkdir($dir.'/proc/1', 0755, true);
@mkdir($store.'/config', 0755, true);
foreach (['access-token.json', 'access-restarts.json'] as $f) @unlink($store.'/config/'.$f);

function settings(array $o = []): void {
  global $store;
  $text = '';
  foreach ($o + ['ACCESS_CALLS' => 'off', 'ACCESS_STATUS' => 'on', 'ACCESS_RESTART' => 'on', 'ACCESS_LOGS' => 'on'] as $k => $v) $text .= $k.'="'.$v."\"\n";
  file_put_contents($store.'/config/'.STAXX_PLUGIN.'.cfg', $text);
}
settings();

// A fake docker: canned `ps`, `inspect` and `logs`; "fail" or "fail-<verb>"
// makes it exit 1; on restart, after.txt replaces the inspect answer at once
// and later.txt half a second afterwards. Every call is recorded.
file_put_contents($dir.'/docker', "#!/bin/sh\nd=".escapeshellarg($dir)."\nprintf '%s\\n' \"\$*\" >> \$d/calls.log\n"
  ."[ -e \$d/fail ] && exit 1\n[ -e \$d/fail-\$1 ] && exit 1\ncase \"\$1\" in\n"
  ."  ps) cat \$d/ps.txt ;;\n  inspect) cat \$d/inspect.txt ;;\n  logs) cat \$d/logs.txt ;;\n"
  ."  restart) [ -f \$d/after.txt ] && cp \$d/after.txt \$d/inspect.txt\n"
  ."    if [ -f \$d/later.txt ]; then (sleep 0.5; cp \$d/later.txt \$d/inspect.txt) >/dev/null 2>&1 & fi ;;\nesac\nexit 0\n");
chmod($dir.'/docker', 0755);

$fails = 0;
function ok(string $what, bool $pass, string $note = ''): void {
  global $fails;
  if (!$pass) $fails++;
  printf("%-6s %s%s\n", $pass ? 'ok' : 'FAIL', $what, (!$pass && $note !== '') ? '  ('.substr($note, 0, 300).')' : '');
}

/* ===== the decision, as a table ===== */
$T   = 1800000000;
$TOK = str_repeat('ab', 32);
/** One decision. $r overrides the request ('auth' sets the header), $c the context. */
function decide(string $call, array $r = [], array $c = []): array {
  global $T, $TOK;
  [$method, $path] = explode(' ', $call, 2);
  $auth = array_key_exists('auth', $r) ? $r['auth'] : 'Bearer '.$TOK;
  $r += ['method' => $method, 'path' => $path, 'headers' => [], 'body' => '', 'ip' => '192.168.1.50'];
  if ($auth !== null) $r['headers'] += ['authorization' => $auth];
  return staxx_access_decide($r, $c + ['token' => $TOK, 'ownNetworks' => [], 'now' => $T,
    'ticks' => ['status' => true, 'restart' => true, 'logs' => true], 'counters' => [], 'lastRestart' => []]);
}
function table(array $cases): void {
  foreach ($cases as $case) {
    [$what, $status, $result, $call] = $case;
    $d = decide($call, $case[4] ?? [], $case[5] ?? []);
    ok($what, $d['status'] === $status && $d['result'] === $result && ($status < 300) === ($d['do'] !== null),
       $d['status'].' '.$d['result'].' '.$d['message']);
  }
}

$body = fn(string $b) => ['body' => $b];
$no = ['status' => false, 'restart' => false, 'logs' => false];
table([
  ['status of all', 200, 'ok', 'GET /status'],
  ['status of one', 200, 'ok', 'GET /status/web'],
  ['logs', 200, 'ok', 'GET /logs/web'],
  ['restart accepted', 202, 'accepted', 'POST /restart/web'],
  ['status tick off', 403, 'not-allowed', 'GET /status', [], ['ticks' => ['status' => false] + $no]],
  ['restart tick off', 403, 'not-allowed', 'POST /restart/web', [], ['ticks' => ['restart' => false, 'status' => true, 'logs' => true]]],
  ['logs tick off', 403, 'not-allowed', 'GET /logs/web', [], ['ticks' => ['logs' => false, 'status' => true, 'restart' => true]]],
  ['no token', 403, 'refused', 'GET /status', ['auth' => null]],
  ['wrong token', 403, 'refused', 'GET /status', ['auth' => 'Bearer '.str_repeat('cd', 32)]],
  ['token in the query only', 403, 'refused', 'GET /status?token='.$TOK, ['auth' => null]],
  ['lower-case "bearer"', 403, 'refused', 'GET /status', ['auth' => 'bearer '.$TOK]],
  ['empty stored token', 403, 'refused', 'GET /status', ['auth' => 'Bearer '], ['token' => '']],
  ['POST for status', 403, 'refused', 'POST /status'],
  ['GET for restart', 403, 'refused', 'GET /restart/web'],
  ['unknown path', 403, 'refused', 'GET /containers'],
  ['root path', 403, 'refused', 'GET /'],
  ['logs with no name', 403, 'refused', 'GET /logs'],
  ['public address', 403, 'refused', 'GET /status', ['ip' => '8.8.8.8']],
  ['X-Forwarded-For', 403, 'refused', 'GET /status', ['headers' => ['x-forwarded-for' => '192.168.1.9']]],
  ['X-Real-IP', 403, 'refused', 'GET /status', ['headers' => ['x-real-ip' => '192.168.1.9']]],
  ['Forwarded', 403, 'refused', 'GET /status', ['headers' => ['forwarded' => 'for=192.168.1.9']]],
  ['lines=1', 200, 'ok', 'GET /logs/web?lines=1'],
  ['lines=1000', 200, 'ok', 'GET /logs/web?lines=1000'],
  ['lines=0', 400, 'bad-request', 'GET /logs/web?lines=0'],
  ['lines=1001', 400, 'bad-request', 'GET /logs/web?lines=1001'],
  ['lines="5;id"', 400, 'bad-request', 'GET /logs/web?lines=5;id'],
  ['lines="5%3Bid"', 400, 'bad-request', 'GET /logs/web?lines=5%3Bid'],
  ['lines empty', 400, 'bad-request', 'GET /logs/web?lines='],
  ['since good', 200, 'ok', 'GET /logs/web?since=2026-01-31T14:05:00Z'],
  ['since with +02:00', 200, 'ok', 'GET /logs/web?since=2026-01-31T14:05:00+02:00'],
  ['since without a zone', 400, 'bad-request', 'GET /logs/web?since=2026-01-31T14:05:00'],
  ['since holding shell characters', 400, 'bad-request', 'GET /logs/web?since=$(id)'],
  ['body empty object', 202, 'accepted', 'POST /restart/web', $body('{}')],
  ['body a list', 400, 'bad-request', 'POST /restart/web', $body('["x"]')],
  ['body a bare number', 400, 'bad-request', 'POST /restart/web', $body('5')],
  ['body bad JSON', 400, 'bad-request', 'POST /restart/web', $body('{"reason":')],
  ['reason not text', 400, 'bad-request', 'POST /restart/web', $body('{"reason":["x"]}')],
  ['reason of 200 characters', 202, 'accepted', 'POST /restart/web', $body(json_encode(['reason' => str_repeat('é', 200)]))],
  ['reason of 201 characters', 400, 'bad-request', 'POST /restart/web', $body(json_encode(['reason' => str_repeat('é', 201)]))],
  ['restarted 3599 s ago', 429, 'too-soon', 'POST /restart/web', [], ['lastRestart' => ['web' => $T - 3599]]],
  ['restarted 3600 s ago', 202, 'accepted', 'POST /restart/web', [], ['lastRestart' => ['web' => $T - 3600]]],
  ['another container restarted just now', 202, 'accepted', 'POST /restart/web', [], ['lastRestart' => ['db' => $T]]],
  ['59 status calls in the minute', 200, 'ok', 'GET /status', [], ['counters' => ['status' => array_fill(0, 59, $T - 10)]]],
  ['60 status calls in the minute', 429, 'too-soon', 'GET /status', [], ['counters' => ['status' => array_fill(0, 60, $T - 10)]]],
  ['5 log calls in the minute', 200, 'ok', 'GET /logs/web', [], ['counters' => ['logs' => array_fill(0, 5, $T - 10)]]],
  ['6 log calls in the minute', 429, 'too-soon', 'GET /logs/web', [], ['counters' => ['logs' => array_fill(0, 6, $T - 10)]]],
  ['6 log calls a minute ago', 200, 'ok', 'GET /logs/web', [], ['counters' => ['logs' => array_fill(0, 6, $T - 60)]]],
  ['helper: restart', 403, 'not-allowed', 'POST /restart/StaXXCrypt'],
  ['helper: logs, other case', 403, 'not-allowed', 'GET /logs/staxxcrypt'],
  ['helper: status is allowed', 200, 'ok', 'GET /status/StaXXCrypt'],
  ['name with dot, underscore, hyphen', 200, 'ok', 'GET /status/a.b_c-1'],
  ['name "../x"', 403, 'refused', 'GET /status/../x'],
  ['name ".."', 403, 'refused', 'GET /status/..'],
  ['name starting with a hyphen', 403, 'refused', 'POST /restart/-f'],
  ['name with a semicolon', 403, 'refused', 'POST /restart/web;id'],
  ['name with $()', 403, 'refused', 'GET /logs/$(id)'],
  ['name percent-encoded', 403, 'refused', 'GET /status/a%20b'],
  ['name with a trailing newline', 403, 'refused', "GET /status/web\n"],
]);

$d = decide('POST /restart/web', [], ['lastRestart' => ['web' => $T - 3599]]);
ok('too-soon restart gives Retry-After with the seconds left', ($d['headers']['Retry-After'] ?? '') === '1', json_encode($d['headers']));
$d = decide('GET /logs/web', [], ['counters' => ['logs' => array_fill(0, 6, $T - 10)]]);
ok('too many log calls: Retry-After 50', ($d['headers']['Retry-After'] ?? '') === '50', json_encode($d['headers']));
$d = decide('GET /logs/web?since=2026-01-31T14:05:00+02:00&lines=7');
ok('lines and a +02:00 since are read exactly', $d['params'] === ['lines' => 7, 'since' => gmmktime(12, 5, 0, 1, 31, 2026)], json_encode($d['params']));
ok('lines default to 200', decide('GET /logs/web')['params']['lines'] === 200);
$shell = '$(touch '.$dir.'/pwned); `id` | "x" \'y';
ok('a reason holding shell characters is kept as text', decide('POST /restart/web', $body(json_encode(['reason' => $shell])))['params']['reason'] === $shell);

/* ===== who is on the home network ===== */
$own6 = ['2001:db8:1:2::10/64'];
foreach ([
  ['10.1.2.3', [], true], ['172.16.0.1', [], true], ['172.31.255.254', [], true], ['172.32.0.1', [], false],
  ['192.168.9.9', [], true], ['192.169.0.1', [], false], ['169.254.3.4', [], true], ['127.0.0.1', [], true],
  ['::1', [], true], ['fe80::1%br0', [], true], ['fd12::1', [], true], ['::ffff:192.168.1.5', [], true],
  ['::ffff:8.8.8.8', [], false], ['8.8.8.8', [], false], ['2001:db8:1:2::99', $own6, true],
  ['2001:db8:1:3::99', $own6, false], ['2001:db8:1:2::99', [], false],
  ['100.101.1.1', ['100.90.0.5/32'], true], ['100.101.1.1', ['192.168.1.2/24'], false],
  ['100.64.0.1', [], false], ['100.128.0.1', ['100.90.0.5/32'], false], ['', [], false], ['nonsense', [], false],
] as [$ip, $nets, $want]) {
  ok('caller '.($ip === '' ? '(blank)' : $ip).($nets ? ' with '.$nets[0] : '').($want ? ' is home' : ' is not home'),
     staxx_access_caller_ok($ip, $nets) === $want);
}

/* ===== fixtures ===== */
$ID = ['web' => str_repeat('a1', 32), 'db' => str_repeat('b2', 32), 'vpn' => str_repeat('c3', 32), 'torrent' => str_repeat('d4', 32)];
$STACKDIR = $store.'/stacks/zz-access-test';
$ASKED    = time() - 100;
$STARTED  = gmdate('Y-m-d\TH:i:s', time() - 100).'.123456789Z';
$SECRETS  = ['ENVSECRET-hunter2', '/mnt/MOUNTSECRET', '51413:PORTSECRET', 'LABELSECRET'];
/** Write ps.txt and inspect.txt (or another inspect file); $web overrides fields of "web". */
function fake(array $web = [], string $file = 'inspect.txt'): void {
  global $dir, $ID, $STACKDIR, $STARTED, $SECRETS;
  $rows = [
    'web'     => $web + ['status' => 'running', 'health' => 'healthy', 'restarts' => 0, 'image' => 'x/web:1', 'net' => 'bridge', 'dir' => $STACKDIR],
    'db'      => ['status' => 'exited', 'health' => '', 'restarts' => 2, 'image' => 'x/db:1', 'net' => 'bridge', 'dir' => '/opt/other'],
    'vpn'     => ['status' => 'running', 'health' => '', 'restarts' => 0, 'image' => 'x/vpn:1', 'net' => 'bridge', 'dir' => ''],
    'torrent' => ['status' => 'running', 'health' => '', 'restarts' => 0, 'image' => 'x/torrent:1', 'net' => 'container:'.$ID['vpn'], 'dir' => ''],
  ];
  $out = '';
  foreach ($rows as $name => $r) {
    $labels = ['org.opencontainers.image.version' => '1.2.3', 'com.docker.compose.project.working_dir' => $r['dir'],
               'env' => $SECRETS[0], 'mount' => $SECRETS[1], 'port' => $SECRETS[2], 'traefik.rule' => $SECRETS[3]];
    $out .= implode("\t", [$ID[$name], '/'.$name, $r['status'], $r['health'], $r['restarts'], $STARTED, $r['image'], $r['net'],
                           json_encode($labels, JSON_UNESCAPED_SLASHES)])."\n";
  }
  file_put_contents($dir.'/'.$file, $out);
  file_put_contents($dir.'/ps.txt', implode("\n", $ID)."\n");
}
function dcalls(): string { global $dir; return (string)@file_get_contents($dir.'/calls.log'); }

fake();
file_put_contents($dir.'/logs.txt', "2026-01-01T00:00:00Z hello LOGSECRET\n2026-01-01T00:00:01Z world\n");
file_put_contents($dir.'/updates.json', json_encode(['images' => [
  'x/web:1' => ['local' => 'sha256:a', 'remote' => 'sha256:b', 'asked' => $ASKED],
  'x/db:1'  => ['local' => 'sha256:a', 'remote' => 'sha256:a', 'asked' => $ASKED],
]]));

$token = staxx_access_token_make();
ok('a token is made: 64 hex characters, and read back', preg_match('/^[0-9a-f]{64}$/', $token) === 1 && staxx_access_token() === $token);
clearstatcache();
ok('the token file is mode 0600', (fileperms($store.'/config/access-token.json') & 0777) === 0600);

$rt = [];
/** One whole call; returns [status, decoded body, headers, raw response]. */
function call(string $what, array $o = [], ?array &$runtime = null): array {
  global $token, $rt;
  [$method, $path] = explode(' ', $what, 2);
  $req = $o + ['method' => $method, 'path' => $path, 'headers' => ['authorization' => 'Bearer '.$token], 'body' => '', 'ip' => '192.168.1.50'];
  if ($runtime === null) $res = staxx_access_handle($req, $rt);
  else $res = staxx_access_handle($req, $runtime);
  return [$res['status'], json_decode($res['body'], true) ?: [], $res['headers'], $res];
}
/** A status/result check on a whole call. */
function expect(string $label, array $got, int $status, string $result): void {
  ok($label, $got[0] === $status && ($got[1]['result'] ?? '') === $result, $got[3]['body']);
}

/* ===== refusals look the same ===== */
$auth = ['authorization' => 'Bearer '.$token];
$seen = [];
foreach ([
  call('GET /status', ['headers' => []]), call('GET /status', ['headers' => ['authorization' => 'Bearer no']]),
  call('GET /status', ['ip' => '8.8.8.8']), call('GET /status', ['headers' => $auth + ['x-real-ip' => '1.2.3.4']]),
  call('GET /nothing'), call('POST /status'), call('GET /status?token='.$token, ['headers' => []]),
] as $got) $seen[serialize($got[3])] = $got;
ok('every refused answer is byte-identical to the caller', count($seen) === 1 && reset($seen)[0] === 403, count($seen).' different');

/* ===== status ===== */
$fields = ['name', 'stack', 'state', 'health', 'startedAt', 'uptime', 'restarts', 'version', 'updateWaiting', 'checkedAt'];
$all = call('GET /status');
expect('status of all answers', $all, 200, 'ok');
$by = array_column($all[1]['containers'] ?? [], null, 'name');
ok('the answer holds result, message, containers', array_keys($all[1]) === ['result', 'message', 'containers']);
ok('all four containers, each with exactly the named fields', count($by) === 4 && array_unique(array_map(fn($c) => implode(',', array_keys($c)), array_values($by))) === [implode(',', $fields)], $all[3]['body']);
$w = $by['web'] ?? [];
ok('running app: stack, state, health, version, restarts', ($w['stack'] ?? '') === 'zz-access-test' && ($w['state'] ?? '') === 'running' && ($w['health'] ?? '') === 'healthy' && ($w['version'] ?? '') === '1.2.3' && ($w['restarts'] ?? -1) === 0, json_encode($w));
ok('running app: startedAt and uptime from Docker\'s nanosecond time', preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $w['startedAt'] ?? '') === 1 && ($w['uptime'] ?? 0) >= 100 && $w['uptime'] < 200, json_encode($w));
ok('update waiting true, with the time it was checked', ($w['updateWaiting'] ?? null) === true && ($w['checkedAt'] ?? '') === staxx_access_iso($ASKED), json_encode($w));
ok('stopped app: state, no health check, no uptime, no update', ($by['db']['state'] ?? '') === 'stopped' && $by['db']['health'] === 'none' && $by['db']['startedAt'] === '' && $by['db']['uptime'] === 0 && $by['db']['updateWaiting'] === false && $by['db']['stack'] === '', json_encode($by['db'] ?? null));
ok('never checked: null, null', array_key_exists('vpn', $by) && $by['vpn']['updateWaiting'] === null && $by['vpn']['checkedAt'] === null);
$one = call('GET /status/web');
ok('status of one answers with that one only', $one[0] === 200 && array_column($one[1]['containers'] ?? [], 'name') === ['web'], $one[3]['body']);
$text = $all[3]['body'].$one[3]['body'];
ok('no environment, mount, port or other label value in an answer', array_filter($SECRETS, fn($s) => strpos($text, $s) !== false) === []);
ok('Docker is never asked for environment, mounts or ports', preg_match('/\.Config\.Env|\.Mounts|PortBindings|NetworkSettings|ExposedPorts/', dcalls()) === 0);
expect('unknown name', call('GET /status/nobody'), 404, 'not-found');
touch($dir.'/fail');
expect('Docker failing: status', call('GET /status'), 503, 'unavailable');
expect('Docker failing: restart', call('POST /restart/web'), 503, 'unavailable');
ok('and no restart is recorded for it', staxx_access_restarts() === []);
unlink($dir.'/fail');

/* ===== logs ===== */
$lrt = [];
$l = call('GET /logs/web', [], $lrt);
ok('logs: the text and the truncated flag', $l[0] === 200 && ($l[1]['text'] ?? '') === file_get_contents($dir.'/logs.txt') && ($l[1]['truncated'] ?? null) === false, $l[3]['body']);
call('GET /logs/web?lines=5&since=2026-01-31T14:05:00+02:00', [], $lrt);
ok('logs: the number, the UTC time and the exact id reach docker', strpos(dcalls(), 'logs --timestamps --tail 5 --since 2026-01-31T12:05:00Z '.$ID['web']) !== false);
file_put_contents($dir.'/logs.txt', str_repeat(str_repeat('x', 99)."\n", 3000)."the end\n");
$l = call('GET /logs/web', [], $lrt);
$t = $l[1]['text'] ?? '';
ok('logs: cut to 256 KB, newest kept, starting on a line', ($l[1]['truncated'] ?? null) === true && strlen($t) <= 262144 && strlen($t) > 262000 && substr($t, -8) === "the end\n" && strpos($t, str_repeat('x', 99)."\n") === 0, strlen($t).' bytes');
file_put_contents($dir.'/logs.txt', "bad \xff\xfe bytes\n");
$l = call('GET /logs/web', [], $lrt);
ok('logs: invalid UTF-8 is substituted and the answer is still JSON', $l[0] === 200 && strpos($l[1]['text'] ?? '', "\u{FFFD}") !== false, bin2hex(substr($l[3]['body'], 0, 60)));
touch($dir.'/fail-logs');
expect('logs that cannot be read', call('GET /logs/web', [], $lrt), 503, 'unavailable');
unlink($dir.'/fail-logs');
call('GET /logs/web', [], $lrt);
$l = call('GET /logs/web', [], $lrt);
ok('a seventh log call in a minute is too soon, with Retry-After', $l[0] === 429 && (int)($l[2]['Retry-After'] ?? 0) >= 1 && $l[2]['Retry-After'] <= 60, $l[3]['body']);
ok('no log file is left behind', (glob($dir.'/run/logs.*') ?: []) === []);

/* ===== restart refusals that need Docker ===== */
expect('a stopped container is not started', call('POST /restart/db'), 409, 'not-running');
expect('another container borrows its network (by id)', call('POST /restart/vpn'), 409, 'shared-network');
file_put_contents($dir.'/inspect.txt', str_replace('container:'.$ID['vpn'], 'container:vpn', file_get_contents($dir.'/inspect.txt')));
expect('another container borrows its network (by name)', call('POST /restart/vpn'), 409, 'shared-network');
fake();
file_put_contents($dir.'/proc/1/cmdline', "sh\0-c\0cd ".escapeshellarg($STACKDIR)." && docker compose up -d; echo '".STAXX_JOB_END."'\0");
expect('a job running in its stack folder: busy', call('POST /restart/web'), 409, 'busy');
file_put_contents($dir.'/proc/1/cmdline', "php\0relocate.php\0".STAXX_JOB_END."\0");
expect('a stack being moved: busy', call('POST /restart/web'), 409, 'busy');
unlink($dir.'/proc/1/cmdline');
echo "skip   busy from Appdata Backup or the update queue: neither file can be moved to scratch\n";
ok('no refusal recorded a restart or ran one', staxx_access_restarts() === [] && strpos(dcalls(), "\nrestart ") === false);

/* ===== restart accepted, through the detached worker ===== */
$got = call('POST /restart/web', ['body' => json_encode(['reason' => $shell])]);
$rec = staxx_access_restarts()['web'] ?? [];
if (($rec['id'] ?? '') !== '') $workers[] = $rec['id'];
expect('restart accepted', $got, 202, 'accepted');
ok('the detached worker finishes', isset($rec['id']) && await_worker($rec['id']));
$workers = [];  // ended or killed; the record is reused below
ok('docker restart was given the exact id, once', substr_count(dcalls(), "\nrestart ") === 1 && strpos(dcalls(), "\nrestart ".$ID['web']."\n") !== false);
ok('the record says back', (staxx_access_restarts()['web']['state'] ?? '') === 'back', json_encode(staxx_access_restarts()));
$entry = array_values(array_filter(staxx_access_log_get(), fn($e) => ($e['id'] ?? '') === ($rec['id'] ?? '-')))[0] ?? [];
ok('the call log holds the reason as text and the outcome', ($entry['reason'] ?? '') === $shell && ($entry['back'] ?? '') === 'back', json_encode($entry));
ok('nothing in the reason was run', !file_exists($dir.'/pwned'));
$fresh = [];
$again = call('POST /restart/web', [], $fresh);
ok('the hour holds for a new listener, because the store keeps it', $again[0] === 429 && (int)($again[2]['Retry-After'] ?? 0) > 3500, $again[3]['body']);
$lr = call('GET /status/web')[1]['containers'][0]['lastRestart'] ?? [];
ok('status shows lastRestart with at, state, message', array_keys($lr) === ['at', 'state', 'message'] && $lr['state'] === 'back', json_encode($lr));
staxx_webhook_edit(staxx_webhook_file('access-restarts.json'), function (array &$d) { $d['web'] = ['at' => time() - 901, 'state' => 'working'] + $d['web']; });
ok('"working" for over 15 minutes reads as failed', (call('GET /status/web')[1]['containers'][0]['lastRestart']['state'] ?? '') === 'failed');

/* ===== the worker, run directly ===== */
/** Seed a record and a log line, run the worker with the stub set up, return [record, log line]. */
function run_worker(?array $after = null, ?array $later = null): array {
  global $dir;
  static $n = 0;
  $id = 'direct'.++$n;
  fake();
  if ($after !== null) fake($after, 'after.txt');
  if ($later !== null) fake($later, 'later.txt');
  staxx_webhook_edit(staxx_webhook_file('access-restarts.json'), function (array &$d) use ($id) {
    $d['web'] = ['at' => time(), 'id' => $id, 'state' => 'working', 'message' => ''];
  });
  staxx_access_log_add(['time' => time(), 'ip' => '192.168.1.50', 'request' => 'POST /restart/web', 'container' => 'web',
                        'reason' => '', 'result' => 'accepted', 'message' => '', 'id' => $id, 'back' => 'working']);
  staxx_access_restart_run('web', $id);
  @unlink($dir.'/after.txt');
  @unlink($dir.'/later.txt');
  return [staxx_access_restarts()['web'] ?? [], staxx_access_log_get()[0] ?? []];
}
function outcome(string $label, array $got, string $state, string $says): void {
  ok($label, ($got[0]['state'] ?? '') === $state && strpos($got[0]['message'] ?? '', $says) !== false && ($got[1]['back'] ?? '') === $state, json_encode($got));
}
outcome('worker: running and healthy is back', run_worker(), 'back', 'running again');
outcome('worker: exited after the restart is failed', run_worker(['status' => 'exited']), 'failed', 'did not stay running');
outcome('worker: restarted by Docker while settling is failed', run_worker(null, ['restarts' => 1]), 'failed', 'did not stay running');
outcome('worker: unhealthy past the deadline is failed', run_worker(['health' => 'unhealthy']), 'failed', 'did not report healthy');
touch($dir.'/fail-restart');
outcome('worker: docker restart failing is failed', run_worker(), 'failed', 'could not restart');
unlink($dir.'/fail-restart');
fake();

/* ===== a replaced token ===== */
$old = $token;
$token = staxx_access_token_make();
ok('the new token differs', $token !== '' && $token !== $old);
expect('the old token stops at once', call('GET /status', ['headers' => ['authorization' => 'Bearer '.$old]]), 403, 'refused');
expect('the new token works', call('GET /status'), 200, 'ok');

/* ===== the call log ===== */
$logFile = staxx_access_log_file();
$log = (string)file_get_contents($logFile);
ok('the log holds no token', strpos($log, $token) === false && strpos($log, $old) === false);
ok('the log holds no log text or label value', strpos($log, 'LOGSECRET') === false && array_filter($SECRETS, fn($s) => strpos($log, $s) !== false) === []);
unlink($logFile);
$clean = [];
call('GET /status', [], $clean);
call('GET /status', [], $clean);
$e = staxx_access_log_get();
ok('two identical status calls fold into one line with a count', count($e) === 1 && $e[0]['count'] === 2, json_encode($e));
call('GET /status', ['headers' => []], $clean);
call('GET /status?token='.$token, ['headers' => []], $clean);
call('GET /x/'.$token, ['headers' => []], $clean);
ok('refused calls: one line per address per minute', count(staxx_access_log_get()) === 2, json_encode(staxx_access_log_get()));
call('GET /x/'.$token, ['headers' => [], 'ip' => '192.168.1.51'], $clean);
call('GET /status?token='.$token, ['headers' => [], 'ip' => '192.168.1.52'], $clean);
ok('a token typed into an address is never logged', strpos((string)file_get_contents($logFile), $token) === false);
for ($i = 0; $i < 110; $i++) {
  staxx_access_log_add(['time' => $i, 'ip' => '192.168.1.50', 'request' => 'GET /logs/n'.$i, 'result' => 'ok']);
}
$e = staxx_access_log_get();
ok('the log keeps 100 lines, newest first', count($e) === 100 && $e[0]['request'] === 'GET /logs/n109', count($e).' lines');

/* ===== the listener, on a real socket ===== */
// The server's once-a-minute app watch reads the redirected settings too, and
// with the switch on would start a listener of its own: stay clear of the minute.
$sec = (int)date('s');
if ($sec >= 40) sleep(62 - $sec);
$probe = stream_socket_server('tcp://0.0.0.0:0');
$port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
settings(['ACCESS_CALLS' => 'on', 'ACCESS_RESTART' => 'off', 'ACCESS_PORT' => (string)$port]);
function listener() {
  global $listeners, $dir;
  $p = proc_open([staxx_php_bin(), STAXX_ROOT.'/scripts/access-listener'],
                 [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir.'/listener.out', 'a'], 2 => ['file', $dir.'/listener.out', 'a']], $pipes);
  return $listeners[] = $p;
}
/** The exit code once it has stopped, or null if still running after $secs. */
function ended($p, float $secs): ?int {
  $until = microtime(true) + $secs;
  do {
    $s = proc_get_status($p);
    if (!$s['running']) return $s['exitcode'];
    usleep(50000);
  } while (microtime(true) < $until);
  return null;
}

$holder = stream_socket_server('tcp://0.0.0.0:'.$port);
$p = listener();
$code = ended($p, 8);
$why = (string)@file_get_contents($dir.'/run/problem');
ok('port in use: the listener exits and writes the problem file', $code === 1 && strpos($why, 'Port '.$port) === 0 && strpos($why, 'not listening') !== false, var_export($code, true).' '.$why);
if ($holder) fclose($holder);

$p = listener();
for ($i = 0; $i < 60 && !is_file($dir.'/run/listener.pid'); $i++) usleep(100000);
ok('starts, writes its pid and port, clears the old problem', (int)@file_get_contents($dir.'/run/listener.pid') === proc_get_status($p)['pid']
   && (int)@file_get_contents($dir.'/run/port') === $port && !file_exists($dir.'/run/problem'), (string)@file_get_contents($dir.'/listener.out'));

function connect(string $send) {
  global $port;
  $s = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $errstr, 3);
  if ($s) { stream_set_timeout($s, 9); if ($send !== '') @fwrite($s, $send); }
  return $s;
}
function reply(string $send): string {
  $s = connect($send);
  if (!$s) return '';
  $out = (string)@stream_get_contents($s);
  fclose($s);
  return $out;
}
$A = "Authorization: Bearer $token\r\n";
$silent = connect('');
$since  = microtime(true);
$r = reply("GET /status/web HTTP/1.1\r\nHost: x\r\n$A\r\n");
ok('a GET with no Content-Length is answered over the socket', strpos($r, "HTTP/1.1 200 OK\r\n") === 0 && strpos($r, '"name":"web"') !== false, $r);
ok('and answered while another connection says nothing', microtime(true) - $since < 2);
ok('Content-Type and Content-Length match', strpos($r, 'Content-Type: application/json') !== false
   && preg_match('/Content-Length: (\d+)\r\n.*?\r\n\r\n(.*)$/s', $r, $m) === 1 && strlen($m[2]) === (int)$m[1]);
$r = reply("POST /restart/web HTTP/1.1\r\n$A\r\n");
ok('a POST with no body or length is read (Restart is off)', strpos($r, ' 403 ') !== false && strpos($r, 'not-allowed') !== false, $r);
$refused = fn(string $r) => strpos($r, 'HTTP/1.1 403 ') === 0 && strpos($r, '"result":"refused"') !== false;
ok('oversized header is refused', $refused($r = reply("GET /status HTTP/1.1\r\n$A".'X-Pad: '.str_repeat('a', 8400)."\r\n\r\n")), $r);
ok('a header that never ends is refused', $refused($r = reply('GET /status HTTP/1.1'."\r\nX-Pad: ".str_repeat('a', 8400))), $r);
ok('oversized body is refused', $refused($r = reply("POST /restart/web HTTP/1.1\r\n{$A}Content-Length: 4097\r\n\r\n")), $r);
ok('chunked is refused', $refused($r = reply("POST /restart/web HTTP/1.1\r\n{$A}Transfer-Encoding: chunked\r\n\r\n0\r\n\r\n")), $r);
ok('a request that is not HTTP is refused', $refused($r = reply("hello\r\n\r\n")), $r);
$left = $silent ? (string)@stream_get_contents($silent) : 'no connection';
$took = microtime(true) - $since;
ok('the silent connection is dropped after about 5 seconds', $left === '' && $took > 4 && $took < 8, round($took, 1).' s');
if ($silent) fclose($silent);

settings(['ACCESS_CALLS' => 'off', 'ACCESS_PORT' => (string)$port]);
$code = ended($p, 6);
ok('switched off, it stops by itself and removes its files', $code === 0 && !file_exists($dir.'/run/listener.pid') && !file_exists($dir.'/run/port'), var_export($code, true));
ok('and the port is closed', @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $errstr, 1) === false);

echo $fails === 0 ? "\nAll passed.\n" : "\n$fails FAILED.\n";
exit($fails === 0 ? 0 : 1);
