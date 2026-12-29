<?PHP
/* StaXX — the MCP server: an AI assistant looks at, runs, creates and changes
 * stacks through `POST /mcp` on the incoming-calls port (PLAN_266).
 * Copyright 2026, StaXX contributors.
 *
 * Two halves. staxx_mcp_gate() runs in the listener and decides who may speak.
 * staxx_mcp_respond() runs in a child of it, one request each, and holds the
 * protocol and the tools. Every tool goes through the function the page uses,
 * so the page's refusals apply here too; include/McpGuard.php adds what only an
 * assistant is refused.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Access.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Folders.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Autostart.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Record.php';
require_once '/usr/local/emhttp/plugins/staxx/include/CA.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Images.php';
require_once '/usr/local/emhttp/plugins/staxx/include/UpdateRun.php';
require_once '/usr/local/emhttp/plugins/staxx/include/ComposeErrors.php';
require_once '/usr/local/emhttp/plugins/staxx/include/McpGuard.php';

if (defined('STAXX_MCP_LOADED')) return;
define('STAXX_MCP_LOADED', true);

const STAXX_MCP_MODERN     = '2026-07-28';
const STAXX_MCP_LEGACY     = ['2025-11-25', '2025-06-18', '2025-03-26'];
const STAXX_MCP_PER_MINUTE = 60;
const STAXX_MCP_BODY_MAX   = 262144;
const STAXX_MCP_RESULT_MAX = 262144;
const STAXX_MCP_OFF        = 'That tool is turned off in StaXX\'s settings.';

/** A tool's ordinary failure: the message is for the assistant to read. */
class StaxxMcpFail extends Exception {}

function staxx_mcp_fail(string $message): void { throw new StaxxMcpFail($message); }

/* ------------------------------------------------------------------- gate -- */

/**
 * Who may speak to /mcp. Returns the refusal, or null to carry on. Runs in the
 * listener, which holds the minute's count, so it must stay quick.
 */
function staxx_mcp_gate(array $request, array &$runtime): ?array {
  $now = time();
  $runtime += ['counters' => [], 'strangers' => [], 'own' => [], 'ownAt' => 0];
  if ($now - $runtime['ownAt'] >= 60) { $runtime['own'] = staxx_access_own_networks(); $runtime['ownAt'] = $now; }

  $ip      = (string)($request['ip'] ?? '');
  $headers = (array)($request['headers'] ?? []);
  $no = function (array $response, string $result, string $message) use (&$runtime, $ip, $now): array {
    staxx_access_log_stranger(['time' => $now, 'ip' => $ip, 'request' => 'MCP', 'container' => '',
                               'reason' => '', 'result' => $result, 'message' => $message], $runtime);
    return $response;
  };
  // The same bytes as any other unknown address, so "off" cannot be told apart.
  $refuse = fn() => $no(staxx_access_response(403, ['result' => 'refused', 'message' => 'That call was refused.']),
                        'refused', 'That call was refused.');

  if (staxx_access_outsider($request, $runtime['own'])) return $refuse();
  $settings = staxx_access_settings();
  if ($settings === null || !$settings['mcp']) return $refuse();
  $token = staxx_access_token('mcp');
  if ($token === '' || !hash_equals('Bearer '.$token, (string)($headers['authorization'] ?? ''))) return $refuse();
  // A browser names the page it came from; no assistant does.
  if (isset($headers['origin'])) {
    return $no(staxx_mcp_http_error(403, -32600, 'Requests from a web page are refused.'), 'refused', 'A web page tried to call.');
  }
  if (($request['method'] ?? '') !== 'POST') {
    return ['status' => 405, 'headers' => ['Allow' => 'POST'], 'body' => ''];
  }
  $recent = array_values(array_filter($runtime['counters']['mcp'] ?? [], fn($t) => $now - $t < 60));
  // The variable lets a suite make more calls than a person's assistant would.
  if (count($recent) >= staxx_access_env('STAXX_MCP_PER_MINUTE', STAXX_MCP_PER_MINUTE)) {
    $wait = max(1, 60 - ($now - min($recent)));
    $say  = 'Too many calls in a minute. Try again in '.$wait.' seconds.';
    return $no(staxx_mcp_http_error(429, -32603, $say, ['Retry-After' => (string)$wait]), 'too-soon', $say);
  }
  $recent[] = $now;
  $runtime['counters']['mcp'] = $recent;
  return null;
}

/* --------------------------------------------------------------- protocol -- */

