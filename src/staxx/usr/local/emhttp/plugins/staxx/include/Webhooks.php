<?PHP
/* StaXX — webhooks: call an address when something happens to a stack (PLAN_261).
 * Copyright 2026, StaXX contributors.
 *
 * A webhook is one event and one address. They are listed under `webhooks:` in
 * a stack's or a service's `x-unraid:` block (the list travels with the file),
 * or, for the three server-wide events, in the server list kept in the store.
 * The signing secret never travels with the file: it is kept per block in a
 * private file in the store, so a shared or exported stack cannot leak it.
 *
 * Nothing here may slow or break what raised the event. staxx_webhook_dispatch()
 * only writes the calls to a spool and starts one detached sender, which makes
 * the calls, retries, and records every outcome. Nothing is ever rolled back.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Defines.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';
// For staxx_expose_curl_quote(): the one quoting rule for a curl config file.
require_once '/usr/local/emhttp/plugins/staxx/include/Expose.php';

if (defined('STAXX_WEBHOOK_LOADED')) return;
define('STAXX_WEBHOOK_LOADED', true);

// Events a stack or a service list may hold, and the ones only the server list may.
const STAXX_WEBHOOK_EVENTS = ['installed', 'failed', 'found', 'pinned', 'stopped', 'started', 'restarted',
                              'recreated', 'unhealthy', 'healthy', 'restarting'];
const STAXX_WEBHOOK_SERVER_EVENTS = ['dockerdown', 'dockerback', 'cleanup'];

// The stack key and service key of the server-wide list, in the secret store and the log.
const STAXX_WEBHOOK_SERVER = '*server*';

// Spool, sender lock and curl config files. Private, and in /tmp because none
// of it is worth keeping across a reboot.
const STAXX_WEBHOOK_DIR = '/tmp/staxx/webhooks';

// Waits before the second and third attempt, in seconds.
const STAXX_WEBHOOK_WAITS = [15, 60];

/* ------------------------------------------------------------ files in the store -- */

function staxx_webhook_file(string $name): string {
  $root = staxx_config_root();
  return $root === '' ? '' : $root.'/'.$name;
}

function staxx_webhook_load_json(string $file): array {
  $raw  = $file === '' ? false : @file_get_contents($file);
  $data = $raw === false ? null : json_decode($raw, true);
  return is_array($data) ? $data : [];
}

/**
 * Read, change and write one of the private files as a single step under a lock,
 * mode 0600 from the first byte. $fn takes the decoded data by reference.
 */
function staxx_webhook_edit(string $file, callable $fn): bool {
  if ($file === '' || !staxx_private_dir(STAXX_WEBHOOK_DIR)) return false;
  $lock = STAXX_WEBHOOK_DIR.'/edit.lock';
  $got  = false;
  for ($i = 0; $i < 20; $i++) {
    if (staxx_mkdir_lock_stale($lock, 60)) { $got = true; break; }
    usleep(100000);
  }
  if (!$got) return false;
  $data = staxx_webhook_load_json($file);
  $fn($data);
  $dir = dirname($file);
  $ok  = (is_dir($dir) || @mkdir($dir, 0755, true))
      && staxx_atomic_write($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0600);
  @rmdir($lock);
  return $ok;
}

/* ---------------------------------------------------------------- secrets -- */

/**
 * The secret store's key for one block. A stack's path is its identity here
 * (staxx_webhook_rekey() carries the keys along when a stack is renamed, moved
 * or deleted); '' is the stack-wide block and STAXX_WEBHOOK_SERVER the server list.
 */
function staxx_webhook_key(string $stack, string $service): string {
  return $stack.'::'.$service;
}

function staxx_webhook_secret_get(string $stack, string $service): string {
  $all = staxx_webhook_load_json(staxx_webhook_file('webhook-secrets.json'));
  $s   = $all[staxx_webhook_key($stack, $service)] ?? '';
  return is_string($s) ? $s : '';
}

/** Make (or replace) a block's secret: 32 random bytes, hex. '' when it could not be saved. */
function staxx_webhook_secret_make(string $stack, string $service): string {
  $secret = bin2hex(random_bytes(32));
  $key    = staxx_webhook_key($stack, $service);
  $ok = staxx_webhook_edit(staxx_webhook_file('webhook-secrets.json'), function (array &$d) use ($key, $secret) { $d[$key] = $secret; });
  return $ok ? $secret : '';
}

