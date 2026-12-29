<?PHP
/* StaXX — incoming calls: another program on the home network reads a
 * container's status or logs, or restarts it, through StaXX's own port
 * (PLAN_265). The port also carries include/Mcp.php (PLAN_266).
 * Copyright 2026, StaXX contributors.
 *
 * One token covers every container; three switches in Settings say what it
 * may do. AI assistants have a switch and a token of their own.
 * scripts/access-listener owns the port and everything it decides is here.
 * staxx_access_decide() is pure, so every refusal can be driven without Docker.
 *
 * The listener runs for weeks, so nothing on its path may trust a per-request
 * memory (staxx_cfg() and the update state are both remembered for ever).
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Defines.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Updates.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Webhooks.php';

if (defined('STAXX_ACCESS_LOADED')) return;
define('STAXX_ACCESS_LOADED', true);

const STAXX_ACCESS_PORT_DEFAULT = 7830;
const STAXX_ACCESS_LIMITS       = ['status' => 60, 'logs' => 6];  // calls a minute, in total
const STAXX_ACCESS_RESTART_GAP  = 3600;
const STAXX_ACCESS_LOG_KEEP     = 100;
const STAXX_ACCESS_TEXT_MAX     = 262144;

/** Pid, port, problem and temporary files. The variable lets a suite move it. */
function staxx_access_dir(): string {
  $d = getenv('STAXX_ACCESS_DIR');
  return ($d !== false && $d !== '') ? $d : '/tmp/staxx/access';
}

function staxx_access_docker(): string {
  $b = getenv('STAXX_DOCKER_BIN');
  return ($b !== false && $b !== '') ? $b : staxx_docker_bin();
}

function staxx_access_env(string $name, int $default): int {
  $v = getenv($name);
  return ($v !== false && ctype_digit($v)) ? (int)$v : $default;
}

/**
 * The settings as the files say right now. null when a data store is chosen
 * but cannot be read, so a caller leaves things as they are.
 *
 * @return array{on:bool,mcp:bool,look:bool,run:bool,change:bool,port:int,status:bool,restart:bool,logs:bool,checks:bool,store:string}|null
 */
function staxx_access_settings(): ?array {
  clearstatcache();
  $flash = @parse_ini_file(STAXX_CFG, false, INI_SCANNER_RAW) ?: [];
  $root  = rtrim(trim((string)($flash['STORE_ROOT'] ?? '')), '/');
  if ($root !== '' && !is_dir($root.'/config')) return null;
  $cfg  = $root === '' ? [] : (@parse_ini_file($root.'/config/'.STAXX_PLUGIN.'.cfg', false, INI_SCANNER_RAW) ?: []);
  $port = (int)($cfg['ACCESS_PORT'] ?? 0);
  return [
    'on'      => $root !== '' && ($cfg['ACCESS_CALLS'] ?? 'off') === 'on',
    'mcp'     => $root !== '' && ($cfg['MCP_CALLS'] ?? 'off') === 'on',
    'look'    => ($cfg['MCP_LOOK'] ?? 'on') === 'on',
    'run'     => ($cfg['MCP_RUN'] ?? 'off') === 'on',
    'change'  => ($cfg['MCP_CHANGE'] ?? 'off') === 'on',
    'port'    => ($port >= 1024 && $port <= 65535) ? $port : STAXX_ACCESS_PORT_DEFAULT,
    'status'  => ($cfg['ACCESS_STATUS'] ?? 'on') === 'on',
    'restart' => ($cfg['ACCESS_RESTART'] ?? 'off') === 'on',
    'logs'    => ($cfg['ACCESS_LOGS'] ?? 'off') === 'on',
    'checks'  => ($cfg['UPDATE_CHECK'] ?? 'daily') !== 'off',
    'store'   => $root,
  ];
}

/* ------------------------------------------------------------------ token -- */

/** 'calls' is the webhooks' token, 'mcp' the AI assistants'. */
function staxx_access_token_file(string $which): string {
  return staxx_webhook_file($which === 'mcp' ? 'mcp-token.json' : 'access-token.json');
}

