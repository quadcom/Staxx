<?PHP
/* StaXX — the MCP safety line (PLAN_266): what an AI assistant may not add to a
 * stack, and what is kept out of what it reads.
 * Copyright 2026, StaXX contributors.
 *
 * The assistant may have been misled by text it read, so everything here fails
 * closed: a file that cannot be understood is refused, not passed.
 *
 * WHICH PARSER. Unraid's PHP has no YAML parser to lean on, and
 * staxx_yaml_flatten() is a reader for listings, not a parser. So the check
 * that runs before Compose opens anything still uses Compose's own parser: the
 * assistant's text is indented under an `x-` key of a tiny wrapper file, where
 * Compose resolves anchors, merge keys, tags and every spelling exactly as it
 * will later, but acts on none of it — no include, extends or env_file below an
 * `x-` key is ever opened. Every line is indented, so nothing in the text can
 * climb out of the wrapper; the few other things YAML treats as a line break
 * are refused for the same reason.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Defines.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';

const STAXX_MCP_HIDDEN = '[hidden]';

/* ----------------------------------------------------------------- paths -- */

/** $path with '.', '..' and doubled slashes worked out on paper. */
function staxx_mcp_guard_clean(string $path): string {
  $out = [];
  foreach (explode('/', $path) as $part) {
    if ($part === '' || $part === '.') continue;
    if ($part === '..') array_pop($out); else $out[] = $part;
  }
  return '/'.implode('/', $out);
}

/**
 * Where $path really leads, following links one part at a time. Unlike
 * realpath() it copes with a path that does not exist yet and with a link
 * whose target is missing. Null for a loop or a link that cannot be read.
 */
function staxx_mcp_guard_real(string $path): ?string {
  clearstatcache();
  $todo = explode('/', $path);
  $done = '';
  $hops = 0;
  while ($todo) {
    $part = array_shift($todo);
    if ($part === '' || $part === '.') continue;
    if ($part === '..') { $done = substr($done, 0, (int)strrpos($done, '/')); continue; }
    $next = $done.'/'.$part;
    if (is_link($next)) {
      $to = (string)@readlink($next);
      if ($to === '' || ++$hops > 40) return null;
      if ($to[0] === '/') $done = '';
      $todo = array_merge(explode('/', $to), $todo);
      continue;
    }
    $done = $next;
  }
  return $done === '' ? '/' : $done;
}

function staxx_mcp_guard_within(string $path, string $base): bool {
  return $path === $base || strpos($path, rtrim($base, '/').'/') === 0;
}

/** /mnt/user/X, /mnt/cache/X and /mnt/disk1/X are one place on Unraid. */
function staxx_mcp_guard_share(string $path): string {
  return preg_replace('#^/mnt/(?!(?:disks|remotes)(?:/|$))[^/]+(?=/|$)#', '/mnt/*', $path);
}

/* ------------------------------------------------- before Compose reads it -- */

/** Compose's own reading of the text, one entry per YAML document, or null. */
function staxx_mcp_guard_parse(string $yaml): ?array {
  $cmd = staxx_compose_cmd();
  if ($cmd === '' || strlen($yaml) > 1048576) return null;

  $yaml = str_replace("\r\n", "\n", $yaml);
  if (strncmp($yaml, "\xEF\xBB\xBF", 3) === 0) $yaml = substr($yaml, 3);
  // Control characters and YAML's other line breaks would start a line this
  // does not indent. Invalid UTF-8 makes preg_match() answer false.
  if (preg_match('/[\x00-\x08\x0B-\x1F\x7F\x{85}\x{2028}\x{2029}\x{FEFF}]/u', $yaml) !== 0) return null;

  $docs = [[]];
  foreach (explode("\n", $yaml) as $line) {
    if (preg_match('/^---[ \t]*(#.*)?$/', $line)) { $docs[] = []; continue; }
    if (preg_match('/^(---[ \t]|\.\.\.([ \t]|$)|%)/', $line)) return null;
    $docs[count($docs) - 1][] = '  '.$line;
  }

  $wrap = "services:\n  guard:\n    image: guard\n";
  $want = [];
  foreach ($docs as $i => $lines) {
    $wrap .= "x-doc$i:\n".implode("\n", $lines)."\n";
    if (preg_grep('/^\s*[^\s#]/', $lines)) $want[] = "x-doc$i";
  }

  // An empty folder of its own, so no .env is picked up.
  $tmp = sys_get_temp_dir().'/staxx-guard-'.bin2hex(random_bytes(8));
  if (!@mkdir($tmp, 0700)) return null;
  $code = 1;
  $out  = '';
  if (@file_put_contents($tmp.'/compose.yaml', $wrap) === strlen($wrap)) {
    $out = staxx_sh($cmd.' -p staxxguard --project-directory '.escapeshellarg($tmp)
         . ' -f '.escapeshellarg($tmp.'/compose.yaml').' config --no-interpolate --format json', 20, $code);
  }
  @unlink($tmp.'/compose.yaml');
  @rmdir($tmp);

  $data = $code === 0 ? json_decode($out, true) : null;
  if (!is_array($data)) return null;
  $read = [];
  foreach ($want as $key) {
    if (!array_key_exists($key, $data)) return null;
    $read[] = $data[$key];
  }
  return $read;
}