function staxx_webhook_secret_remove(string $stack, string $service): bool {
  $key = staxx_webhook_key($stack, $service);
  return staxx_webhook_edit(staxx_webhook_file('webhook-secrets.json'), function (array &$d) use ($key) { unset($d[$key]); });
}

/**
 * Which of a stack's blocks have a secret, never the secrets themselves.
 * @return array<string,bool> service ('' = stack-wide) => true
 */
function staxx_webhook_secret_list(string $stack): array {
  $out = [];
  foreach (staxx_webhook_load_json(staxx_webhook_file('webhook-secrets.json')) as $key => $secret) {
    $parts = explode('::', (string)$key, 2);
    if (($parts[0] ?? '') === $stack && is_string($secret) && $secret !== '') $out[$parts[1] ?? ''] = true;
  }
  return $out;
}

/**
 * Follow a stack (or a folder's worth of stacks) to a new path, or drop what
 * belonged to it when $to is ''. Same prefix rule as staxx_start_rekey(), which
 * calls this, so a rename, a move between folders and a delete all land here.
 */
function staxx_webhook_rekey(string $from, string $to): void {
  if ($from === '') return;
  $rename = function (string $stack) use ($from, $to): ?string {
    if ($stack === $from) return $to === '' ? null : $to;
    if (str_starts_with($stack, $from.'/')) {
      $tail = substr($stack, strlen($from) + 1);
      return $to === '' ? $tail : $to.'/'.$tail;
    }
    return $stack;
  };
  $secrets = staxx_webhook_file('webhook-secrets.json');
  if ($secrets !== '' && is_file($secrets)) {
    staxx_webhook_edit($secrets, function (array &$d) use ($rename) {
      $new = [];
      foreach ($d as $key => $secret) {
        $parts = explode('::', (string)$key, 2);
        $stack = $rename($parts[0]);
        if ($stack !== null) $new[staxx_webhook_key($stack, $parts[1] ?? '')] = $secret;
      }
      $d = $new;
    });
  }
  $log = staxx_webhook_file('webhook-log.json');
  if ($log !== '' && is_file($log)) {
    staxx_webhook_edit($log, function (array &$d) use ($rename) {
      $new = [];
      foreach ($d as $stack => $entries) {
        $s = $rename((string)$stack);
        if ($s !== null) $new[$s] = $entries;
      }
      $d = $new;
    });
  }
}

/* -------------------------------------------------------------------- log -- */

const STAXX_WEBHOOK_LOG_KEEP = 20;

/** Add one outcome to a stack's last-calls list (the server list has its own). */
function staxx_webhook_log_add(string $stack, array $entry): void {
  staxx_webhook_edit(staxx_webhook_file('webhook-log.json'), function (array &$d) use ($stack, $entry) {
    $list   = is_array($d[$stack] ?? null) ? $d[$stack] : [];
    $list[] = $entry;
    $d[$stack] = array_slice($list, -STAXX_WEBHOOK_LOG_KEEP);
  });
}

function staxx_webhook_log_get(string $stack): array {
  $list = staxx_webhook_load_json(staxx_webhook_file('webhook-log.json'))[$stack] ?? [];
  return is_array($list) ? array_values($list) : [];
}

/* ------------------------------------------------- reading the compose file -- */

function staxx_webhook_unquote(string $v): string {
  $v = trim($v);
  $n = strlen($v);
  if ($n >= 2 && $v[0] === "'" && $v[$n - 1] === "'") return str_replace("''", "'", substr($v, 1, -1));
  if ($n >= 2 && $v[0] === '"' && $v[$n - 1] === '"') {
    $j = json_decode($v);
    return is_string($j) ? $j : substr($v, 1, -1);
  }
  return $v;
}

/**
 * The webhooks lists out of `docker compose config` text. staxx_yaml_flatten()
 * skips sequences, so this is a small line reader of its own, in the style of
 * staxx_pending_read_items(): it follows the key path, and a `webhooks:` under
 * the top-level x-unraid is the stack-wide list while one under
 * services.<name>.x-unraid is that service's. Entries with an unknown event or
 * a non-http address are dropped.
 *
 * @return array<string,array<int,array{event:string,url:string,enabled:bool}>> '' = stack-wide
 */
