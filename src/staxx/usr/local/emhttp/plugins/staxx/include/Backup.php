<?PHP
/* StaXX — is the store actually in somebody's backup?
 * Copyright 2026, StaXX contributors.
 *
 * The compose files are the definition of the whole Docker setup, and nothing
 * backs them up by default. The Appdata Backup plugin — the tool most people
 * on Unraid already run — works from each CONTAINER's volume mappings, and a
 * plugin's own store is not a container volume, so it is never included. The
 * proof is on any box that has both: Compose Manager's project folder sits in
 * appdata beside StaXX's and appears in none of the archives. Being inside
 * appdata is not being backed up; somebody has to name the folder.
 *
 * So this file answers exactly one question — is StaXX's data store named in
 * that plugin's "include extra files/folders" list — and it does so READ-ONLY.
 * It never writes to that config. That file belongs to another plugin, their
 * settings page rewrites it wholesale on save, and the thing a bad write
 * would break is the backup this exists to protect.
 *
 * Two rules make it safe to depend on another plugin's private format:
 *
 *  1. Only ever assert the NEGATIVE. Missing file, unparseable JSON, renamed
 *     key, unexpected type — every one of those returns null, meaning "say
 *     nothing". A format change on their side switches this feature off; it
 *     can never invent an alarm.
 *  2. Never claim "backed up". Only ever "listed" or "not listed". Whether a
 *     run succeeds depends on their whole pipeline and an off-box destination
 *     that may not even be reachable. That a string is absent from a list
 *     just read is the only claim safe to make.
 *
 * There is deliberately no version check on their plugin: a version test rots
 * faster than a format does, and would turn a working read into a refusal.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
/* Stacks.php, not just Defines.php: staxx_stack_root() lives there, and
 * staxx_backup_covers_store() needs it alongside staxx_archive_root() and
 * staxx_config_root() from Defines.php. Nothing here is reached from
 * Stacks.php in return except through function_exists(), so there is no
 * loading order to get wrong. */
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';

if (defined('STAXX_BACKUP_LOADED')) return;
define('STAXX_BACKUP_LOADED', true);

/* All three live on the flash drive, so an answer built from them survives a
 * reboot — unlike anything under /usr/local/emhttp, which is rebuilt at boot.
 * The legacy CA name is checked too: it is the plugin this one replaced, and
 * an install that never migrated still has its marker and no new one. */
define('STAXX_AB_CONFIG',   '/boot/config/plugins/appdata.backup/config.json');
define('STAXX_AB_MARKERS',  '/boot/config/plugins/appdata.backup.plg,/boot/config/plugins/ca.backup2.plg');

// Where to send someone to fix it. Relative on purpose — a server is reached
// by hostname, by IP and by the remote-access domain, and a link naming one of
// those breaks on the other two.
define('STAXX_AB_SETTINGS_URL', '/Settings/AB.Main#includeFiles');

/**
 * Is the Appdata Backup plugin installed at all? Nothing else here is worth
 * asking otherwise, and someone who has chosen not to use it should never be
 * nagged about it.
 */
function staxx_backup_plugin_installed(): bool {
  foreach (explode(',', STAXX_AB_MARKERS) as $marker) {
    if (is_file($marker)) return true;
  }
  return false;
}

/** Trailing slashes and stray carriage returns off; '' if nothing is left. */
function staxx_backup_norm(string $p): string {
  $p = rtrim(trim(str_replace("\r", '', $p)), '/');
  return $p === '' ? '' : $p;
}

/**
 * The one folder StaXX owns and that therefore needs backing up: the data
 * store itself (staxx_store_root()), which holds stacks, archives and
 * config together. '' when no store has been chosen.
 *
 * PLAN_186: this used to name stacks and archives as two separate paths,
 * which left config/ — the settings file, updates.json and similar — out
 * of the answer entirely. One path covering the whole store means
 * Copy the path hands over a single folder, and nobody who names it that
 * way is ever told part of StaXX is missing.
 */
function staxx_backup_owned_paths(): array {
  $store = staxx_backup_norm(staxx_store_root());
  return $store === '' ? [] : [$store];
}

/**
 * Does one listed entry cover this path — is it the path itself, or a folder
 * the path sits inside?
 *
 * Generous about the one difference that is not a real one: /mnt/user/appdata
 * and /mnt/<pool>/appdata are the same directory when that share lives on that
 * pool, so an entry written either way counts. Both sides have to differ in
 * exactly that respect for the tails to be compared — two different pools
 * sharing a tail are genuinely different places, and treating them as one
 * would be the silence that hides a real gap.
 */