function staxx_access_token(string $which = 'calls'): string {
  $t = staxx_webhook_load_json(staxx_access_token_file($which))['token'] ?? '';
  return is_string($t) ? $t : '';
}

/** Make or replace a token; '' when it could not be saved. */
function staxx_access_token_make(string $which = 'calls'): string {
  $token = bin2hex(random_bytes(32));
  $ok = staxx_webhook_edit(staxx_access_token_file($which), function (array &$d) use ($token) { $d = ['token' => $token]; });
  return $ok ? $token : '';
}

/** The address programs call, on the server's own LAN address. */
function staxx_access_address(int $port): string {
  $host = staxx_host_ip() ?: (string)gethostname();
  if (strpos($host, ':') !== false) $host = '['.$host.']';
  return 'http://'.$host.':'.$port;
}

/* ------------------------------------------------------------- containers -- */

/**
 * Every container on the server. A caller's name is only ever compared with
 * this list, so it never reaches a command. null when Docker does not answer.
 *
 * @return array<int,array>|null
 */
function staxx_access_containers(int $timeout = 5): ?array {
  $bin  = escapeshellarg(staxx_access_docker());
  $code = 1;
  $list = staxx_sh($bin.' ps -aq --no-trunc', $timeout, $code);
  if ($code !== 0) return null;
  $ids = preg_grep('/^[0-9a-f]+$/', preg_split('/\s+/', trim($list)));
  if (!$ids) return [];

  // Real tabs, and `index` for keys that may be absent; see staxx_appwatch_snapshot().
  $fields = [
    '{{.Id}}', '{{.Name}}', '{{.State.Status}}', '{{with index .State "Health"}}{{.Status}}{{end}}',
    '{{.RestartCount}}', '{{.State.StartedAt}}', '{{.Config.Image}}', '{{.HostConfig.NetworkMode}}', '{{json .Config.Labels}}',
  ];
  $out = staxx_sh($bin.' inspect --format '.escapeshellarg(implode("\t", $fields))
                  .' '.implode(' ', array_map('escapeshellarg', $ids)), $timeout, $code);
  if ($code !== 0) return null;

  $rows = [];
  foreach (explode("\n", $out) as $line) {
    $p = explode("\t", rtrim($line, "\r"), 9);
    if (count($p) < 9) continue;
    $labels = json_decode($p[8], true) ?: [];
    $rows[] = [
      'id' => $p[0], 'name' => ltrim($p[1], '/'), 'status' => $p[2], 'health' => $p[3],
      'restarts' => (int)$p[4], 'started' => $p[5], 'image' => $p[6], 'netMode' => $p[7],
      'version' => (string)(staxx_update_labels_meta($labels)['version'] ?? ''),
      'dir' => (string)($labels['com.docker.compose.project.working_dir'] ?? ''),
    ];
  }
  return $rows;
}

function staxx_access_find(array $rows, string $name): ?array {
  foreach ($rows as $r) if ($r['name'] === $name) return $r;
  return null;
}

/** The StaXX stack a compose folder belongs to, or ''. */
function staxx_access_stack(string $dir): string {
  $root = staxx_stack_root();
  if ($root === '' || strncmp($dir, $root.'/', strlen($root) + 1) !== 0) return '';
  $rel = rtrim(substr($dir, strlen($root) + 1), '/');
  return staxx_valid_path($rel) ? $rel : '';
}

/**
 * Why a container must be left alone just now, or ''. Nothing in StaXX marks a
 * stack as busy, so the jobs themselves are looked for: every one runs as a
 * shell that changes into the stack's folder and ends with the job sentinel.
 */
function staxx_access_busy(string $stack): string {
  if (staxx_webhook_backup_running()) return 'Appdata Backup is running.';
  if ($stack === '') return '';
  require_once '/usr/local/emhttp/plugins/staxx/include/UpdateRun.php';
  foreach ((array)(staxx_update_queue_read()['items'] ?? []) as $item) {
    if (($item['stack'] ?? '') === $stack && in_array($item['state'] ?? '', ['running', 'checking'], true)) {
      return 'Its stack is being updated.';
    }
  }
  $proc = getenv('STAXX_ACCESS_PROC') ?: '/proc';
  $cd   = 'cd '.escapeshellarg(staxx_stack_dir($stack)).' ';
  foreach (glob($proc.'/[0-9]*/cmdline') ?: [] as $f) {
    $cmd = (string)@file_get_contents($f);
    if (strpos($cmd, STAXX_JOB_END) === false) continue;
    if (strpos($cmd, $cd) !== false || strpos($cmd, 'relocate.php') !== false) return 'Its stack is being changed.';
  }
  return '';
}