function staxx_mcp_json($v): string {
  return (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

function staxx_mcp_http(int $status, array $message, array $headers = []): array {
  return ['status' => $status, 'headers' => ['Content-Type' => 'application/json'] + $headers,
          'body' => staxx_mcp_json(['jsonrpc' => '2.0'] + $message)];
}

function staxx_mcp_http_error(int $status, int $code, string $message, array $headers = [], $id = null, ?array $data = null): array {
  $error = ['code' => $code, 'message' => $message] + ($data === null ? [] : ['data' => $data]);
  return staxx_mcp_http($status, ['id' => $id, 'error' => $error], $headers);
}

/** An Mcp-Name header, which may arrive in the protocol's Base64 form. */
function staxx_mcp_header_value(string $v): ?string {
  if (!preg_match('/^=\?base64\?(.*)\?=$/s', $v, $m)) return $v;
  $d = base64_decode($m[1], true);
  return $d === false ? null : $d;
}

function staxx_mcp_server_info(): array {
  $v = (string)(staxx_manifest_facts()['version'] ?? '');
  return ['name' => 'StaXX', 'version' => $v !== '' ? $v : '0'];
}

const STAXX_MCP_INSTRUCTIONS = 'StaXX runs Docker Compose stacks on an Unraid server. Call list_stacks first. '
  .'Call read_stack before changing a stack, and server_facts before creating one. run_stack returns a job id; '
  .'call job_result to see how it went. Values shown as [hidden] are secrets you cannot read.';

/** One authorised POST: the protocol, both eras. */
function staxx_mcp_respond(array $request): array {
  $headers = (array)($request['headers'] ?? []);
  $body    = (string)($request['body'] ?? '');
  $msg     = json_decode($body, true);
  if (json_last_error() !== JSON_ERROR_NONE) return staxx_mcp_http_error(400, -32700, 'The body is not JSON.');
  if (!is_array($msg) || substr(ltrim($body), 0, 1) !== '{' || ($msg['jsonrpc'] ?? null) !== '2.0') {
    return staxx_mcp_http_error(400, -32600, 'The body must be one JSON-RPC message.');
  }
  $accepted = ['status' => 202, 'headers' => [], 'body' => ''];
  $method = $msg['method'] ?? null;
  if (!is_string($method)) {
    // A reply from a client: nothing here ever asks it anything.
    return array_key_exists('result', $msg) || array_key_exists('error', $msg)
      ? $accepted : staxx_mcp_http_error(400, -32600, 'The message has no method.');
  }
  if (!array_key_exists('id', $msg)) return $accepted;
  $id = $msg['id'];
  if (!is_string($id) && !is_int($id)) return staxx_mcp_http_error(400, -32600, 'The id must be a string or a whole number.');

  $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
  $meta   = is_array($params['_meta'] ?? null) ? $params['_meta'] : [];
  $asked  = $meta['io.modelcontextprotocol/protocolVersion'] ?? null;
  $header = $headers['mcp-protocol-version'] ?? null;
  $supported = array_merge([STAXX_MCP_MODERN], STAXX_MCP_LEGACY);

  $modern = $asked !== null || $method === 'server/discover'
         || ($method !== 'initialize' && $header !== null && !in_array($header, STAXX_MCP_LEGACY, true));

  if ($modern) {
    $mismatch = fn(string $why) => staxx_mcp_http_error(400, -32020, 'Header mismatch: '.$why, [], $id);
    if ($header === null) return $mismatch('MCP-Protocol-Version is missing.');
    if (($headers['mcp-method'] ?? null) !== $method) return $mismatch('Mcp-Method does not match the body.');
    if ($method === 'tools/call') {
      $name = isset($headers['mcp-name']) ? staxx_mcp_header_value($headers['mcp-name']) : null;
      if ($name === null || $name !== ($params['name'] ?? null)) return $mismatch('Mcp-Name does not match the body.');
    }
    if (!is_string($asked) || !is_array($meta['io.modelcontextprotocol/clientCapabilities'] ?? null)) {
      return staxx_mcp_http_error(400, -32602, 'params._meta must carry the protocol version and client capabilities.', [], $id);
    }
    if ($header !== $asked) return $mismatch('MCP-Protocol-Version does not match the body.');
    if ($asked !== STAXX_MCP_MODERN) {
      return staxx_mcp_http_error(400, -32022, 'Unsupported protocol version', [], $id,
                                  ['supported' => $supported, 'requested' => $asked]);
    }
  } elseif ($method !== 'initialize' && $header !== null && !in_array($header, STAXX_MCP_LEGACY, true)) {
    return staxx_mcp_http_error(400, -32022, 'Unsupported protocol version', [], $id,
                                ['supported' => $supported, 'requested' => $header]);
  }

  $done = function (array $result, bool $cached = false) use ($modern, $id): array {
    if ($modern) {
      $result = ['resultType' => 'complete'] + $result
              + ($cached ? ['ttlMs' => 60000, 'cacheScope' => 'private'] : [])
              + ['_meta' => ['io.modelcontextprotocol/serverInfo' => staxx_mcp_server_info()]];
    }
    return staxx_mcp_http(200, ['id' => $id, 'result' => $result ?: new stdClass]);
  };
  $capabilities = ['tools' => new stdClass];

  if ($modern && $method === 'server/discover') {
    return $done(['supportedVersions' => $supported, 'capabilities' => $capabilities,
                  'instructions' => STAXX_MCP_INSTRUCTIONS], true);
  }
  if (!$modern && $method === 'initialize') {
    $want = $params['protocolVersion'] ?? '';
    return $done(['protocolVersion' => in_array($want, STAXX_MCP_LEGACY, true) ? $want : STAXX_MCP_LEGACY[0],
                  'capabilities' => $capabilities, 'serverInfo' => staxx_mcp_server_info(),
                  'instructions' => STAXX_MCP_INSTRUCTIONS]);
  }
  if (!$modern && $method === 'ping') return $done([]);
  if ($method === 'tools/list') return $done(['tools' => staxx_mcp_list()], true);
  if ($method === 'tools/call') {
    $result = staxx_mcp_call((string)($params['name'] ?? ''), $params['arguments'] ?? [], (string)($request['ip'] ?? ''));
    if ($result === null) return staxx_mcp_http_error(200, -32602, 'There is no such tool.', [], $id);
    return $done($result);
  }
  return staxx_mcp_http_error($modern ? 404 : 200, -32601, 'Method not found', [], $id);
}

/* ------------------------------------------------------------------ tools -- */

/**
 * The one tool table, in the order it is listed. 'tick' is the Settings box
 * that must be on; a Look tool changes nothing.
 */
function staxx_mcp_tools(): array {
  static $tools = null;
  if ($tools !== null) return $tools;

  $str  = fn(string $d, array $more = []) => ['type' => 'string', 'description' => $d] + $more;
  $int  = fn(string $d) => ['type' => 'integer', 'description' => $d];
  $bool = fn(string $d) => ['type' => 'boolean', 'description' => $d];
  $stack = $str('The stack\'s name as list_stacks gives it, for example "jellyfin" or "Media/jellyfin".');
  $edit = ['type' => 'object', 'additionalProperties' => false, 'required' => ['old_text', 'new_text'],
           'properties' => ['old_text' => $str('Text that occurs exactly once in the file.'), 'new_text' => $str('What replaces it.')]];

  $tools = [];
  $add = function (string $name, string $tick, string $title, string $description, array $props = [],
                   array $required = [], bool $destructive = false, ?bool $idempotent = null) use (&$tools): void {
    $read = $tick === 'look';
    $tools[$name] = [
      'tick' => $tick, 'title' => $title, 'description' => $description,
      'inputSchema' => ['type' => 'object', 'properties' => $props ?: new stdClass, 'required' => $required,
                        'additionalProperties' => false],
      'annotations' => ['readOnlyHint' => $read, 'destructiveHint' => $destructive, 'idempotentHint' => $idempotent ?? $read],
      'fn' => 'staxx_mcp_tool_'.$name,
    ];
  };

  $add('list_stacks', 'look', 'List stacks', 'Every folder, stack and container with its state, health, version and waiting updates. Call this first.');
  $add('read_stack', 'look', 'Read a stack', 'A stack\'s compose and override files (secrets shown as [hidden]), the names in its .env, its start-at-boot and update settings, and how to write x-unraid keys. Call before edit_stack.',
       ['stack' => $stack], ['stack']);
  $add('read_logs', 'look', 'Read logs', 'The newest log lines of one container, named as list_stacks gives it.',
       ['container' => $str('Container name.'), 'lines' => $int('1 to 1000; 200 if left out.'),
        'since' => $str('Only lines after this time, like 2026-01-31T14:05:00Z.')], ['container']);
  $add('server_facts', 'look', 'Server facts', 'What a new stack must fit around: ports in use, Docker networks, where app data goes, time zone, free space. Call before create_stack.');
  $add('search_apps', 'look', 'Search apps', 'Search the Community Applications catalogue. Use read_app for one result\'s template.',
       ['query' => $str('Words to look for.'), 'category' => $str('A category from a result.')], ['query']);
  $add('read_app', 'look', 'Read an app', 'One catalogue entry and its template, by the number "i" from search_apps.',
       ['app' => $int('The "i" of a search_apps result.')], ['app']);
  $add('image_facts', 'look', 'Image facts', 'The ports, folders and settings a container image declares.',
       ['image' => $str('Image reference, for example "nginx:alpine".')], ['image']);
  $add('check_compose', 'look', 'Check a compose file', 'Ask Compose whether a file is valid, and whether StaXX would accept it from you. Saves nothing.',
       ['compose' => $str('The whole file\'s text.'), 'stack' => $str('Check it as this stack\'s file.'),
        'file' => $str('Which of the stack\'s files this text is.', ['enum' => ['compose', 'override']])], ['compose']);
  $add('list_versions', 'look', 'List versions', 'The saved History versions of a stack\'s files.', ['stack' => $stack], ['stack']);
  $add('read_version', 'look', 'Read a version', 'One History version, with secrets hidden.',
       ['stack' => $stack, 'n' => $int('The version number from list_versions.')], ['stack', 'n']);
  $add('job_result', 'look', 'Job result', 'How a job ended, with the end of its output. Ask again while "finished" is false.',
       ['job' => $str('The job id another tool returned.')], ['job']);

  $add('run_stack', 'run', 'Start, stop or update', 'Start, stop, restart, recreate or update a stack, or one app in it. Returns a job id for job_result.',
       ['stack' => $stack, 'action' => $str('What to do.', ['enum' => ['start', 'stop', 'restart', 'recreate', 'update']]),
        'app' => $str('One app (service) in the stack; the whole stack if left out.')], ['stack', 'action'], true, false);
  $add('check_updates', 'run', 'Check for updates', 'Ask for an update check, within StaXX\'s registry limits. Returns a job id.',
       ['stack' => $str('One stack or folder; everything if left out.')], [], false, true);

  $add('create_stack', 'change', 'Create a stack', 'Make a new stack from a compose file. Call server_facts first. It is not started unless "start" is true.',
       ['name' => $str('New stack name: letters, numbers, dot, dash, underscore.'), 'compose' => $str('The compose file\'s text.'),
        'folder' => $str('An existing folder to put it in.'), 'start' => $bool('Start it once saved.')], ['name', 'compose']);
  $add('edit_stack', 'change', 'Edit a stack', 'Replace exact pieces of text in a stack\'s compose or override file, including adding or removing containers. Call read_stack first. All edits apply, or none. Never include [hidden].',
       ['stack' => $stack, 'file' => $str('Which file.', ['enum' => ['compose', 'override']]),
        'edits' => ['type' => 'array', 'description' => 'Applied in order.', 'items' => $edit]], ['stack', 'file', 'edits'], true);
  $add('set_env_value', 'change', 'Set a .env value', 'Set one value in a stack\'s .env file, or remove it by leaving "value" out. Values are never read back.',
       ['stack' => $stack, 'name' => $str('Variable name.'), 'value' => $str('New value; leave out to remove.')], ['stack', 'name'], true, true);
  $add('restore_version', 'change', 'Restore a version', 'Put a History version back. Call list_versions first.',
       ['stack' => $stack, 'n' => $int('Version number.')], ['stack', 'n'], true, true);
  $add('create_folder', 'change', 'Create a folder', 'Make a folder for stacks.', ['name' => $str('Folder name.')], ['name']);
  $add('move_stack', 'change', 'Move a stack', 'Move a stack into a folder, or to the top level with an empty folder.',
       ['stack' => $stack, 'folder' => $str('Folder name, or "" for the top level.')], ['stack', 'folder'], false, true);
  $add('rename_stack', 'change', 'Rename a stack', 'Rename a stack. Stop it first.',
       ['stack' => $stack, 'name' => $str('The new name, without a folder.')], ['stack', 'name']);
  $add('set_start_at_boot', 'change', 'Start at boot', 'Turn starting at boot on or off for a stack.',
       ['stack' => $stack, 'on' => $bool('true to start it at boot.')], ['stack', 'on'], false, true);
  $add('remove_stack', 'change', 'Remove a stack', 'Stop a stack and remove it, keeping a zip in StaXX\'s archive. Ask the person first.',
       ['stack' => $stack, 'confirm' => $str('The stack name again.')], ['stack', 'confirm'], true);
  return $tools;
}

function staxx_mcp_list(): array {
  $settings = staxx_access_settings();
  $out = [];
  foreach (staxx_mcp_tools() as $name => $t) {
    if (empty($settings[$t['tick']])) continue;
    $out[] = ['name' => $name, 'title' => $t['title'], 'description' => $t['description'],
              'inputSchema' => $t['inputSchema'], 'annotations' => $t['annotations']];
  }
  return $out;
}

/** '' when $value fits $schema, otherwise what is wrong. Only what the table uses. */
function staxx_mcp_invalid($value, array $schema, string $at): string {
  $type = $schema['type'];
  if ($type === 'string' && !is_string($value))  return $at.' must be text.';
  if ($type === 'integer' && !is_int($value))    return $at.' must be a whole number.';
  if ($type === 'boolean' && !is_bool($value))   return $at.' must be true or false.';
  if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
    return $at.' must be one of: '.implode(', ', $schema['enum']).'.';
  }
  if ($type === 'array') {
    if (!is_array($value) || !array_is_list($value)) return $at.' must be a list.';
    foreach ($value as $i => $item) {
      $why = staxx_mcp_invalid($item, $schema['items'], $at.'['.$i.']');
      if ($why !== '') return $why;
    }
  }
  if ($type === 'object') {
    if (!is_array($value) || ($value !== [] && array_is_list($value))) return $at.' must be an object.';
    $props = (array)$schema['properties'];
    foreach ($schema['required'] as $key) if (!array_key_exists($key, $value)) return '"'.$key.'" is needed.';
    foreach ($value as $key => $v) {
      if (!isset($props[$key])) return 'There is no "'.$key.'" here.';
      $why = staxx_mcp_invalid($v, $props[$key], '"'.$key.'"');
      if ($why !== '') return $why;
    }
  }
  return '';
}

/** A tools/call result, or null when there is no such tool. Every one is logged. */
function staxx_mcp_call(string $name, $args, string $ip): ?array {
  $tool = staxx_mcp_tools()[$name] ?? null;
  if ($tool === null) return null;

  $outcome = 'ok';
  $data = [];
  $said = '';
  try {
    $settings = staxx_access_settings();
    if (empty($settings[$tool['tick']])) { $outcome = 'not-allowed'; staxx_mcp_fail(STAXX_MCP_OFF); }
    $why = staxx_mcp_invalid($args, $tool['inputSchema'], 'The arguments');
    if ($why !== '') staxx_mcp_fail($why);
    // One change at a time, so nothing moves between a check and its save.
    // 'e' keeps the lock out of the jobs a change may start.
    $lock = null;
    if ($tool['tick'] === 'change') {
      $lock = staxx_private_dir(staxx_access_dir()) ? fopen(staxx_access_dir().'/mcp-change.lock', 'ce') : false;
      if (!$lock || !flock($lock, LOCK_EX)) staxx_mcp_fail('StaXX could not lock the stacks for a change.');
    }
    $data = $tool['fn']($args);
    if ($lock) fclose($lock);
    $said = (string)($data['message'] ?? 'Done.');
    if (strlen(staxx_mcp_json($data)) > STAXX_MCP_RESULT_MAX) staxx_mcp_fail('That answer is too big to send. Ask for less.');
  } catch (StaxxMcpFail $e) {
    if ($outcome === 'ok') $outcome = 'failed';
    $said = $e->getMessage();
  } catch (Throwable $e) {
    error_log('StaXX: MCP tool '.$name.' failed: '.$e->getMessage());
    $outcome = 'failed';
    $said = 'StaXX could not do that just now.';
  }

  // Only a name of a known shape is logged, never the arguments.
  $target = '';
  foreach (['stack', 'container', 'name'] as $key) {
    $v = is_array($args) ? ($args[$key] ?? null) : null;
    if (is_string($v) && staxx_valid_path($v) && !($name === 'set_env_value' && $key === 'name')) { $target = $v; break; }
  }
  staxx_access_log_add(['time' => time(), 'ip' => $ip, 'request' => 'MCP '.$name, 'container' => $target,
                        'reason' => '', 'result' => $outcome, 'message' => $said, 'fold' => $tool['tick'] === 'look']);

  if ($outcome !== 'ok') return ['content' => [['type' => 'text', 'text' => $said]], 'isError' => true];
  $object = $data ?: new stdClass;
  return ['content' => [['type' => 'text', 'text' => staxx_mcp_json($object)]], 'structuredContent' => $object, 'isError' => false];
}

/* ---------------------------------------------------------------- helpers -- */

/** The compose file of an existing stack. */
function staxx_mcp_file(string $stack): string {
  $file = staxx_valid_path($stack) ? (staxx_stack_compose_map()[$stack] ?? '') : '';
  if ($file === '') staxx_mcp_fail('There is no stack with a compose file called "'.$stack.'". Call list_stacks.');
  return $file;
}

/** StaXX's own helper is left alone, however it came to be in a stack. */
function staxx_mcp_not_helper(string $stack): void {
  $mine = strcasecmp(staxx_path_leaf($stack), STAXX_CRYPT_CONTAINER) === 0;
  foreach (staxx_compose_meta(staxx_stack_compose_map()[$stack] ?? '')['services'] ?? [] as $service => $s) {
    if (strcasecmp((string)($s['container_name'] ?: $service), STAXX_CRYPT_CONTAINER) === 0) $mine = true;
  }
  if ($mine) staxx_mcp_fail(STAXX_CRYPT_CONTAINER.' is StaXX\'s own helper and is left alone.');
}

/**
 * The variables of a .env text, with the lines each one covers, so a quoted
 * value running over several lines is never read as further names.
 *
 * @return array<int,array{name:string,from:int,to:int}> indexes into $lines
 */
function staxx_mcp_env_entries(array $lines): array {
  $out = [];
  for ($i = 0, $n = count($lines); $i < $n; $i++) {
    if (!preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.\-]*)\s*(?:[=:]\s*(.*))?$/s', rtrim($lines[$i]), $m)) continue;
    $from  = $i;
    $value = $m[2] ?? '';
    $q     = $value[0] ?? '';
    if ($q === '"' || $q === "'") {
      $closed = '/(?<!\\\\)(?:\\\\\\\\)*'.$q.'/';
      $rest = substr($value, 1);
      while (!preg_match($closed, $rest) && $i + 1 < $n) $rest = $lines[++$i];
    }
    $out[] = ['name' => $m[1], 'from' => $from, 'to' => $i];
  }
  return $out;
}