function staxx_webhook_parse(string $yaml): array {
  $out   = [];
  $path  = [];     // [[indent, key], …] of the mapping keys above this line
  $seq   = null;   // ['indent' => int, 'svc' => string] while inside a webhooks list
  $cur   = null;

  $bank = function () use (&$out, &$cur, &$seq) {
    if ($cur !== null && $seq !== null) {
      $event = (string)($cur['event'] ?? '');
      $url   = (string)($cur['url'] ?? '');
      if (in_array($event, STAXX_WEBHOOK_EVENTS, true) && preg_match('#^https?://#i', $url)) {
        $out[$seq['svc']][] = ['event' => $event, 'url' => $url, 'enabled' => strtolower((string)($cur['enabled'] ?? 'true')) !== 'false'];
      }
    }
    $cur = null;
  };

  foreach (explode("\n", $yaml) as $raw) {
    $line = rtrim($raw, "\r");
    if (trim($line) === '' || preg_match('/^\s*#/', $line)) continue;
    $indent = strlen($line) - strlen(ltrim($line, ' '));
    $body   = ltrim($line, ' ');
    $dash   = $body === '-' || strncmp($body, '- ', 2) === 0;

    if ($seq !== null) {
      if ($indent > $seq['indent'] || ($indent === $seq['indent'] && $dash)) {
        if ($dash) {
          $bank();
          $cur  = [];
          $body = ltrim(substr($body, 1));
        }
        if ($cur !== null && preg_match('/^(event|url|enabled)\s*:\s*(.*)$/', $body, $m)) {
          $cur[$m[1]] = staxx_webhook_unquote($m[2]);
        }
        continue;
      }
      $bank();
      $seq = null;
    }

    if (!preg_match('/^([A-Za-z0-9_.\-]+):(?:\s+(.*))?$/', $body, $m)) continue;
    while ($path && end($path)[0] >= $indent) array_pop($path);
    $names = array_column($path, 1);
    if ($m[1] === 'webhooks' && trim((string)($m[2] ?? '')) === '') {
      if ($names === ['x-unraid']) $seq = ['indent' => $indent, 'svc' => ''];
      elseif (count($names) === 3 && $names[0] === 'services' && $names[2] === 'x-unraid') $seq = ['indent' => $indent, 'svc' => $names[1]];
      if ($seq !== null) continue;
    }
    $path[] = [$indent, $m[1]];
  }
  $bank();
  return $out;
}

/**
 * A stack's webhooks, variables filled in: '' => the stack-wide list, then one
 * list per service. Cheap when the stack has none (the raw files are searched
 * for the word first, so `compose config` runs only for stacks that use them),
 * and remembered for the rest of the request.
 *
 * @return array<string,array<int,array{event:string,url:string,enabled:bool}>>
 */
function staxx_webhook_read(string $stack): array {
  static $cache = [];
  if (isset($cache[$stack])) return $cache[$stack];
  if (!staxx_valid_path($stack)) return [];

  $file = staxx_find_compose_file(staxx_stack_dir($stack));
  $cmd  = $file === '' ? '' : staxx_compose_cmd();
  if ($cmd === '') return $cache[$stack] = [];

  $files = staxx_compose_files($file);
  $has   = false;
  foreach ($files as $f) {
    if (strpos((string)@file_get_contents($f), 'webhooks') !== false) { $has = true; break; }
  }
  if (!$has) return $cache[$stack] = [];

  // '*' switches every profile on, so a profiled service's list is still read.
  $code = 1;
  $yaml = staxx_sh($cmd.' '.staxx_compose_file_args($files).' --profile '.escapeshellarg('*').' config 2>&1', 15, $code);
  return $cache[$stack] = ($code === 0 ? staxx_webhook_parse($yaml) : []);
}

/* ---------------------------------------------------------- server-wide list -- */

/**
 * Check a list of {event,url,enabled}: only the server events, only http(s)
 * addresses. Returns the cleaned list, or null with $error as a sentence.
 */