/** '' when $ref plainly names a file inside $dir, otherwise why not. */
function staxx_mcp_guard_ref($ref, string $dir, bool $compose): string {
  if (!is_string($ref) || $ref === '') return 'is not written as a plain file name';
  if (strpos($ref, '$') !== false) return 'uses a variable';
  // A colon covers web, git, oci and drive-letter forms; Compose also takes a
  // bare github.com/ address as a repository.
  if ($ref[0] === '/' || $ref[0] === '~' || strpos($ref, '\\') !== false || strpos($ref, ':') !== false
      || stripos($ref, 'github.com/') === 0 || in_array('..', explode('/', $ref), true)) {
    return 'points outside the stack’s folder';
  }
  $base = staxx_mcp_guard_real($dir);
  $real = staxx_mcp_guard_real($dir.'/'.$ref);
  if ($base === null || $real === null || !staxx_mcp_guard_within($real, $base)) {
    return 'points outside the stack’s folder';
  }
  // A file Compose reads as more configuration must be an existing YAML file,
  // and not one of StaXX's own copies.
  if ($compose && (!preg_match('/\.ya?ml$/i', $real) || !is_file($real)
      || strpos($real.'/', '/.staxx/') !== false)) {
    return 'does not name a compose file in the stack’s folder';
  }
  return '';
}

/** A value that may be one item or a list of them. */
function staxx_mcp_guard_list($v): array {
  if ($v === null) return [];
  return is_array($v) && array_is_list($v) ? $v : [$v];
}

/** A mapping with its keys lower-cased, or null when it is not a mapping. */
function staxx_mcp_guard_map($v): ?array {
  if ($v === null || $v === []) return [];
  return is_array($v) && !array_is_list($v) ? array_change_key_case($v) : null;
}

/**
 * Every setting that makes Compose open a file, as [setting, part, whose, value,
 * read as compose], or null when the documents cannot be judged. "Whose" is the
 * app or the definition it sits on, so a reference cannot be passed from one to
 * another and still count as the same.
 */
function staxx_mcp_guard_refs(?array $docs): ?array {
  if ($docs === null) return null;
  $refs = [];
  foreach ($docs as $doc) {
    $doc = staxx_mcp_guard_map($doc);
    if ($doc === null || isset($doc['<<'])) return null;

    foreach (staxx_mcp_guard_list($doc['include'] ?? null) as $item) {
      if (is_string($item)) { $refs[] = ['include', 'path', '', $item, true]; continue; }
      $item = staxx_mcp_guard_map($item);
      if ($item === null || !isset($item['path'])) return null;
      $paths = staxx_mcp_guard_list($item['path']);
      foreach ($paths as $p) $refs[] = ['include', 'path', '', $p, true];
      foreach (staxx_mcp_guard_list($item['env_file'] ?? null) as $p) $refs[] = ['include', 'env_file', $paths, $p, false];
      if (isset($item['project_directory'])) {
        $refs[] = ['include', 'project_directory', $paths, $item['project_directory'], false];
      }
    }

    // The maps are only checked here; they are walked under their own names.
    foreach (['services', 'secrets', 'configs'] as $section) {
      if (staxx_mcp_guard_map($doc[$section] ?? null) === null) return null;
    }
    foreach ((array)($doc['services'] ?? []) as $name => $service) {
      $service = staxx_mcp_guard_map($service);
      if ($name === '<<' || $service === null || isset($service['<<'])) return null;
      foreach (staxx_mcp_guard_list($service['env_file'] ?? null) as $item) {
        $refs[] = ['env_file', '', $name, is_array($item) ? ($item['path'] ?? null) : $item, false];
      }
      foreach (staxx_mcp_guard_list($service['label_file'] ?? null) as $item) {
        $refs[] = ['label_file', '', $name, $item, false];
      }
      $extends = $service['extends'] ?? null;
      if ($extends !== null && !is_string($extends)) {
        $extends = staxx_mcp_guard_map($extends);
        if ($extends === null) return null;
        if (isset($extends['file'])) $refs[] = ['extends', '', $name, $extends['file'], true];
      }
    }

    foreach (['secrets', 'configs'] as $kind) {
      foreach ((array)($doc[$kind] ?? []) as $name => $def) {
        if ($def === null) continue;
        $def = staxx_mcp_guard_map($def);
        if ($def === null) return null;
        if (isset($def['file'])) $refs[] = [$kind, '', $name, $def['file'], false];
      }
    }
  }
  return $refs;
}

/**
 * The check on one compose file's text, before Compose opens anything it names.
 * '' when the change names nothing new outside $dir, otherwise the refusal.
 * $before is the file as it stands: what a person already wrote there stays.
 */
function staxx_mcp_guard_text(string $yaml, string $dir, string $before = ''): string {
  $refs = staxx_mcp_guard_refs(staxx_mcp_guard_parse($yaml));
  if ($refs === null) {
    return 'StaXX could not read this compose file well enough to check it is safe, so it was not '
         . 'accepted. Write it as plain YAML, or make the change in StaXX’s editor.';
  }

  $stands = [];
  if ($before !== '') {
    foreach (staxx_mcp_guard_refs(staxx_mcp_guard_parse($before)) ?? [] as $ref) {
      $stands[json_encode(array_slice($ref, 0, 4))] = true;
    }
  }

  foreach ($refs as $found) {
    if (isset($stands[json_encode(array_slice($found, 0, 4))])) continue;
    [$setting, , , $ref, $compose] = $found;
    $why = staxx_mcp_guard_ref($ref, $dir, $compose);
    if ($why !== '') {
      return 'This was not accepted: a “'.$setting.'” entry '.$why.'. An AI assistant may only name '
           . 'files inside the stack’s own folder; add anything else in StaXX’s editor.';
    }
  }
  return '';
}