function staxx_mcp_env_text(string $stack): string {
  return (string)@file_get_contents(staxx_stack_dir($stack).'/.env');
}

/** What is at a stack's compose, override and .env just now; null for absent. */
function staxx_mcp_on_disk(string $stack): array {
  $dir   = staxx_stack_dir($stack);
  $files = staxx_compose_files(staxx_find_compose_file($dir));
  $read  = fn(string $f) => $f !== '' && is_file($f) ? (string)file_get_contents($f) : null;
  return [
    'composeName'  => isset($files[0]) ? basename($files[0]) : 'compose.yaml',
    'overrideName' => isset($files[1]) ? basename($files[1]) : '',
    'compose'      => $read($files[0] ?? ''),
    'override'     => $read($files[1] ?? ''),
    'env'          => $read($dir.'/.env'),
  ];
}

/**
 * Compose's resolved reading of a set of files that need not be saved yet: they
 * are written to a private folder and read as if they sat in the stack's own.
 */
function staxx_mcp_read_copy(array $set, string $dir, string &$error): ?array {
  $error = '';
  $base  = staxx_access_dir();
  if (!staxx_private_dir($base)) { $error = 'StaXX could not make a private folder to check this in.'; return null; }
  // Left by a call that was cut off; they can hold passwords.
  foreach (glob($base.'/try.*') ?: [] as $old) {
    if (filemtime($old) < time() - 300) staxx_sh('rm -rf '.escapeshellarg($old), 5);
  }
  $tmp = $base.'/try.'.bin2hex(random_bytes(8));
  if (!@mkdir($tmp, 0700)) { $error = 'StaXX could not make a private folder to check this in.'; return null; }

  $files = [];
  $ok = true;
  foreach (['compose' => $set['composeName'], 'override' => $set['overrideName']] as $key => $name) {
    if ($set[$key] === null) continue;
    $files[] = $tmp.'/'.$name;
    $ok = staxx_atomic_write($tmp.'/'.$name, $set[$key], 0600) && $ok;
  }
  // Always written and named to Compose, or it would read the real folder's .env.
  $ok = staxx_atomic_write($tmp.'/.env', (string)$set['env'], 0600) && $ok;

  $read = null;
  if ($ok) $read = staxx_mcp_guard_read($files, $dir, $error, $tmp.'/.env');
  else $error = 'StaXX could not write its private copy to check this.';
  foreach (array_merge($files, [$tmp.'/.env']) as $f) @unlink($f);
  @rmdir($tmp);
  return $read;
}