/* ---------------------------------------------------------------- callers -- */

/** The address as packed bytes, an IPv4 address inside IPv6 unwrapped; '' when not one. */
function staxx_access_ip_bytes(string $ip): string {
  $b = @inet_pton((string)preg_replace('/%.*$/', '', trim($ip, '[] ')));
  if ($b === false) return '';
  if (strlen($b) === 16 && substr($b, 0, 12) === str_repeat("\0", 10)."\xff\xff") return substr($b, 12);
  return $b;
}

function staxx_access_in(string $bytes, string $cidr): bool {
  [$net, $bits] = explode('/', $cidr, 2) + [1 => ''];
  $n = staxx_access_ip_bytes($net);
  $bits = (int)$bits;
  if ($n === '' || strlen($n) !== strlen($bytes) || $bits < 1 || $bits > strlen($n) * 8) return false;
  $whole = intdiv($bits, 8);
  if (strncmp($bytes, $n, $whole) !== 0) return false;
  $rest = $bits % 8;
  return $rest === 0 || ((ord($bytes[$whole]) ^ ord($n[$whole])) >> (8 - $rest)) === 0;
}

/**
 * Is this caller on the home network? $ownNetworks is the server's own
 * "address/bits" list. Pure.
 */
function staxx_access_caller_ok(string $ip, array $ownNetworks): bool {
  $b = staxx_access_ip_bytes($ip);
  if ($b === '') return false;
  $home = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '169.254.0.0/16', '127.0.0.0/8',
           '::1/128', 'fe80::/10', 'fc00::/7'];
  foreach (array_merge($home, $ownNetworks) as $cidr) {
    if (staxx_access_in($b, (string)$cidr)) return true;
  }
  // The carrier range is only home when the server is in it too, which means Tailscale.
  if (staxx_access_in($b, '100.64.0.0/10')) {
    foreach ($ownNetworks as $cidr) {
      if (staxx_access_in(staxx_access_ip_bytes(explode('/', (string)$cidr)[0]), '100.64.0.0/10')) return true;
    }
  }
  return false;
}

function staxx_access_own_networks(): array {
  $out = [];
  preg_match_all('#\sinet6?\s+([0-9a-fA-F.:]+)/(\d+)#', staxx_sh('ip -o addr show', 5), $m, PREG_SET_ORDER);
  foreach ($m as $hit) $out[] = $hit[1].'/'.$hit[2];
  return $out;
}

/** Not from the home network, or passed on by a proxy that hides where from. */
function staxx_access_outsider(array $request, array $ownNetworks): bool {
  if (!staxx_access_caller_ok((string)($request['ip'] ?? ''), $ownNetworks)) return true;
  foreach (['x-forwarded-for', 'x-real-ip', 'forwarded'] as $h) if (isset($request['headers'][$h])) return true;
  return false;
}

/* --------------------------------------------------------------- decision -- */

function staxx_access_answer(int $status, string $result, string $message, array $more = []): array {
  return $more + ['status' => $status, 'result' => $result, 'message' => $message, 'headers' => [],
                  'do' => null, 'name' => '', 'request' => '', 'params' => []];
}

/** An ISO 8601 time with a zone as unix seconds, or null. */
function staxx_access_time($v): ?int {
  if (!is_string($v) || !preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)(?:\.\d{1,9})?(Z|[+-]\d\d:?\d\d)$/', $v, $m)) return null;
  $t = strtotime($m[1].$m[2]);
  return $t === false ? null : $t;
}

/**
 * Everything about a call that needs no Docker. Pure.
 *
 * $request: method, path (query string included), headers (lower-case names), body, ip.
 * $context: token, ownNetworks, now, ticks (status, restart, logs => bool),
 *   counters ('status'|'logs' => unix times), lastRestart (name => unix time).
 */
