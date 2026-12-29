<?php
/* StaXX — the MCP server (PLAN_266, include/Mcp.php and scripts/access-listener):
 * the protocol in both eras, who may speak, every tool, and the listener's
 * forked children. include/McpGuard.php has a suite of its own (mcp_guard).
 *
 * Copyright 2026, StaXX contributors. GPL-2.0.
 *
 * Runs ON THE SERVER, through tests/server/run-with-store.sh:
 *
 *     pscp tests/server/run-with-store.sh tests/server/mcp.php root@<box>:/tmp/
 *     plink … 'bash /tmp/run-with-store.sh /tmp/staxx-mcp-store /tmp/mcp.php'
 *
 * Nothing real is changed: the containers StaXX lists and reads logs from are a
 * stub's, and the boot-start file, boot copy, update state and pid files are
 * under /tmp. `docker compose config` is real. No stack is ever started:
 * run_stack is driven only into its refusals. remove_stack runs StaXX's own
 * Remove on stacks named zz-mcp-*, which have never had a container.
 *
 * Every tool call goes over the listener's socket, so each runs in a fresh child
 * as it does for real.
 */

$dir = '/tmp/staxx-mcp-test';
foreach (['STAXX_ACCESS_DIR' => $dir.'/run', 'STAXX_DOCKER_BIN' => $dir.'/docker', 'STAXX_ACCESS_PROC' => $dir.'/proc',
          'STAXX_AUTOSTART_FILE' => $dir.'/autostart', 'STAXX_BOOT_COPY_ROOT' => $dir.'/bootcopy',
          'STAXX_UPDATE_STATE' => $dir.'/updates.json', 'STAXX_MCP_CHILD_SECS' => '7',
          'STAXX_MCP_PER_MINUTE' => '1000'] as $k => $v) {
  putenv($k.'='.$v);
}
require_once '/usr/local/emhttp/plugins/staxx/include/Mcp.php';

$store = staxx_store_root();
if (strncmp($store, '/tmp/', 5) !== 0 || strpos($store, '..') !== false) {
  fwrite(STDERR, "refusing: the store is not under /tmp; run this through run-with-store.sh\n");
  exit(2);
}
if (!function_exists('pcntl_fork')) echo "note: no pcntl here, so the checks on children will fail\n";

$listener = null;
function cleanup(): void {
  global $listener, $dir, $store;
  if (is_resource($listener)) { if (proc_get_status($listener)['running']) proc_terminate($listener, 9); proc_close($listener); }
  foreach (['staxx.cfg', 'access-token.json', 'mcp-token.json'] as $f) @unlink($store.'/config/'.$f);
  @exec('rm -rf '.escapeshellarg($dir).' '.escapeshellarg($store.'/stacks').' '.escapeshellarg($store.'/archives'));
}
register_shutdown_function('cleanup');
if (function_exists('pcntl_signal')) {
  pcntl_async_signals(true);
  foreach ([SIGINT, SIGTERM, SIGHUP] as $sig) pcntl_signal($sig, function () { exit(130); });
}

$fails = 0;
function ok(string $what, bool $pass, string $note = ''): void {
  global $fails;
  if (!$pass) $fails++;
  printf("%-6s %s%s\n", $pass ? 'ok' : 'FAIL', $what, (!$pass && $note !== '') ? '  ('.substr($note, 0, 400).')' : '');
}

/* ===== fixtures ===== */
@exec('rm -rf '.escapeshellarg($dir).' '.escapeshellarg($store.'/stacks'));
mkdir($dir.'/run', 0700, true);
mkdir($dir.'/proc/1', 0755, true);
mkdir($dir.'/bootcopy', 0755, true);
@mkdir($store.'/config', 0755, true);
@mkdir($store.'/stacks', 0755, true);
touch($dir.'/autostart');

$probe = stream_socket_server('tcp://0.0.0.0:0');
$port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);

function settings(array $o = []): void {
  global $store, $port;
  $text = '';
  foreach ($o + ['ACCESS_CALLS' => 'on', 'MCP_CALLS' => 'on', 'MCP_LOOK' => 'on', 'MCP_RUN' => 'on', 'MCP_CHANGE' => 'on',
                 'ACCESS_PORT' => (string)$port] as $k => $v) $text .= $k.'="'.$v."\"\n";
  file_put_contents($store.'/config/'.STAXX_PLUGIN.'.cfg', $text);
}
settings();

$ID = str_repeat('a1', 32);
file_put_contents($dir.'/ps.txt', $ID."\n");
file_put_contents($dir.'/inspect.txt', implode("\t", [$ID, '/zzmcp-web', 'running', 'healthy', 0, gmdate('Y-m-d\TH:i:s\Z', time() - 100),
  'alpine:3', 'bridge', json_encode(['org.opencontainers.image.version' => '1.2.3'])])."\n");
file_put_contents($dir.'/logs.txt', "2026-01-01T00:00:00Z a log line\n");
// `logs` can be made to hang, to stand for a tool that never comes back.
file_put_contents($dir.'/docker', "#!/bin/sh\nd=".escapeshellarg($dir)."\ncase \"\$1\" in\n"
  ."  ps) cat \$d/ps.txt ;;\n  inspect) cat \$d/inspect.txt ;;\n  logs) [ -e \$d/hang ] && sleep 9; cat \$d/logs.txt ;;\nesac\nexit 0\n");