/* ---------------------------------------------------------- Compose's view -- */

/**
 * Compose's error with anything it may have quoted from a file taken out. A
 * quoted word survives only when it is a key in the compose files, which is how
 * service and volume names stay readable.
 */
function staxx_mcp_guard_scrub(string $error, array $files): string {
  $keys = '';
  foreach ($files as $f) $keys .= "\n".@file_get_contents($f);

  $lines = preg_grep('/^\s*$|level=(warn|info)|^time=/', explode("\n", $error), PREG_GREP_INVERT);
  $text  = trim(preg_replace('/\s+/', ' ', implode(' ', $lines)));
  // These are followed by the offending line itself, not always closed off.
  $text  = preg_replace('/(unterminated quoted value|in variable name|unexpected character).*$/i', '$1', $text);
  $text  = preg_replace_callback(
    '/"(?:\\\\.|[^"\\\\])*+"?|`[^`]*+`?|(?<![A-Za-z])\'[^\']*\'?/',
    function (array $m) use ($keys): string {
      $word = trim($m[0], '"\'`');
      $safe = preg_match('/^[A-Za-z0-9_.\-]{1,63}$/', $word)
           && preg_match('/^[ \t\-]*'.preg_quote($word, '/').'[ \t]*:/m', $keys);
      return $safe ? '“'.$word.'”' : '…';
    }, $text);
  return substr($text, 0, 400);
}

/**
 * What Docker already holds under these volume names, asked in one read-only
 * call. A volume made earlier keeps its own settings whatever the file says.
 */
function staxx_mcp_guard_volumes(array $names): array {
  if (!$names) return ['answered' => true, 'found' => []];
  $bin  = getenv('STAXX_DOCKER_BIN') ?: staxx_docker_bin();
  $log  = sys_get_temp_dir().'/staxx-guard-'.bin2hex(random_bytes(8)).'.log';
  $code = 1;
  $out  = staxx_sh(escapeshellarg($bin).' volume inspect -- '.implode(' ', array_map('escapeshellarg', $names))
        . ' 2>'.escapeshellarg($log), 10, $code);
  $said = trim((string)@file_get_contents($log, false, null, 0, 8192));
  @unlink($log);

  $list = json_decode($out, true);
  // A missing name also fails the call. Docker being away prints "[]" too, so
  // only "no such volume" lines count as an answer.
  $answered = is_array($list) && ($code === 0 || ($code === 1 && $said !== ''
              && !preg_grep('/no such volume/i', explode("\n", $said), PREG_GREP_INVERT)));
  $found = [];
  foreach (is_array($list) ? $list : [] as $v) {
    if (isset($v['Name'])) {
      $found[$v['Name']] = ['driver' => (string)($v['Driver'] ?? ''), 'options' => (array)($v['Options'] ?? [])];
    }
  }
  return ['answered' => $answered, 'found' => $found];
}

/**
 * What Compose makes of the files, every profile on so nothing hides in an
 * inactive one. $dir is the stack's own folder, wherever the files are.
 * $envFile stands in for that folder's .env, for values not yet saved.
 */
function staxx_mcp_guard_read(array $files, string $dir, string &$error, string $envFile = ''): ?array {
  $error = '';
  $cmd = staxx_compose_cmd();
  if ($cmd === '') { $error = 'Docker Compose is not available, so the file could not be checked.'; return null; }
  if ($envFile !== '') $cmd .= ' --env-file '.escapeshellarg($envFile);

  $log  = sys_get_temp_dir().'/staxx-guard-'.bin2hex(random_bytes(8)).'.log';
  $code = 1;
  $out  = staxx_sh($cmd.' --project-directory '.escapeshellarg($dir).' '.staxx_compose_file_args($files)
        . ' --profile '.escapeshellarg('*').' config --no-env-resolution --format json 2>'.escapeshellarg($log), 20, $code);
  $said = (string)@file_get_contents($log, false, null, 0, 8192);
  @unlink($log);

  $data = $code === 0 ? json_decode($out, true) : null;
  if (!is_array($data)) {
    $why   = staxx_mcp_guard_scrub($said, $files);
    $error = 'Compose could not read these files'.($why !== '' ? ': '.$why : '.');
    return null;
  }
  // staxx_mcp_guard_risks() needs to know which folder is the stack's own.
  $data['x-staxx-dir'] = $dir;
  $names = [];
  foreach ((array)($data['volumes'] ?? []) as $key => $def) $names[] = (string)($def['name'] ?? $key);
  $data['x-staxx-volumes'] = staxx_mcp_guard_volumes($names);

  // The reading above has every env_file already folded into the app's
  // environment and its name gone; only the uninterpolated one still names it.
  $raw = json_decode(staxx_sh($cmd.' --project-directory '.escapeshellarg($dir).' '.staxx_compose_file_args($files)
       . ' --profile '.escapeshellarg('*').' config --no-interpolate --no-env-resolution --format json', 20, $code), true);
  if ($code !== 0 || !is_array($raw)) { $error = 'Compose could not read these files.'; return null; }
  $data['x-staxx-env'] = [];
  foreach ((array)($raw['services'] ?? []) as $name => $s) {
    foreach (staxx_mcp_guard_list($s['env_file'] ?? null) as $e) {
      $data['x-staxx-env'][$name][] = is_array($e) ? (string)($e['path'] ?? '') : (string)$e;
    }
  }
  return $data;
}

/* ----------------------------------------------------------------- risks -- */

