<?PHP
/* StaXX — folders for organising stacks.
 * Copyright 2026, StaXX contributors.
 *
 * A FOLDER IS A DIRECTORY. There is no index, no ids, no membership file.
 * A stack at <root>/Media/jellyfin/ is in the folder "Media" because that is
 * where it is. Creating a folder is mkdir, renaming one is mv, and moving a
 * stack between folders is moving its directory.
 *
 * This used to be a separate presentational layer with its own folders.json
 * holding generated ids and a stack-name-to-folder map. That was the one index
 * in a project whose stated model is "a stack is a directory containing a
 * compose file, and nothing else — no database, no index, no metadata file",
 * and it showed: the modal said "Folder" meaning the directory the compose file
 * sat in, while the list said "folder" meaning something else entirely. Now
 * they are the same thing.
 *
 * What remains here is the one piece of it that genuinely has nowhere else to
 * live: whether a folder is shown collapsed. That is a note about the view and
 * not about the stacks, an empty folder still needs somewhere to keep it, and
 * it is stored on the server rather than in the browser so the layout is the
 * same on every device you open the page on.
 *
 * Folders are still one level deep. See staxx_scan_stacks().
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';

if (defined('STAXX_FOLDERS_LOADED')) return;
define('STAXX_FOLDERS_LOADED', true);

/**
 * Where folders.json lives: <store>/config/folders.json, or '' when no data
 * store has been chosen yet — a function rather than a constant because
 * that answer can change, and every caller below checks for '' rather than
 * building a path out of it, which would otherwise be a real,
 * writable-looking path at the root of the filesystem.
 */
function staxx_folders_file(): string {
  $cfg = staxx_config_root();
  return $cfg === '' ? '' : $cfg.'/folders.json';
}

/**
 * The stored view state.
 *
 * Shape:
 *   version    int
 *   collapsed  map of folder name => true
 *   icons      map of folder name => file name under config/icons/dash/
 *              (the Stacks-page folder icon; VERSION 4)
 *   start     the boot/display order block — see staxx_start_defaults()
 *
 * Only the collapsed ones are listed, so a folder nobody has touched needs no
 * entry and deleting this file loses nothing but which folders were shut.
 *
 * NOTE ON REMOVED FIELDS: this file used to carry `folders` (generated ids and
 * display names) and `assign` (stack name => folder id). Both are gone — the
 * directory tree answers those questions now. An older file's keys are simply
 * ignored, and because staxx_folders_save() writes back only what this
 * function returns, they are dropped the next time anything saves. That is a
 * one-way door and is intended, but worth being able to find.
 *
 * VERSION 3 adds `start`: the order things are shown and started in, plus
 * their boot waits (see PLAN_43). A version 1 or 2 file simply has no `start`
 * key, so staxx_start_normalise() fills in the defaults and everything looks
 * and behaves exactly as it did before — nothing to migrate.
 *
 * @return array{version:int, collapsed:array<string,bool>, start:array}
 */
function staxx_folders_load(bool $fresh = false): array {
  // Cached for the request: staxx_stack_children() asks for the start order
  // once per stack, and a 40-stack page has no business reading and decoding
  // the same small file 40 times. $fresh re-reads, which is how
  // staxx_folders_save() keeps the cache honest after a write.
  static $cache = null;
  if ($cache !== null && !$fresh) return $cache;

  $empty = ['version' => 4, 'collapsed' => [], 'icons' => [], 'start' => staxx_start_defaults()];

  $file = staxx_folders_file();
  if ($file === '' || !is_file($file)) return $cache = $empty;

  $data = json_decode((string)@file_get_contents($file), true);
  if (!is_array($data)) return $cache = $empty;

  $collapsed = [];

  // Version 1 kept the flag inside each folder record, alongside an id we no
  // longer have any use for. Read the names across so an existing install does
  // not open with every folder flung open.
  foreach ((array)($data['folders'] ?? []) as $f) {
    if (!is_array($f)) continue;
    $name = trim((string)($f['name'] ?? ''));
    if ($name !== '' && !empty($f['collapsed'])) $collapsed[$name] = true;
  }

  foreach ((array)($data['collapsed'] ?? []) as $name => $on) {
    if (is_string($name) && $on) $collapsed[$name] = true;
  }

  // A version 3 file has no `icons` key and loads as "no icons".
  $icons = [];
  foreach ((array)($data['icons'] ?? []) as $name => $file) {
    if (is_string($name) && $name !== '' && is_string($file) && $file !== '') $icons[$name] = $file;
  }

  return $cache = [
    'version'   => 4,
    'collapsed' => $collapsed,
    'icons'     => $icons,
    'start'     => staxx_start_normalise($data['start'] ?? []),
  ];
}

/**
 * Write folders.json, the whole document — temp-then-rename so a reader
 * never sees a half-written file, and json_encode() checked for failure
 * rather than trusted, since an unchecked one would write a near-empty "\n"
 * over every collapsed flag, drag order and boot wait already on disk.
 *
 * Does NOT lock. Every caller reaches this already holding the lock
 * staxx_folders_update() below takes on this file's actual path, which is
 * how every mutator in this file gets here. Locking a second time in here as
 * well would just make this call wait out its own caller's lock and then
 * time out.
 */