chmod($dir.'/docker', 0755);

$SECRETS = ['COMPOSESECRET-hunter2', 'ENVSECRET-swordfish', 'MULTILINESECRETzz', 'VERSIONSECRET-old'];
$WEB = <<<YAML
# A comment that must survive.
services:
  web:
    image: alpine:3   # trailing comment
    environment:
      DB_PASSWORD: COMPOSESECRET-hunter2
      GREETING:    'hello'
    volumes:
      - \${MCP_SRC:-./data}:/data
x-unraid:
  overview: "Test stack"

YAML;
$ENV = "# kept\nAPI_KEY=ENVSECRET-swordfish\nPEM=\"line one\nMULTILINESECRETzz=\nlast\"\nPLAIN=1\n";
function stack(string $name, string $compose, ?string $env = null): void {
  global $store;
  @mkdir($store.'/stacks/'.$name, 0755, true);
  file_put_contents($store.'/stacks/'.$name.'/compose.yaml', $compose);
  if ($env !== null) file_put_contents($store.'/stacks/'.$name.'/.env', $env);
}
function onDisk(string $name, string $file = 'compose.yaml'): string {
  global $store;
  clearstatcache();
  return (string)@file_get_contents($store.'/stacks/'.$name.'/'.$file);
}
stack('zz-mcp-web', str_replace('COMPOSESECRET-hunter2', 'VERSIONSECRET-old', $WEB), $ENV);
$err = '';
staxx_save_stack('zz-mcp-web', $WEB, $err);
ok('fixture saved', $err === '' && onDisk('zz-mcp-web') === $WEB, $err);
$PRIV = "services:\n  app:\n    image: alpine:3\n    privileged: true\n    labels:\n      a: one\n";
stack('zz-mcp-priv', $PRIV);
stack('zz-mcp-review', "services:\n  app:\n    image: alpine:3\n");
file_put_contents($store.'/stacks/zz-mcp-review/'.STAXX_REVIEW_FILE, "review me\n");
stack('StaXXCrypt', "services:\n  app:\n    image: alpine:3\n");
// A version with something risky in it, as a person once saved it.
stack('zz-mcp-was', $PRIV);
staxx_record_seed('zz-mcp-was', $err);
staxx_save_stack('zz-mcp-was', "services:\n  app:\n    image: alpine:3\n", $err);

$calls = staxx_access_token_make('calls');
$mcp   = staxx_access_token_make('mcp');
ok('two tokens, different, each 64 hex and mode 0600', $calls !== $mcp && preg_match('/^[0-9a-f]{64}$/', $mcp) === 1
   && staxx_access_token('mcp') === $mcp && staxx_access_token() === $calls && (fileperms($store.'/config/mcp-token.json') & 0777) === 0600);

/* ===== the protocol ===== */
/** A request as the listener builds it. */
function request(array $body, array $headers = [], string $method = 'POST'): array {
  global $mcp;
  return ['method' => $method, 'path' => '/mcp', 'headers' => $headers + ['authorization' => 'Bearer '.$mcp],
          'body' => json_encode($body), 'ip' => '192.168.1.50'];
}
function modern(string $method, array $params = [], array $headers = [], $id = 1, string $version = STAXX_MCP_MODERN): array {
  $params['_meta'] = ['io.modelcontextprotocol/protocolVersion' => $version,
                      'io.modelcontextprotocol/clientCapabilities' => new stdClass];
  $h = ['mcp-protocol-version' => $version, 'mcp-method' => $method];
  if ($method === 'tools/call') $h['mcp-name'] = (string)($params['name'] ?? '');
  $headers += $h;
  return request(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params],
                 array_filter($headers, fn($v) => $v !== null));
}
function respond(array $req): array {
  $r = staxx_mcp_respond($req);
  return [$r['status'], json_decode($r['body'], true) ?: [], $r['body']];
}
function is_error(array $got, int $status, int $code): bool {
  return $got[0] === $status && ($got[1]['error']['code'] ?? 0) === $code;
}

$g = respond(modern('server/discover'));
$res = $g[1]['result'] ?? [];
ok('discover: complete, versions, tools, cache hints', $g[0] === 200 && ($res['resultType'] ?? '') === 'complete'
   && in_array(STAXX_MCP_MODERN, $res['supportedVersions'] ?? [], true) && strpos($g[2], '"tools":{}') !== false
   && ($res['ttlMs'] ?? 0) === 60000 && ($res['cacheScope'] ?? '') === 'private', $g[2]);
$g = respond(modern('tools/list'));
$names = array_column($g[1]['result']['tools'] ?? [], 'name');
ok('tools/list: all 22 tools in the table\'s order', $names === array_keys(staxx_mcp_tools()) && count($names) === 22, implode(',', $names));
ok('every schema is closed, every tool annotated', array_filter($g[1]['result']['tools'], fn($t) => ($t['inputSchema']['additionalProperties'] ?? true) !== false
   || !isset($t['annotations']['readOnlyHint'], $t['annotations']['destructiveHint'], $t['annotations']['idempotentHint'])) === []);
ok('a tool with no arguments has an object of properties', strpos($g[2], '"properties":[]') === false);