function staxx_backup_covers_one(string $entry, string $path): bool {
  if ($entry === '' || $path === '') return false;
  if ($entry === $path || strpos($path, $entry.'/') === 0) return true;

  if (!preg_match('#^/mnt/([^/]+)/(.+)$#', $entry, $me)) return false;
  if (!preg_match('#^/mnt/([^/]+)/(.+)$#', $path,  $mp)) return false;
  if (($me[1] === 'user') === ($mp[1] === 'user')) return false;

  return $me[2] === $mp[2] || strpos($mp[2], $me[2].'/') === 0;
}

/**
 * Is the store covered by this list of entries — named directly (or a parent
 * of it, via staxx_backup_covers_one()), OR the long way: stacks, archives
 * and config each named separately (or each covered by their own parent).
 * That second shape is what the dialog used to ask people to set up before
 * PLAN_186, so anyone who already did it that way is not told they are
 * missing anything, even though the one-path answer is now what is offered.
 */
function staxx_backup_covers_store(array $entries, string $storePath): bool {
  foreach ($entries as $entry) {
    if (staxx_backup_covers_one($entry, $storePath)) return true;
  }

  foreach ([staxx_stack_root(), staxx_archive_root(), staxx_config_root()] as $sub) {
    $sub = staxx_backup_norm($sub);
    if ($sub === '') return false;
    $found = false;
    foreach ($entries as $entry) {
      if (staxx_backup_covers_one($entry, $sub)) { $found = true; break; }
    }
    if (!$found) return false;
  }
  return true;
}

/**
 * The extras list from the backup plugin's config, normalised — or null when
 * no claim can be made about it. Null is the answer for a file that will not
 * read or parse, a key that is absent, and a key holding anything other than
 * a list of strings. See rule 1 in the file header: every one of those has to
 * mean "say nothing", never "not listed".
 *
 * No install check here on purpose. A missing config file is the same answer
 * as a missing plugin — say nothing — so testing both would be testing one
 * thing twice. staxx_backup_plugin_installed() exists for the separate
 * question of whether to offer a fix-it button at all.
 *
 * $configPath is a parameter so the test suite can hand it a fixture. Nothing
 * in the plugin passes it.
 */
function staxx_backup_entries(string $configPath = STAXX_AB_CONFIG): ?array {
  if (!is_file($configPath) || !is_readable($configPath)) return null;

  $raw = @file_get_contents($configPath);
  if ($raw === false || $raw === '') return null;

  $cfg = @json_decode($raw, true);
  if (!is_array($cfg) || !array_key_exists('includeFiles', $cfg)) return null;

  $list = $cfg['includeFiles'];
  // Their settings page stores this as an array, but it is a textarea behind
  // the scenes, so a single string of CRLF-separated lines is the other shape
  // worth accepting rather than reading as "nothing listed".
  if (is_string($list)) $list = preg_split('/\r\n|\r|\n/', $list);
  if (!is_array($list)) return null;

  $out = [];
  foreach ($list as $item) {
    if (!is_string($item)) return null;   // an unexpected shape: say nothing at all
    $item = staxx_backup_norm($item);
    if ($item !== '') $out[] = $item;
  }
  return $out;
}

/**
 * Which of StaXX's folders are named in that list, and which are missing.
 * Null when nothing can be said (see staxx_backup_entries()). An empty
 * 'missing' means the store is listed — which is still not a promise that a
 * backup will run, only that the folder is named. See
 * staxx_backup_covers_store() for what counts.
 *
 * @return array{listed:string[], missing:string[], url:string}|null
 */
function staxx_backup_coverage(string $configPath = STAXX_AB_CONFIG): ?array {
  $entries = staxx_backup_entries($configPath);
  if ($entries === null) return null;

  $listed = $missing = [];
  foreach (staxx_backup_owned_paths() as $path) {
    if (staxx_backup_covers_store($entries, $path)) $listed[] = $path; else $missing[] = $path;
  }

  return ['listed' => $listed, 'missing' => $missing, 'url' => STAXX_AB_SETTINGS_URL];
}

/**
 * Is this one path — an OLD store folder, after a move — still named in the
 * list? A move leaves the old entry behind pointing at a folder that no
 * longer exists, and the backup then keeps running, keeps reporting success,
 * and copies nothing. That silent version of a working backup is the worst
 * failure in this whole area, which is why it gets its own question.
 *
 * Null carries the same meaning as everywhere else here: no claim available.
 */