function staxx_folders_save(array $data, ?string &$error = null): bool {
  $error = '';
  $file = staxx_folders_file();
  if ($file === '') {
    $error = 'StaXX has nowhere to keep the folder layout yet — choose where its data should live first.';
    return false;
  }

  $dir = dirname($file);
  // Only the config folder INSIDE a store that exists — never the store root
  // itself. A recursive mkdir here quietly invented an empty store at the old
  // path the moment its pool went missing, which is exactly the case the
  // recovery card (PLAN_103) has to be able to see (found 2026-09-11).
  if (!staxx_store_reachable()) { $error = 'The data store is not reachable right now.'; return false; }
  if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
    $error = 'Could not create '.$dir;
    return false;
  }

  $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
  if ($json === false) {
    $error = 'Could not encode the folder layout, so nothing was written.';
    return false;
  }

  if (!staxx_atomic_write($file, $json."\n", null, $failed)) {
    $error = $failed === 'write' ? 'Could not write '.$file
                                  : 'Could not save '.$file.' — the temporary file could not be put in place.';
    return false;
  }

  staxx_folders_load(true);   // the cached copy is now a lie
  return true;
}

/**
 * Run one change to folders.json under a single lock spanning both the read
 * and the write — the atomic-mkdir trick staxx_update_lock() uses for its own,
 * longer-lived pass, held here just long enough that a second save started
 * while this one is still in flight waits for it, rather than starting from
 * the same stale read and silently overwriting it once both finish. $mutate
 * is handed the freshly-reloaded data (never the request-cached copy) and
 * returns what should be saved.
 */
function staxx_folders_update(callable $mutate, ?string &$error = null): bool {
  $error = '';
  $file = staxx_folders_file();
  if ($file === '') {
    $error = 'StaXX has nowhere to keep the folder layout yet — choose where its data should live first.';
    return false;
  }
  if (!staxx_mkdir_lock($file, $error)) return false;

  $data = $mutate(staxx_folders_load(true));
  $ok   = staxx_folders_save($data, $error);

  staxx_mkdir_unlock($file);
  return $ok;
}

/* --------------------------------------------------------- start order -- */

/** The shape of the `start` block when nothing has ever touched it. */
function staxx_start_defaults(): array {
  return [
    'folders'  => [],
    'stacks'   => [],
    'services' => [],
    'delay'    => [],
    'seen'     => '',
    'pending'  => false,
    'root'     => [],
  ];
}

/**
 * Coerce whatever was read back from disk into the exact shape above, every
 * key present and of the right type. Anything foreign (a stray scalar where a
 * list belongs, a non-numeric delay) is dropped rather than trusted — this is
 * the one gate between a hand-edited or corrupted file and the rest of the
 * plugin, so callers never have to guard against a missing key again.
 */
function staxx_start_normalise($raw): array {
  $raw = is_array($raw) ? $raw : [];
  $out = staxx_start_defaults();

  if (is_array($raw['folders'] ?? null)) {
    $out['folders'] = array_values(array_filter($raw['folders'], 'is_string'));
  }

  // The top level's own order — folder and loose-stack tokens interleaved.
  // Absent (or foreign) on an older file, which is exactly what makes a file
  // with no `root` key draw folders-then-loose-stacks, today's behaviour.
  if (is_array($raw['root'] ?? null)) {
    $out['root'] = array_values(array_filter($raw['root'], 'is_string'));
  }

  foreach (['stacks', 'services'] as $key) {
    if (!is_array($raw[$key] ?? null)) continue;
    foreach ($raw[$key] as $parent => $list) {
      if (is_string($parent) && is_array($list)) {
        $out[$key][$parent] = array_values(array_filter($list, 'is_string'));
      }
    }
  }

  if (is_array($raw['delay'] ?? null)) {
    foreach ($raw['delay'] as $key => $secs) {
      // Only non-zero values are kept — a zero-wait entry means nothing and
      // would otherwise accumulate forever as rows are dragged around.
      if (is_string($key) && is_numeric($secs) && (int)$secs !== 0) {
        $out['delay'][$key] = (int)$secs;
      }
    }
  }

  if (is_string($raw['seen'] ?? null)) $out['seen'] = $raw['seen'];
  $out['pending'] = !empty($raw['pending']);

  return $out;
}

/** The `start` block alone, normalised — the common case for a reader. */
function staxx_start_load(): array {
  return staxx_folders_load()['start'];
}

/** Replace the `start` block and save, leaving `collapsed` untouched. */
function staxx_start_store(array $start, ?string &$error = null): bool {
  return staxx_folders_update(function (array $data) use ($start) {
    $data['start'] = staxx_start_normalise($start);
    return $data;
  }, $error);
}