/**
 * The safety line: what would change between what is on disk ($before, null for
 * a new stack) and $after. Fails with the sentence when it is not allowed. $env
 * says it is the .env that changes.
 */
function staxx_mcp_check(?array $before, array $after, string $dir, bool $env = false): void {
  // The text first: Compose must not open what would be refused.
  foreach (['compose', 'override'] as $key) {
    if ($after[$key] === null) continue;
    $why = staxx_mcp_guard_text($after[$key], $dir, (string)($before[$key] ?? ''));
    if ($why !== '') staxx_mcp_fail($why);
  }
  $store = staxx_store_root();
  $error = '';
  // Unreadable as it stands, or new: nothing on disk excuses anything.
  $old = $before !== null && $before['compose'] !== null ? staxx_mcp_read_copy($before, $dir, $error) : null;
  $was = $old === null ? [] : staxx_mcp_guard_risks($old, $store);
  $new = staxx_mcp_read_copy($after, $dir, $error);
  if ($new === null) staxx_mcp_fail($error.' Nothing was saved.');
  $why = staxx_mcp_guard_refusal($was, staxx_mcp_guard_risks($new, $store));
  if ($why === '' && $old !== null) $why = staxx_mcp_guard_trusted($old, $was, $new);
  if ($why !== '') staxx_mcp_fail($why);
  if ($env && $old !== null && staxx_mcp_guard_env_files($old, $was)) {
    staxx_mcp_fail('An app here that can already reach the server itself takes its settings from a file, so StaXX '
                   .'cannot tell what this change would do. Make it in StaXX\'s editor.');
  }
}