function staxx_backup_lists_path(string $path, string $configPath = STAXX_AB_CONFIG): ?bool {
  $entries = staxx_backup_entries($configPath);
  if ($entries === null) return null;

  $path = staxx_backup_norm($path);
  if ($path === '') return null;

  foreach ($entries as $entry) {
    if (staxx_backup_covers_one($entry, $path)) return true;
  }
  return false;
}

/**
 * Should the stack list page tell somebody their backup is set up the old
 * way — naming stacks and/or archives separately but not the store as a
 * whole? True only when the backup plugin is installed, its list can be
 * read, the store itself is NOT covered (see staxx_backup_covers_store()),
 * and at least one of stacks or archives IS covered on its own — the shape
 * the dialog used to ask for, before PLAN_186 asked for the store instead.
 *
 * Someone who never listed any of StaXX's folders gets no notice here —
 * that is not "set up the old way", it is "not set up at all", and the
 * ordinary dialog and self-test line already say so when asked. Plugin
 * absent, config unreadable, or the store already covered: false, per the
 * "only ever assert the negative" rule at the top of this file.
 *
 * $configPath is a parameter so the test suite can hand it a fixture, same
 * as its siblings above. $installed likewise: null (nothing in the plugin
 * ever passes anything else) asks staxx_backup_plugin_installed() for the
 * real answer, and the test suite can pass true or false directly instead
 * of depending on whether the box it happens to run on has the plugin.
 */
function staxx_backup_partial_notice(string $configPath = STAXX_AB_CONFIG, ?bool $installed = null): bool {
  if ($installed === null) $installed = staxx_backup_plugin_installed();
  if (!$installed) return false;

  $entries = staxx_backup_entries($configPath);
  if ($entries === null) return false;

  $store = staxx_backup_norm(staxx_store_root());
  if ($store === '' || staxx_backup_covers_store($entries, $store)) return false;

  foreach ([staxx_stack_root(), staxx_archive_root()] as $sub) {
    $sub = staxx_backup_norm($sub);
    if ($sub === '') continue;
    foreach ($entries as $entry) {
      if (staxx_backup_covers_one($entry, $sub)) return true;
    }
  }
  return false;
}

/**
 * The "allowedSources" value from the plugin's config, normalised: the only
 * folders its backup saves volumes from. Null when no claim can be made (same
 * silence rule as staxx_backup_entries(): file, key or shape wrong, or nothing
 * listed). It is a string of CRLF-separated lines in practice; a list is
 * accepted too. An empty list is null because "every folder is skipped" would
 * be an alarm built on a setting that was simply not understood.
 */
function staxx_backup_sources(string $configPath = STAXX_AB_CONFIG): ?array {
  if (!is_file($configPath) || !is_readable($configPath)) return null;
  $raw = @file_get_contents($configPath);
  if ($raw === false || $raw === '') return null;
  $cfg = @json_decode($raw, true);
  if (!is_array($cfg) || !array_key_exists('allowedSources', $cfg)) return null;

  $list = $cfg['allowedSources'];
  if (is_string($list)) $list = preg_split('/\r\n|\r|\n/', $list);
  if (!is_array($list)) return null;

  $out = [];
  foreach ($list as $item) {
    if (!is_string($item)) return null;
    $item = staxx_backup_norm($item);
    if ($item !== '') $out[] = $item;
  }
  return $out === [] ? null : $out;
}

/** Is $p the folder $root or somewhere inside it? */
function staxx_backup_under(string $p, string $root): bool {
  return $root !== '' && ($p === $root || strpos($p, $root.'/') === 0);
}

/**
 * The /mnt/user spelling the backup would save for a folder a container
 * binds, or null when there is nothing to say. Pure: every input is a
 * parameter. Appdata Backup keeps only volumes under its allowed folders, and
 * the same folder written by its pool or disk path (/mnt/<pool>/appdata/x)
 * is skipped without a word. Null when the folder is already allowed, is
 * covered by an include-files entry or lives in StaXX's own store (both are
 * backed up another way), is not under a pool, array disk or user0 at all
 * (shares, remote mounts, rootshare), or when the /mnt/user spelling would not
 * be allowed either, since then the fix would not help.
 *
 * @param string[] $allowed allowedSources, normalised
 * @param string[] $include includeFiles, normalised
 */