function staxx_access_decide(array $request, array $context): array {
  // One answer for everything a stranger can do wrong, so nothing can be probed.
  $refused = staxx_access_answer(403, 'refused', 'That call was refused.');
  $headers = (array)($request['headers'] ?? []);
  [$path, $query] = explode('?', (string)($request['path'] ?? ''), 2) + [1 => ''];
  if (!preg_match('#^/(?:(status)(?:/([A-Za-z0-9][A-Za-z0-9_.\-]*))?|(logs|restart)/([A-Za-z0-9][A-Za-z0-9_.\-]*))$#D', $path, $m)) return $refused;
  $do   = $m[1] !== '' ? $m[1] : $m[3];
  $name = $m[1] !== '' ? ($m[2] ?? '') : $m[4];
  // Only a path of a known shape is ever logged, so a token typed into an address is not.
  $seen = (($request['method'] ?? '') === 'POST' ? 'POST ' : 'GET ').$path;
  $refused['request'] = $seen;
  if (($request['method'] ?? '') !== ($do === 'restart' ? 'POST' : 'GET')) return $refused;
  if (staxx_access_outsider($request, (array)$context['ownNetworks'])) return $refused;
  $token = (string)($context['token'] ?? '');
  if ($token === '' || !hash_equals('Bearer '.$token, (string)($headers['authorization'] ?? ''))) return $refused;

  $no = fn(int $status, string $result, string $message, array $more = []) =>
    staxx_access_answer($status, $result, $message, $more + ['name' => $name, 'request' => $seen]);

  if (empty($context['ticks'][$do])) {
    return $no(403, 'not-allowed', ['status' => 'Reading status', 'restart' => 'Restarting', 'logs' => 'Reading logs'][$do].' is turned off in StaXX\'s settings.');
  }
  if ($do !== 'status' && strcasecmp($name, STAXX_CRYPT_CONTAINER) === 0) {
    return $no(403, 'not-allowed', $name.' is StaXX\'s own helper and is left alone.');
  }

  $params = [];
  if ($do === 'logs') {
    $q = [];
    // By hand: the usual decoder would turn the + of a time zone into a space.
    foreach (explode('&', $query) as $pair) {
      [$k, $v] = explode('=', $pair, 2) + [1 => ''];
      $q[$k] = rawurldecode($v);
    }
    $lines = $q['lines'] ?? '200';
    if (!preg_match('/^\d{1,4}$/D', $lines) || $lines < 1 || $lines > 1000) return $no(400, 'bad-request', '"lines" must be a whole number from 1 to 1000.');
    $since = null;
    if (isset($q['since'])) {
      $since = staxx_access_time($q['since']);
      if ($since === null) return $no(400, 'bad-request', '"since" must be written like 2026-01-31T14:05:00Z.');
    }
    $params = ['lines' => (int)$lines, 'since' => $since];
  } elseif ($do === 'restart') {
    $body = trim((string)($request['body'] ?? ''));
    $data = $body === '' ? [] : json_decode($body, true);
    if (!is_array($data) || ($body !== '' && $body[0] !== '{')) return $no(400, 'bad-request', 'The body must be empty or a JSON object.');
    $reason = $data['reason'] ?? '';
    if (!is_string($reason) || !preg_match('/^.{0,200}$/usD', $reason)) return $no(400, 'bad-request', '"reason" must be text of 200 characters at most.');
    $params = ['reason' => $reason];
  }

  $now  = (int)$context['now'];
  $wait = 0;
  if ($do === 'restart') {
    $last = (int)($context['lastRestart'][$name] ?? 0);
    if ($last && $now - $last < STAXX_ACCESS_RESTART_GAP) {
      $wait = STAXX_ACCESS_RESTART_GAP - ($now - $last);
      $say  = $name.' was restarted less than an hour ago. Try again in '.(int)ceil($wait / 60).' minutes.';
    }
  } else {
    $recent = array_values(array_filter((array)($context['counters'][$do] ?? []), fn($t) => $now - $t < 60));
    if (count($recent) >= STAXX_ACCESS_LIMITS[$do]) {
      $wait = max(1, 60 - ($now - min($recent)));
      $say  = 'Too many '.$do.' calls in a minute. Try again in '.$wait.' seconds.';
    }
  }
  if ($wait) return $no(429, 'too-soon', $say, ['headers' => ['Retry-After' => (string)$wait]]);

  return $no($do === 'restart' ? 202 : 200, $do === 'restart' ? 'accepted' : 'ok', '', ['do' => $do, 'params' => $params]);
}