/** The page may have saved while the check ran. */
function staxx_mcp_unchanged(string $stack, array $before): void {
  if (staxx_mcp_on_disk($stack) !== $before) {
    staxx_mcp_fail('The stack changed while this was being checked. Read it again, then retry. Nothing was saved.');
  }
}

/** Mark the versions this change made. $from is the record's next number beforehand. */
function staxx_mcp_label(string $stack, string $file, int $from): void {
  $hash = @hash_file('sha256', staxx_stack_dir($stack).'/'.$file);
  foreach (staxx_record_list($stack) as $v) {
    if ($v['n'] >= $from && $v['file'] === $file && $v['hash'] === $hash) {
      $error = '';
      staxx_record_name($stack, $v['n'], STAXX_RECORD_ASSISTANT, $error);
    }
  }
}

/** Save one checked file the way the page saves it. $key is compose, override or env. */
function staxx_mcp_save(string $stack, string $key, string $file, string $text): void {
  $from  = (int)(staxx_record_read($stack)['next'] ?? 1);
  $error = '';
  if ($key === 'compose') {
    $note = '';
    $needs = '';
    $refused = false;
    if (!staxx_save_stack($stack, $text, $error, $note, false, $needs, $refused)) {
      // Compose's own words may quote other files.
      staxx_mcp_fail($refused ? 'Compose refused this file, so nothing was saved.' : $error);
    }
  } else {
    if (!staxx_write_file($stack, $file, $text, true, $error)) staxx_mcp_fail($error);
    if ($key === 'override') {
      $note = '';
      staxx_record_capture($stack, $file, $note);
    }
  }
  if ($key !== 'env') {
    staxx_record_set_needs_fix(staxx_stack_dir($stack), '');
    staxx_mcp_label($stack, $file, $from);
  }
}

/* ------------------------------------------------------------- look tools -- */

function staxx_mcp_tool_list_stacks(array $a): array {
  $settings = staxx_access_settings();
  $rows = staxx_access_containers();
  $facts = array_column($rows === null ? [] : staxx_access_status($rows, !empty($settings['checks'])), null, 'name');
  $stacks = [];
  foreach (staxx_list_stacks() as $s) {
    $meta = $s['file'] !== '' ? staxx_compose_meta($s['file']) : ['services' => []];
    $apps = [];
    $seen = [];
    foreach (staxx_stack_containers($s) as $c) {
      $f = $facts[$c['name']] ?? [];
      $seen[$c['service']] = true;
      $apps[] = ['app' => $c['service'], 'container' => $c['name'],
                 'image' => (string)($meta['services'][$c['service']]['image'] ?? '')]
              + array_intersect_key($f, array_flip(['state', 'health', 'version', 'updateWaiting', 'uptime', 'restarts']));
    }
    foreach ($meta['services'] as $service => $m) {
      if (!isset($seen[$service])) $apps[] = ['app' => (string)$service, 'image' => (string)$m['image'], 'state' => 'not created'];
    }
    $stacks[] = ['name' => $s['name'], 'folder' => $s['folder'], 'running' => $s['running'], 'status' => $s['status'],
                 'updateWaiting' => in_array(true, array_column($apps, 'updateWaiting'), true),
                 'needsReview' => $s['review'], 'readable' => $s['parses'], 'apps' => $apps];
  }
  return ['folders' => staxx_folder_names(), 'stacks' => $stacks, 'dockerAnswers' => $rows !== null,
          'message' => count($stacks).' stacks.'];
}

const STAXX_MCP_KEYS_GUIDE = <<<'TEXT'
x-unraid keys are optional and Compose ignores them.
Top level `x-unraid` (the stack): overview (Markdown), category, project, support, readme, author, update, webhooks.
`services.<name>.x-unraid` (one app): icon, overview, project, support, webui, webui-network, update, webhooks, expose.
icon: a URL, a path in the stack folder (./icon.png), a selfh.st icon name (jellyfin) or a Font Awesome name.
webui: the app's web page, for example http://[IP]:[PORT:8096]/ ; webui-network: the network name it opens on.
update: {mode: manual|auto, delay: hours to wait in auto mode, notify: true|false or {found, installed, failed}}.
webhooks: a list of {event, url, enabled}; event is one of installed, failed, found, pinned, stopped, started, restarted, recreated, unhealthy, healthy, restarting.
expose: {domain, certificate (its Nginx Proxy Manager name), dns: true for a Pi-hole record, websockets, http2, enabled}.
TEXT;

function staxx_mcp_tool_read_stack(array $a): array {
  $stack = $a['stack'];
  $file  = staxx_mcp_file($stack);
  $disk  = staxx_mcp_on_disk($stack);
  $lines = explode("\n", (string)$disk['env']);
  $policy = [];
  foreach (array_keys(staxx_compose_meta($file)['services']) as $service) {
    $policy[$service] = staxx_update_policy($stack, (string)$service);
  }
  $boot = staxx_autostart_state(staxx_list_stacks());
  return [
    'stack'    => $stack,
    'compose'  => ['file' => $disk['composeName'], 'text' => staxx_mcp_hide((string)$disk['compose'])],
    'override' => $disk['override'] === null ? null
                  : ['file' => $disk['overrideName'], 'text' => staxx_mcp_hide($disk['override'])],
    'envNames' => array_values(array_unique(array_column(staxx_mcp_env_entries($lines), 'name'))),
    'startAtBoot' => $boot['available'] ? ($boot['stacks'][$stack]['mode'] ?? 'none') : 'unknown',
    'updates'  => $policy ?: new stdClass,
    'locked'   => staxx_stack_locked($stack, 'starting it'),
    'keysGuide' => STAXX_MCP_KEYS_GUIDE,
    'message'  => 'Read '.$stack.'.',
  ];
}