ok('no version header', is_error(respond(modern('tools/list', [], ['mcp-protocol-version' => null])), 400, -32020));
ok('no Mcp-Method', is_error(respond(modern('tools/list', [], ['mcp-method' => null])), 400, -32020));
ok('wrong Mcp-Method', is_error(respond(modern('tools/list', [], ['mcp-method' => 'tools/call'])), 400, -32020));
$call = ['name' => 'no_such_tool', 'arguments' => new stdClass];
ok('no Mcp-Name on a call', is_error(respond(modern('tools/call', $call, ['mcp-name' => null])), 400, -32020));
ok('wrong Mcp-Name', is_error(respond(modern('tools/call', $call, ['mcp-name' => 'other'])), 400, -32020));
ok('Mcp-Name in Base64 is read (then the tool is unknown)', is_error(respond(modern('tools/call', $call, ['mcp-name' => '=?base64?'.base64_encode('no_such_tool').'?='])), 200, -32602));
ok('header and body versions differ', is_error(respond(modern('tools/list', [], ['mcp-protocol-version' => '2099-01-01'])), 400, -32020));
$g = respond(modern('tools/list', [], [], 1, '1900-01-01'));
ok('unknown version: -32022 with supported and requested', is_error($g, 400, -32022) && ($g[1]['error']['data']['requested'] ?? '') === '1900-01-01'
   && in_array(STAXX_MCP_MODERN, $g[1]['error']['data']['supported'] ?? [], true), $g[2]);
ok('no _meta fields: -32602', is_error(respond(request(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'],
   ['mcp-protocol-version' => STAXX_MCP_MODERN, 'mcp-method' => 'tools/list'])), 400, -32602));
ok('unknown method: 404 -32601', is_error(respond(modern('resources/list')), 404, -32601));

$legacy = fn(string $method, array $params = [], array $headers = []) =>
  respond(request(['jsonrpc' => '2.0', 'id' => 'a', 'method' => $method, 'params' => $params ?: new stdClass], $headers));
foreach (['2025-11-25', '2025-06-18', '2025-03-26'] as $v) {
  $g = $legacy('initialize', ['protocolVersion' => $v, 'capabilities' => new stdClass]);
  ok('initialize '.$v, $g[0] === 200 && ($g[1]['result']['protocolVersion'] ?? '') === $v && $g[1]['id'] === 'a' && !isset($g[1]['result']['resultType']), $g[2]);
}
ok('initialize with a version unknown here answers the newest older one', ($legacy('initialize', ['protocolVersion' => '2024-01-01'])[1]['result']['protocolVersion'] ?? '') === '2025-11-25');
$g = respond(request(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
ok('a notification: 202, empty', $g[0] === 202 && $g[2] === '', $g[2]);
$g = $legacy('ping');
ok('ping answers an empty object', $g[0] === 200 && strpos($g[2], '"result":{}') !== false, $g[2]);
ok('legacy tools/list with and without a version header', count($legacy('tools/list')[1]['result']['tools'] ?? []) === 22
   && count($legacy('tools/list', [], ['mcp-protocol-version' => '2025-06-18'])[1]['result']['tools'] ?? []) === 22);
ok('legacy unknown method: -32601', is_error($legacy('prompts/list'), 200, -32601));
ok('not JSON: -32700', is_error(respond(['body' => '{', 'headers' => []]), 400, -32700));
ok('a batch: -32600', is_error(respond(['body' => '[{"jsonrpc":"2.0","id":1,"method":"ping"}]', 'headers' => []]), 400, -32600));

/* ===== who may speak ===== */
function gate(array $req, array &$rt = []): ?array { return staxx_mcp_gate($req, $rt); }
$ping = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'];
ok('the right token passes', gate(request($ping)) === null);
$refusal = staxx_access_response(403, ['result' => 'refused', 'message' => 'That call was refused.']);
ok('no token, a wrong one and the webhook token are refused alike',
   gate(request($ping, ['authorization' => ''])) === $refusal && gate(request($ping, ['authorization' => 'Bearer no'])) === $refusal
   && gate(request($ping, ['authorization' => 'Bearer '.$calls])) === $refusal);
ok('a public address and a proxy header are refused', gate(['ip' => '8.8.8.8'] + request($ping)) === $refusal
   && gate(request($ping, ['x-forwarded-for' => '192.168.1.2'])) === $refusal);
ok('Origin: 403', (gate(request($ping, ['origin' => 'http://x']))['status'] ?? 0) === 403);
ok('Origin with a wrong token gets only the plain refusal', gate(request($ping, ['origin' => 'http://x', 'authorization' => 'no'])) === $refusal);
ok('GET and DELETE: 405', (gate(request($ping, [], 'GET'))['status'] ?? 0) === 405 && (gate(request($ping, [], 'DELETE'))['status'] ?? 0) === 405);
putenv('STAXX_MCP_PER_MINUTE=60');
$rt = ['counters' => ['mcp' => array_fill(0, 60, time())], 'strangers' => [], 'own' => [], 'ownAt' => time()];
$g = gate(request($ping), $rt);
ok('the 61st call in a minute: 429 with Retry-After', ($g['status'] ?? 0) === 429 && (int)($g['headers']['Retry-After'] ?? 0) > 0);
putenv('STAXX_MCP_PER_MINUTE=1000');
settings(['MCP_CALLS' => 'off']);
ok('switched off: the right token gets the plain refusal', gate(request($ping)) === $refusal);
settings();

/* ===== over the socket ===== */
$listener = proc_open([staxx_php_bin(), STAXX_ROOT.'/scripts/access-listener'],
                      [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir.'/listener.out', 'a'], 2 => ['file', $dir.'/listener.out', 'a']], $pipes);
for ($i = 0; $i < 60 && !is_file($dir.'/run/listener.pid'); $i++) usleep(100000);
ok('the listener starts', is_file($dir.'/run/listener.pid'), (string)@file_get_contents($dir.'/listener.out'));

function open_call(string $head, string $body = '') {
  global $port;
  $s = @stream_socket_client('tcp://127.0.0.1:'.$port, $errno, $errstr, 3);
  if ($s) { stream_set_timeout($s, 20); fwrite($s, $head.'Content-Length: '.strlen($body)."\r\n\r\n".$body); }
  return $s;
}
function read_call($s): array {
  $raw = $s ? (string)stream_get_contents($s) : '';
  if ($s) fclose($s);
  $status = (int)substr($raw, 9, 3);
  $body = (string)substr($raw, (int)strpos($raw, "\r\n\r\n") + 4);
  return [$status, json_decode($body, true) ?: [], $raw];
}
$EVERY = '';   // every answer a tool gave, searched for secrets at the end
function start_tool(string $name, array $args = []) {
  global $mcp;
  return open_call("POST /mcp HTTP/1.1\r\nAuthorization: Bearer $mcp\r\n",
                   json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $args ?: new stdClass]]));
}
/** @return array{0:bool,1:array,2:string} failed, structured result, sentence */
function finish_tool($s, bool $keep = true): array {
  global $EVERY;
  $got = read_call($s);
  if ($keep) $EVERY .= $got[2];
  $r = $got[1]['result'] ?? [];
  return [($r['isError'] ?? true) === true, $r['structuredContent'] ?? [], (string)($r['content'][0]['text'] ?? $got[2])];
}
function tool(string $name, array $args = []): array { return finish_tool(start_tool($name, $args)); }
function good(string $label, array $got): array { ok($label, !$got[0], $got[2]); return $got[1]; }
function bad(string $label, array $got, string $says = ''): void { ok($label, $got[0] && ($says === '' || strpos($got[2], $says) !== false), $got[2]); }