/* ------------------------------------------------------- status and logs -- */

function staxx_access_iso(int $t): string { return gmdate('Y-m-d\TH:i:s\Z', $t); }

function staxx_access_restarts(): array {
  return staxx_webhook_load_json(staxx_webhook_file('access-restarts.json'));
}

/** The status entries for $rows. */
function staxx_access_status(array $rows, bool $checks): array {
  $images   = (array)(staxx_webhook_load_json(staxx_update_state_file())['images'] ?? []);
  $restarts = staxx_access_restarts();
  $out = [];
  foreach ($rows as $r) {
    $state   = in_array($r['status'], ['running', 'restarting', 'paused'], true) ? $r['status'] : 'stopped';
    $started = $state === 'running' ? (int)strtotime($r['started']) : 0;
    $image   = $r['image'];
    $pill    = staxx_updates_pill_for_image($image, $images)['state'];
    $asked   = (int)($images[$image]['asked'] ?? 0);
    $known   = $checks && !in_array($pill, ['unknown', 'missing', 'error'], true) && empty($images[$image]['built']);
    $entry = [
      'name' => $r['name'], 'stack' => staxx_access_stack($r['dir']), 'state' => $state,
      'health' => $r['health'] === '' ? 'none' : $r['health'],
      'startedAt' => $started > 0 ? staxx_access_iso($started) : '',
      'uptime' => $started > 0 ? max(0, time() - $started) : 0,
      'restarts' => $r['restarts'], 'version' => $r['version'],
      'updateWaiting' => $known ? $pill === 'update' : null,
      'checkedAt' => $asked > 0 ? staxx_access_iso($asked) : null,
    ];
    $last = $restarts[$r['name']] ?? null;
    if (is_array($last)) {
      // A worker lost to a reboot would otherwise read "working" for ever.
      if ($last['state'] === 'working' && time() - (int)$last['at'] > 900) {
        $last = ['state' => 'failed', 'message' => 'StaXX lost track of this restart.'] + $last;
      }
      $entry['lastRestart'] = ['at' => staxx_access_iso((int)$last['at']), 'state' => $last['state'], 'message' => $last['message']];
    }
    $out[] = $entry;
  }
  return $out;
}

/**
 * The newest lines of one container, both streams.
 *
 * @return array{text:string,truncated:bool,message:string}|array{} [] when they could not be read
 */
function staxx_access_logs(array $container, int $lines, ?int $since): array {
  if (!staxx_private_dir(staxx_access_dir())) return [];
  $tmp  = staxx_access_dir().'/logs.'.bin2hex(random_bytes(6));
  $cmd  = escapeshellarg(staxx_access_docker()).' logs --timestamps --tail '.(int)$lines
        .($since === null ? '' : ' --since '.escapeshellarg(staxx_access_iso($since)))
        .' '.escapeshellarg($container['id']);
  // Through files, not exec(), so a huge line never sits in memory and the cut is exact.
  // --bytes=, not -c: Unraid's tail reads the number after -c as a file name.
  staxx_sh('{ '.$cmd.' 2>&1; echo $? > '.escapeshellarg($tmp.'.rc').'; } | tail --bytes='.(STAXX_ACCESS_TEXT_MAX + 1)
           .' > '.escapeshellarg($tmp), 10);
  $ok   = trim((string)@file_get_contents($tmp.'.rc')) === '0';
  $text = (string)@file_get_contents($tmp);
  @unlink($tmp);
  @unlink($tmp.'.rc');
  if (!$ok) return [];

  $cut = strlen($text) > STAXX_ACCESS_TEXT_MAX;
  if ($cut) {
    $text = substr($text, -STAXX_ACCESS_TEXT_MAX);
    $nl = strpos($text, "\n");
    if ($nl !== false && $nl < strlen($text) - 1) $text = substr($text, $nl + 1);
  }
  return ['text' => $text, 'truncated' => $cut, 'message' => 'The newest log lines of '.$container['name'].'.'];
}