function staxx_mcp_tool_read_logs(array $a): array {
  $name  = $a['container'];
  $lines = $a['lines'] ?? 200;
  if ($lines < 1 || $lines > 1000) staxx_mcp_fail('"lines" must be from 1 to 1000.');
  $since = null;
  if (isset($a['since']) && ($since = staxx_access_time($a['since'])) === null) {
    staxx_mcp_fail('"since" must be written like 2026-01-31T14:05:00Z.');
  }
  if (strcasecmp($name, STAXX_CRYPT_CONTAINER) === 0) staxx_mcp_fail($name.' is StaXX\'s own helper and is left alone.');
  $rows = staxx_access_containers();
  if ($rows === null) staxx_mcp_fail('Docker is not answering.');
  $one = staxx_access_find($rows, $name);
  if ($one === null) staxx_mcp_fail('There is no container called '.$name.'.');
  $got = staxx_access_logs($one, $lines, $since);
  if ($got === []) staxx_mcp_fail('The logs of '.$name.' could not be read. Its logging setup may not keep any.');
  // Leaves room for what JSON adds, within the answer's own limit.
  if (strlen($got['text']) > 180000) $got = ['text' => substr($got['text'], -180000), 'truncated' => true] + $got;
  return $got;
}

function staxx_mcp_tool_server_facts(array $a): array {
  $ports = [];
  foreach (['tcp' => 'ss -ltnH', 'udp' => 'ss -lunH'] as $proto => $cmd) {
    $found = [];
    foreach (explode("\n", staxx_sh($cmd, 5)) as $line) {
      if (preg_match('/^\S+\s+\d+\s+\d+\s+\S*:(\d+)\s/', $line, $m)) $found[(int)$m[1]] = true;
    }
    ksort($found);
    $ports[$proto] = array_keys($found);
  }
  $appdata = staxx_appdata_root();
  $root = staxx_stack_root();
  $free = fn(string $p) => is_dir($p) ? (int)round((float)disk_free_space($p) / 1073741824) : null;
  return [
    'portsInUse' => $ports,
    'networks'   => array_map(fn($n) => ['name' => $n['name'], 'driver' => $n['driver'], 'subnet' => $n['subnet']],
                              staxx_docker_networks_with_subnets()),
    'appData'    => $appdata,
    'stacksFolder' => $root,
    'timeZone'   => staxx_server_timezone() ?: staxx_ident_timezone(),
    'freeGB'     => ['appData' => $free($appdata), 'stacks' => $free($root)],
    'PUID'       => 99,
    'PGID'       => 100,
    'message'    => 'Server facts.',
  ];
}

function staxx_mcp_catalogue(): void {
  $status = staxx_ca_status();
  if ($status['state'] === 'stale' || !$status['usable']) staxx_ca_refresh_start();
  if (!$status['usable']) staxx_mcp_fail('The applications catalogue is not ready. Try again in a minute.');
}

function staxx_mcp_tool_search_apps(array $a): array {
  staxx_mcp_catalogue();
  $apps = staxx_ca_search($a['query'], $a['category'] ?? '', 25);
  foreach ($apps as &$app) {
    unset($app['ic']);
    $app['ov'] = substr($app['ov'], 0, 300);
  }
  unset($app);
  return ['apps' => $apps, 'message' => count($apps).' apps found.'];
}

function staxx_mcp_tool_read_app(array $a): array {
  staxx_mcp_catalogue();
  $app = staxx_ca_app($a['app']);
  if ($app === null) staxx_mcp_fail('That app is no longer in the catalogue. Search again.');
  return ['app' => $app, 'message' => 'Read an app.'];
}

function staxx_mcp_tool_image_facts(array $a): array {
  $image = $a['image'];
  if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._\-/:@]{0,255}$#D', $image)) staxx_mcp_fail('That is not an image reference.');
  $facts = staxx_image_facts($image, staxx_local_image_config($image) ? 'local' : '', true);
  if (!empty($facts['off'])) staxx_mcp_fail('Looking up images is turned off in StaXX\'s settings.');
  return $facts + ['message' => 'Read what '.$image.' declares.'];
}

function staxx_mcp_tool_check_compose(array $a): array {
  $which = $a['file'] ?? 'compose';
  if (isset($a['stack'])) {
    staxx_mcp_file($a['stack']);
    $before = staxx_mcp_on_disk($a['stack']);
    $dir = staxx_stack_dir($a['stack']);
  } else {
    if ($which === 'override') staxx_mcp_fail('Name the stack this override belongs to.');
    $before = null;
    $dir = staxx_stack_root().'/.check';
  }
  $after = $before ?? ['composeName' => 'compose.yaml', 'overrideName' => '', 'compose' => null, 'override' => null, 'env' => null];
  $after[$which] = $a['compose'];
  if ($which === 'override' && $after['overrideName'] === '') $after['overrideName'] = 'compose.override.yaml';

  // The text check comes first: Compose must not open what it would refuse.
  $why = staxx_mcp_guard_text($a['compose'], $dir, (string)($before[$which] ?? ''));
  if ($why !== '') return ['valid' => false, 'accepted' => false, 'problem' => $why, 'message' => $why];
  $error = '';
  if (staxx_mcp_read_copy($after, $dir, $error) === null) {
    return ['valid' => false, 'accepted' => false, 'problem' => $error, 'message' => $error];
  }
  try {
    staxx_mcp_check($before, $after, $dir);
  } catch (StaxxMcpFail $e) {
    return ['valid' => true, 'accepted' => false, 'problem' => $e->getMessage(), 'message' => $e->getMessage()];
  }
  return ['valid' => true, 'accepted' => true, 'problem' => '', 'message' => 'The file is valid.'];
}

function staxx_mcp_tool_list_versions(array $a): array {
  staxx_mcp_file($a['stack']);
  $versions = array_map(fn($v) => ['n' => $v['n'], 'at' => staxx_access_iso($v['at']), 'file' => $v['file'],
                                   'size' => $v['size'], 'label' => $v['name']], staxx_record_list($a['stack']));
  return ['versions' => $versions, 'message' => count($versions).' versions.'];
}

/** @return array{entry:array,text:string} */
function staxx_mcp_version(string $stack, int $n): array {
  staxx_mcp_file($stack);
  foreach (staxx_record_list($stack) as $v) {
    if ($v['n'] !== $n) continue;
    $text = staxx_record_get($stack, $n);
    if ($text === null) staxx_mcp_fail('The stored copy of that version no longer matches what was recorded.');
    return ['entry' => $v, 'text' => $text];
  }
  staxx_mcp_fail('That version is not kept. Call list_versions.');
}