/** What is risky about mounting this host path, or ''. */
function staxx_mcp_guard_path(string $path, string $stack, string $store): string {
  if ($path === '' || $path[0] !== '/') return 'a host path that cannot be checked';
  if (stripos($path, 'docker.sock') !== false) return 'the Docker socket';
  // Docker tidies '..' on paper before mounting, the kernel follows links
  // first; judge both.
  foreach ([staxx_mcp_guard_clean($path), $path] as $candidate) {
    $real = staxx_mcp_guard_real($candidate);
    if ($real === null) return 'a host path that cannot be checked';
    if (stripos($real, 'docker.sock') !== false) return 'the Docker socket';
    $share = staxx_mcp_guard_share($real);
    if ($stack !== '' && staxx_mcp_guard_within($share, staxx_mcp_guard_share($stack))
        && !preg_match('#/\.staxx(/|$)#', substr($share, strlen(staxx_mcp_guard_share($stack))))) continue;
    if (!staxx_mcp_guard_within($real, '/mnt')) return 'a host folder outside /mnt';
    if (substr_count($real, '/') < 3) return 'the whole of /mnt, or a whole disk, pool or user share tree';
    if ($store !== '') {
      $own = staxx_mcp_guard_share($store);
      if (staxx_mcp_guard_within($share, $own) || staxx_mcp_guard_within($own, $share)) {
        return 'a folder holding StaXX’s own files';
      }
    }
  }
  return '';
}

/** Whether a volume's options take it anywhere but Docker's own space or memory. */
function staxx_mcp_guard_opts(array $opts): bool {
  $tmpfs = ($opts['type'] ?? '') === 'tmpfs' && strpos((string)($opts['o'] ?? ''), 'bind') === false;
  return $opts && !$tmpfs;
}

/** True when $path is a file or folder of the stack's own. */
function staxx_mcp_guard_own($path, string $stack): bool {
  if (!is_string($path) || $stack === '') return false;
  $real = staxx_mcp_guard_real($path !== '' && $path[0] === '/' ? $path : $stack.'/'.$path);
  return $real !== null && staxx_mcp_guard_within($real, $stack)
      && !preg_match('#/\.staxx(/|$)#', substr($real, strlen($stack)));
}

function staxx_mcp_guard_remote(string $ref): bool {
  return (bool)preg_match('#://|^(git@|oci:|github\.com/)|\.git(\#|$)#i', $ref);
}

/**
 * Every setting in a resolved reading that reaches the server itself, as
 * key (app, kind and value) => plain words. The words never carry a value:
 * a value may have been filled in from .env, which the assistant must not see.
 * The keys do, so they are for comparing only and are never shown.
 */