/**
 * Mutate the `start` block under the same lock the write itself takes:
 * $mutate is handed the freshly-reloaded, normalised block and returns what
 * it should become. staxx_start_store() alone cannot close this race for a
 * caller that read the block with staxx_start_load() before taking any
 * lock — that read can already be stale by the time a save follows it, so a
 * drag order saved from one tab and a boot-wait saved from another can have
 * the second overwrite the first's change rather than merge with it. Every
 * mutator that changes the `start` block from a fresh read should call this
 * instead of staxx_start_load() + staxx_start_store().
 */
function staxx_start_update(callable $mutate, ?string &$error = null): bool {
  return staxx_folders_update(function (array $data) use ($mutate) {
    $data['start'] = staxx_start_normalise($mutate(staxx_start_normalise($data['start'] ?? [])));
    return $data;
  }, $error);
}

/**
 * Arrange $names by $order: everything $order mentions, in that order, then
 * everything else in the order it already arrived in. A name in $order that
 * is not in $names is simply skipped — a stack can vanish from view for a
 * refresh (compose down, an import mid-flight) without losing its place once
 * it is back, which is why nothing here prunes $order itself.
 */
function staxx_start_sort(array $names, array $order): array {
  $remaining = array_flip($names);
  $result    = [];

  foreach ($order as $name) {
    if (is_string($name) && isset($remaining[$name])) {
      $result[] = $name;
      unset($remaining[$name]);
    }
  }
  foreach ($names as $name) {
    if (isset($remaining[$name])) $result[] = $name;
  }
  return $result;
}

/**
 * The top level's own order, as one interleaved list of tokens —
 * `folder:<name>` or `stack:<leaf>` — shared by the on-screen layout and the
 * boot projection so the two cannot disagree.
 *
 * $orderedFolders and $orderedLeaves are already sorted by their own lists
 * (the folder order and the '' stack order); this only decides how the two
 * SETS interleave, via `root`. A token `root` does not mention keeps today's
 * shape, because staxx_start_sort() falls back to the order it was handed —
 * every folder token before every loose-stack token — so a record with no
 * `root` key draws exactly what it always has.
 */
function staxx_start_root_tokens(array $orderedFolders, array $orderedLeaves, array $root): array {
  $tokens = array_merge(
    array_map(fn($f) => 'folder:'.$f, $orderedFolders),
    array_map(fn($s) => 'stack:'.$s, $orderedLeaves)
  );
  return staxx_start_sort($tokens, $root);
}

/** Is this a name compose would accept for a service? */
function staxx_start_valid_service_name(string $name): bool {
  return $name !== '' && strlen($name) <= 63 && (bool)preg_match('/^[A-Za-z0-9._-]+$/', $name);
}

/**
 * Save one sibling group's order after a drag: every folder, every folder's
 * stacks (or the ungrouped top level, $parent === ''), or one stack's
 * services. Refuses the whole call on any bad name — never writes a partial
 * list — because a partly-applied drag is worse than one that visibly failed.
 */
function staxx_start_order_set(string $scope, string $parent, array $names, string &$error): bool {
  $error = '';

  if (!in_array($scope, ['folders', 'stacks', 'services', 'root'], true)) {
    $error = 'That is not something StaXX knows how to order.';
    return false;
  }
  if (($scope === 'folders' || $scope === 'root') && $parent !== '') {
    $error = 'Folders have no parent to be ordered within.';
    return false;
  }
  // Checked against real folders on disk, not just against the naming rule —
  // a name that merely looks valid but does not exist would otherwise be
  // accepted here and quietly grow a "stacks" entry for a folder nobody can
  // ever see or clear.
  if ($scope === 'stacks' && $parent !== '' && !in_array($parent, staxx_folder_names(), true)) {
    $error = 'No such folder.';
    return false;
  }
  if ($scope === 'services' && !staxx_valid_path($parent)) {
    $error = 'Invalid stack name.';
    return false;
  }

  // The top level's own order is a mix of two kinds of thing, so each token
  // carries which kind it names — a bare name would be ambiguous the day a
  // folder and a loose stack happened to share one.
  $rootFolders = [];
  $rootLeaves  = [];
  foreach ($names as $name) {
    if ($scope !== 'root') {
      $valid = is_string($name) && (
        $scope === 'services' ? staxx_start_valid_service_name($name) : staxx_valid_name($name)
      );
      if (!$valid) {
        $error = $scope === 'services'
          ? 'Service names may only contain letters, numbers, dots, dashes and underscores, '
          . 'and must be 63 characters or fewer.'
          : staxx_folder_name_rule();
        return false;
      }
      continue;
    }

    if (!is_string($name)) {
      $error = 'That is not something StaXX can place at the top level.';
      return false;
    }
    if (str_starts_with($name, 'folder:')) {
      $folder = substr($name, 7);
      if (!in_array($folder, staxx_folder_names(), true)) {
        $error = 'No such folder.';
        return false;
      }
      $rootFolders[] = $folder;
    } elseif (str_starts_with($name, 'stack:')) {
      $leaf = substr($name, 6);
      if (!staxx_valid_name($leaf)) { $error = staxx_folder_name_rule(); return false; }
      $rootLeaves[] = $leaf;
    } else {
      $error = 'That is not something StaXX can place at the top level.';
      return false;
    }
  }

  $names = array_values($names);

  return staxx_start_update(function (array $start) use ($scope, $parent, $names, $rootFolders, $rootLeaves): array {
    if ($scope === 'folders')    $start['folders']          = $names;
    elseif ($scope === 'stacks') $start['stacks'][$parent]   = $names;
    elseif ($scope === 'services') $start['services'][$parent] = $names;
    else {
      // `root` is the top level's own order, but `folders` and the ''
      // stack list still have to agree with it — everything else in the
      // plugin reads one of those two, not `root` itself.
      $start['root']        = $names;
      $start['folders']     = $rootFolders;
      $start['stacks']['']  = $rootLeaves;
    }
    return $start;
  }, $error);
}