/* -------------------------------------------------------------------- log -- */

/**
 * In RAM, lost at a reboot: a dashboard asks every few seconds, and a write
 * for each would wear a flash drive or keep an array disk awake.
 */
function staxx_access_log_file(): string {
  return staxx_private_dir(staxx_access_dir()) ? staxx_access_dir().'/calls.json' : '';
}

/** Add a call; repeats of a status call or an assistant's look fold into a line with a count. */
function staxx_access_log_add(array $entry): void {
  staxx_webhook_edit(staxx_access_log_file(), function (array &$d) use ($entry) {
    $entry['count'] = 1;
    if (strncmp($entry['request'], 'GET /status', 11) === 0 || !empty($entry['fold'])) {
      foreach ($d as $i => $old) {
        if ($old['request'] === $entry['request'] && $old['ip'] === $entry['ip'] && $old['result'] === $entry['result']
            && $old['container'] === $entry['container']) {
          $entry['count'] = $old['count'] + 1;
          unset($d[$i]);
          break;
        }
      }
    }
    $d[] = $entry;
    $d = array_slice(array_values($d), -STAXX_ACCESS_LOG_KEEP);
  });
}

/** A refused caller: one line per address per minute, so noise cannot push the real calls out. */
function staxx_access_log_stranger(array $entry, array &$runtime): void {
  $runtime['strangers'] = array_filter($runtime['strangers'] ?? [], fn($t) => $entry['time'] - $t < 60);
  if (isset($runtime['strangers'][$entry['ip']]) || count($runtime['strangers']) >= 100) return;
  $runtime['strangers'][$entry['ip']] = $entry['time'];
  staxx_access_log_add($entry);
}

/** Newest first. */
function staxx_access_log_get(): array {
  return array_reverse(array_values(staxx_webhook_load_json(staxx_access_log_file())));
}

/* ----------------------------------------------------------------- a call -- */

/**
 * Run one request. $runtime is the listener's own memory and starts as [].
 *
 * @return array{status:int,headers:array<string,string>,body:string}
 */