function staxx_mcp_guard_risks(array $config, string $storeRoot): array {
  $risks = [];
  $dir   = (string)($config['x-staxx-dir'] ?? '');
  $stack = $dir === '' ? '' : (string)staxx_mcp_guard_real($dir);
  $store = $storeRoot === '' ? '' : (string)staxx_mcp_guard_real($storeRoot);
  // A "stack folder" that is the store, or near the top of the disk, excuses nothing.
  if ($stack === $store || substr_count($stack, '/') < 3) $stack = '';

  foreach ((array)($config['services'] ?? []) as $name => $s) {
    $add = function (string $kind, $value, string $words) use (&$risks, $name): void {
      $risks[$name.'|'.$kind.'|'.json_encode($value)] = $words.' for “'.$name.'”';
    };
    // A writable mount also counts as the read-only one, so tightening a
    // mount passes and loosening it does not.
    $mount = function (string $kind, $value, bool $ro, string $words) use ($add): void {
      $add($kind.' ro', $value, $words);
      if (!$ro) $add($kind.' rw', $value, $words);
    };

    if (!empty($s['privileged']))     $add('privileged', true, 'privileged mode');
    if (!empty($s['use_api_socket'])) $add('api', true, 'access to Docker itself (use_api_socket)');
    if (!empty($s['provider']))       $add('provider', $s['provider'], 'a provider program');
    if (!empty($s['cgroup_parent']))  $add('cgroup_parent', $s['cgroup_parent'], 'a cgroup_parent');
    foreach ((array)($s['cap_add'] ?? []) as $v) $add('cap_add', $v, 'extra system powers (cap_add)');
    foreach ((array)($s['security_opt'] ?? []) as $v) {
      // The one option that only ever tightens.
      if (!preg_match('/^no-new-privileges([:=]true)?$/', (string)$v)) $add('security_opt', $v, 'a security_opt setting');
    }
    foreach ((array)($s['sysctls'] ?? []) as $k => $v) $add('sysctl', [$k, $v], 'a kernel setting (sysctls)');
    foreach ((array)($s['device_cgroup_rules'] ?? []) as $v) $add('cgroup_rule', $v, 'a device_cgroup_rules entry');
    foreach (['pid', 'ipc', 'userns_mode', 'cgroup', 'uts', 'network_mode'] as $key) {
      $v = (string)($s[$key] ?? '');
      // Host networking is ordinary; the other "host" settings are not.
      if (($v === 'host' && $key !== 'network_mode') || preg_match('/^(container|ns):/', $v)) {
        $add($key, $v, 'a shared host or container space ('.$key.')');
      }
    }
    if (!in_array((string)($s['runtime'] ?? ''), ['', 'runc', 'io.containerd.runc.v2', 'nvidia'], true)) {
      $add('runtime', $s['runtime'], 'an unusual runtime');
    }
    foreach ((array)($s['devices'] ?? []) as $device) {
      $src = is_array($device) ? (string)($device['source'] ?? '') : explode(':', (string)$device)[0];
      if (strpos($src, 'nvidia.com/gpu=') === 0) continue;
      $real = (string)staxx_mcp_guard_real($src);
      if (staxx_mcp_guard_within(staxx_mcp_guard_clean($src), '/dev/dri')
          && staxx_mcp_guard_within($real, '/dev/dri') && $src[0] === '/') continue;
      $add('device', $device, 'a hardware device other than /dev/dri');
    }
    $gpus = array_merge((array)($s['gpus'] ?? []), (array)($s['deploy']['resources']['reservations']['devices'] ?? []));
    foreach ($gpus as $g) {
      if (!is_array($g) || ($g['driver'] ?? '') !== 'cdi') continue;
      if (preg_grep('#^nvidia\.com/gpu=#', (array)($g['device_ids'] ?? []), PREG_GREP_INVERT)) {
        $add('cdi', $g, 'a hardware device (cdi)');
      }
    }
    foreach ((array)($s['volumes_from'] ?? []) as $v) {
      if (strpos((string)$v, 'container:') === 0) $add('volumes_from', $v, 'another container’s folders (volumes_from)');
    }
    foreach (['post_start', 'pre_start', 'pre_stop'] as $hook) {
      foreach ((array)($s[$hook] ?? []) as $h) {
        if (!empty($h['privileged'])) $add($hook, $h, 'a privileged '.$hook.' command');
      }
    }

    foreach ((array)($s['volumes'] ?? []) as $v) {
      if (!is_array($v)) { $add('volume', $v, 'a mount that cannot be checked'); continue; }
      $type = $v['type'] ?? '';
      $src  = str_replace('$$', '$', (string)($v['source'] ?? ''));
      $ro   = !empty($v['read_only']);
      if ($type === 'bind') {
        $why = staxx_mcp_guard_path($src, $stack, $store);
        if ($why !== '') $mount('bind', $src, $ro, $why);
      } elseif ($type === 'volume') {
        $def    = $config['volumes'][$src] ?? [];
        $driver = (string)($def['driver'] ?? '');
        $opts   = (array)($def['driver_opts'] ?? []);
        if (($driver !== '' && $driver !== 'local') || staxx_mcp_guard_opts($opts)) {
          $mount('named volume', [$driver, $opts], $ro, 'a named volume that reaches a host or network path');
        }
        if ($src === '') continue;   // a new anonymous volume
        $real = (string)($def['name'] ?? $src);
        $fact = $config['x-staxx-volumes']['found'][$real] ?? null;
        if ($fact !== null) {
          if ($fact['driver'] !== 'local' || staxx_mcp_guard_opts($fact['options'])) {
            $mount('docker volume', $real, $ro, 'an existing Docker volume that reaches a host or network path');
          }
        } elseif (!empty($def['external']) && empty($config['x-staxx-volumes']['answered'])) {
          $mount('docker volume', $real, $ro, 'an outside Docker volume that could not be checked');
        }
      } elseif ($type !== 'tmpfs' && $type !== 'image') {
        $add('volume', $v, 'an unusual kind of mount');
      }
    }

    $build = (array)($s['build'] ?? []);
    foreach (['secrets', 'configs'] as $kind) {
      $refs = (array)($s[$kind] ?? []);
      if ($kind === 'secrets') $refs = array_merge($refs, (array)($build['secrets'] ?? []));
      foreach ($refs as $r) {
        $from = is_array($r) ? (string)($r['source'] ?? '') : (string)$r;
        $file = $config[$kind][$from]['file'] ?? null;
        if ($file !== null && !staxx_mcp_guard_own($file, $stack)) {
          $add($kind, $file, 'a file from outside the stack’s folder ('.$kind.')');
        }
      }
    }

    if (!$build) continue;
    if (!empty($build['privileged']))              $add('build privileged', true, 'a privileged build');
    if (($build['network'] ?? '') === 'host')      $add('build network', 'host', 'a build on the host network');
    foreach (['entitlements', 'ssh', 'secrets', 'outputs'] as $key) {
      if (!empty($build[$key])) $add('build '.$key, $build[$key], 'build '.$key);
    }
    foreach (['cache_from', 'cache_to'] as $key) {
      foreach ((array)($build[$key] ?? []) as $v) {
        if (preg_match('/type\s*=\s*local/i', (string)$v)) $add('build '.$key, $v, 'a build cache in a host folder');
      }
    }
    $context = (string)($build['context'] ?? '');
    $remote  = staxx_mcp_guard_remote($context);
    if ($context !== '' && ($remote || !staxx_mcp_guard_own($context, $stack))) {
      $add('build context', $context, 'a build from outside the stack’s folder');
    }
    foreach ((array)($build['additional_contexts'] ?? []) as $k => $v) {
      // A list is written "name=path".
      $v = is_int($k) ? (string)substr((string)strstr((string)$v, '='), 1) : (string)$v;
      if (preg_match('#^(docker-image://|service:)#', $v)) continue;
      if (staxx_mcp_guard_remote($v) || !staxx_mcp_guard_own($v, $stack)) {
        $add('build extra context', $v, 'a build context from outside the stack’s folder');
      }
    }
    $file = (string)($build['dockerfile'] ?? '');
    if ($file !== '' && !$remote) {
      $full = $file[0] === '/' ? $file : rtrim($context !== '' ? $context : $stack, '/').'/'.$file;
      if (!staxx_mcp_guard_own($full, $stack)) $add('dockerfile', $full, 'a Dockerfile from outside the stack’s folder');
    }
  }
  return $risks;
}