/**
 * Re-parent every start-block entry under one stack or folder path, when a
 * rename or a move changes it. Matches a services-map key or a delay key's
 * embedded path exactly (a single stack moving or being renamed) or as a
 * "$from/" prefix (a whole folder moving, carrying every stack beneath it).
 *
 * $to === '' means "drop the prefix" rather than "delete" — used when a
 * folder is dissolved and its stacks fold back to the top level, so
 * "Services/npm" becomes "npm" rather than vanishing. Deleting a stack
 * outright is staxx_start_drop()'s job, not this one, because unfolding a
 * single stack's own services to the top level (rather than removing them)
 * would collide with whatever is already down there.
 *
 * A folder-level delay key ("folder:NAME") only ever matches $from exactly,
 * and is simply dropped when $to is '' — there is no top-level equivalent of
 * a folder.
 */
function staxx_start_rekey(array &$start, string $from, string $to): void {
  // Webhook secrets and last calls are keyed by stack path too (PLAN_261).
  if (function_exists('staxx_webhook_rekey')) staxx_webhook_rekey($from, $to);
  $rename = function (string $path) use ($from, $to): ?string {
    if ($path === $from) return $to === '' ? null : $to;
    if (str_starts_with($path, $from.'/')) {
      $tail = substr($path, strlen($from) + 1);
      return $to === '' ? $tail : $to.'/'.$tail;
    }
    return $path;
  };

  $services = [];
  foreach ($start['services'] as $key => $order) {
    $newKey = $rename($key);
    if ($newKey !== null) $services[$newKey] = $order;
  }
  $start['services'] = $services;

  $delay = [];
  foreach ($start['delay'] as $key => $secs) {
    $at = strpos($key, ':');
    if ($at === false) { $delay[$key] = $secs; continue; }

    $level = substr($key, 0, $at);
    $path  = substr($key, $at + 1);

    if ($level === 'folder') {
      if ($path !== $from) $delay[$key] = $secs;
      elseif ($to !== '') $delay['folder:'.$to] = $secs;
      continue;
    }

    $newPath = $rename($path);
    if ($newPath !== null) $delay[$level.':'.$newPath] = $secs;
  }
  $start['delay'] = $delay;
}

/**
 * staxx_rename_stack() lives in Stacks.php, which sits below Folders.php in
 * the include order and must not depend on it — so the endpoint's
 * 'stack-rename' case calls this instead, to keep the stored order pointed
 * at the new name. Without it the drag position a rename inherits would
 * silently be lost.
 */
function staxx_folders_follow_rename(string $from, string $to): void {
  $folder = staxx_path_folder($from);
  staxx_folders_update(function (array $data) use ($folder, $from, $to): array {
    $start = $data['start'];
    $list  = $start['stacks'][$folder] ?? [];
    $pos   = array_search(staxx_path_leaf($from), $list, true);
    if ($pos !== false) $list[$pos] = staxx_path_leaf($to);
    $start['stacks'][$folder] = $list;
    // A loose stack's top-level token carries its leaf name too.
    if ($folder === '') {
      $ridx = array_search('stack:'.staxx_path_leaf($from), $start['root'], true);
      if ($ridx !== false) $start['root'][$ridx] = 'stack:'.staxx_path_leaf($to);
    }
    staxx_start_rekey($start, $from, $to);
    $data['start'] = $start;
    return $data;
  });
}

/** Drop every start-block entry that belongs to one stack, root and branch. */
function staxx_start_drop(array &$start, string $stack): void {
  if (function_exists('staxx_webhook_rekey')) staxx_webhook_rekey($stack, '');
  unset($start['services'][$stack]);

  foreach (array_keys($start['delay']) as $key) {
    $at = strpos($key, ':');
    if ($at === false) continue;
    $level = substr($key, 0, $at);
    $path  = substr($key, $at + 1);
    if ($level === 'folder') continue;
    if ($path === $stack || str_starts_with($path, $stack.'/')) unset($start['delay'][$key]);
  }
}

/**
 * A removed stack's place in the stored order, and its own service and wait
 * entries, so a later stack of the same name does not inherit them.
 */