$r = read_call(open_call("GET /mcp HTTP/1.1\r\nAuthorization: Bearer $mcp\r\n"));
ok('GET over the socket: 405', $r[0] === 405, $r[2]);
$r = read_call(open_call("POST /mcp HTTP/1.1\r\nAuthorization: Bearer $mcp\r\n",
  json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat('a', 100000)]])));
ok('a 100 KB body is read on /mcp', $r[0] === 200, substr($r[2], 0, 200));
$r = read_call(open_call("POST /mcp HTTP/1.1\r\nAuthorization: Bearer $mcp\r\n", str_repeat('a', STAXX_MCP_BODY_MAX + 1)));
ok('over 256 KB is not', $r[0] !== 200, substr($r[2], 0, 200));
$r = read_call(open_call("GET /status HTTP/1.1\r\nAuthorization: Bearer $mcp\r\n"));
ok('the assistant token does nothing on /status', $r[0] === 403, $r[2]);
settings(['ACCESS_CALLS' => 'off']);
$r = read_call(open_call("GET /status HTTP/1.1\r\nAuthorization: Bearer $calls\r\n"));
ok('webhooks off, assistants on: /status is refused', $r[0] === 403 && ($r[1]['result'] ?? '') === 'refused', $r[2]);

/* ===== ticks ===== */
settings(['MCP_RUN' => 'off', 'MCP_CHANGE' => 'off']);
$r = read_call(open_call("POST /mcp HTTP/1.1\r\nAuthorization: Bearer $mcp\r\n", '{"jsonrpc":"2.0","id":1,"method":"tools/list"}'));
$names = array_column($r[1]['result']['tools'] ?? [], 'name');
ok('only the Look tools are listed', count($names) === 11 && !in_array('create_stack', $names, true) && !in_array('run_stack', $names, true), implode(',', $names));
bad('run_stack is refused when its tick is off', tool('run_stack', ['stack' => 'zz-mcp-web', 'action' => 'stop']), 'turned off');
bad('create_stack too', tool('create_stack', ['name' => 'zz-mcp-no', 'compose' => "services:\n  a:\n    image: alpine:3\n"]), 'turned off');
settings(['MCP_LOOK' => 'off']);
bad('a Look tool with its tick off', tool('list_stacks'), 'turned off');
settings();
ok('nothing was made', !is_dir($store.'/stacks/zz-mcp-no'));

/* ===== look ===== */
$d = good('list_stacks', tool('list_stacks'));
$by = array_column($d['stacks'] ?? [], null, 'name');
ok('list_stacks names the stacks and their apps', isset($by['zz-mcp-web'], $by['zz-mcp-priv']) && ($by['zz-mcp-web']['apps'][0]['app'] ?? '') === 'web'
   && ($by['zz-mcp-review']['needsReview'] ?? false) === true, json_encode($by));