/** '' when $after adds nothing risky to $before, otherwise the refusal. */
function staxx_mcp_guard_refusal(array $before, array $after): string {
  $added = array_values(array_unique(array_diff_key($after, $before)));
  if (!$added) return '';
  if (count($added) > 5) {
    $added = array_merge(array_slice($added, 0, 5), [(count($added) - 5).' more']);
  }
  $last = array_pop($added);
  $list = $added ? implode(', ', $added).' and '.$last : $last;
  return 'This change would add '.$list.', which an AI assistant is not allowed to do. '
       . 'If you want it, add it yourself in StaXX’s editor.';
}

/* ------------------------------------------------------------ trusted apps -- */

/** The apps that carry at least one risk. */
function staxx_mcp_guard_risky(array $risks): array {
  $names = [];
  foreach (array_keys($risks) as $key) $names[explode('|', (string)$key, 2)[0]] = true;
  return array_map('strval', array_keys($names));
}

/** Mappings in key order, so only a real difference shows. Lists keep theirs. */
function staxx_mcp_guard_sorted($v) {
  if (!is_array($v)) return $v;
  if (!array_is_list($v)) ksort($v);
  return array_map('staxx_mcp_guard_sorted', $v);
}

/**
 * Everything about an app that decides what runs in it. What is left out is all
 * an assistant may change; a key not named here counts, known or not.
 */
function staxx_mcp_guard_fixed(array $config, string $name): string {
  $s = (array)$config['services'][$name];
  foreach (['labels', 'annotations', 'restart', 'ports', 'expose', 'networks', 'dns', 'hostname',
            'container_name', 'mem_limit', 'cpus', 'logging', 'depends_on', 'stop_grace_period',
            'profiles'] as $free) unset($s[$free]);
  // The same repository at another tag or digest is an update.
  if (isset($s['image'])) $s['image'] = preg_replace(['/@.*$/', '/:[^:\/]*$/'], '', (string)$s['image']);
  if (isset($s['deploy'])) {
    unset($s['deploy']['resources']['limits'], $s['deploy']['resources']['reservations']['cpus'],
          $s['deploy']['resources']['reservations']['memory']);
    $prune = function ($v) use (&$prune) {
      return is_array($v) ? array_filter(array_map($prune, $v), fn($x) => $x !== [] && $x !== null) : $v;
    };
    $s['deploy'] = $prune($s['deploy']);
    if (!$s['deploy']) unset($s['deploy']);
  }

  // A definition the app uses is part of it, shared or not.
  $shared = [];
  foreach ((array)($s['volumes'] ?? []) as $v) {
    if (($v['type'] ?? '') === 'volume' && isset($v['source'])) {
      $shared['volumes'][$v['source']] = $config['volumes'][$v['source']] ?? null;
    }
  }
  foreach (['configs', 'secrets'] as $kind) {
    $refs = (array)($s[$kind] ?? []);
    if ($kind === 'secrets') $refs = array_merge($refs, (array)($s['build']['secrets'] ?? []));
    foreach ($refs as $r) {
      $from = is_array($r) ? (string)($r['source'] ?? '') : (string)$r;
      $shared[$kind][$from] = $config[$kind][$from] ?? null;
    }
  }
  return (string)json_encode(staxx_mcp_guard_sorted([$s, $shared]));
}

/**
 * A person trusted an app that can reach the server as it stands, so what runs
 * in it may not change. '' or the refusal. Removing the app is allowed.
 */
function staxx_mcp_guard_trusted(array $beforeConfig, array $beforeRisks, array $afterConfig): string {
  $changed = [];
  foreach (staxx_mcp_guard_risky($beforeRisks) as $name) {
    if (!isset($beforeConfig['services'][$name], $afterConfig['services'][$name])) continue;
    if (staxx_mcp_guard_fixed($beforeConfig, $name) !== staxx_mcp_guard_fixed($afterConfig, $name)) {
      $changed[] = '“'.$name.'”';
    }
  }
  if (!$changed) return '';
  return 'StaXX’s own rule: '.implode(' and ', $changed).' can already reach the server itself, so an AI '
       . 'assistant may not change what runs in it. Make this change in StaXX’s editor.';
}

/**
 * The files an app with a risk takes settings from. Their contents are not in
 * the reading, so a change to one of them has to be refused by its path.
 */
function staxx_mcp_guard_env_files(array $config, array $risks): array {
  $dir   = (string)($config['x-staxx-dir'] ?? '');
  $files = [];
  foreach (staxx_mcp_guard_risky($risks) as $name) {
    $s = (array)($config['services'][$name] ?? []);
    foreach ((array)($config['x-staxx-env'][$name] ?? []) as $e) $files[] = $e;
    foreach (['configs', 'secrets'] as $kind) {
      $refs = (array)($s[$kind] ?? []);
      if ($kind === 'secrets') $refs = array_merge($refs, (array)($s['build']['secrets'] ?? []));
      foreach ($refs as $r) {
        $def = $config[$kind][is_array($r) ? (string)($r['source'] ?? '') : (string)$r] ?? [];
        if (isset($def['file'])) $files[] = (string)$def['file'];
        // Filled from a variable when the app starts, so .env decides it.
        if (isset($def['environment'])) $files[] = '.env';
      }
    }
  }
  $real = [];
  foreach (array_filter($files, 'strlen') as $f) {
    $path = staxx_mcp_guard_real($f[0] === '/' ? $f : $dir.'/'.$f);
    if ($path !== null) $real[$path] = true;
  }
  return array_keys($real);
}