function staxx_start_forget(string $name): void {
  $folder = staxx_path_folder($name);
  $leaf   = staxx_path_leaf($name);
  staxx_folders_update(function (array $data) use ($folder, $leaf, $name): array {
    $start = $data['start'];
    $start['stacks'][$folder] = staxx_start_list_remove($start['stacks'][$folder] ?? [], $leaf);
    // A loose stack also has its own spot in the top-level order.
    if ($folder === '') {
      $ridx = array_search('stack:'.$leaf, $start['root'], true);
      if ($ridx !== false) array_splice($start['root'], $ridx, 1);
    }
    staxx_start_drop($start, $name);
    $data['start'] = $start;
    return $data;
  });
}

/** Remove one leaf name from a stacks-order list, if it is there at all. */
function staxx_start_list_remove(array $list, string $leaf): array {
  $pos = array_search($leaf, $list, true);
  if ($pos !== false) array_splice($list, $pos, 1);
  return $list;
}

/**
 * A folder's name is now a directory name, so it has to survive being one.
 * The same gate every stack name goes through, for the same reason.
 */
function staxx_folder_valid_name(string $name): bool {
  return staxx_valid_name(trim($name));
}

/** The message shown whenever a folder name is refused. */
function staxx_folder_name_rule(): string {
  return 'Folder names may contain letters, numbers, dots, dashes and underscores, '
       . 'must start with a letter or number, and must be 63 characters or fewer. '
       . 'A folder is a real directory on disk now, so its name has to be one too.';
}

/** Is anything already using this name at the top of the stack root? */
function staxx_folder_taken(string $name, ?string &$what = null): bool {
  $scan = staxx_scan_stacks();

  foreach ($scan['folders'] as $f) {
    if (strcasecmp($f, $name) === 0) { $what = 'folder'; return true; }
  }
  foreach ($scan['stacks'] as $s) {
    if ($s['folder'] === '' && strcasecmp($s['leaf'], $name) === 0) {
      $what = 'stack';
      return true;
    }
  }
  return false;
}

function staxx_folder_create(string $name, string &$error): string {
  $error = '';
  $name  = trim($name);

  if (!staxx_folder_valid_name($name)) { $error = staxx_folder_name_rule(); return ''; }

  $what = '';
  if (staxx_folder_taken($name, $what)) {
    $error = 'There is already a '.$what.' called "'.$name.'".';
    return '';
  }

  $dir = staxx_stack_root().'/'.$name;
  if (!@mkdir($dir, 0755, true)) { $error = 'Could not create '.$dir; return ''; }

  // The tree's shape just changed on disk; see staxx_scan_stacks_reset().
  staxx_scan_stacks_reset();

  return $name;
}

/**
 * Rename a folder. This moves the directory, and with it every stack inside —
 * which does not disturb any of them, because a compose project is named after
 * the directory holding its file and that name is not the one changing.
 */
function staxx_folder_rename(string $from, string $to, string &$error): bool {
  $error = '';
  $to    = trim($to);

  if (!staxx_folder_valid_name($from)) { $error = 'No such folder.'; return false; }
  if (!staxx_folder_valid_name($to))   { $error = staxx_folder_name_rule(); return false; }
  if ($from === $to) return true;

  $root = staxx_stack_root();
  if (!is_dir($root.'/'.$from)) { $error = 'No such folder.'; return false; }

  $what = '';
  if (strcasecmp($from, $to) !== 0 && staxx_folder_taken($to, $what)) {
    $error = 'There is already a '.$what.' called "'.$to.'".';
    return false;
  }

  if (!@rename($root.'/'.$from, $root.'/'.$to)) {
    $error = 'Could not rename the folder on disk.';
    return false;
  }

  // The tree's shape just changed on disk; see staxx_scan_stacks_reset().
  staxx_scan_stacks_reset();

  staxx_folders_update(function (array $data) use ($from, $to): array {
    if (!empty($data['collapsed'][$from])) {
      unset($data['collapsed'][$from]);
      $data['collapsed'][$to] = true;
    }
    if (isset($data['icons'][$from])) {
      $data['icons'][$to] = $data['icons'][$from];
      unset($data['icons'][$from]);
    }

    $start = $data['start'];
    $idx = array_search($from, $start['folders'], true);
    if ($idx !== false) $start['folders'][$idx] = $to;
    $ridx = array_search('folder:'.$from, $start['root'], true);
    if ($ridx !== false) $start['root'][$ridx] = 'folder:'.$to;
    if (isset($start['stacks'][$from])) {
      $start['stacks'][$to] = $start['stacks'][$from];
      unset($start['stacks'][$from]);
    }
    staxx_start_rekey($start, $from, $to);
    $data['start'] = $start;

    return $data;
  });
  return true;
}

/**
 * Remove a folder, moving anything inside it back to the top level first.
 *
 * A folder is still a label as far as the user is concerned, and deleting a
 * label must never delete the thing it was attached to. The difference now is
 * that "returning to the ungrouped list" is a real move on disk.
 *
 * Nothing is moved unless everything can be: a half-emptied folder is worse
 * than a refusal, and a name collision at the top level is exactly the case
 * where stopping is the right answer.
 */