bad('an argument that is not in the schema', tool('list_stacks', ['x' => 1]), 'no "x"');
$d = good('read_stack', tool('read_stack', ['stack' => 'zz-mcp-web']));
$text = (string)($d['compose']['text'] ?? '');
ok('read_stack hides the password and keeps the rest', $text === str_replace('COMPOSESECRET-hunter2', STAXX_MCP_HIDDEN, $WEB), $text);
ok('read_stack gives .env names only, a multi-line value being one', ($d['envNames'] ?? []) === ['API_KEY', 'PEM', 'PLAIN'], json_encode($d['envNames'] ?? null));
ok('read_stack carries the x-unraid guide', strpos((string)($d['keysGuide'] ?? ''), 'webhooks') !== false);
bad('read_stack of nothing', tool('read_stack', ['stack' => 'zz-mcp-nothing']));
bad('read_stack with a path out', tool('read_stack', ['stack' => '../config']));
bad('read_stack with no stack', tool('read_stack'), '"stack"');
$d = good('read_logs', tool('read_logs', ['container' => 'zzmcp-web', 'lines' => 5]));
ok('read_logs returns the line', strpos((string)($d['text'] ?? ''), 'a log line') !== false, json_encode($d));
bad('read_logs, unknown container', tool('read_logs', ['container' => 'nobody']));
bad('read_logs, too many lines', tool('read_logs', ['container' => 'zzmcp-web', 'lines' => 1001]));
bad('read_logs, lines as text', tool('read_logs', ['container' => 'zzmcp-web', 'lines' => '5']), 'whole number');
bad('read_logs of StaXX\'s helper', tool('read_logs', ['container' => 'staxxcrypt']), 'helper');
$d = good('server_facts', tool('server_facts'));
ok('server_facts: ports, networks, app data, PUID', isset($d['portsInUse']['tcp'], $d['networks'], $d['appData']) && ($d['PUID'] ?? 0) === 99, json_encode($d));
if (is_file(STAXX_CA_INDEX)) {
  $d = good('search_apps', tool('search_apps', ['query' => 'nginx']));
  if (!empty($d['apps'])) good('read_app', tool('read_app', ['app' => $d['apps'][0]['i']]));
  bad('read_app, no such number', tool('read_app', ['app' => 99999999]));
} else {
  echo "skip   search_apps and read_app: no catalogue has been built here\n";
}
bad('search_apps with no query', tool('search_apps'), '"query"');
bad('image_facts, a shell-shaped name', tool('image_facts', ['image' => 'a; id']), 'image reference');
$local = trim((string)strtok(staxx_sh('docker image ls --format "{{.Repository}}:{{.Tag}}" | grep -v "<none>"', 10), "\n"));
if ($local !== '') good('image_facts of a local image', tool('image_facts', ['image' => $local]));
$d = good('check_compose, valid', tool('check_compose', ['compose' => "services:\n  a:\n    image: alpine:3\n"]));
ok('  and it says so', ($d['valid'] ?? false) === true && ($d['accepted'] ?? false) === true, json_encode($d));
$d = good('check_compose, invalid', tool('check_compose', ['compose' => "services:\n  a:\n    nonsense: true\n"]));
ok('  and it says so', ($d['valid'] ?? true) === false, json_encode($d));
$d = good('check_compose, risky', tool('check_compose', ['compose' => $PRIV]));
ok('  valid but not accepted', ($d['valid'] ?? false) === true && ($d['accepted'] ?? true) === false, json_encode($d));
$d = good('check_compose naming a file outside', tool('check_compose', ['compose' => "include:\n  - /boot/config/plugins/staxx/staxx.cfg\nservices: {}\n"]));
ok('  refused before Compose reads it', ($d['valid'] ?? true) === false && strpos((string)($d['problem'] ?? ''), 'include') !== false, json_encode($d));
$d = good('list_versions', tool('list_versions', ['stack' => 'zz-mcp-web']));
$oldest = $d['versions'] ? min(array_column($d['versions'], 'n')) : 0;
$d = good('read_version', tool('read_version', ['stack' => 'zz-mcp-web', 'n' => $oldest]));
ok('read_version hides secrets', strpos((string)($d['text'] ?? ''), STAXX_MCP_HIDDEN) !== false, json_encode($d));
bad('read_version, no such version', tool('read_version', ['stack' => 'zz-mcp-web', 'n' => 999]));
@mkdir(STAXX_JOB_DIR, 0755, true);
$job = bin2hex(random_bytes(8));
file_put_contents(STAXX_JOB_DIR.'/'.$job.'.log', str_repeat('x', 9000)."\nlast words\n".STAXX_JOB_END." 3\n");
$d = good('job_result', tool('job_result', ['job' => $job]));
ok('job_result: finished, exit, the last 4000 characters', ($d['finished'] ?? false) === true && ($d['exit'] ?? 0) === 3
   && strlen((string)($d['output'] ?? '')) <= 4000 && strpos((string)($d['output'] ?? ''), 'last words') !== false, json_encode($d));
@unlink(STAXX_JOB_DIR.'/'.$job.'.log');
bad('job_result, no such job', tool('job_result', ['job' => '0000000000000000']));
bad('job_result, a path', tool('job_result', ['job' => '../../etc/passwd']));

/* ===== run ===== */
bad('run_stack start on a stack to review', tool('run_stack', ['stack' => 'zz-mcp-review', 'action' => 'start']), 'reviewed');
bad('run_stack update on it too', tool('run_stack', ['stack' => 'zz-mcp-review', 'action' => 'update']), 'reviewed');
bad('run_stack, an action that is not offered', tool('run_stack', ['stack' => 'zz-mcp-web', 'action' => 'down']), 'one of');
bad('run_stack, no such app', tool('run_stack', ['stack' => 'zz-mcp-web', 'action' => 'update', 'app' => 'nobody']));
bad('run_stack on StaXX\'s helper', tool('run_stack', ['stack' => 'StaXXCrypt', 'action' => 'stop']), 'helper');
$d = good('check_updates, a scope holding nothing', tool('check_updates', ['stack' => 'zz-mcp-nothing']));
ok('  returns a job', preg_match('/^[0-9a-f]{16}$/', (string)($d['job'] ?? '')) === 1, json_encode($d));
bad('check_updates, a bad scope', tool('check_updates', ['stack' => '../x']));