function staxx_access_handle(array $request, array &$runtime): array {
  $now = time();
  $runtime += ['counters' => [], 'strangers' => [], 'own' => [], 'ownAt' => 0];
  try {
    if ($now - $runtime['ownAt'] >= 60) { $runtime['own'] = staxx_access_own_networks(); $runtime['ownAt'] = $now; }
    $settings = staxx_access_settings() ?? ['status' => false, 'restart' => false, 'logs' => false, 'checks' => false];
    // Token and restart times are read per call, so a replaced token stops working at once.
    // Listening for assistants alone, every other address is refused like a stranger's.
    $d = staxx_access_decide($request, [
      'token' => !empty($settings['mcp']) && empty($settings['on']) ? '' : staxx_access_token(),
      'ownNetworks' => $runtime['own'], 'now' => $now, 'ticks' => $settings,
      'counters' => $runtime['counters'], 'lastRestart' => array_map(fn($r) => (int)($r['at'] ?? 0), staxx_access_restarts()),
    ]);

    $extra = [];
    $callId = '';
    if ($d['do'] !== null) {
      $do = $d['do'];
      if ($do !== 'restart') {
        $recent = array_filter($runtime['counters'][$do] ?? [], fn($t) => $now - $t < 60);
        $recent[] = $now;
        $runtime['counters'][$do] = array_values($recent);
      }
      $rows = staxx_access_containers();
      $one  = ($rows !== null && $d['name'] !== '') ? staxx_access_find($rows, $d['name']) : null;
      $gone = ['status' => 503, 'result' => 'unavailable', 'message' => 'Docker is not answering.'];
      if ($rows === null) {
        $d = $gone + $d;
      } elseif ($d['name'] !== '' && $one === null) {
        $d = ['status' => 404, 'result' => 'not-found', 'message' => 'There is no container called '.$d['name'].'.'] + $d;
      } elseif ($do === 'status') {
        $extra = ['containers' => staxx_access_status($one === null ? $rows : [$one], $settings['checks'])];
        $up = count(array_filter($extra['containers'], fn($c) => $c['state'] === 'running'));
        $d['message'] = $one !== null ? $one['name'].' is '.$extra['containers'][0]['state'].'.'
                                      : $up.' of '.count($rows).' containers are running.';
      } elseif ($do === 'logs') {
        $got = staxx_access_logs($one, $d['params']['lines'], $d['params']['since']);
        if ($got === []) $d = ['message' => 'The logs of '.$one['name'].' could not be read. Its logging setup may not keep any.'] + $gone + $d;
        else {
          $d['message'] = $got['message'];
          unset($got['message']);
          $extra = $got;
        }
      } else {
        $callId = bin2hex(random_bytes(8));
        $d = staxx_access_restart_begin($one, $rows, $callId, $now) + $d;
      }
    }

    $ip = (string)($request['ip'] ?? '');
    $entry = ['time' => $now, 'ip' => $ip, 'request' => $d['request'], 'container' => $d['name'],
              'reason' => $d['params']['reason'] ?? '', 'result' => $d['result'], 'message' => $d['message']];
    if ($d['status'] === 202) $entry += ['id' => $callId, 'back' => 'working'];
    if ($d['result'] !== 'refused') staxx_access_log_add($entry);
    else staxx_access_log_stranger($entry, $runtime);
    return staxx_access_response($d['status'], ['result' => $d['result'], 'message' => $d['message']] + $extra, $d['headers']);
  } catch (Throwable $e) {
    error_log('StaXX: an incoming call failed: '.$e->getMessage());
    return staxx_access_response(503, ['result' => 'unavailable', 'message' => 'StaXX could not answer that just now.']);
  }
}