function staxx_folder_delete(string $name, string &$error): bool {
  $error = '';
  if (!staxx_folder_valid_name($name)) { $error = 'No such folder.'; return false; }

  $root = staxx_stack_root();
  $dir  = $root.'/'.$name;
  if (!is_dir($dir)) { $error = 'No such folder.'; return false; }

  $scan    = staxx_scan_stacks();
  $members = array_values(array_filter($scan['stacks'], fn($s) => $s['folder'] === $name));

  $clash = [];
  foreach ($members as $m) {
    $what = '';
    if (staxx_folder_taken($m['leaf'], $what)) $clash[] = $m['leaf'];
  }
  if ($clash) {
    $error = 'Nothing was moved. These would collide with something already at the top level: '
           . implode(', ', $clash) . '. Rename them first.';
    return false;
  }

  // Checked BEFORE anything moves, not after: the docblock promises nothing
  // is moved unless everything can be, and running this once every member is
  // already gone can only describe what is left, never what was really here
  // to begin with.
  $memberLeaves = array_map(fn($m) => $m['leaf'], $members);
  $left = array_values(array_diff((array)@scandir($dir), ['.', '..'], $memberLeaves));
  if ($left) {
    $error = 'Nothing was moved. The folder also contains: '
           . implode(', ', array_slice($left, 0, 6)) . (count($left) > 6 ? ', …' : '')
           . '. Remove it by hand first, or move the stacks out yourself.';
    return false;
  }

  $moved      = [];
  $failedLeaf = '';
  foreach ($members as $m) {
    if (@rename($m['dir'], $root.'/'.$m['leaf'])) { $moved[] = $m['leaf']; continue; }
    $failedLeaf = $m['leaf'];
    break;
  }
  if ($moved) staxx_scan_stacks_reset(); // stacks left the folder on disk

  // Bookkeeping runs regardless of whether anything actually needed moving
  // (an empty folder has none), and for whatever DID move even when a
  // sibling did not — a stack that really is sitting at the top level now
  // must never be left pointing at a folder that no longer holds it, even
  // when the folder itself survives because a sibling could not be moved.
  staxx_folders_update(function (array $data) use ($name, $moved, $failedLeaf): array {
    $start = $data['start'];
    foreach ($moved as $leaf) staxx_start_rekey($start, $name.'/'.$leaf, $leaf);
    if ($moved) {
      $ordered = staxx_start_sort($moved, $start['stacks'][$name] ?? []);
      $start['stacks'][''] = array_values(array_merge($start['stacks'][''] ?? [], $ordered));
    } else {
      $ordered = [];
    }

    if ($failedLeaf === '') {
      unset($start['stacks'][$name]);
      $idx = array_search($name, $start['folders'], true);
      if ($idx !== false) array_splice($start['folders'], $idx, 1);
      unset($data['collapsed'][$name]);
      unset($data['icons'][$name]);

      // The folder's own spot in the top-level order is taken by the stacks
      // it held, in the order they just left it — an empty folder simply
      // vanishes from `root` rather than leaving a gap.
      $ridx = array_search('folder:'.$name, $start['root'], true);
      $tokens = array_map(fn($leaf) => 'stack:'.$leaf, $ordered);
      if ($ridx !== false) array_splice($start['root'], $ridx, 1, $tokens);
      else $start['root'] = array_merge($start['root'], $tokens);
    } else {
      // A sibling is still in the folder, so its own order entry has to
      // survive — just without the leaves that already left.
      $start['stacks'][$name] = array_values(array_diff($start['stacks'][$name] ?? [], $moved));
    }

    $data['start'] = $start;
    return $data;
  });

  if ($failedLeaf !== '') {
    $error = 'Moved what it could, but "'.$failedLeaf.'" could not be moved out of the folder. '
           . 'The folder has been left in place.';
    return false;
  }

  if (!@rmdir($dir)) { $error = 'Could not remove the folder '.$dir; return false; }

  // The tree's shape just changed on disk; see staxx_scan_stacks_reset().
  staxx_scan_stacks_reset();

  return true;
}

/**
 * Move a stack into a folder, or pass an empty folder to move it back to the
 * top level. This is a directory move, so the stack's identity changes with it
 * — "jellyfin" becomes "Media/jellyfin" — and the caller gets the new one back.
 *
 * Its containers are not disturbed. A compose project is named after the
 * directory holding its file, and that directory is the one being moved rather
 * than renamed, so the project name is the same on the other side. The plugin
 * finds them again by that name until the next start restamps the path.
 */