/* ---------------------------------------------------------------- hiding -- */

/** Whether a setting's name reads like something that holds a secret. */
function staxx_mcp_hide_name(string $name): bool {
  $words = preg_split('/[^a-z0-9]+/', strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name)), -1, PREG_SPLIT_NO_EMPTY);
  foreach ($words as $w) {
    $w = rtrim($w, '0123456789');
    // Whole words or endings, so KEYBOARD and TOKENIZER stay readable.
    if (preg_match('/password|passwd|passphrase|apikey|privatekey|secretkey|accesskey|authkey|credential/', $w)
        || preg_match('/(secret|secrets|token|tokens|pwd|creds)$/', $w)
        || preg_match('/(?<!com|by)pass$/', $w)
        || in_array($w, ['key', 'keys', 'auth', 'oauth', 'authorization'], true)) return true;
  }
  return false;
}

/** Marks [$from, $to) for hiding, unless what is there gives nothing away. */
function staxx_mcp_hide_span(string $t, int $from, int $to, string $name, array &$spans): void {
  $v = substr($t, $from, max(0, $to - $from));
  // ${VAR} only names where the secret is; a default written inside it does not.
  $rest = preg_replace('/\$\{[A-Za-z_]\w*(:?\?[^}]*)?\}|\$[A-Za-z_]\w*/', '', $v);
  if (preg_match('/^[\s:\/@._\-]*$/', $rest) || preg_match('/^(true|false|yes|no|on|off|null|~)$/i', $v)) return;
  if (preg_match('/(file|path|dir)$/i', $name) && strncmp($v, '/', 1) === 0) return;
  if (preg_match('/^(\$\{[A-Za-z_]\w*:?[\-+])(.+)\}$/s', $v, $m)) {
    $from += strlen($m[1]);
    $to   -= 1;
  }
  $spans[] = [$from, $to];
}

/** Where the lines indented past column $col, following the line at $pos, end. */
function staxx_mcp_hide_block(string $t, int $pos, int $col): int {
  $end = $pos + strcspn($t, "\r\n", $pos);
  $at  = $pos;
  while (($at = strpos($t, "\n", $at)) !== false) {
    $at++;
    $indent = strspn($t, ' ', $at);
    $len    = strcspn($t, "\r\n", $at);
    if (trim(substr($t, $at, $len)) === '') continue;
    if ($indent <= $col) break;
    $end = $at + $len;
  }
  return $end;
}

/** Whether $pos sits inside {…} or […] opened on its own line. */
function staxx_mcp_hide_flow(string $t, int $pos): bool {
  $from = (int)strrpos(substr($t, 0, $pos), "\n");
  $line = preg_replace('/"[^"]*"|\'[^\']*\'|\$\{[^}]*\}/', '', substr($t, $from, $pos - $from));
  return preg_match_all('/[{\[]/', $line) > preg_match_all('/[}\]]/', $line);
}

/** Hides the value starting at $p of a secret setting written at column $col. */
function staxx_mcp_hide_value(string $t, int $p, string $name, int $col, bool $flow, array &$spans, array &$aliases): void {
  while (preg_match('/\G[ \t]*[!&][^\s,\[\]{}]*(?=\s)/', $t, $m, 0, $p)) $p += strlen($m[0]);
  $p += strspn($t, " \t", $p);
  if ($p >= strlen($t)) return;
  $c = $t[$p];

  if ($c === '*') {
    if (preg_match('/\G\*([^\s,\[\]{}]+)/', $t, $m, 0, $p)) $aliases[$m[1]] = true;
  } elseif ($c === '"' || $c === "'") {
    $re = $c === '"' ? '/\G"(?:\\\\.|[^"\\\\])*+"/s' : "/\\G'(?:''|[^'])*+'/s";
    $to = preg_match($re, $t, $m, 0, $p) ? $p + strlen($m[0]) - 1 : strlen($t);
    staxx_mcp_hide_span($t, $p + 1, $to, $name, $spans);
  } elseif ($c === '|' || $c === '>') {
    $spans[] = [$p, staxx_mcp_hide_block($t, $p, $col)];
  } elseif ($c === "\n" || $c === "\r" || $c === '#') {
    // Nothing on this line: the value may be a scalar on the next.
    if (!preg_match('/\G[^\n]*\n(?:[ \t]*(?:#[^\n]*)?\r?\n)*( *)/', $t, $m, 0, $p)) return;
    $q = $p + strlen($m[0]);
    if (strlen($m[1]) <= $col || preg_match('/\G(-\s|\?\s|[{\[]|[^\n#"\'|>]*?:(\s|$))/', $t, $x, 0, $q)) return;
    staxx_mcp_hide_value($t, $q, $name, $col, $flow, $spans, $aliases);
  } elseif ($c !== '{' && $c !== '[') {
    if ($flow) {
      preg_match('/\G(?:\$\{[^}\n]*\}|[^,}\]\r\n])*/', $t, $m, 0, $p);
      $to = $p + strlen(rtrim($m[0]));
    } else {
      $line = substr($t, $p, strcspn($t, "\r\n", $p));
      $bare = preg_replace('/[ \t]+#.*$/', '', $line);
      $to   = $bare === $line ? staxx_mcp_hide_block($t, $p, $col) : $p + strlen($bare);
      while ($to > $p && strpos(" \t,", $t[$to - 1]) !== false) $to--;
    }
    staxx_mcp_hide_span($t, $p, $to, $name, $spans);
  }
}