function staxx_backup_skip_suggestion(string $source, array $allowed, array $include, string $storeRoot): ?string {
  $source = staxx_backup_norm($source);
  if ($source === '' || !preg_match('#^/mnt/([^/]+)/(.+)$#', $source, $m)) return null;
  if (in_array($m[1], ['user', 'remotes', 'disks', 'addons', 'rootshare'], true)) return null;
  $candidate = '/mnt/user/'.$m[2];

  foreach (array_merge($allowed, $include) as $root) {
    if (staxx_backup_under($source, $root)) return null;
  }

  $store = staxx_backup_norm($storeRoot);
  if ($store !== '') {
    $roots = [$store];
    if (preg_match('#^/mnt/(?!user/)([^/]+)/(.+)$#', $store, $sm)) $roots[] = '/mnt/user/'.$sm[2];
    foreach ($roots as $r) {
      if (staxx_backup_under($source, $r) || staxx_backup_under($candidate, $r)) return null;
    }
  }

  foreach ($allowed as $root) {
    if (staxx_backup_under($candidate, $root)) return $candidate;
  }
  return null;
}

function staxx_backup_skips_file(): string {
  $cfg = staxx_config_root();
  return $cfg === '' ? '' : $cfg.'/backup-skips.json';
}

/**
 * Which folders do the containers on this server bind in a way Appdata Backup
 * skips? One `docker inspect` over every container, bind mounts only, leaving
 * out containers the plugin is told to skip anyway. Saved to backup-skips.json
 * for the page notice. Null when no claim can be made: plugin or setting
 * absent, or Docker cannot be asked.
 *
 * Each item: stack ('' when the container is not a StaXX stack), service,
 * container, source, target, suggest, fixable (the pool path is written in the
 * stack's compose file, so StaXX can rewrite it), note (when it is not, which
 * value to change), slow (the share is not exclusive, so /mnt/user costs
 * speed).
 *
 * @return ?array<int,array<string,mixed>>
 */