function staxx_folder_assign(string $stack, string $folder, string &$error): string {
  $error  = '';
  $folder = trim($folder);

  if (!staxx_valid_path($stack)) { $error = 'Invalid stack name.'; return ''; }
  if ($folder !== '' && !staxx_folder_valid_name($folder)) {
    $error = 'No such folder.';
    return '';
  }

  $root = staxx_stack_root();
  $from = staxx_stack_dir($stack);
  if (!is_dir($from)) { $error = 'No such stack.'; return ''; }

  $leaf = staxx_path_leaf($stack);
  $rel  = $folder === '' ? $leaf : $folder.'/'.$leaf;
  if ($rel === $stack) return $stack;

  if ($folder !== '' && !is_dir($root.'/'.$folder)) { $error = 'No such folder.'; return ''; }

  // Case-insensitive, the same rule staxx_folder_taken() already uses for a
  // brand new folder or stack: staxx_project_name() lowercases, so
  // "Media/Jellyfin" moving in beside an existing "Media/jellyfin" would give
  // both stacks the same compose project the moment either one started,
  // regardless of what the filesystem itself is willing to hold side by side.
  if ($folder === '') {
    $what = '';
    if (staxx_folder_taken($leaf, $what)) {
      $error = 'There is already a '.$what.' called "'.$leaf.'" at the top level.';
      return '';
    }
  } else {
    foreach (staxx_scan_stacks()['stacks'] as $s) {
      if ($s['folder'] === $folder && strcasecmp($s['leaf'], $leaf) === 0) {
        $error = 'There is already a stack called "'.$leaf.'" in "'.$folder.'".';
        return '';
      }
    }
  }

  // The checks above only know about stacks and folders. A stray empty
  // directory is neither, and rename() onto an empty directory *succeeds* on
  // Linux — so this still catches it, same reasoning as staxx_rename_stack().
  $to = $root.'/'.$rel;
  if (file_exists($to)) {
    $error = 'There is already something called "'.$leaf.'" '
           . ($folder === '' ? 'at the top level.' : 'in "'.$folder.'".');
    return '';
  }

  // PLAN_118 — the checks above only catch a leaf already sitting at the top
  // level or in the SAME destination folder. Moving "tdarr" into "Backup"
  // while "Media/tdarr" exists trips neither, but both would still run as
  // the same compose project. $stack excludes this stack's own current
  // entry, since it is the one being moved.
  if (!staxx_name_free($leaf, $stack, $clashError)) {
    $error = $clashError;
    return '';
  }

  if (!@rename($from, $to)) { $error = 'Could not move the stack on disk.'; return ''; }

  // The tree's shape just changed on disk; see staxx_scan_stacks_reset().
  staxx_scan_stacks_reset();

  staxx_folders_update(function (array $data) use ($stack, $rel, $folder, $leaf): array {
    $start = $data['start'];

    $oldFolder = staxx_path_folder($stack);
    $start['stacks'][$oldFolder] = staxx_start_list_remove($start['stacks'][$oldFolder] ?? [], $leaf);
    $newList = $start['stacks'][$folder] ?? [];

    // staxx_start_sort() lists stored names first, then every unnamed member
    // after — so appending onto an empty (or partial) stored list puts this
    // stack ahead of siblings the list never named, landing it at the TOP
    // instead of the bottom. Filling the gaps with the folder's current
    // display order first means the append lands after everyone already
    // there, same as staxx_folder_layout() would show them.
    $siblings = [];
    foreach (staxx_scan_stacks()['stacks'] as $s) {
      if ($s['folder'] === $folder && $s['leaf'] !== $leaf) $siblings[] = $s['leaf'];
    }
    if (array_diff($siblings, $newList)) $newList = staxx_start_sort($siblings, $newList);

    $newList[] = $leaf;
    $start['stacks'][$folder] = $newList;

    // `root` only ever names the top level, so a stack loses its token on
    // the way into a folder and gains a fresh one, at the end, on the way
    // back out — the same "new stacks land at the bottom" rule as everywhere
    // else, rather than trying to guess where it should reappear.
    if ($oldFolder === '') {
      $ridx = array_search('stack:'.$leaf, $start['root'], true);
      if ($ridx !== false) array_splice($start['root'], $ridx, 1);
    }
    if ($folder === '') $start['root'][] = 'stack:'.$leaf;

    staxx_start_rekey($start, $stack, $rel);
    $data['start'] = $start;
    return $data;
  });

  return $rel;
}

function staxx_folder_collapse(string $name, bool $collapsed, string &$error): bool {
  $error = '';
  if (!staxx_folder_valid_name($name)) { $error = 'No such folder.'; return false; }

  return staxx_folders_update(function (array $data) use ($name, $collapsed): array {
    if ($collapsed) $data['collapsed'][$name] = true;
    else unset($data['collapsed'][$name]);
    return $data;
  }, $error);
}

/**
 * Set or clear a folder's Stacks-page icon. $icon is a bare file name already
 * in config/icons/dash/ (checked by the caller, staxx_dash_clean_icon());
 * '' removes the choice.
 */
function staxx_folder_set_icon(string $name, string $icon, string &$error): bool {
  $error = '';
  if (!staxx_folder_valid_name($name) || !is_dir(staxx_stack_root().'/'.$name)) {
    $error = 'No such folder.';
    return false;
  }

  return staxx_folders_update(function (array $data) use ($name, $icon): array {
    if ($icon === '') unset($data['icons'][$name]);
    else $data['icons'][$name] = $icon;
    return $data;
  }, $error);
}

/** Is Unraid showing a dark theme (black or gray)? Read from dynamix.cfg each
 *  time, not remembered: the file is tiny and a theme change should show at once. */