/* ===== edit ===== */
$edit = fn(string $stack, array $pairs, string $file = 'compose') => tool('edit_stack',
  ['stack' => $stack, 'file' => $file, 'edits' => array_map(fn($p) => ['old_text' => $p[0], 'new_text' => $p[1]], $pairs)]);
good('edit_stack', $edit('zz-mcp-web', [["'hello'", "'goodbye'"], ['goodbye', 'bonjour']]));
$want = str_replace("'hello'", "'bonjour'", $WEB);
ok('edits apply in order and every other byte is kept', onDisk('zz-mcp-web') === $want, onDisk('zz-mcp-web'));
$d = tool('list_versions', ['stack' => 'zz-mcp-web'])[1];
$newest = $d['versions'][0] ?? [];
ok('the version is labelled as an assistant\'s', ($newest['label'] ?? '') === STAXX_RECORD_ASSISTANT, json_encode($d));
ok('  and only that one', count(array_filter(array_column($d['versions'], 'label'), fn($l) => $l === STAXX_RECORD_ASSISTANT)) === 1, json_encode($d));
bad('old_text that is not there', $edit('zz-mcp-web', [['absent', 'x']]), 'not in the file');
bad('old_text there more than once', $edit('zz-mcp-web', [['comment', 'x']]), 'more than once');
bad('all or nothing', $edit('zz-mcp-web', [["'bonjour'", "'x'"], ['absent', 'y']]));
bad('an edit holding [hidden]', $edit('zz-mcp-web', [['DB_PASSWORD: '.STAXX_MCP_HIDDEN, 'DB_PASSWORD: x']]), STAXX_MCP_HIDDEN);
bad('a file Compose cannot read', $edit('zz-mcp-web', [['image: alpine:3', 'nonsense: 1']]));
bad('no override to edit', $edit('zz-mcp-web', [['a', 'b']], 'override'), 'no override');
bad('edit adding privileged', $edit('zz-mcp-web', [["    environment:\n", "    privileged: true\n    environment:\n"]]), 'privileged');
bad('edit adding an env_file outside', $edit('zz-mcp-web', [["    environment:\n", "    env_file: /boot/config/plugins/staxx/staxx.cfg\n    environment:\n"]]), 'env_file');
bad('edit_stack on StaXX\'s helper', $edit('StaXXCrypt', [['alpine:3', 'alpine:4']]), 'helper');
ok('none of those changed the file', onDisk('zz-mcp-web') === $want);
good('a setting a person put there does not block another edit', $edit('zz-mcp-priv', [['a: one', 'a: two']]));
stack('zz-mcp-outside', "services:\n  app:\n    image: alpine:3\n    env_file: /tmp/staxx-mcp-test/logs.txt.env\n    labels:\n      a: one\n");
file_put_contents($dir.'/logs.txt.env', "A=1\n");
good('nor does an outside file a person named', $edit('zz-mcp-outside', [['a: one', 'a: two']]));
bad('but another one cannot be added', $edit('zz-mcp-outside', [["    labels:\n", "    label_file: /etc/hostname\n    labels:\n"]]));
$one = start_tool('edit_stack', ['stack' => 'zz-mcp-priv', 'file' => 'compose', 'edits' => [['old_text' => 'a: two', 'new_text' => 'a: three']]]);
$two = start_tool('edit_stack', ['stack' => 'zz-mcp-priv', 'file' => 'compose', 'edits' => [['old_text' => "alpine:3\n", 'new_text' => "alpine:3.20\n"]]]);
good('two changes at once: the first', finish_tool($one));
good('  and the second', finish_tool($two));
ok('  and both landed', strpos(onDisk('zz-mcp-priv'), 'a: three') !== false && strpos(onDisk('zz-mcp-priv'), 'alpine:3.20') !== false, onDisk('zz-mcp-priv'));

/* ===== .env ===== */
good('set_env_value, new', tool('set_env_value', ['stack' => 'zz-mcp-web', 'name' => 'ADDED', 'value' => 'two words']));
ok('  appended, the rest untouched', onDisk('zz-mcp-web', '.env') === $ENV."ADDED='two words'\n", onDisk('zz-mcp-web', '.env'));
good('set_env_value, replace a multi-line value', tool('set_env_value', ['stack' => 'zz-mcp-web', 'name' => 'PEM', 'value' => 'short']));
good('set_env_value, remove', tool('set_env_value', ['stack' => 'zz-mcp-web', 'name' => 'ADDED']));
$envNow = "# kept\nAPI_KEY=ENVSECRET-swordfish\nPEM=short\nPLAIN=1\n";
ok('  exactly the expected file', onDisk('zz-mcp-web', '.env') === $envNow, onDisk('zz-mcp-web', '.env'));
bad('a value that points a mount at the system', tool('set_env_value', ['stack' => 'zz-mcp-web', 'name' => 'MCP_SRC', 'value' => '/etc']), 'outside /mnt');
bad('a bad name', tool('set_env_value', ['stack' => 'zz-mcp-web', 'name' => 'A B', 'value' => '1']));
bad('a value of two lines', tool('set_env_value', ['stack' => 'zz-mcp-web', 'name' => 'A', 'value' => "1\nB=2"]), 'one line');
bad('removing what is not there', tool('set_env_value', ['stack' => 'zz-mcp-web', 'name' => 'NOPE']));
ok('.env unchanged by the refusals', onDisk('zz-mcp-web', '.env') === $envNow);