function staxx_access_response(int $status, array $fields, array $headers = []): array {
  return ['status' => $status, 'headers' => ['Content-Type' => 'application/json'] + $headers,
          'body' => (string)json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
}

/* ---------------------------------------------------------------- restart -- */

/** The checks that need Docker, then the detached worker. Returns the answer's changes. */
function staxx_access_restart_begin(array $one, array $rows, string $callId, int $now): array {
  $no = fn(int $status, string $result, string $message) => ['status' => $status, 'result' => $result, 'message' => $message];
  $name = $one['name'];
  if (!in_array($one['status'], ['running', 'restarting'], true)) {
    return $no(409, 'not-running', $name.' is not running, and this call never starts a stopped container.');
  }
  // Docker records a borrowed network with the lender's id or name.
  $users = array_column(array_filter($rows, fn($r) => in_array($r['netMode'], ['container:'.$one['id'], 'container:'.$name], true)), 'name');
  if ($users) {
    return $no(409, 'shared-network', implode(' and ', $users).' uses the network of '.$name.', so restarting it would cut that off.');
  }
  $why = staxx_access_busy(staxx_access_stack($one['dir']));
  if ($why !== '') return $no(409, 'busy', $why.' Try again in a few minutes.');

  $ok = staxx_webhook_edit(staxx_webhook_file('access-restarts.json'), function (array &$d) use ($name, $callId, $now) {
    $d[$name] = ['at' => $now, 'id' => $callId, 'state' => 'working', 'message' => 'Restarting '.$name.'.'];
  });
  // Without the record the hourly limit could not hold, so nothing is restarted.
  if (!$ok) return $no(503, 'unavailable', 'StaXX could not record this restart, so it did not do it.');

  staxx_access_spawn(staxx_php_bin().' -r '.escapeshellarg('require '.var_export(__FILE__, true)
                     .'; staxx_access_restart_run('.var_export($name, true).', '.var_export($callId, true).');'));
  return $no(202, 'accepted', 'Restarting '.$name.'. Ask for its status to see whether it came back.');
}

/**
 * The detached worker. "back" means still running after the settle time with
 * no restart by Docker since, and healthy in time where there is a check.
 */
function staxx_access_restart_run(string $name, string $callId): void {
  $done = function (bool $back, string $message) use ($name, $callId) {
    $state = $back ? 'back' : 'failed';
    staxx_webhook_edit(staxx_webhook_file('access-restarts.json'), function (array &$d) use ($name, $callId, $state, $message) {
      if (($d[$name]['id'] ?? '') === $callId) $d[$name] = ['state' => $state, 'message' => $message] + $d[$name];
    });
    staxx_webhook_edit(staxx_access_log_file(), function (array &$d) use ($callId, $state) {
      foreach ($d as $i => $e) if (($e['id'] ?? '') === $callId) $d[$i]['back'] = $state;
    });
  };
  $look = fn() => staxx_access_find(staxx_access_containers(15) ?? [], $name);

  $one = $look();
  if ($one === null || !in_array($one['status'], ['running', 'restarting'], true)) { $done(false, $name.' was not running any more.'); return; }
  $id    = $one['id'];
  $code  = 1;
  $began = time();
  staxx_sh(escapeshellarg(staxx_access_docker()).' restart '.escapeshellarg($id), 300, $code);
  if ($code !== 0) { $done(false, 'Docker could not restart '.$name.'.'); return; }

  $before = (int)($look()['restarts'] ?? 0);
  sleep(staxx_access_env('STAXX_ACCESS_SETTLE_SECS', 30));
  $deadline = $began + staxx_access_env('STAXX_ACCESS_HEALTH_SECS', 180);
  while (true) {
    $r = $look();
    if ($r === null || $r['id'] !== $id || $r['status'] !== 'running' || $r['restarts'] > $before) {
      $done(false, $name.' did not stay running.');
      return;
    }
    if ($r['health'] === '' || $r['health'] === 'healthy') { $done(true, $name.' is running again.'); return; }
    if (time() >= $deadline) { $done(false, $name.' is running but did not report healthy in time.'); return; }
    sleep(5);
  }
}

/* ------------------------------------------------------------ the process -- */

/**
 * Detach a command with every inherited handle closed. Without this a worker
 * would hold the listening port and the caller's connection open.
 */
function staxx_access_spawn(string $cmd): void {
  $close = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] && eval "exec $n>&-"; done; exec ';
  staxx_detach('exec bash -c '.escapeshellarg($close.$cmd), '/dev/null');
}

/** The listener's process id, or 0 when none is alive. */
function staxx_access_pid(): int {
  $pid = (int)@file_get_contents(staxx_access_dir().'/listener.pid');
  if ($pid <= 0) return 0;
  return strpos((string)@file_get_contents('/proc/'.$pid.'/cmdline'), 'access-listener') !== false ? $pid : 0;
}

/** @return array{listening:bool,problem:string} */
function staxx_access_listening(?array $settings = null): array {
  clearstatcache();
  $settings = $settings ?? staxx_access_settings();
  $up = $settings !== null && staxx_access_pid() > 0
     && (int)@file_get_contents(staxx_access_dir().'/port') === $settings['port'];
  return ['listening' => $up, 'problem' => $up ? '' : trim((string)@file_get_contents(staxx_access_dir().'/problem'))];
}

/**
 * Start, stop or restart the listener to match the two switches, the port and
 * the tokens. Called after a settings save, a new token and once a minute by the
 * app watch. Turning a switch on is what makes its first token.
 */
function staxx_access_sync(): void {
  $s = staxx_access_settings();
  if ($s === null) return;
  // Both are asked, so each switch gets its token.
  $calls = $s['on'] && (staxx_access_token() !== '' || staxx_access_token_make() !== '');
  $mcp   = $s['mcp'] && (staxx_access_token('mcp') !== '' || staxx_access_token_make('mcp') !== '');
  $want  = $calls || $mcp;
  $pid  = staxx_access_pid();
  if ($pid && $want && (int)@file_get_contents(staxx_access_dir().'/port') === $s['port']) return;
  if ($pid) staxx_sh('kill '.$pid, 5);
  if (!$want) { @unlink(staxx_access_dir().'/problem'); return; }
  staxx_access_spawn(staxx_php_bin().' '.escapeshellarg(STAXX_ROOT.'/scripts/access-listener'));
}