function staxx_unraid_theme_dark(): bool {
  $path = getenv('STAXX_DYNAMIX_CFG');
  $path = ($path !== false && $path !== '') ? $path : '/boot/config/plugins/dynamix/dynamix.cfg';
  $cfg  = @parse_ini_file($path, true, INI_SCANNER_RAW) ?: [];
  $theme = strtolower(trim((string)($cfg['display']['theme'] ?? ''), " \t\"'"));
  return $theme === 'black' || $theme === 'gray';
}

/** The file to draw for a stored dash icon name: its '-light' drawing on a dark
 *  theme or its '-dark' drawing on a light one when that file exists, else the
 *  name unchanged. Lives here, not in Dashboard.php, for the same cycle reason
 *  as staxx_folder_pic_url(). */
function staxx_dash_icon_themed(string $file): string {
  $cfg = staxx_config_root();
  if ($cfg === '' || !staxx_valid_filename($file)) return $file;
  $alt = pathinfo($file, PATHINFO_FILENAME).(staxx_unraid_theme_dark() ? '-light' : '-dark');
  $ext = pathinfo($file, PATHINFO_EXTENSION);
  $alt .= $ext === '' ? '' : '.'.$ext;
  return is_file($cfg.'/icons/dash/'.$alt) ? $alt : $file;
}

/**
 * The address a folder's icon file is loaded from. Written out here rather than
 * calling staxx_dash_icon_url(): Dashboard.php requires the table file that
 * requires this one, and a require cycle is not worth one line of address. The
 * file's mtime rides along so a replaced picture never serves stale.
 */
function staxx_folder_pic_url(string $file): string {
  $cfg   = staxx_config_root();
  if ($cfg !== '' && staxx_valid_filename($file)) $file = staxx_dash_icon_themed($file);
  $mtime = ($cfg !== '' && staxx_valid_filename($file)) ? (int)@filemtime($cfg.'/icons/dash/'.$file) : 0;
  return '/plugins/'.STAXX_PLUGIN.'/include/icon.php?dash='.rawurlencode($file).'&v='.$mtime;
}

/**
 * Arrange stacks into their folders for rendering.
 *
 * Returns a flat list of rows in display order, because that is what a table
 * needs. Each row is either a folder heading or a stack. A folder's `id` is its
 * name — there is nothing else it could be now, and the two were only ever
 * separate so that renaming a folder did not have to touch anything.
 *
 * @param  array $stacks from staxx_list_stacks() or staxx_stack_states(): reads
 *   name, folder, leaf and running, and keeps their order for anything the
 *   start order does not name
 * @return array<int, array{type:string, ...}>
 */
function staxx_folder_layout(array $stacks): array {
  $data  = staxx_folders_load();
  $start = $data['start'];
  $rows  = [];

  // Folders, in the stored drag order (folders nobody has dragged fall back
  // to whatever staxx_folder_names() already returns them in), and the loose
  // stacks at the top level, in the '' list's order. `root` then decides how
  // the two interleave — see staxx_start_root_tokens().
  $folderOrder = staxx_start_sort(staxx_folder_names(), $start['folders']);

  $top = array_values(array_filter($stacks, fn($s) => ($s['folder'] ?? '') === ''));
  $topByLeaf = [];
  foreach ($top as $s) $topByLeaf[$s['leaf']] = $s;
  $looseOrder = staxx_start_sort(array_keys($topByLeaf), $start['stacks'][''] ?? []);

  foreach (staxx_start_root_tokens($folderOrder, $looseOrder, $start['root']) as $token) {
    if (str_starts_with($token, 'stack:')) {
      $leaf = substr($token, 6);
      $rows[] = ['type' => 'stack', 'folder' => '', 'hidden' => false, 'stack' => $topByLeaf[$leaf],
                 'expanded' => false];
      continue;
    }

    // Every folder on disk, including the empty ones — an empty folder you
    // just made must appear, or it looks as though the button did nothing.
    $folder = substr($token, 7);
    $members = array_values(array_filter($stacks, fn($s) => ($s['folder'] ?? '') === $folder));

    // Sorted by leaf name — the folder's stored order — not by the whole
    // stack record, which is why the map goes leaf => record and back.
    $byLeaf = [];
    foreach ($members as $m) $byLeaf[$m['leaf']] = $m;
    $order = staxx_start_sort(array_keys($byLeaf), $start['stacks'][$folder] ?? []);
    $members = array_map(fn($leaf) => $byLeaf[$leaf], $order);

    $running = 0;
    foreach ($members as $m) if ($m['running']) $running++;

    $collapsed = !empty($data['collapsed'][$folder]);

    $rows[] = [
      'type'      => 'folder',
      'id'        => $folder,
      'name'      => $folder,
      'collapsed' => $collapsed,
      'icon'      => (string)($data['icons'][$folder] ?? ''),
      'count'     => count($members),
      'running'   => $running,
    ];

    // 'expanded' is forced to false — always collapsed on load, by the user's
    // choice. javascript/stacks.js keeps its own in-memory record so that a
    // mid-session refresh does not slam shut everything that was open.
    foreach ($members as $m) {
      $rows[] = ['type' => 'stack', 'folder' => $folder,
                 'hidden' => $collapsed, 'stack' => $m,
                 'expanded' => false];
    }
  }

  return $rows;
}
?>