/* ===== a new value is what gets checked ===== */
foreach (['plain' => '${DIR}:/d', 'default' => '${DIR:-./data}:/d', 'override' => ''] as $how => $mount) {
  $n = 'zz-mcp-dir-'.$how;
  $base = "services:\n  app:\n    image: alpine:3\n";
  stack($n, $base.($mount !== '' ? "    volumes:\n      - \"$mount\"\n" : ''), "DIR=/mnt/user/data\n");
  if ($mount === '') file_put_contents($store.'/stacks/'.$n.'/compose.override.yaml', "services:\n  app:\n    volumes:\n      - \"\${DIR}:/d\"\n");
  bad('DIR=/etc is refused, '.$how, tool('set_env_value', ['stack' => $n, 'name' => 'DIR', 'value' => '/etc']), 'outside /mnt');
  ok('  and .env is byte for byte as it was', onDisk($n, '.env') === "DIR=/mnt/user/data\n", onDisk($n, '.env'));
  good('  a harmless value is saved', tool('set_env_value', ['stack' => $n, 'name' => 'DIR', 'value' => '/mnt/user/other']));
}
bad('a name the server already sets', tool('set_env_value', ['stack' => 'zz-mcp-dir-plain', 'name' => 'PATH', 'value' => '/mnt/user/x']), 'already set');

/* ===== an app that already reaches the server ===== */
$REACH = "services:\n  app:\n    image: alpine:3\n    privileged: true\n    env_file: app.env\n"
       ."    labels:\n      a: one\n  side:\n    image: alpine:3\n    labels:\n      b: \${SIDE:-one}\n";
stack('zz-mcp-reach', $REACH, "SIDE=one\n");
file_put_contents($store.'/stacks/zz-mcp-reach/app.env', "A=1\n");
bad('what runs in it may not be changed', $edit('zz-mcp-reach', [["image: alpine:3\n    privileged", "image: busybox:1\n    privileged"]]), 'can already reach the server');
bad('nor what it is told to run', $edit('zz-mcp-reach', [["    env_file: app.env\n", "    env_file: app.env\n    command: sh\n"]]), 'can already reach the server');
ok('  and the file is as it was', onDisk('zz-mcp-reach') === $REACH);
good('the app beside it may be changed', $edit('zz-mcp-reach', [['b: ${SIDE:-one}', 'c: ${SIDE:-one}']]));
bad('.env is refused while such an app reads a file', tool('set_env_value', ['stack' => 'zz-mcp-reach', 'name' => 'SIDE', 'value' => 'two']), 'takes its settings from a file');
ok('  and .env is as it was', onDisk('zz-mcp-reach', '.env') === "SIDE=one\n");
stack('zz-mcp-steer', "services:\n  app:\n    image: alpine:3\n    env_file: \${WHERE:-/tmp/staxx-mcp-test/logs.txt.env}\n", "PLAIN=1\n");
bad('a value cannot steer a file a person named with a variable', tool('set_env_value', ['stack' => 'zz-mcp-steer', 'name' => 'WHERE', 'value' => 'x.env']), 'outside');

/* ===== restore ===== */
good('restore_version', tool('restore_version', ['stack' => 'zz-mcp-web', 'n' => $newest['n'] - 1]));
ok('  the file is back, byte for byte', onDisk('zz-mcp-web') === $WEB, onDisk('zz-mcp-web'));
bad('restoring what is already there', tool('restore_version', ['stack' => 'zz-mcp-web', 'n' => $newest['n'] - 1]), 'already');
$was = tool('list_versions', ['stack' => 'zz-mcp-was'])[1]['versions'] ?? [];
bad('restore_version adding privileged', tool('restore_version', ['stack' => 'zz-mcp-was', 'n' => $was ? min(array_column($was, 'n')) : 0]), 'privileged');
ok('  and nothing changed', strpos(onDisk('zz-mcp-was'), 'privileged') === false);