function staxx_mcp_tool_read_version(array $a): array {
  $v = staxx_mcp_version($a['stack'], $a['n']);
  return ['file' => $v['entry']['file'], 'at' => staxx_access_iso($v['entry']['at']),
          'text' => staxx_mcp_hide($v['text']), 'message' => 'Read version '.$a['n'].'.'];
}

function staxx_mcp_tool_job_result(array $a): array {
  $job = $a['job'];
  $log = STAXX_JOB_DIR.'/'.$job.'.log';
  if (!preg_match('/^[0-9a-f]{16}$/D', $job) || !is_file($log)) {
    staxx_mcp_fail('There is no such job. StaXX keeps a job\'s record for about an hour.');
  }
  $r = staxx_job_log($job, max(0, (int)filesize($log) - 16384));
  return ['job' => $job, 'finished' => $r['done'], 'exit' => $r['exit'], 'output' => staxx_mcp_hide(substr($r['text'], -4000)),
          'message' => !$r['done'] ? 'Still running.' : ($r['exit'] === 0 ? 'Finished.' : 'Finished with an error.')];
}

/* -------------------------------------------------------------- run tools -- */

function staxx_mcp_tool_run_stack(array $a): array {
  $stack = $a['stack'];
  $app   = $a['app'] ?? '';
  staxx_mcp_file($stack);
  staxx_mcp_not_helper($stack);
  $error = '';
  if ($a['action'] === 'update') {
    // Through the update queue, as from the page, so the running version is recorded for roll back.
    if (staxx_stack_gate($stack, 'updating it', $app, $error) === '') staxx_mcp_fail($error);
    if (!staxx_update_queue_add($stack, $app, $error)) staxx_mcp_fail($error);
    staxx_prune_jobs();
    $items = array_filter((array)(staxx_update_queue_tick()['items'] ?? []), fn($i) => ($i['stack'] ?? '') === $stack);
    $item = end($items) ?: [];
    if (($item['state'] ?? '') === 'failed') staxx_mcp_fail((string)($item['error'] ?? 'Could not start the update.'));
    if (($item['state'] ?? '') === 'running') return ['job' => $item['job'], 'message' => 'Updating '.$stack.'.'];
    return ['queued' => true, 'message' => $stack.' is in the update queue, behind other work. Check list_stacks later.'];
  }
  $verb = $a['action'] === 'start' ? 'up' : $a['action'];
  $job = staxx_start_job($stack, $verb, $error, $app);
  if ($job === '') staxx_mcp_fail($error);
  staxx_prune_jobs();
  return ['job' => $job, 'message' => staxx_job_verbs()[$verb]['label'].' of '.$stack.' has begun.'];
}

function staxx_mcp_tool_check_updates(array $a): array {
  $error = '';
  $job = staxx_update_check_start(($a['stack'] ?? '') !== '' ? $a['stack'] : 'all', false, $error);
  if ($job === '') staxx_mcp_fail($error);
  return ['job' => $job, 'message' => 'Checking for updates.'];
}

/* ----------------------------------------------------------- change tools -- */

function staxx_mcp_tool_create_stack(array $a): array {
  $folder = $a['folder'] ?? '';
  if (!staxx_valid_name($a['name'])) staxx_mcp_fail(STAXX_NAME_RULE);
  if ($folder !== '' && !in_array($folder, staxx_folder_names(), true)) {
    staxx_mcp_fail('There is no folder called "'.$folder.'". Make it with create_folder.');
  }
  $stack = ($folder === '' ? '' : $folder.'/').$a['name'];
  $start = !empty($a['start']);
  if ($start && empty(staxx_access_settings()['run'])) {
    staxx_mcp_fail('Starting is turned off in StaXX\'s settings. Create it without "start".');
  }
  $why = staxx_create_refusal($stack, false);
  if ($why !== '') staxx_mcp_fail($why);
  if (!staxx_name_free($a['name'], '', $clash)) staxx_mcp_fail($clash);

  $after = ['composeName' => 'compose.yaml', 'overrideName' => '', 'compose' => $a['compose'], 'override' => null, 'env' => null];
  staxx_mcp_check(null, $after, staxx_stack_dir($stack));
  staxx_mcp_save($stack, 'compose', 'compose.yaml', $a['compose']);

  $out = ['stack' => $stack, 'message' => 'Created '.$stack.'.'];
  if ($start) {
    $error = '';
    $job = staxx_start_job($stack, 'up', $error);
    if ($job === '') $out['message'] .= ' It was not started: '.$error;
    else $out['job'] = $job;
  }
  return $out;
}

function staxx_mcp_tool_edit_stack(array $a): array {
  $stack = $a['stack'];
  $key   = $a['file'];
  staxx_mcp_file($stack);
  staxx_mcp_not_helper($stack);
  $before = staxx_mcp_on_disk($stack);
  if ($before[$key] === null) staxx_mcp_fail('This stack has no '.$key.' file.');
  if (!$a['edits']) staxx_mcp_fail('Give at least one edit.');
  $text = $before[$key];
  foreach ($a['edits'] as $i => $e) {
    $n = 'Edit '.($i + 1).': ';
    if (strpos($e['old_text'].$e['new_text'], STAXX_MCP_HIDDEN) !== false) {
      staxx_mcp_fail($n.'it holds '.STAXX_MCP_HIDDEN.'. Choose text around the hidden value instead. Nothing was saved.');
    }
    if ($e['old_text'] === '') staxx_mcp_fail($n.'"old_text" is empty. Nothing was saved.');
    $at = strpos($text, $e['old_text']);
    if ($at === false) staxx_mcp_fail($n.'"old_text" is not in the file. Nothing was saved.');
    if (strpos($text, $e['old_text'], $at + 1) !== false) {
      staxx_mcp_fail($n.'"old_text" is in the file more than once; include more of its surroundings. Nothing was saved.');
    }
    $text = substr_replace($text, $e['new_text'], $at, strlen($e['old_text']));
  }
  if ($text === $before[$key]) staxx_mcp_fail('Those edits change nothing.');
  $after = [$key => $text] + $before;
  staxx_mcp_check($before, $after, staxx_stack_dir($stack));
  staxx_mcp_unchanged($stack, $before);
  staxx_mcp_save($stack, $key, $before[$key.'Name'], $text);
  return ['stack' => $stack, 'message' => 'Saved '.$before[$key.'Name'].' of '.$stack.'. It takes effect when the stack is next started or restarted.'];
}