function staxx_webhook_server_clean($list, string &$error): ?array {
  $error = '';
  if (!is_array($list) || count($list) > 50) {
    $error = 'The server-wide webhooks must be a list of at most 50 entries.';
    return null;
  }
  $out = [];
  foreach ($list as $item) {
    $event = is_array($item) ? (string)($item['event'] ?? '') : '';
    $url   = is_array($item) ? trim((string)($item['url'] ?? '')) : '';
    if (!in_array($event, STAXX_WEBHOOK_SERVER_EVENTS, true)) {
      $error = 'A server-wide webhook can only be for "dockerdown", "dockerback" or "cleanup".';
      return null;
    }
    if (!preg_match('#^https?://[^\s]+$#i', $url) || strlen($url) > 2000) {
      $error = 'Each webhook address must start with http:// or https:// and hold no spaces.';
      return null;
    }
    $out[] = ['event' => $event, 'url' => $url, 'enabled' => !array_key_exists('enabled', $item) || filter_var($item['enabled'], FILTER_VALIDATE_BOOLEAN)];
  }
  return $out;
}

function staxx_webhook_server_load(): array {
  $got = staxx_webhook_load_json(staxx_webhook_file('webhooks-server.json'));
  $err = '';
  return staxx_webhook_server_clean(array_is_list($got) ? $got : [], $err) ?? [];
}

function staxx_webhook_server_save($list, string &$error): bool {
  $clean = staxx_webhook_server_clean($list, $error);
  if ($clean === null) return false;
  $file = staxx_webhook_file('webhooks-server.json');
  if ($file === '') { $error = 'Choose a data store first; StaXX keeps the server-wide webhooks there.'; return false; }
  $ok = staxx_webhook_edit($file, function (array &$d) use ($clean) { $d = $clean; });
  if (!$ok) $error = 'The server-wide webhooks could not be saved. Check the data store is writable.';
  return $ok;
}

/* ------------------------------------------------- payload, signature, matching -- */

/** The plugin's own version, e.g. 00.08.00 (the dev suffix is dropped). */
function staxx_webhook_version(): string {
  static $v = null;
  if ($v === null) {
    $v = preg_match('/^\d{2}\.\d{2}\.\d{2}/', (string)(staxx_manifest_facts()['version'] ?? ''), $m) ? $m[0] : '';
  }
  return $v;
}

/** The JSON body for one event: every key always present, unknown = ''. */
function staxx_webhook_payload(array $e): array {
  $s = fn(string $k): string => isset($e[$k]) && is_scalar($e[$k]) ? (string)$e[$k] : '';
  $t = isset($e['time']) && is_numeric($e['time']) ? (int)$e['time'] : time();
  return [
    'event' => $s('event'), 'stack' => $s('stack'), 'service' => $s('service'), 'container' => $s('container'),
    'image' => $s('image'), 'version' => $s('version'), 'previousVersion' => $s('previousVersion'),
    'digest' => $s('digest'), 'previousDigest' => $s('previousDigest'), 'by' => $s('by'), 'reason' => $s('reason'),
    'time' => gmdate('Y-m-d\TH:i:s\Z', $t),
    'staxx' => isset($e['staxx']) ? $s('staxx') : staxx_webhook_version(),
  ];
}

/**
 * An update event as the notification code builds it (kind, was, wasDigest…)
 * turned into a webhook event, so the update paths share one list.
 */
function staxx_webhook_from_notify_event(array $e): array {
  return [
    'event' => (string)($e['kind'] ?? ''), 'stack' => (string)($e['stack'] ?? ''), 'service' => (string)($e['service'] ?? ''),
    'image' => (string)($e['image'] ?? ''), 'version' => (string)($e['version'] ?? ''),
    'previousVersion' => (string)($e['was'] ?? ''), 'digest' => (string)($e['digest'] ?? ''),
    'previousDigest' => (string)($e['wasDigest'] ?? ''), 'reason' => (string)($e['reason'] ?? ''),
  ];
}

/** GitHub's scheme: the hex HMAC-SHA256 of the raw body, keyed by the secret. */
function staxx_webhook_signature(string $body, string $secret): string {
  return 'sha256='.hash_hmac('sha256', $body, $secret);
}