function staxx_backup_skips(string $configPath = STAXX_AB_CONFIG): ?array {
  $allowed = staxx_backup_sources($configPath);
  if ($allowed === null) return null;
  if (!staxx_docker_running()) return null;

  $include = staxx_backup_entries($configPath) ?? [];
  $cfg = @json_decode((string)@file_get_contents($configPath), true);
  $skipSet = is_array($cfg['containerSettings'] ?? null) ? $cfg['containerSettings'] : [];
  $store = staxx_store_root();

  $code = 1;
  $docker = escapeshellarg(staxx_docker_bin());
  $ids = trim(staxx_sh($docker.' ps -aq', 20, $code));
  if ($code !== 0) return null;
  $containers = [];
  if ($ids !== '') {
    $out = staxx_sh($docker.' inspect '.implode(' ', array_map('escapeshellarg', preg_split('/\s+/', $ids))), 60, $code);
    $containers = $code === 0 ? json_decode($out, true) : null;
    if (!is_array($containers)) return null;
  }

  // A container belongs to a stack when its working_dir label is that stack's folder.
  $dirs = [];
  foreach (staxx_stack_compose_map() as $rel => $file) $dirs[rtrim(staxx_stack_dir($rel), '/')] = [$rel, $file];

  $shares = @parse_ini_file('/var/local/emhttp/shares.ini', true) ?: [];
  $exclusive = [];
  foreach ($shares as $sec => $vals) {
    if (is_array($vals)) $exclusive[trim((string)$sec, '"')] = (($vals['exclusive'] ?? '') === 'yes');
  }

  $texts = [];
  $items = [];
  foreach ($containers as $c) {
    $name = ltrim((string)($c['Name'] ?? ''), '/');
    if (($skipSet[$name]['skip'] ?? '') === 'yes') continue;
    $labels = is_array($c['Config']['Labels'] ?? null) ? $c['Config']['Labels'] : [];
    $wd = rtrim((string)($labels['com.docker.compose.project.working_dir'] ?? ''), '/');
    [$rel, $file] = $dirs[$wd] ?? ['', ''];

    foreach (($c['Mounts'] ?? []) as $mnt) {
      if (($mnt['Type'] ?? '') !== 'bind') continue;
      $src = (string)($mnt['Source'] ?? '');
      $sug = staxx_backup_skip_suggestion($src, $allowed, $include, $store);
      if ($sug === null) continue;

      $root  = preg_replace('#^(/mnt/[^/]+/[^/]+).*$#', '$1', $src);
      $share = basename($root);

      $fixable = false;
      $note = '';
      if ($rel !== '') {
        if (!isset($texts[$rel])) $texts[$rel] = (string)@file_get_contents($file);
        $fixable = strpos($texts[$rel], $root) !== false;
        if (!$fixable) {
          $env = (string)@file_get_contents(staxx_stack_dir($rel).'/.env');
          $note = strpos($env, $root) !== false
            ? 'This folder comes from a setting in the stack\'s .env file. Change '.$root.' there to /mnt/user/'.$share.'.'
            : 'This folder comes from a setting outside the compose file, so StaXX cannot change it. Change '.$root.' to /mnt/user/'.$share.' where it is set.';
        }
      }

      $items[] = [
        'stack' => $rel, 'service' => (string)($labels['com.docker.compose.service'] ?? ''),
        'container' => $name, 'source' => $src, 'target' => (string)($mnt['Destination'] ?? ''),
        'suggest' => $sug, 'fixable' => $fixable, 'note' => $note,
        'slow' => !($exclusive[$share] ?? false),
      ];
    }
  }

  $save = staxx_backup_skips_file();
  if ($save !== '' && (is_dir(dirname($save)) || @mkdir(dirname($save), 0755, true))) {
    staxx_atomic_write($save, json_encode(['at' => time(), 'skips' => $items], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0600);
  }
  return $items;
}

/**
 * What the page and the endpoint read: the last saved scan, or null when none
 * has been saved yet.
 *
 * @return ?array{at:int, skips:array}
 */
function staxx_backup_skips_saved(): ?array {
  $file = staxx_backup_skips_file();
  $raw  = $file === '' ? false : @file_get_contents($file);
  $data = $raw === false ? null : json_decode($raw, true);
  return is_array($data) && is_array($data['skips'] ?? null) ? $data : null;
}

/**
 * Swap one folder prefix for another in compose text, line by line. $from
 * counts only where it ends a path (followed by /, a quote, a colon,
 * whitespace or the end of the line) and does not continue a longer name, so
 * /mnt/m2cache/appdata leaves /mnt/m2cache/appdata2 alone. Comment lines and
 * everything else on a line, line endings included, stay exactly as written
 * (rule 2: nothing the author wrote is lost).
 *
 * @return array{0:string,1:int} the new text and how many places changed
 */
function staxx_backup_replace_root(string $text, string $from, string $to): array {
  if ($from === '') return [$text, 0];
  $rx = '#(?<![\w./])'.preg_quote($from, '#').'(?=[/"\':\s]|$)#';
  $total = 0;
  $out = '';
  foreach (preg_split('/(?<=\n)/', $text) as $line) {
    $t = ltrim($line);
    if ($t !== '' && $t[0] === '#') { $out .= $line; continue; }
    $n = 0;
    $out .= preg_replace_callback($rx, function () use ($to) { return $to; }, $line, -1, $n);
    $total += $n;
  }
  return [$out, $total];
}

/**
 * Rewrite one stack's compose file so every pool-path folder the backup skips
 * is written as /mnt/user/<share>. Works from a fresh scan, never from
 * anything the browser sent. Goes through the ordinary save, so the old text
 * is in the stack's history and can be put back.
 *
 * @return array{changed?:array<int,array{0:string,1:string}>} empty on refusal, with $error set
 */
function staxx_backup_fix_stack(string $name, string &$error): array {
  $error = '';
  if (!staxx_valid_path($name)) { $error = 'That stack name is not valid.'; return []; }
  $locked = staxx_stack_locked($name, 'changing its folders');
  if ($locked !== '') { $error = $locked; return []; }

  $skips = staxx_backup_skips();
  if ($skips === null) { $error = 'StaXX could not read the backup plugin\'s settings or ask Docker, so nothing was changed.'; return []; }

  $pairs = [];
  foreach ($skips as $it) {
    if ($it['stack'] !== $name || !$it['fixable']) continue;
    $root = preg_replace('#^(/mnt/[^/]+/[^/]+).*$#', '$1', $it['source']);
    $pairs[$root] = '/mnt/user/'.basename($root);
  }
  if ($pairs === []) { $error = 'Nothing in this stack\'s compose file needs changing. Check the stack again.'; return []; }

  $file = staxx_find_compose_file(staxx_stack_dir($name));
  $body = $file === '' ? false : @file_get_contents($file);
  if ($body === false) { $error = 'No compose file could be read for this stack.'; return []; }

  $changed = [];
  foreach ($pairs as $from => $to) {
    [$body, $n] = staxx_backup_replace_root($body, $from, $to);
    if ($n > 0) $changed[] = [$from, $to];
  }
  if ($changed === []) { $error = 'Those folders are not written in the compose file, so nothing was changed.'; return []; }

  // Same save as every editor save: a stack with no history keeps its current
  // text as version one first, so the change can be undone.
  $note = '';
  staxx_record_seed($name, $note);
  $note = '';
  if (!staxx_save_stack($name, $body, $error, $note)) return [];
  return ['changed' => $changed];
}
?>