function staxx_mcp_tool_set_env_value(array $a): array {
  $stack = $a['stack'];
  $name  = $a['name'];
  $value = $a['value'] ?? null;
  staxx_mcp_file($stack);
  staxx_mcp_not_helper($stack);
  if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $name)) staxx_mcp_fail('That is not a variable name.');
  // The environment beats .env, so the check would not see what a start might.
  if (getenv($name) !== false) staxx_mcp_fail($name.' is already set by the server itself. Choose another name.');
  $line = '';
  if ($value !== null) {
    if (strlen($value) > 8192 || preg_match('/[\x00\r\n]/', $value)) staxx_mcp_fail('A value must be one line of 8192 characters at most.');
    // Bare when it can be, else quoted so that Compose reads it back exactly.
    if (preg_match('#^[A-Za-z0-9_./:,@%+=\-]*$#D', $value)) $line = $name.'='.$value;
    elseif (strpos($value, "'") === false && substr($value, -1) !== '\\') $line = $name."='".$value."'";
    elseif (!preg_match('/["\\\\$]/', $value)) $line = $name.'="'.$value.'"';
    else staxx_mcp_fail('That value mixes quotes with $ or \\, which .env cannot hold safely. Set it in StaXX\'s editor.');
  }

  $before = staxx_mcp_on_disk($stack);
  $text  = (string)$before['env'];
  $lines = $text === '' ? [] : preg_split('/(?<=\n)/', $text, -1, PREG_SPLIT_NO_EMPTY);
  $mine  = array_values(array_filter(staxx_mcp_env_entries($lines), fn($e) => $e['name'] === $name));
  if ($value === null && !$mine) staxx_mcp_fail('There is no "'.$name.'" in this stack\'s .env.');
  $eol = strpos($text, "\r\n") !== false ? "\r\n" : "\n";
  foreach (array_reverse($mine, true) as $i => $e) {
    array_splice($lines, $e['from'], $e['to'] - $e['from'] + 1, $i === 0 && $value !== null ? [$line.$eol] : []);
  }
  if (!$mine) {
    if ($lines && substr($lines[count($lines) - 1], -1) !== "\n") $lines[count($lines) - 1] .= $eol;
    $lines[] = $line.$eol;
  }
  $new = implode('', $lines);

  $dir = staxx_stack_dir($stack);
  // A file a person pointed elsewhere must not be steered by a value.
  foreach (['compose', 'override'] as $key) {
    if ($before[$key] !== null && preg_match('/\$\{?'.$name.'\b/', $before[$key]) && staxx_mcp_guard_text($before[$key], $dir) !== '') {
      staxx_mcp_fail('This file names something outside the stack\'s folder and uses '.$name.'. Change it in StaXX\'s editor.');
    }
  }
  staxx_mcp_check($before, ['env' => $new] + $before, $dir, true);
  staxx_mcp_unchanged($stack, $before);
  staxx_mcp_save($stack, 'env', '.env', $new);
  return ['stack' => $stack, 'message' => ($value === null ? 'Removed ' : 'Set ').$name.' in '.$stack.'.'];
}

function staxx_mcp_tool_restore_version(array $a): array {
  $stack = $a['stack'];
  $v = staxx_mcp_version($stack, $a['n']);
  staxx_mcp_not_helper($stack);
  $before = staxx_mcp_on_disk($stack);
  $file = $v['entry']['file'];
  $key  = staxx_is_override_name($file) ? 'override' : 'compose';
  $after = [$key => $v['text']] + $before;
  if ($key === 'override') {
    if ($before['overrideName'] !== '' && $before['overrideName'] !== $file) staxx_mcp_fail('This stack now uses a differently named override file.');
    $after['overrideName'] = $file;
  }
  if ($before[$key] === $v['text']) staxx_mcp_fail('The file already matches that version.');
  staxx_mcp_check($before, $after, staxx_stack_dir($stack));
  staxx_mcp_unchanged($stack, $before);
  $name = $key === 'override' ? $file : $before['composeName'];
  staxx_mcp_save($stack, $key, $name, $v['text']);
  return ['stack' => $stack, 'message' => 'Put version '.$a['n'].' of '.$name.' back.'];
}

function staxx_mcp_tool_create_folder(array $a): array {
  $error = '';
  $name = staxx_folder_create($a['name'], $error);
  if ($name === '') staxx_mcp_fail($error);
  return ['folder' => $name, 'message' => 'Made the folder '.$name.'.'];
}

function staxx_mcp_tool_move_stack(array $a): array {
  staxx_mcp_file($a['stack']);
  staxx_mcp_not_helper($a['stack']);
  $error = '';
  $moved = staxx_folder_assign($a['stack'], $a['folder'], $error);
  if ($moved === '') staxx_mcp_fail($error);
  return ['stack' => $moved, 'message' => 'It is now '.$moved.'.'];
}

function staxx_mcp_tool_rename_stack(array $a): array {
  $stack = $a['stack'];
  $file = staxx_mcp_file($stack);
  staxx_mcp_not_helper($stack);
  // The page stops and restarts a running stack around a rename; here it is asked for.
  foreach (staxx_stack_containers(['name' => $stack, 'leaf' => staxx_path_leaf($stack), 'project' => '', 'file' => $file]) as $c) {
    if (in_array(strtolower($c['state']), ['running', 'restarting', 'paused'], true)) {
      staxx_mcp_fail($stack.' is running. Stop it with run_stack first, then rename it.');
    }
  }
  $error = '';
  $renamed = staxx_rename_stack($stack, $a['name'], $error);
  if ($renamed === '') staxx_mcp_fail($error);
  if ($renamed !== $stack) staxx_folders_follow_rename($stack, $renamed);
  return ['stack' => $renamed, 'message' => 'It is now '.$renamed.'.'];
}

function staxx_mcp_tool_set_start_at_boot(array $a): array {
  staxx_mcp_file($a['stack']);
  $error = '';
  if (!staxx_autostart_set(staxx_list_stacks(), $a['stack'], '', $a['on'], $error)) staxx_mcp_fail($error);
  return ['stack' => $a['stack'], 'message' => $a['stack'].($a['on'] ? ' starts' : ' no longer starts').' at boot.'];
}

function staxx_mcp_tool_remove_stack(array $a): array {
  $stack = $a['stack'];
  if ($a['confirm'] !== $stack) staxx_mcp_fail('"confirm" must be the stack\'s name, exactly. Nothing was removed.');
  staxx_mcp_file($stack);
  staxx_mcp_not_helper($stack);
  $error = '';
  $archive = null;
  $note = '';
  if (!staxx_archive_stack($stack, $error, true, $archive, $note)) staxx_mcp_fail($error);
  staxx_start_forget($stack);
  return ['archive' => (string)$archive, 'note' => (string)$note, 'message' => 'Removed '.$stack.'; a zip is in the archive.'];
}