/**
 * The text with secret-looking values replaced and every other byte kept. A
 * help, not a promise: an oddly named one is not caught.
 */
function staxx_mcp_hide(string $yaml): string {
  $spans = $aliases = [];
  $column = fn(int $at): int => $at - (int)strrpos("\n".substr($yaml, 0, $at), "\n");

  // name: value, block or flow.
  preg_match_all('/(?<![^\s{\[,])(?:(["\'])((?:(?!\1)[^\n]){1,120})\1[ \t]*:|([A-Za-z0-9_.\-]+)[ \t]*:(?=\s|$))/',
                 $yaml, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
  foreach ($found as $m) {
    $name = isset($m[3]) ? $m[3][0] : $m[2][0];
    if (!staxx_mcp_hide_name($name)) continue;
    staxx_mcp_hide_value($yaml, $m[0][1] + strlen($m[0][0]), $name, $column($m[0][1]),
                         staxx_mcp_hide_flow($yaml, $m[0][1]), $spans, $aliases);
  }

  // NAME=value: list entries, command options, query and connection strings.
  preg_match_all('/(?<![\w.\-])(-{0,2}[A-Za-z_][\w.\-]*)=/', $yaml, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
  foreach ($found as $m) {
    [$name, $at] = $m[1];
    if (!staxx_mcp_hide_name($name)) continue;
    $p    = $at + strlen($name) + 1;
    $prev = $at > 0 ? $yaml[$at - 1] : '';
    $next = $yaml[$p] ?? '';
    $re   = null;
    if ($prev === '"' || $prev === "'") {
      $re = '/\G(?:\\\\.|[^\\\\'.$prev.'])*+/s';
    } elseif ($next === '"' || $next === "'") {
      staxx_mcp_hide_value($yaml, $p, $name, $column($at), false, $spans, $aliases);
      continue;
    } elseif ($name[0] === '-') {
      $re = '/\G[^\s,\]"\']*/';
    } elseif ($prev !== '' && strpos('?&;', $prev) !== false) {
      $re = '/\G[^\s&;"\',]*/';
    } elseif (staxx_mcp_hide_flow($yaml, $at)) {
      $re = '/\G(?:\$\{[^}\n]*\}|[^,\]\r\n])*/';
    }
    if ($re !== null) {
      preg_match($re, $yaml, $v, 0, $p);
      $to = $p + strlen($v[0] ?? '');
    } else {
      $line = substr($yaml, $p, strcspn($yaml, "\r\n", $p));
      $bare = rtrim(preg_replace('/[ \t]+#.*$/', '', $line));
      $to   = $p + strlen($bare);
      // A list entry may run on to deeper lines.
      $head = substr($yaml, $at - $column($at), $column($at));
      if ($bare === $line && preg_match('/^( *)- +$/', $head, $h)) {
        $to = max($to, staxx_mcp_hide_block($yaml, $p, strlen($h[1])));
      }
    }
    staxx_mcp_hide_span($yaml, $p, $to, $name, $spans);
  }

  // --password value, and the same as two items of a command list.
  preg_match_all('/(?<![\w\-])--?([A-Za-z][\w\-]*)(?:["\']?[ \t]*,[ \t]*|[ \t]+)(?=[^\s\-])/',
                 $yaml, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
  foreach ($found as $m) {
    if (!staxx_mcp_hide_name($m[1][0])) continue;
    $p = $m[0][1] + strlen($m[0][0]);
    if (preg_match('/\G(["\'])((?:(?!\1)[^\n])*)\1/', $yaml, $v, PREG_OFFSET_CAPTURE, $p)) {
      staxx_mcp_hide_span($yaml, $v[2][1], $v[2][1] + strlen($v[2][0]), $m[1][0], $spans);
    } elseif (preg_match('/\G[^\s,\[\]{}"\'#|>&*]+/', $yaml, $v, 0, $p)) {
      staxx_mcp_hide_span($yaml, $p, $p + strlen($v[0]), $m[1][0], $spans);
    }
  }

  // scheme://user:password@host, under any name.
  preg_match_all('#[a-z][a-z0-9+.\-]*://[^\s/:@"\'\[\]]*:((?:\$\{[^}\n]*\}|[^\s/"\'])+)@#i',
                 $yaml, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
  foreach ($found as $m) {
    staxx_mcp_hide_span($yaml, $m[1][1], $m[1][1] + strlen($m[1][0]), '', $spans);
  }

  // A secret written once under an anchor and used by alias is hidden at the anchor.
  foreach (array_keys($aliases) as $alias) {
    preg_match_all('/&'.preg_quote((string)$alias, '/').'(?=\s)/', $yaml, $found, PREG_OFFSET_CAPTURE);
    foreach ($found[0] as [$text, $at]) {
      $col = strspn($yaml, ' ', $at - $column($at));
      staxx_mcp_hide_value($yaml, $at + strlen($text), 'secret', $col, false, $spans, $aliases);
    }
  }

  sort($spans);
  $merged = [];
  foreach ($spans as [$from, $to]) {
    if ($to <= $from) continue;
    $last = count($merged) - 1;
    if ($last >= 0 && $from < $merged[$last][1]) $merged[$last][1] = max($merged[$last][1], $to);
    else $merged[] = [$from, $to];
  }
  foreach (array_reverse($merged) as [$from, $to]) {
    $yaml = substr_replace($yaml, STAXX_MCP_HIDDEN, $from, $to - $from);
  }
  return $yaml;
}