/* ===== create, folders, move, rename, boot, remove ===== */
$NEW = "# mine\nservices:\n  a:\n    image: alpine:3\n    environment:\n      NEEDED: REPLACE-ME\n";
bad('create_stack with privileged', tool('create_stack', ['name' => 'zz-mcp-bad', 'compose' => $PRIV]), 'privileged');
bad('create_stack mounting the system', tool('create_stack', ['name' => 'zz-mcp-bad', 'compose' => "services:\n  a:\n    image: alpine:3\n    volumes:\n      - /:/host\n"]));
bad('create_stack Compose cannot read', tool('create_stack', ['name' => 'zz-mcp-bad', 'compose' => "services: [\n"]));
bad('create_stack, a bad name', tool('create_stack', ['name' => '../x', 'compose' => $NEW]));
bad('create_stack, a name in use', tool('create_stack', ['name' => 'zz-mcp-web', 'compose' => $NEW]), 'already exists');
bad('create_stack in a folder that is not there', tool('create_stack', ['name' => 'zz-mcp-new', 'folder' => 'zzNone', 'compose' => $NEW]), 'no folder');
ok('  none of them left anything behind', !is_dir($store.'/stacks/zz-mcp-bad') && !is_dir($store.'/stacks/zz-mcp-new') && onDisk('zz-mcp-web') === $WEB);
good('create_folder', tool('create_folder', ['name' => 'zzFolder']));
bad('create_folder twice', tool('create_folder', ['name' => 'zzFolder']), 'already');
$d = good('create_stack, asking to start a file with a blank left', tool('create_stack', ['name' => 'zz-mcp-new', 'folder' => 'zzFolder', 'compose' => $NEW, 'start' => true]));
ok('  saved as given, and says why it did not start', onDisk('zzFolder/zz-mcp-new') === $NEW && !isset($d['job']) && strpos((string)($d['message'] ?? ''), 'filling in') !== false, json_encode($d));
$d = good('move_stack', tool('move_stack', ['stack' => 'zzFolder/zz-mcp-new', 'folder' => '']));
ok('  it moved', ($d['stack'] ?? '') === 'zz-mcp-new' && onDisk('zz-mcp-new') === $NEW);
bad('move_stack to no folder', tool('move_stack', ['stack' => 'zz-mcp-new', 'folder' => 'zzNone']));
good('rename_stack', tool('rename_stack', ['stack' => 'zz-mcp-new', 'name' => 'zz-mcp-renamed']));
ok('  it was renamed', onDisk('zz-mcp-renamed') === $NEW);
bad('rename_stack onto another', tool('rename_stack', ['stack' => 'zz-mcp-renamed', 'name' => 'zz-mcp-web']), 'already');
good('set_start_at_boot', tool('set_start_at_boot', ['stack' => 'zz-mcp-renamed', 'on' => true]));
bad('set_start_at_boot of nothing', tool('set_start_at_boot', ['stack' => 'zz-mcp-nothing', 'on' => true]));
bad('remove_stack without the name twice', tool('remove_stack', ['stack' => 'zz-mcp-renamed', 'confirm' => 'yes']), 'confirm');
bad('remove_stack of StaXX\'s helper', tool('remove_stack', ['stack' => 'StaXXCrypt', 'confirm' => 'StaXXCrypt']), 'helper');
$d = good('remove_stack', tool('remove_stack', ['stack' => 'zz-mcp-renamed', 'confirm' => 'zz-mcp-renamed']));
clearstatcache();
ok('  gone, with a zip in the archive', !is_dir($store.'/stacks/zz-mcp-renamed') && is_file((string)($d['archive'] ?? '')), json_encode($d));

/* ===== nothing secret, and the log ===== */
$log = json_encode(staxx_access_log_get());
ok('no secret in any tool answer', array_filter($SECRETS, fn($s) => strpos($EVERY, $s) !== false) === []);
ok('no secret and no argument in the call log', array_filter(array_merge($SECRETS, ['two words']), fn($s) => strpos($log, $s) !== false) === []);
$rows = array_filter(staxx_access_log_get(), fn($e) => $e['request'] === 'MCP edit_stack' && $e['container'] === 'zz-mcp-web');
ok('tool calls are logged by tool and stack', array_column($rows, 'result') !== [] && in_array('ok', array_column($rows, 'result'), true)
   && in_array('failed', array_column($rows, 'result'), true), $log);
ok('protocol calls are not', array_filter(staxx_access_log_get(), fn($e) => preg_match('/ping|tools\/list|initialize|discover/', $e['request'])) === []);

/* ===== a call that hangs ===== */
touch($dir.'/hang');
$since = microtime(true);
$hung = [];
for ($i = 0; $i < 4; $i++) $hung[] = start_tool('read_logs', ['container' => 'zzmcp-web']);
usleep(500000);
$r = read_call(start_tool('list_versions', ['stack' => 'zz-mcp-web']));
ok('a fifth call while four are busy: 503 with Retry-After', $r[0] === 503 && strpos($r[2], 'Retry-After') !== false, $r[2]);
$r = read_call(open_call("GET /status HTTP/1.1\r\nAuthorization: Bearer no\r\n"));
ok('and the port still answers', $r[0] === 403 && microtime(true) - $since < 3, $r[2]);
$r = read_call($hung[0]);
$took = microtime(true) - $since;
ok('a hung call is ended at its limit and told so', $r[0] !== 200 || ($r[1]['result']['isError'] ?? false), round($took, 1).' s '.$r[2]);
ok('  within the limit', $took < 12, round($took, 1).' s');
foreach (array_slice($hung, 1) as $s) read_call($s);
@unlink($dir.'/hang');
usleep(1500000);
good('its place is free again', tool('list_versions', ['stack' => 'zz-mcp-web']));

/* ===== standing down ===== */
settings(['ACCESS_CALLS' => 'off', 'MCP_CALLS' => 'off']);
$until = microtime(true) + 8;
while (proc_get_status($listener)['running'] && microtime(true) < $until) usleep(100000);
ok('both off: it stops by itself', !proc_get_status($listener)['running'] && !file_exists($dir.'/run/listener.pid'));

echo $fails === 0 ? "\nAll passed.\n" : "\n$fails FAILED.\n";
exit($fails === 0 ? 0 : 1);