/**
 * Which addresses an event goes to. Server events only go to the server list.
 * A stack event goes to the event's own service list, then the stack-wide
 * list; an event with no service (a failed update is per stack) goes to every
 * service list too. Disabled entries are ignored, and one address is called
 * once per event however many lists name it.
 *
 * @param array $stackHooks staxx_webhook_read()'s answer
 * @param array $serverHooks staxx_webhook_server_load()'s answer
 * @return array<int,array{url:string,service:string}> service '' = stack-wide, STAXX_WEBHOOK_SERVER = server list
 */
function staxx_webhook_match(array $e, array $stackHooks, array $serverHooks): array {
  $event = (string)($e['event'] ?? '');
  $lists = [];
  if (in_array($event, STAXX_WEBHOOK_SERVER_EVENTS, true)) {
    $lists[STAXX_WEBHOOK_SERVER] = $serverHooks;
  } elseif (in_array($event, STAXX_WEBHOOK_EVENTS, true)) {
    $svc = (string)($e['service'] ?? '');
    if ($svc !== '') {
      $lists[$svc] = $stackHooks[$svc] ?? [];
    } else {
      foreach ($stackHooks as $name => $list) if ($name !== '') $lists[$name] = $list;
    }
    $lists[''] = $stackHooks[''] ?? [];
  }
  $out = [];
  $seen = [];
  foreach ($lists as $block => $list) {
    foreach ($list as $h) {
      if (($h['event'] ?? '') !== $event || ($h['enabled'] ?? true) === false) continue;
      $url = (string)($h['url'] ?? '');
      if ($url === '' || isset($seen[$url])) continue;
      $seen[$url] = true;
      $out[] = ['url' => $url, 'service' => (string)$block];
    }
  }
  return $out;
}

/**
 * Is the Appdata Backup run in progress? Its marker file holds the run's
 * process id and counts only while that process is alive — the same test the
 * plugin makes itself. Both paths are parameters so a suite can use a fake.
 */
function staxx_webhook_backup_running(string $marker = '/tmp/appdata.backup/running', string $proc = '/proc'): bool {
  $pid = (int)trim((string)@file_get_contents($marker));
  return $pid > 0 && is_dir($proc.'/'.$pid);
}

/* ------------------------------------------------------------------ sending -- */

/** One plain sentence for what happened to a call. */
function staxx_webhook_sentence(int $status, int $curlCode, string $url): string {
  $host = (string)parse_url($url, PHP_URL_HOST);
  $port = parse_url($url, PHP_URL_PORT);
  if ($port) $host .= ':'.$port;
  if ($status >= 200 && $status < 300) return 'The receiver answered '.$status.'.';
  if ($status > 0) return 'The receiver at '.$host.' answered '.$status.', which is not a success.';
  switch ($curlCode) {
    case 6:   return 'The name '.$host.' could not be found.';
    case 7:   return 'Nothing is listening at '.$host.'.';
    case 28: case 124: return $host.' did not answer in time.';
    case 35: case 51: case 58: case 59: case 60: case 77:
              return 'A secure connection to '.$host.' could not be set up.';
  }
  return 'StaXX could not reach '.$host.'.';
}

/**
 * One call, headers and body in a 0600 curl config file like staxx_expose_http()
 * (so neither the secret's signature nor the address shows in `ps`), no
 * redirects, 5 s to connect and 10 s in all. Any 2xx is success. The secret is
 * used for the signature only and never appears in anything returned.
 *
 * @return array{ok:bool,status:int,message:string}
 */
function staxx_webhook_post(string $url, array $payload, string $secret): array {
  if (!preg_match('#^https?://[^\s]+$#i', $url)) {
    return ['ok' => false, 'status' => 0, 'message' => 'That is not a valid web address. It must start with http:// or https://.'];
  }
  if (!staxx_private_dir(STAXX_WEBHOOK_DIR)) {
    return ['ok' => false, 'status' => 0, 'message' => 'Could not make a private folder to hold this call.'];
  }
  $body  = (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  $lines = [
    'url = '.staxx_expose_curl_quote($url),
    'header = '.staxx_expose_curl_quote('Content-Type: application/json'),
    'header = '.staxx_expose_curl_quote('X-StaXX-Event: '.(string)$payload['event']),
  ];
  if ($secret !== '') $lines[] = 'header = '.staxx_expose_curl_quote('X-StaXX-Signature: '.staxx_webhook_signature($body, $secret));
  $lines[] = 'data = '.staxx_expose_curl_quote($body);

  $cfg = STAXX_WEBHOOK_DIR.'/'.bin2hex(random_bytes(8)).'.cfg';
  @file_put_contents($cfg, implode("\n", $lines)."\n");
  @chmod($cfg, 0600);
  $code = 1;
  $out  = staxx_sh('curl -sS -K '.escapeshellarg($cfg).' --connect-timeout 5 --max-time 10 -o /dev/null -w '
                   .escapeshellarg('%{http_code}'), 15, $code);
  @unlink($cfg);   // before anything below can return early

  $status = (int)trim($out);
  $ok     = $status >= 200 && $status < 300;
  return ['ok' => $ok, 'status' => $status, 'message' => staxx_webhook_sentence($status, $code, $url)];
}

/**
 * The editor's "Send a test call": one synchronous attempt, same code as a real
 * call, event "test". $service picks the secret ('' stack-wide, or the server list).
 * The outcome goes in the last-calls list like any other.
 */
function staxx_webhook_test(string $stack, string $service, string $url): array {
  $server = ($stack === STAXX_WEBHOOK_SERVER || $service === STAXX_WEBHOOK_SERVER);
  $key    = $server ? STAXX_WEBHOOK_SERVER : $stack;
  $svc    = $server ? '' : $service;
  $res = staxx_webhook_post($url, staxx_webhook_payload(['event' => 'test', 'stack' => $server ? '' : $stack, 'service' => $svc]),
                            staxx_webhook_secret_get($key, $svc));
  staxx_webhook_log_add($key, ['time' => time(), 'event' => 'test', 'service' => $svc, 'url' => $url,
                               'ok' => $res['ok'], 'status' => $res['status'], 'message' => $res['message']]);
  return $res;
}

/** What the editor draws: which blocks have a secret, and the last calls. */
function staxx_webhook_state(string $name): array {
  $secrets = staxx_webhook_secret_list($name);
  if ($name === STAXX_WEBHOOK_SERVER) $secrets = isset($secrets['']) ? [STAXX_WEBHOOK_SERVER => true] : [];
  return ['secrets' => $secrets, 'log' => staxx_webhook_log_get($name)];
}

/* ----------------------------------------------------- spool and the sender -- */

function staxx_webhook_spool(): string { return STAXX_WEBHOOK_DIR.'/spool.jsonl'; }
function staxx_webhook_lock(): string  { return STAXX_WEBHOOK_DIR.'/sender.lock'; }

/**
 * The entry point every event source calls, with UNFILTERED events (a
 * notification setting never gates a webhook). Each event: 'event' and 'stack'
 * (the StaXX stack path, '' for a server event), and optionally service,
 * container, image, version, previousVersion, digest, previousDigest, by,
 * reason and time (unix seconds, default now).
 *
 * Returns at once while Appdata Backup is running (it stops and starts every
 * container it backs up); otherwise writes the matching calls to the spool and
 * starts the one detached sender if none is running. Never throws, never waits.
 */
function staxx_webhook_dispatch(array $events): void {
  if ($events === [] || staxx_webhook_backup_running()) return;
  $jobs = [];
  $serverHooks = null;
  foreach ($events as $e) {
    if (!is_array($e)) continue;
    $event  = (string)($e['event'] ?? '');
    $server = in_array($event, STAXX_WEBHOOK_SERVER_EVENTS, true);
    $stack  = $server ? '' : (string)($e['stack'] ?? '');
    if (!$server && !staxx_valid_path($stack)) continue;
    if ($server && $serverHooks === null) $serverHooks = staxx_webhook_server_load();
    $hooks = $server ? [] : staxx_webhook_read($stack);
    foreach (staxx_webhook_match($e, $hooks, $serverHooks ?? []) as $t) {
      $block = $t['service'];
      $jobs[] = [
        'stack'   => $block === STAXX_WEBHOOK_SERVER ? STAXX_WEBHOOK_SERVER : $stack,
        'service' => $block === STAXX_WEBHOOK_SERVER ? '' : $block,
        'url'     => $t['url'],
        'payload' => staxx_webhook_payload($e),
      ];
    }
  }
  if ($jobs === [] || !staxx_private_dir(STAXX_WEBHOOK_DIR)) return;

  $text = '';
  foreach ($jobs as $j) $text .= json_encode($j, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
  if (@file_put_contents(staxx_webhook_spool(), $text, FILE_APPEND | LOCK_EX) === false) return;
  @chmod(staxx_webhook_spool(), 0600);

  // A running sender picks up new lines on its next turn; only start one when
  // there is none (its lock is touched on every turn, so an old one is dead).
  $lock = staxx_webhook_lock();
  if (is_dir($lock) && time() - (int)@filemtime($lock) <= 300) return;
  staxx_detach(staxx_php_bin().' -r '.escapeshellarg('require '.var_export(__FILE__, true).'; staxx_webhook_deliver_spool();'), '/dev/null');
}

/** Take everything waiting in the spool, leaving it empty. @return array[] */
function staxx_webhook_spool_take(): array {
  $work = STAXX_WEBHOOK_DIR.'/spool.'.getmypid().'.work';
  if (!@rename(staxx_webhook_spool(), $work)) return [];
  $jobs = [];
  foreach (explode("\n", (string)@file_get_contents($work)) as $line) {
    $j = $line === '' ? null : json_decode($line, true);
    if (is_array($j) && isset($j['url'], $j['payload'])) $jobs[] = $j + ['attempt' => 0, 'due' => 0];
  }
  @unlink($work);
  return $jobs;
}

/** The one Unraid notification after a webhook's last attempt has failed. */
function staxx_webhook_notify_failure(string $stack, string $sentence): void {
  if (!function_exists('staxx_update_notify')) require_once '/usr/local/emhttp/plugins/staxx/include/UpdateRun.php';
  $where = $stack === STAXX_WEBHOOK_SERVER ? 'the server-wide list' : $stack;
  staxx_update_notify('StaXX webhook not delivered', 'StaXX could not reach the webhook for '.$where.': '.$sentence, '', '', 'warning');
}

/**
 * Deliver what is in the spool. Run inside the detached `php -r`; one sender
 * at a time (a lock the loop keeps fresh). Each call gets up to three
 * attempts, 15 s and then 60 s apart, kept as a due time per call rather than
 * a sleep, so one dead address never holds up the others. Every attempt is
 * logged; after the last failure one notification is raised.
 */
function staxx_webhook_deliver_spool(): void {
  if (!staxx_private_dir(STAXX_WEBHOOK_DIR)) return;
  $lock = staxx_webhook_lock();
  if (!staxx_mkdir_lock_stale($lock, 300)) return;

  $jobs = [];
  while (true) {
    @touch($lock);
    foreach (staxx_webhook_spool_take() as $j) $jobs[] = $j;
    if ($jobs === []) break;

    $now  = time();
    $next = $now + 5;
    foreach ($jobs as $i => $j) {
      if ($j['due'] > $now) { $next = min($next, $j['due']); continue; }
      $stack = (string)$j['stack'];
      $svc   = (string)($j['service'] ?? '');
      $res   = staxx_webhook_post((string)$j['url'], (array)$j['payload'], staxx_webhook_secret_get($stack, $svc));
      $n     = $j['attempt'] + 1;
      staxx_webhook_log_add($stack, ['time' => time(), 'event' => (string)($j['payload']['event'] ?? ''), 'service' => $svc,
                                     'url' => (string)$j['url'], 'ok' => $res['ok'], 'status' => $res['status'], 'message' => $res['message']]);
      if ($res['ok']) { unset($jobs[$i]); continue; }
      if ($n >= 1 + count(STAXX_WEBHOOK_WAITS)) {
        staxx_webhook_notify_failure($stack, $res['message']);
        unset($jobs[$i]);
        continue;
      }
      $jobs[$i]['attempt'] = $n;
      $jobs[$i]['due']     = time() + STAXX_WEBHOOK_WAITS[$n - 1];
      $next = min($next, $jobs[$i]['due']);
    }
    if ($jobs !== []) sleep(max(1, min(5, $next - time())));
  }
  @rmdir($lock);
  // A dispatch that saw the lock just before it went wrote its calls after our last look.
  if (is_file(staxx_webhook_spool())) staxx_webhook_deliver_spool();
}
