<?PHP
/* StaXX — the stack model.
 * Copyright 2026, StaXX contributors.
 *
 * Everything that reads or writes a stack goes through this file. A "stack" is
 * a directory containing a compose file, and nothing else is required: no
 * database, no index, no metadata file. Drop a compose file in a folder and it
 * is a stack. Delete the folder and it is gone.
 *
 * That is a deliberate design choice. The compose file is the source of truth,
 * so anything we would keep alongside it is a second copy that can disagree
 * with it.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Defines.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Record.php';
require_once '/usr/local/emhttp/plugins/staxx/include/BootCopy.php';
// The bundle importer writes a stack's own picture and checks it is really a
// picture, both of which live here. Named rather than left to whichever page
// happened to pull Icons.php in first, so a server suite that requires only
// this file still finds them.
require_once '/usr/local/emhttp/plugins/staxx/include/Icons.php';
// Unraid's own labels, passed as one extra compose file on every start (PLAN_236).
require_once '/usr/local/emhttp/plugins/staxx/include/Labels.php';

if (defined('STAXX_JOB_DIR')) return;

// Job logs live in RAM, not on the flash drive. They are noisy, they are
// worthless after a reboot, and the flash drive has a finite number of writes.
define('STAXX_JOB_DIR', '/tmp/staxx/jobs');

// Written to a job's log once the command finishes, followed by its exit code.
// Deliberately unlikely to appear in compose output.
define('STAXX_JOB_END', '###staxx-finished###');

// The most any single poll of a log or exec buffer hands back. Without this a
// first poll against a long-running `pull` (or an exec session nobody has
// read from in a while) returns the whole thing in one reply; a later poll
// just picks up at the new offset, so nothing is lost by capping it.
define('STAXX_LOG_CHUNK_MAX', 256 * 1024);

// Remembered `docker compose config` answers, one file per stack, in /tmp for
// the same reasons as the job logs above. See staxx_compose_meta().
define('STAXX_META_DIR', '/tmp/staxx/meta');

// A log follower's own directory — separate from STAXX_JOB_DIR because a
// follower's lifetime works differently: a job ends on its own and is only
// ever pruned by age, while a follower is meant to keep running and has to be
// reaped on a heartbeat instead. See staxx_log_start().
define('STAXX_LOG_DIR', '/tmp/staxx/logs');

// Same stale figure scripts/stats-collector.sh uses for the same reason: give
// up on a follower once nobody has asked it for output in this many seconds.
define('STAXX_LOG_STALE', 45);

// A `compose logs --follow` file has no size ceiling of its own, and an open
// tab keeps its heartbeat fresh indefinitely — so a chatty container over a
// long weekend could otherwise fill /tmp, which is RAM on Unraid. This is the
// most a follower's log is allowed to grow to before staxx_log_reap() kills
// it outright, heartbeat or not.
define('STAXX_LOG_SIZE_MAX', 64 * 1024 * 1024);

// Cap on what a single "download the whole log" reply carries — the browser
// posts everything in one page load, so this is chosen to sit well under
// PHP's post_max_size the same way STAXX_FILE_MAX does for a companion file.
define('STAXX_LOG_DOWNLOAD_MAX', 2097152); // 2 MiB

// A shell session's own directory — see the "exec" section near the foot of
// this file. Under /tmp for the same reason job logs and followers are:
// worthless after a reboot, and noisy.
define('STAXX_EXEC_DIR', '/tmp/staxx/exec');

// Compose reads whichever of these it finds first, in this order.
const STAXX_COMPOSE_FILENAMES = [
  'compose.yaml', 'compose.yml', 'docker-compose.yaml', 'docker-compose.yml',
];

// The hidden per-stack history folder (see Record.php). Never listed, never
// reachable through the companion-file tools — a stack works exactly as it
// does today whether or not this exists.
define('STAXX_RECORD_DIR', '.staxx');

// A companion file's size cap. The browser reads the file itself and posts
// its content as an ordinary form field, so the whole thing sits in one POST
// body — this keeps that comfortably under PHP's post_max_size (8M on the
// test box).
define('STAXX_FILE_MAX', 262144);   // 256 KiB

// The container file manager's own temp folder — a `docker cp` lands here on
// its way in or out. Under /tmp for the same reason job logs and exec
// sessions are: worthless after a reboot, and noisy.
define('STAXX_CFILE_TMP', '/tmp/staxx/cfile');

// Cap on one directory listing inside a container, the same idea as
// staxx_browse_dirs()'s cap on the host-folder picker: a directory with tens
// of thousands of entries gets a partial answer instead of no answer at all.
define('STAXX_CFILE_LIST_MAX', 2000);

// The one placeholder value StaXX ever writes in on someone's behalf — used
// by an exported stack to mark a value it stripped out, and by the export
// screen to know a blank has been left rather than a real one forgotten. One
// literal string, never varied by field, so a plain text search is all it
// takes to find every one of them.
define('STAXX_PLACEHOLDER', 'REPLACE-ME');

// PLAN_76 Phase 5 — the export packer's own caps. The browser posts every
// selected file's content as one JSON array in a single POST body, so this
// keeps the total comfortably under PHP's post_max_size (8M on the test box)
// the same way STAXX_LOG_DOWNLOAD_MAX does for a whole log download.
define('STAXX_EXPORT_MAX', 2097152); // 2 MiB, summed across every file

// Not a size question — a sanity ceiling so a malformed request cannot make
// the packer loop over an unbounded list of tiny entries.
define('STAXX_EXPORT_FILES_MAX', 200);

// PLAN_101 — the bundle importer's own cap on an uploaded ".staxx" file. The
// real server's PHP accepts an 8 MB request body, and the bundle travels
// base64-encoded — a third larger than its raw bytes — while an export can
// only ever hold STAXX_EXPORT_MAX (2 MiB) of content. 4 MiB raw is roomy for
// anything StaXX itself ever made, and still safely inside what PHP will
// accept once encoded.
define('STAXX_BUNDLE_MAX', 4194304); // 4 MiB

/**
 * Make sure a job/log working directory exists and is private — job output
 * can hold a resolved compose config, variables and all, so nobody but this
 * process's owner should be able to read it. The same lesson
 * staxx_browse_mkdir() already carries: mkdir()'s mode is filtered by the
 * process umask, so it has to be set again with chmod() regardless of what
 * mkdir() was given, and regardless of whether this call made the directory
 * or found it already there from an earlier, looser-mode request.
 */
function staxx_private_dir(string $dir): bool {
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
  @chmod($dir, 0700);
  return true;
}

define('STAXX_LOG_MARK', '@@STAXX_JOB_LOG@@');

/**
 * A job the page's `job` poller can follow: its own log in STAXX_JOB_DIR
 * whose first line is "$ <shown>", then $inner detached. Returns the job id,
 * or '' with $error set.
 */
function staxx_spawn_job(string $shown, string $inner, string &$error): string {
  if (!staxx_private_dir(STAXX_JOB_DIR)) { $error = 'Could not create '.STAXX_JOB_DIR; return ''; }
  $job = bin2hex(random_bytes(8));
  $log = STAXX_JOB_DIR.'/'.$job.'.log';
  @file_put_contents($log, '$ '.$shown."\n\n");
  @chmod($log, 0600);
  // The log's name only exists here, so a command that has to read its own
  // log (the pull retry in staxx_start_job) carries this marker for it.
  $inner = str_replace(STAXX_LOG_MARK, escapeshellarg($log), $inner);
  staxx_detach($inner, $log);
  return $job;
}

/* ------------------------------------------------------------------ paths -- */

/**
 * '' when no data store has been chosen — callers must check
 * staxx_store_ready() rather than treating an empty string as a workable
 * path. There is no flash fallback any more: blank has to mean "not chosen"
 * so the first-run dialog and its gates can key off it.
 */
function staxx_stack_root(): string {
  $store = staxx_store_root();
  return $store === '' ? '' : $store.'/stacks';
}

/**
 * Is this a name we are willing to turn into a directory?
 *
 * Everything the user types here ends up in a filesystem path, so this is the
 * gate that stops a crafted name reaching outside the stack folder. Reject
 * anything that is not plainly a name: no slashes, no dots leading a segment,
 * no traversal.
 */
function staxx_valid_name(string $name): bool {
  if ($name === '' || strlen($name) > 63) return false;
  if (strpos($name, '..') !== false) return false;
  return (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name);
}

/**
 * Is this a stack's path — either "name" or "folder/name"?
 *
 * A stack now lives either at the top of the stack root or one folder down, so
 * its identity carries at most one slash. This is the same gate as
 * staxx_valid_name() and NOT a looser version of it: the string is split on
 * "/" and every segment is handed to that function unchanged. Widening the
 * regex to allow a slash would be the obvious way to write this and would also
 * be the bug — one permissive character class is all it takes to turn
 * staxx_stack_dir() into a way out of the stack root.
 *
 * Two segments maximum, deliberately. Folders are one level deep; see the note
 * on staxx_scan_stacks().
 */
function staxx_valid_path(string $rel): bool {
  if ($rel === '' || strlen($rel) > 127) return false;

  $parts = explode('/', $rel);
  if (count($parts) > 2) return false;

  foreach ($parts as $part) {
    if (!staxx_valid_name($part)) return false;
  }
  return true;
}

/**
 * Is this a name we are willing to write into a stack's folder as a
 * companion file — a .env, a certificate, a config snippet?
 *
 * Deliberately separate from staxx_valid_name(): that function requires a
 * leading letter or digit, which is right for a directory name and wrong for
 * a file called ".env". This allows one optional leading dot and otherwise
 * shares the same safe character set, no slash, no traversal.
 */
function staxx_valid_filename(string $file): bool {
  if ($file === '' || strlen($file) > 63) return false;
  if (strpos($file, '..') !== false) return false;
  if (strpos($file, '/') !== false) return false;
  if (!preg_match('/^\.?[A-Za-z0-9][A-Za-z0-9._-]*$/', $file)) return false;

  // Compared lowercased even though the filesystem is case-sensitive: a
  // second compose file in the folder would silently change which one the
  // stack runs, and a near-miss in case ("Compose.YAML") is exactly the sort
  // of thing someone would upload by accident.
  return !in_array(strtolower($file), STAXX_COMPOSE_FILENAMES, true);
}

/** The folder half of a stack's path, or '' when it sits at the top. */
function staxx_path_folder(string $rel): string {
  $at = strpos($rel, '/');
  return $at === false ? '' : substr($rel, 0, $at);
}

/** The stack's own directory name, without its folder. */
function staxx_path_leaf(string $rel): string {
  $at = strrpos($rel, '/');
  return $at === false ? $rel : substr($rel, $at + 1);
}

/**
 * Compose's own normalisation of a project name, not a plain strtolower().
 *
 * Compose lowercases a directory name AND strips anything outside
 * [a-z0-9_-] when it invents a project name from one. A directory called
 * "my.stack" — which staxx_valid_name() happily permits — becomes project
 * "mystack", so every fallback that guesses a project name from a stack's
 * leaf has to run this or the guess misses while the stack is down.
 */
function staxx_project_name(string $leaf): string {
  return preg_replace('/[^a-z0-9_-]/', '', strtolower($leaf));
}

/**
 * A compose file's own top-level `name:` key, if it sets one — read
 * directly off the file rather than through staxx_yaml_flatten(), which
 * needs `docker compose config` to produce the canonical form it expects.
 * This has to work without compose running at all, since it feeds
 * staxx_name_free() (PLAN_118), the check that runs before anything is
 * written or started.
 *
 * Only a line starting in column zero counts — a `name:` indented under a
 * service is something else entirely. Returns '' when the file sets none,
 * which is the ordinary case: most stacks are named after their directory.
 */
function staxx_compose_own_name(string $file): string {
  $lines = @file($file, FILE_IGNORE_NEW_LINES);
  if ($lines === false) return '';
  foreach ($lines as $line) {
    if (preg_match('/^name:\s*[\'"]?([A-Za-z0-9_.-]+)[\'"]?\s*(#.*)?$/', $line, $m)) {
      return strtolower($m[1]);
    }
  }
  return '';
}

/**
 * The compose project name this stack's own file would actually produce —
 * its explicit `name:` if it sets one, else compose's own guess from the
 * directory. Shared by the clash detector and the delete guard below so
 * both agree on what a stack is "really" called (PLAN_118).
 */
function staxx_stack_project_guess(string $file, string $leaf): string {
  $own = $file !== '' ? staxx_compose_own_name($file) : '';
  return $own !== '' ? $own : staxx_project_name($leaf);
}

/**
 * Which stacks on disk would run as the same compose project — worked out
 * from the store itself, never from what is currently running, because the
 * hazard is a twin that has never been started (PLAN_118). Grouped by
 * staxx_stack_project_guess(); any project name claimed by more than one
 * stack is a clash, and every stack in the group carries the others' paths.
 *
 * Cached exactly like staxx_scan_stacks(), which is what it walks — cleared
 * by the same reset so a stack created or renamed mid-request is seen.
 *
 * @return array<string, string[]> stack path => the other stack paths
 *                                  claiming the same project name
 */
function staxx_project_clashes(bool $reset = false): array {
  static $clashes = null;
  if ($reset) { $clashes = null; return []; }
  if ($clashes !== null) return $clashes;

  $projectOf = [];
  foreach (staxx_scan_stacks()['stacks'] as $found) {
    $projectOf[$found['rel']] = staxx_stack_project_guess($found['file'], $found['leaf']);
  }

  $groups = [];
  foreach ($projectOf as $rel => $proj) $groups[$proj][] = $rel;

  $clashes = [];
  foreach ($projectOf as $rel => $proj) {
    $clashes[$rel] = array_values(array_diff($groups[$proj], [$rel]));
  }
  return $clashes;
}

/**
 * Refuse a new stack's leaf if the project name it would run as is already
 * claimed by another stack anywhere in the store (PLAN_118) — two stacks
 * named alike, one in a folder and one not, describe the same compose
 * project, and Docker keeps only one of them. staxx_valid_path() is not the
 * place for this: that gate is about shape, not about what else is already
 * in the store. Called by every door that names a stack directory — new
 * stack, Community Applications install, image import, bundle import,
 * rename and a folder move.
 *
 * $ownPath, when given, is the stack this leaf already belongs to (a rename
 * or a move keeping its own name), so a stack is never compared against
 * itself — the caller means "is this leaf still free", not "is it unique
 * among everyone else too".
 *
 * @param string|null $error set to the full refusal sentence on a clash
 */
function staxx_name_free(string $leaf, string $ownPath = '', ?string &$error = null): bool {
  $guess = staxx_project_name($leaf);
  foreach (staxx_scan_stacks()['stacks'] as $found) {
    if ($found['rel'] === $ownPath) continue;
    if (staxx_stack_project_guess($found['file'], $found['leaf']) !== $guess) continue;

    // Always written: every caller hands in a variable it has not set yet,
    // so testing it for null here would leave the refusal with no sentence.
    $where = $found['folder'] !== '' ? ' in '.$found['folder'] : '';
    $error = 'A stack called "'.$guess.'" already exists'.$where.'. Two stacks with the same '
           . 'name would run as one project — pick another name, or move that one instead.';
    return false;
  }
  return true;
}

function staxx_stack_dir(string $rel): string {
  return staxx_stack_root().'/'.$rel;
}

/**
 * List the folders inside one directory, for the volume picker.
 *
 * Rooted at /mnt and nowhere else. This one is worth reading carefully, because
 * it is the only place in the plugin that takes an arbitrary path from the
 * browser rather than a validated name.
 *
 * The check happens AFTER realpath(), never before. Testing the string as typed
 * would let "/mnt/../etc" through, since it starts with the root; testing a
 * symlink by its own path would let a link inside /mnt pointing at / through as
 * well. Resolving first and comparing the result is what closes both, and it is
 * why nothing here is built out of string prefixes on the raw input.
 *
 * Read-only by construction: it opens a directory and lists names. There is no
 * create, no rename, no delete, so the worst a crafted path can do is list a
 * folder the user could already see in Unraid's own file browser.
 */
function staxx_browse_dirs(string $path, string $purpose = ''): array {
  $root = STAXX_BROWSE_ROOT;
  $want = trim($path) === '' ? $root : trim($path);

  if (strlen($want) > 1024) {
    return ['error' => 'That path is too long to look at.'];
  }

  $real = @realpath($want);
  if ($real === false || !is_dir($real)) {
    return ['error' => 'There is no folder called "'.$want.'" on this server.'];
  }
  if ($real !== $root && strpos($real, $root.'/') !== 0) {
    return ['error' => 'Only folders under '.$root.' can be browsed. '
                     . 'Type a path into the box if you need one elsewhere.'];
  }

  $dh = @opendir($real);
  if ($dh === false) {
    return ['error' => 'The folder "'.$real.'" cannot be read.'];
  }

  // A share can hold tens of thousands of files, and each name costs a stat to
  // tell a folder from a file. Both counts are capped so that pointing this at
  // a media library answers quickly with a partial list instead of slowly with
  // a complete one nobody would scroll through anyway.
  $dirs = [];
  $seen = 0;
  $more = false;

  while (($entry = readdir($dh)) !== false) {
    if (++$seen > 20000)              { $more = true; break; }
    if ($entry === '.' || $entry === '..') continue;
    if ($entry[0] === '.')            continue;      // .Recycle.Bin and friends
    if (!is_dir($real.'/'.$entry))    continue;
    $dirs[] = $entry;
    if (count($dirs) >= 500)          { $more = true; break; }
  }
  closedir($dh);

  natcasesort($dirs);
  $dirs = array_values($dirs);

  /* When the picker is choosing where the STACKS go, most of what /mnt holds
   * is a dead end: sixteen array disks on a big server, plus the two folders
   * that only ever hold mount points. Marked rather than removed, so somebody
   * looking for disk8 can see it and read why it is out — concealing it would
   * just read as a bug.
   *
   * Only ever the top level. Deeper down the rules that bite are about shares,
   * and those are answered by the destination box itself, which must stay the
   * single voice on whether a path can be used.
   */
  $blocked = [];
  $guided  = !function_exists('staxx_placement_guided') || staxx_placement_guided();
  if ($purpose === 'stacks' && $real === $root) {
    foreach ($dirs as $entry) {
      $why = '';
      if (!$guided) {
        // Nothing is marked with the rules set to 'open' — except a memory
        // filesystem, below, which is refused whatever this says.
      } elseif ($entry === 'user0' || preg_match('/^disk[0-9]+$/', $entry)) {
        $why = 'part of the array — one disk has no redundancy of its own';
      } elseif ($entry === 'disks' || $entry === 'remotes') {
        $why = $entry === 'disks'
          ? 'unassigned drives, which can be missing at the next boot'
          : 'network mounts, which can be missing at the next boot';
      }
      if ($why === '' && function_exists('staxx_path_in_memory') && staxx_path_in_memory($root.'/'.$entry)) {
        /* Anything whose filesystem lives in memory, which on Unraid catches
         * /mnt/rootshare and any leftover folder that is not a real mount. The
         * validator refuses these on save for the same reason; catching them
         * here saves somebody browsing into one first.
         *
         * Guarded because that function lives in Settings.php, which requires
         * THIS file rather than the other way round — requiring it back would
         * be a loop. The endpoint always has it loaded; a caller that does not
         * simply gets one fewer row marked, never a wrong one. */
        $why = 'a filesystem living in memory — anything here is lost at the next reboot';
      }
      if ($why !== '') $blocked[$entry] = $why;
    }
  }

  /* The import window only reads a folder, so the placement rules do not apply;
   * what cannot work is a share that lives on another computer, which the
   * server will not read for stacks. Marked whatever the placement setting says. */
  if ($purpose === 'import' && $real === $root) {
    foreach ($dirs as $entry) {
      if ($entry === 'remotes' || $entry === 'rootshare') {
        $blocked[$entry] = 'on another computer on your network';
      }
    }
  }

  return [
    'path'    => $real,
    'up'      => $real === $root ? '' : dirname($real),
    'dirs'    => $dirs,
    'more'    => $more,
    'blocked' => $blocked,
  ];
}

/**
 * Make one folder inside a folder the picker is already showing.
 *
 * This exists because of what happens without it. Docker creates a missing
 * bind-mount source itself when a stack first starts, owned root:root and mode
 * 755 — and most containers run as 99:100, which then cannot write to it. The
 * failure lands at first start, says "permission denied", and cannot be undone
 * over a network share because the folder belongs to root.
 *
 * So the new folder is made to look like the one it goes into: owner, group
 * and mode are copied from the parent. Made inside appdata, it comes out
 * nobody:users 0777 like everything beside it.
 *
 * The name goes through staxx_valid_name(), which forbids a slash — so this
 * can only ever create one folder, directly inside a parent that has already
 * been resolved and checked against the browse root by the same rule browsing
 * uses. Nothing here takes a path apart or puts one together from user text.
 */
function staxx_browse_mkdir(string $parent, string $name, string &$error, string $purpose = ''): string {
  $name = trim($name);
  if (!staxx_valid_name($name)) {
    $error = 'Use letters, numbers, dots, dashes and underscores for a folder name, '
           . 'starting with a letter or a number.';
    return '';
  }

  $root = STAXX_BROWSE_ROOT;
  $real = @realpath(trim($parent) === '' ? $root : trim($parent));

  if ($real === false || !is_dir($real)) {
    $error = 'There is no folder called "'.$parent.'" to make this one inside.';
    return '';
  }
  if ($real !== $root && strpos($real, $root.'/') !== 0) {
    $error = 'Folders can only be made under '.$root.'.';
    return '';
  }

  /* Never invent a share. A new folder directly on a pool, or in /mnt/user,
   * becomes a share Unraid discovers on its own, with whatever defaults happen
   * to apply — which is the one thing staxx_folder_create() refuses everywhere
   * else, and this button could quietly do. Two segments below /mnt is a
   * share's own root ("user/appdata", "m2cache/appdata"); anything shallower
   * than that is where a share would be created.
   *
   * Scoped to the stacks purpose, because the same picker fills in a
   * container's volume paths, where making a folder on a pool is ordinary.
   */
  if ($purpose === 'stacks') {
    $rel   = trim(substr($real, strlen($root)), '/');
    $depth = $rel === '' ? 0 : count(explode('/', $rel));
    if ($depth < 2) {
      $error = 'A folder made here would become a new Unraid share, with whatever settings '
             . 'happen to apply to it. Make the share itself on the Shares page first, then '
             . 'this folder can be made inside it.';
      return '';
    }
  }

  $path = $real.'/'.$name;
  if (file_exists($path)) {
    $error = is_dir($path)
      ? 'There is already a folder called "'.$name.'" in here.'
      : 'There is already a file called "'.$name.'" in here.';
    return '';
  }

  $st   = @stat($real);
  $mode = $st ? ($st['mode'] & 0777) : 0777;

  if (!@mkdir($path, $mode)) {
    $error = 'The folder "'.$path.'" could not be created. Check that '.$real
           . ' can be written to.';
    return '';
  }

  // Ownership first, then the mode: chown can clear permission bits, so setting
  // them the other way round would sometimes undo itself. The mode is set again
  // regardless of what mkdir() was given, because the process umask filters it.
  if ($st) { @chown($path, $st['uid']); @chgrp($path, $st['gid']); }
  @chmod($path, $mode);

  return $path;
}

/**
 * Make every directory a bind-mount host path needs, the same way
 * staxx_browse_mkdir() makes one: ownership and mode copied from the
 * parent, so a container running as 99:100 can actually write to what gets
 * made for it. $path is already absolute — the caller resolves it (see
 * staxx_resolve_host_path()) before this is reached.
 *
 * Validated the same belt-and-braces way staxx_path_verdict() checks
 * containment: staxx_lexical_path() catches a ".." that walks out of /mnt
 * on the text alone, and staxx_real_ancestor() catches a symlink that
 * resolves outside it — text cannot see a symlink, and realpath() cannot
 * resolve a path whose middle does not exist yet, so both have to agree.
 */
function staxx_make_path(string $path, string &$error): bool {
  $error = '';
  if ($path === '' || $path[0] !== '/' || strpos($path, "\0") !== false) {
    $error = 'That is not a path this plugin can create.';
    return false;
  }

  $root   = STAXX_BROWSE_ROOT; // /mnt
  $inRoot = fn(string $real) => $real === $root || strpos($real, $root.'/') === 0;

  $lexical = staxx_lexical_path($path);
  if (!$inRoot($lexical)) {
    $error = 'Folders can only be made under '.$root.'.';
    return false;
  }
  $ancestor = staxx_real_ancestor($path);
  if ($ancestor === null || !$inRoot($ancestor)) {
    $error = 'Folders can only be made under '.$root.'.';
    return false;
  }

  // Never invent a share. A path has to be at least three segments below
  // /mnt ("user/appdata/<folder>") — /mnt/user/<share> on its own covers the
  // user, cache and every diskN share layout in one rule. Making a directory
  // directly inside /mnt/user creates a whole new top-level share with
  // whatever defaults happen to apply, and with the array stopped it would
  // land on Unraid's in-memory root instead of the array at all.
  $segments = explode('/', trim(substr($lexical, strlen($root)), '/'));
  if (count($segments) < 3 || $segments[0] === '') {
    $error = 'This would create a new share. Make the share itself on the '
           . 'Shares page first, then this folder can be made inside it.';
    return false;
  }

  if (file_exists($path)) {
    if (is_dir($path)) return true; // already there; nothing to do
    $error = $path.' is a file, not a folder. A volume\'s host side must be a folder.';
    return false;
  }

  // Walk down one level at a time from the deepest existing ancestor, so each
  // new folder copies its OWN parent's owner and mode rather than the top of
  // the tree's — a folder made two levels under appdata should look like
  // appdata, not like /mnt.
  $parts = explode('/', trim($path, '/'));
  $built = '';
  foreach ($parts as $part) {
    $built .= '/'.$part;
    if (is_dir($built)) continue;

    $parent = dirname($built);
    $st     = @stat($parent);
    $mode   = $st ? ($st['mode'] & 0777) : 0777;

    if (!@mkdir($built, $mode)) {
      $error = 'The folder "'.$built.'" could not be created. Check that '
             . $parent.' can be written to.';
      return false;
    }

    // Ownership first, then the mode: chown can clear permission bits. The
    // mode is set again regardless of what mkdir() was given, because the
    // process umask filters it.
    if ($st) { @chown($built, $st['uid']); @chgrp($built, $st['gid']); }
    @chmod($built, $mode);
  }

  return true;
}

/**
 * Deepest existing ancestor of a path, resolved.
 *
 * realpath() returns false both for a path that does not exist and for one
 * that resolves outside an allowed root — the two cases this function has to
 * tell apart. So it walks upward from the path until it finds an ancestor
 * that DOES exist, and resolves that instead. Containment is then decided on
 * the ancestor; whether the path itself exists is a separate question the
 * caller answers afterwards.
 */
/**
 * Collapse "." and ".." on the text of an absolute path, touching no disk.
 *
 * A companion to realpath(), not a substitute: this cannot see a symlink, and
 * realpath cannot resolve a path whose middle does not exist yet. Each covers
 * the other's blind spot, so staxx_path_verdict() requires both to agree.
 *
 * ".." at the root stays at the root, which is what the kernel does — /../etc
 * is /etc, not an error.
 */
function staxx_lexical_path(string $path): string {
  $out = [];
  foreach (explode('/', $path) as $part) {
    if ($part === '' || $part === '.') continue;
    if ($part === '..') { array_pop($out); continue; }
    $out[] = $part;
  }
  return '/'.implode('/', $out);
}

function staxx_real_ancestor(string $path): ?string {
  $walked = $path === '' ? '/' : $path;
  for ($i = 0; $i < 64; $i++) { // a real filesystem never nests this deep
    $real = @realpath($walked);
    if ($real !== false) return $real;
    $parent = dirname($walked);
    if ($parent === $walked) return null; // hit the filesystem root; nothing resolved
    $walked = $parent;
  }
  return null;
}

/**
 * The user-share or remote-share mount point a lexical path sits under, or
 * null if it names neither — /mnt/user or /mnt/remotes/<share>. Used by
 * staxx_path_verdict() to tell a FUSE layer that has merely stalled (the
 * mount point itself still answers) from one that is genuinely gone.
 */
function staxx_fuse_mount(string $lexical): ?string {
  $parts = explode('/', ltrim($lexical, '/'));
  if (($parts[0] ?? '') !== 'mnt') return null;
  if (($parts[1] ?? '') === 'user') return '/mnt/user';
  if (($parts[1] ?? '') === 'remotes' && ($parts[2] ?? '') !== '') return '/mnt/remotes/'.$parts[2];
  return null;
}

/**
 * Cheap emptiness test for staxx_path_verdict()'s 'inuse' verdict: stop at
 * the first entry that isn't "." or "..", never build a listing and never
 * recurse — the same "one stat's worth of work per path" spirit
 * staxx_check_paths() holds itself to. An unreadable directory reads as
 * empty; 'ok' is already the safer of the two answers to guess wrong on.
 */
function staxx_dir_has_entries(string $dir): bool {
  $dh = @opendir($dir);
  if ($dh === false) return false;
  while (($entry = readdir($dh)) !== false) {
    if ($entry !== '.' && $entry !== '..') { closedir($dh); return true; }
  }
  closedir($dh);
  return false;
}

/**
 * ok | file | missing | unreachable | skipped | inuse for one
 * already-combined target, checked against one already-resolved root
 * directory.
 *
 * A path outside the root comes back "skipped", never "missing" — reporting
 * "missing" for something like /etc/shadow would turn this into a way to
 * probe the whole filesystem for what does and does not exist, and "missing"
 * is itself an answer. Containment is checked on the deepest existing
 * ancestor (see staxx_real_ancestor()) so a path that does not exist yet
 * can still be reported as "missing" rather than falling through to
 * "skipped" for every path that doesn't already exist.
 *
 * A first realpath() failure under /mnt/user or /mnt/remotes is not trusted
 * on its own: Unraid's user-share FUSE layer can stall for a moment (this is
 * what card 01a08d11 turned out to be — Plex's own path was fine, the check
 * just caught it mid-stall), and one bad answer was being shown as a genuinely
 * missing folder. So the mount point itself is stat()ed first; if it answers,
 * realpath() gets one retry after a quarter-second before "missing" is
 * declared, and if the mount point itself does not answer this returns
 * "unreachable" instead — a share that is not there right now, not a folder
 * that was never made.
 *
 * $checkInUse turns an existing, non-empty folder into "inuse" instead of
 * "ok" — only worth asking for a stack being created, where a folder full of
 * another app's data is a hazard rather than the normal state of the world an
 * existing stack lives in. Off by default so nothing changes for a stack
 * being edited.
 */
function staxx_path_verdict(string $target, string $root, bool $checkInUse = false): string {
  if ($root === '') return 'skipped';
  $inRoot = fn(string $real) => $real === $root || strpos($real, $root.'/') === 0;

  // Collapse "." and ".." on the text first, and refuse anything that walks out
  // of the root that way. realpath() cannot do this job alone: it resolves
  // nothing at all unless every component already exists, so a path through a
  // stack folder that has not been created yet kept its ".." segments
  // unresolved, and the walk below then found its containing ancestor inside
  // the root and let it through.
  //
  // This is an EXTRA gate, never a replacement for the realpath checks — text
  // alone cannot see a symlink, which is the case realpath is there for. Both
  // have to pass.
  $lexical = staxx_lexical_path($target);
  if (!$inRoot($lexical)) return 'skipped';

  $ancestor = staxx_real_ancestor($target);
  if ($ancestor === null || !$inRoot($ancestor)) return 'skipped';

  $real = @realpath($target);
  if ($real === false) {
    $mount = staxx_fuse_mount($lexical);
    if ($mount !== null) {
      if (!@is_dir($mount)) return 'unreachable'; // the share itself is not answering
      usleep(250000);
      $real = @realpath($target);
    }
  }
  if ($real === false) return 'missing'; // ancestor is contained; nothing at the leaf yet
  if (!$inRoot($real)) return 'skipped'; // a symlink resolved outside the root after all

  if (!is_dir($real)) return 'file';
  if ($checkInUse && staxx_dir_has_entries($real)) return 'inuse';
  return 'ok';
}

/**
 * ok | missing | offroot for an absolute path staxx_resolve_host_path() has
 * already decided sits outside STAXX_BROWSE_ROOT (/mnt) — so this asks where
 * it is rather than measuring it against any create-root.
 *
 * A location under one of the system mounts below is legitimate whatever its
 * type — Adrian's own box bind-mounts a socket and a symlinked file from
 * exactly this set — so existence is the only question, asked with
 * file_exists() rather than is_dir()/realpath(): it follows a symlink (a
 * broken one reads as "missing"), and never forces a directory-shaped answer
 * onto a socket or a plain file. Never "file", never "inuse" — "inuse" needs
 * a directory listing, and listing arbitrary places off the array is a
 * disclosure with no benefit.
 *
 * Anywhere else is "offroot", whether or not it exists — existence alone
 * would go quiet the moment Docker creates the missing folder, which is
 * exactly when a mistyped /mnt path matters most. /boot is deliberately not
 * on the list: it survives a reboot, so it isn't the "gone at next boot"
 * problem this verdict is about, but it's flash storage a container
 * shouldn't be writing to either — the browser gives it its own wording by
 * checking the path text itself, not a verdict this function could return.
 *
 * The allowlist is matched on the lexically collapsed path so "/var/run"
 * matches as written even though it is usually a symlink to "/run", and only
 * on whole segments so "/etc" matches "/etc/localtime" but never "/etcetera".
 */
function staxx_offroot_verdict(string $target): string {
  static $allowlist = ['/dev', '/sys', '/proc', '/run', '/var/run', '/etc'];

  // Collapsed once and used for both the allowlist test and the stat: asking
  // about a different string from the one just judged is how the two come to
  // disagree — "/mnt/user/../../etc/x" is allowlisted as "/etc/x" and must be
  // looked for there too, not at a spelling whose middle may not exist.
  $lexical = staxx_lexical_path($target);
  foreach ($allowlist as $prefix) {
    if ($lexical === $prefix || strpos($lexical, $prefix.'/') === 0) {
      return file_exists($lexical) ? 'ok' : 'missing';
    }
  }
  return 'offroot';
}

/**
 * Turn one path exactly as written in a compose file into an absolute path,
 * and say which root it has to land inside. The single resolution step
 * staxx_check_paths() and the make-paths action both need done
 * identically, so what the editor underlines is exactly what the button can
 * create.
 *
 * An absolute path that lexically collapses inside STAXX_BROWSE_ROOT (/mnt —
 * the same root staxx_browse_dirs() confines itself to) is returned with that
 * root, judged by staxx_path_verdict() exactly as before: create-eligible,
 * full containment checks, "inuse" included. An absolute path anywhere else
 * comes back with $root null — there is no create-root to measure it
 * against, so it is left for staxx_check_paths() to judge by location instead
 * (see staxx_offroot_verdict()). A relative path resolves against the
 * stack's own folder, checked against the stack root instead — unchanged by
 * any of this; that only has somewhere safe to resolve against when $rel
 * names a real stack, so an invalid $rel is left with nothing to resolve
 * against rather than a guess at what it might have meant.
 *
 * Returns null for anything with nowhere sound to resolve against: a null
 * byte, an empty string, or a relative path with no valid stack behind it.
 * staxx_check_paths() turns that into "skipped".
 *
 * @return array{path:string, root:?string}|null
 */
function staxx_resolve_host_path(string $p, string $rel): ?array {
  if (strpos($p, "\0") !== false) return null;
  $trimmed = trim($p);
  if ($trimmed === '') return null;

  if ($trimmed[0] === '/') {
    // Resolved, not the literal constant: every path this is compared against
    // has been through realpath(), so the root has to be too or the two are
    // not the same kind of string.
    $root = @realpath(STAXX_BROWSE_ROOT);
    // A /mnt that will not resolve means nothing can be placed against it, so
    // nothing is judged at all. Falling through to the by-location branch
    // instead would report every path on the machine as off-root the one time
    // /mnt is the thing that is missing — every volume in every stack flagged
    // at once, for a fault that is not in any of them.
    if ($root === false) return null;

    $inMnt = fn(string $real) => $real === $root || strpos($real, $root.'/') === 0;
    if ($inMnt(staxx_lexical_path($trimmed))) return ['path' => $trimmed, 'root' => $root];

    // Outside /mnt: not measured against a create-root at all —
    // staxx_check_paths() judges it by location.
    return ['path' => $trimmed, 'root' => null];
  }

  if (!staxx_valid_path($rel)) return null;
  $stackRoot = @realpath(staxx_stack_root());
  if ($stackRoot === false) return null;

  return ['path' => staxx_stack_dir($rel).'/'.$trimmed, 'root' => $stackRoot];
}

/**
 * What's really on disk for a batch of paths taken from a compose file
 * someone is editing — the "does this bind-mount exist" hint under the
 * volumes list. $rel is the stack's own path, used to resolve a relative
 * source ("./data") against the stack's own folder.
 *
 * Every path here is arbitrary text someone is typing, so it is treated as
 * hostile — see staxx_resolve_host_path() for how it is placed. A path
 * inside /mnt, or a relative one inside the stack root, is judged by
 * staxx_path_verdict() exactly as it always was. An absolute path outside
 * /mnt has no create-root to be judged against, so staxx_offroot_verdict()
 * judges it by location instead: "ok" or "missing" under a known system
 * mount, "offroot" everywhere else — flagged whether or not it exists,
 * because Docker will have already created a mistyped one by the second
 * start. Anything that fails to resolve at all is "skipped" — see
 * staxx_resolve_host_path(). This does no shelling out and no directory
 * listing, only file_exists()/realpath()/is_dir() — one stat's worth of
 * work per path.
 *
 * $checkInUse asks staxx_path_verdict() to report an existing non-empty
 * folder as "inuse" rather than "ok" — pass true only for a stack being
 * created, where that folder is someone else's live data rather than the
 * stack's own. Off by default: an existing stack's volumes are expected to
 * be full of its own data, and flagging those would be noise. Never asked
 * of an offroot path — see staxx_offroot_verdict().
 *
 * @param string[] $paths host paths exactly as written in the compose file
 * @param string   $rel   the editing stack's own relative path, or ''
 * @return array<string, string> original path string => ok|file|missing|skipped|inuse|offroot
 */
function staxx_check_paths(array $paths, string $rel = '', bool $checkInUse = false): array {
  $unique = [];
  foreach ($paths as $p) {
    if (!is_string($p)) continue;
    $unique[$p] = true; // de-duplicate, first occurrence wins the slot
  }
  $unique = array_slice(array_keys($unique), 0, 200);

  $out = [];
  foreach ($unique as $p) {
    $resolved = staxx_resolve_host_path($p, $rel);
    if ($resolved === null) {
      $out[$p] = 'skipped';
    } elseif ($resolved['root'] === null) {
      $out[$p] = staxx_offroot_verdict($resolved['path']);
    } else {
      $out[$p] = staxx_path_verdict($resolved['path'], $resolved['root'], $checkInUse);
    }
  }
  return $out;
}

/* -------------------------------------------------------------- timezones -- */

/**
 * Every timezone PHP knows, with the two offsets that matter.
 *
 * Nothing is hardcoded and no data file is shipped. PHP carries its own copy of
 * the IANA database — a fuller one than /usr/share/zoneinfo, which Unraid
 * trims — and it is already the authority for anything else on this box that
 * needs a zone name.
 *
 * The important number is `std`, the STANDARD offset. Placing a zone by what
 * its clock says today would move half the world sideways twice a year, and
 * Toronto and Bogota would swap columns every spring. Standard time is what a
 * map of the world's time zones shows, so that is what the map is drawn from.
 * `now` rides along beside it so the list can still say what the clock reads at
 * this moment.
 *
 * Finding the standard offset: walk forward through the zone's transitions and
 * take the first one that is not daylight saving. A zone that never uses
 * daylight saving matches on its first transition, so there is no special case.
 */
function staxx_timezones(): array {
  $now  = time();
  $ahead = $now + 2 * 365 * 86400;      // long enough to contain a winter
  $out  = [];

  foreach (DateTimeZone::listIdentifiers() as $name) {
    $tz  = new DateTimeZone($name);
    $cur = (new DateTime('now', $tz))->getOffset();

    $std = null;
    foreach ($tz->getTransitions($now, $ahead) as $tr) {
      if (empty($tr['isdst'])) { $std = $tr; break; }
    }

    $at = strrpos($name, '/');
    $out[] = [
      'name'   => $name,
      // "America/Argentina/Buenos_Aires" reads as "Buenos Aires" in the list,
      // with the full name shown beside it so nothing is guessed at.
      'city'   => str_replace('_', ' ', $at === false ? $name : substr($name, $at + 1)),
      'std'    => (int)round(($std ? $std['offset'] : $cur) / 60),
      'now'    => (int)round($cur / 60),
      'abbr'   => (string)($std['abbr'] ?? ''),
    ];
  }

  return ['zones' => $out];
}

/** Absolute path to the compose file inside a stack directory, or ''. */
function staxx_find_compose_file(string $dir): string {
  foreach (STAXX_COMPOSE_FILENAMES as $f) {
    if (is_file($dir.'/'.$f)) return $dir.'/'.$f;
  }
  return '';
}

/**
 * Whether a save that means to create something may go ahead, and why not
 * when it may not: '' to proceed, else the sentence to show.
 *
 * $adopt is the caller claiming it means to give an existing but fileless
 * stack folder its first compose file, rather than to create a new stack.
 * That claim only ever NARROWS the name-clash refusal below — which is what
 * stops "Add stack" writing into a stack somebody else already owns — so it
 * is deliberately not inferred from the directory's own state.
 *
 * A function rather than a few lines inside the endpoint's switch, because a
 * refusal reachable only over HTTP is a refusal no suite on this box can
 * prove; tests/server/adopt.php calls this directly.
 */
function staxx_create_refusal(string $name, bool $adopt): string {
  $dir    = staxx_stack_dir($name);
  $exists = is_dir($dir);

  if (!$exists) {
    return $adopt
      ? 'There is no folder called "'.$name.'" any more. Refresh the stack list and look again.'
      : '';
  }

  if (!$adopt) {
    return 'A stack called "'.$name.'" already exists. Pick another name, or edit the '
         . 'existing one.';
  }

  // Asked the same way the lister asks it — a second guess at which filenames
  // count is exactly how this refusal gets bypassed by a file the lister can
  // see and this gate cannot.
  $have = staxx_find_compose_file($dir);
  if ($have !== '') {
    return 'This folder already has a compose file ('.basename($have).'), so there is nothing '
         . 'to start here. Use Edit to change it instead.';
  }

  return '';
}

/**
 * The four filenames Compose's own loader recognises as an override, in the
 * exact order it tries them: the first one it finds beside a main file is
 * the one it pairs, independent of what the main file itself is called.
 * Measured 2026-09-15 against Compose directly (PLAN_155 C5) — StaXX used to
 * assume compose.yaml paired only with compose.override.*, never with a
 * docker-compose.override.* sitting in the same folder; that was never true
 * of Compose, which had already been pairing them, so a stack with an
 * override under one of the other three names was being started with a
 * different configuration by StaXX than by plain `docker compose up`.
 */
function staxx_override_names(): array {
  return [
    'compose.override.yml', 'compose.override.yaml',
    'docker-compose.override.yml', 'docker-compose.override.yaml',
  ];
}

/** Whether $file is one of the four names Compose would ever pair as an
 * override, whatever the main file beside it is called. Used wherever a
 * name has to be recognised as "an override" before it exists on disk —
 * a first-ever save, or one still being typed and checked — where
 * staxx_compose_files() has nothing written yet to answer from.
 *
 * Exact match, not case-insensitive: Compose on Linux matches these four
 * names by byte comparison, so 'Compose.override.yml' is just another
 * companion file to it and must be to us too (measured 2026-09-15).
 */
function staxx_is_override_name(string $file): bool {
  foreach (staxx_override_names() as $name) {
    if ($file === $name) return true;
  }
  return false;
}

/**
 * The main file plus its override, if one sits beside it — Compose's own
 * pairing rule, not a scan of the folder. $main is a FILE PATH, not a
 * directory: staxx_find_compose_file() already answers "what is this
 * stack's one compose file", and this only ever widens that single answer
 * into a pair.
 *
 * The main file's own name plays no part in which override pairs with it —
 * Compose picks its main file and its override independently, each from its
 * own four-name list, and only warns if more than one candidate exists in
 * either list. This follows the override list in the same order, so when
 * two override files sit in the same folder the one Compose would use is
 * the one paired here and the other is left where it lies (see
 * staxx_stack_extras() and the self-test, which say so rather than staying
 * silent about it).
 *
 * @return string[] [] for '', else [$main] or [$main, $override]
 */
function staxx_compose_files(string $main): array {
  if ($main === '') return [];
  $files = [$main];

  $dir = dirname($main);
  foreach (staxx_override_names() as $name) {   // Compose's own order — first found wins
    $candidate = $dir.'/'.$name;
    if (is_file($candidate)) { $files[] = $candidate; break; }
  }

  return $files;   // order matters: the override wins only because it comes second
}

/**
 * The `-f` sequence for a set of compose files, already shell-quoted.
 *
 * For one file this is character-for-character what every caller used to
 * write inline as '-f '.escapeshellarg($file) — that identity is what keeps
 * every existing command string unchanged for a single-file stack.
 */
function staxx_compose_file_args(array $files): string {
  return implode(' ', array_map(fn($f) => '-f '.escapeshellarg($f), $files));
}

/**
 * Walk the stack root and say what everything in it is.
 *
 * THE ONE RULE: a directory at the top of the root holding a compose file is a
 * STACK; one that does not is a FOLDER. Nothing is recorded anywhere — the
 * shape of the tree is the whole answer, which is what keeps the promise that a
 * stack is a directory holding a compose file and nothing else. Drop a folder
 * of stacks onto another server and the layout arrives with it.
 *
 * One level, and only one. A directory inside a folder is always read as a
 * stack, so a folder inside a folder shows up as a stack with no compose file
 * rather than silently disappearing — which is both a readable error and the
 * reason folder-create refuses to nest.
 *
 * Anything whose name this plugin could not act on is skipped rather than shown.
 * A row we cannot start, stop or delete is worse than no row.
 *
 * PLAN_68 Part C: an empty 'stacks' array must never be read as "there are no
 * stacks" when the real answer is "the root could not be looked at" — a
 * missing directory (an unmounted pool, an array not started) and one that
 * exists but will not scandir() both mean the same thing to a caller, and
 * both are folded into 'ok' => false here so nobody downstream has to
 * re-derive it from is_dir() by hand. 'ok' => true with empty arrays is the
 * genuinely different case: the root was read and there is nothing in it.
 *
 * @return array{stacks: array<int, array{rel:string, dir:string, folder:string, leaf:string, file:string}>,
 *               folders: string[], ok: bool, error: string}
 *
 * `file` is the compose file found in `dir`, or '' for a folder member that
 * has none; like the rest of the scan it is fixed for the request until
 * staxx_scan_stacks_reset().
 */
function staxx_scan_stacks(bool $reset = false): array {
  static $cache = null;
  if ($reset) { $cache = null; return ['stacks' => [], 'folders' => [], 'ok' => true, 'error' => '']; }
  if ($cache !== null) return $cache;

  $root = staxx_stack_root();
  $out  = ['stacks' => [], 'folders' => [], 'ok' => true, 'error' => ''];
  if (!is_dir($root)) {
    $out['ok']    = false;
    $out['error'] = 'The stack folder does not exist or is not mounted right now.';
    return $cache = $out;
  }

  // is_dir() above only proves the path is a directory, not that it can be
  // read — scandir() returns false, not an empty array, when it can't, and
  // (array)@scandir(...) used to fold that silently into "no stacks". A pool
  // that is mounted but unreadable (or drops out mid-request) hits this,
  // not just a missing one.
  $top = @scandir($root);
  if ($top === false) {
    $out['ok']    = false;
    $out['error'] = 'The stack folder exists but could not be read.';
    return $cache = $out;
  }

  foreach ($top as $entry) {
    if ($entry === '.' || $entry === '..') continue;
    if (!staxx_valid_name($entry)) continue;

    $dir = $root.'/'.$entry;
    // is_dir() follows a symlink, and everything downstream — archive,
    // delete, rmtree — assumes the directory it was handed is the thing it
    // may act on. A linked stack must never reach that code as a stack.
    if (is_link($dir) || !is_dir($dir)) continue;

    $file = staxx_find_compose_file($dir);
    if ($file !== '') {
      $out['stacks'][] = ['rel' => $entry, 'dir' => $dir, 'folder' => '', 'leaf' => $entry, 'file' => $file];
      continue;
    }

    $out['folders'][] = $entry;

    foreach ((array)@scandir($dir) as $kid) {
      if ($kid === '.' || $kid === '..') continue;
      if (!staxx_valid_name($kid)) continue;

      $kidDir = $dir.'/'.$kid;
      // Same reasoning as the top-level check above: a linked folder member
      // must not be treated as a stack directory either.
      if (is_link($kidDir) || !is_dir($kidDir)) continue;

      $out['stacks'][] = [
        'rel' => $entry.'/'.$kid, 'dir' => $kidDir, 'folder' => $entry, 'leaf' => $kid,
        'file' => staxx_find_compose_file($kidDir)
      ];
    }
  }

  natcasesort($out['folders']);
  $out['folders'] = array_values($out['folders']);
  return $cache = $out;
}

/**
 * Drop the cached tree walk so the next staxx_scan_stacks() call re-reads
 * disk, rather than a second static living alongside it.
 *
 * Called after every save, rename and archive below as a belt-and-braces
 * measure, though none of them actually need it: one request is one PHP
 * process here, and every one of those functions already reads the tree
 * before it writes, never after, in the same request — the browser always
 * makes a fresh 'rows' request to see the result. This only protects a
 * future caller that reverses that order. Folder moves and imports (in
 * Folders.php and Import.php) follow the same read-before-write shape but
 * sit outside this file, so they rely on the same "next request re-scans"
 * guarantee rather than calling this.
 */
function staxx_scan_stacks_reset(): void {
  staxx_scan_stacks(true);
  staxx_project_clashes(true); // grouped from the same scan; see its own comment
  staxx_stack_compose_map(true);
}

/**
 * Every stack's compose file, keyed by the stack's path under the root
 * ("jellyfin", "Media/jellyfin"), '' for a stack folder that has none, in
 * exactly the order the stack list shows them: leaf name, natural and
 * case-insensitive, the full path breaking a tie. The cheap way to turn a
 * stack's name into its file, or to walk every stack in display order,
 * without building staxx_list_stacks()'s rows (which read every record and
 * ask Docker). Built from the request-cached scan; cleared by the same reset.
 *
 * @return array<string,string> stack path => absolute compose file path, or ''
 */
function staxx_stack_compose_map(bool $reset = false): array {
  static $map = null;
  if ($reset) { $map = null; return []; }
  if ($map !== null) return $map;
  $map = [];
  foreach (staxx_scan_stacks()['stacks'] as $found) $map[$found['rel']] = $found['file'];
  uksort($map, function ($a, $b) {
    $by = strnatcasecmp(staxx_path_leaf($a), staxx_path_leaf($b));
    return $by !== 0 ? $by : strnatcasecmp($a, $b);
  });
  return $map;
}

/**
 * The same "could this even be looked at?" answer staxx_scan_stacks() carries
 * in its own 'ok' key, for a caller holding only staxx_list_stacks()'s plain
 * array — which has no room for the flag, since it's an empty list either
 * way. Reads the same statically-cached scan, so calling this after
 * staxx_list_stacks() in the same request costs nothing further.
 */
function staxx_stacks_visible(): bool {
  return staxx_scan_stacks()['ok'];
}

/** Just the folder names, for the "move to folder" menu and the layout. */
function staxx_folder_names(): array {
  return staxx_scan_stacks()['folders'];
}

/* --------------------------------------------------------------- compose -- */

/**
 * The compose command to run, already shell-quoted, or '' if unavailable.
 * Either `/usr/bin/docker compose` or the standalone `docker-compose`.
 */
function staxx_compose_cmd(): string {
  $info = staxx_compose();
  if (!$info['available']) return '';
  if ($info['form'] === 'standalone') {
    // Not given --ansi never below: this is the legacy standalone binary,
    // which may be pre-v2 and never had the flag added, unlike the plugin
    // form every real install actually runs.
    return $info['path'] !== '' ? escapeshellarg($info['path']) : 'docker-compose';
  }
  // Both are GLOBAL compose flags and only global: on the server's v2.40.3
  // `up --progress plain` is refused as an unknown flag, so they cannot go
  // in staxx_job_verbs()'s per-verb strings. --ansi never strips the colour
  // escape codes and --progress plain replaces the redrawn-in-place bar with
  // one line per step — the shape stacks.js scans for "Downloading image…".
  return escapeshellarg(staxx_docker_bin()).' compose --ansi never --progress plain';
}

/**
 * The same answer indexed three ways, so that moving a stack does not lose it.
 *
 * The full file path is the best key and stays the first choice: it ties a
 * running project to THIS directory and to no other. But the path compose
 * reports is the one recorded when the containers were created, so filing a
 * stack into a folder leaves it pointing at where the file used to be, and a
 * lookup by path alone would call a running stack stopped until it was
 * recreated.
 *
 * So there are two fallbacks, in this order:
 *
 *   byTail  the stack's own directory name plus the compose filename —
 *           "05-busybox-http/compose.yaml". Filing a stack changes what is
 *           ABOVE that, never the tail itself, so this survives the move while
 *           still being specific enough to mean one stack.
 *
 *   byName  the compose project name. Last, because a compose file may set its
 *           own `name:`, in which case the project is not named after any
 *           directory at all — which is exactly the case that proved a
 *           directory-name fallback was not enough on its own.
 *
 * All of it corrects itself the next time the stack is started, because that
 * restamps the path.
 *
 * $stub is test-only: a server suite has no way to make a fake project
 * genuinely running (see tests/server/clash.php), so passing an array here
 * replaces the memoised answer outright rather than asking real docker.
 * Never passed by any real caller — every production call site takes no
 * argument at all.
 *
 * @return array{byFile:array<string,array{name:string,status:string}>,
 *               byTail:array<string,array{name:string,status:string}>,
 *               byName:array<string,array{name:string,status:string}>}
 */
function staxx_compose_state(?array $stub = null): array {
  static $state = null;
  if ($stub !== null) return $state = $stub;
  if ($state !== null) return $state;
  $state = ['byFile' => [], 'byTail' => [], 'byName' => []];

  $cmd = staxx_compose_cmd();
  if ($cmd === '' || !staxx_docker_running()) return $state;

  $json = staxx_sh($cmd.' ls --all --format json', 15);
  $rows = json_decode($json, true);
  if (!is_array($rows)) return $state;

  // A tail ("jellyfin/compose.yaml") only stands in safely for a moved
  // stack's real path while it points at one project. The moment a second
  // project's file produces the same tail — two stacks sharing a leaf name
  // in different folders — neither guess is trustworthy, so the entry is
  // removed rather than left pointing at whichever project happened to be
  // listed second.
  $ambiguousTails = [];

  foreach ($rows as $row) {
    if (!is_array($row)) continue;

    $entry = [
      'name'   => (string)($row['Name'] ?? ''),
      'status' => (string)($row['Status'] ?? ''),
    ];
    if ($entry['name'] !== '') $state['byName'][strtolower($entry['name'])] = $entry;

    foreach (explode(',', (string)($row['ConfigFiles'] ?? '')) as $file) {
      $file = trim($file);
      if ($file === '') continue;
      $state['byFile'][$file] = $entry;

      $tail = staxx_file_tail($file);
      if (isset($ambiguousTails[$tail])) continue;
      if (isset($state['byTail'][$tail]) && $state['byTail'][$tail]['name'] !== $entry['name']) {
        unset($state['byTail'][$tail]);
        $ambiguousTails[$tail] = true;
        continue;
      }
      $state['byTail'][$tail] = $entry;
    }
  }
  return $state;
}

/** "…/stacks/Media/jellyfin/compose.yaml" -> "jellyfin/compose.yaml". */
function staxx_file_tail(string $file): string {
  return basename(dirname($file)).'/'.basename($file);
}

/**
 * What compose knows about one stack: by its file, then by its tail, then by
 * its project name. See staxx_compose_state() for why there are three.
 *
 * @param string $file absolute path to the compose file, or ''
 * @param string $leaf the stack's own directory name, without its folder
 * @param bool $clash PLAN_118 — true when another stack on disk would run as
 *             the same project (staxx_project_clashes()). Both fallbacks
 *             below guess a project from a directory name, which is exactly
 *             the wrong answer for a clashing stack: the tail and name
 *             matches could belong to either twin, and the file path is the
 *             only thing that ties state to THIS directory rather than the
 *             other one. So a clashing stack gets its state from its own
 *             file or not at all.
 */
function staxx_state_for(string $file, string $leaf, bool $clash = false): ?array {
  $state = staxx_compose_state();
  if ($file === '') return $clash ? null : ($state['byName'][staxx_project_name($leaf)] ?? null);

  if (isset($state['byFile'][$file])) return $state['byFile'][$file];
  if ($clash) return null;

  $tail = staxx_file_tail($file);
  if (isset($state['byTail'][$tail])) return $state['byTail'][$tail];

  return $state['byName'][staxx_project_name($leaf)] ?? null;
}

/**
 * Read a block-mapping YAML document into a flat "path => value" map.
 *
 * NOT a YAML parser, and it should never be pointed at a file a user wrote. It
 * is normally fed the output of `docker compose config`, which is CANONICAL
 * yaml: two-space indentation throughout, no anchors, no aliases, no flow
 * style for mappings, every shorthand and override already resolved. Compose
 * guarantees that shape, which is what makes reading it by hand reasonable —
 * the repository's own 07-yaml-quirks stack exists precisely to break
 * anything that tries this on a hand-written file. (PHP on Unraid has no YAML
 * extension, and compose's JSON output cannot be used: it silently drops
 * service-level `x-` fields, which are the whole reason for reading the file.)
 *
 * The one exception, deliberate and documented at its call site
 * (staxx_compose_meta()): with compose not installed there is nothing able to
 * produce that canonical form at all, and the choice is between reading the
 * hand-written file poorly or not listing anything for that stack — so it is
 * fed here anyway, and a file using anchors or flow style is read worse than
 * it would be with compose available. Nothing from that pass is ever cached.
 *
 * Anything it does not understand — sequences, tags — is SKIPPED rather than
 * guessed at. A missing key reads as "not set", which is a correct answer; a
 * guessed one is not. A block scalar is the one exception, collapsed to a
 * single line — see staxx_flatten_block() below for why.
 *
 * Paths are joined with a null byte, which cannot appear in a YAML key.
 *
 * @return array<string,string>
 */
function staxx_yaml_flatten(string $yaml): array {
  $out   = [];
  $path  = [];            // list of [indent, key] currently open
  $skip  = null;          // indent to skip past, or null
  $block = null;          // lines gathered for a block scalar, or null outside one
  $lines = explode("\n", $yaml);

  foreach ($lines as $raw) {
    $line = rtrim($raw, "\r");
    if (trim($line) === '' || preg_match('/^\s*#/', $line)) continue;

    $indent = strlen($line) - strlen(ltrim($line, ' '));

    // Inside something we chose not to read — a sequence — or inside a block
    // scalar, whose lines are gathered rather than dropped. Either ends at
    // the first line indented no further than the key that opened it.
    if ($skip !== null) {
      if ($indent > $skip) {
        if ($block !== null) $block[] = $line;
        continue;
      }
      if ($block !== null) {
        $text = staxx_flatten_block($block);
        if ($text !== '') $out[implode("\0", array_column($path, 1))] = $text;
        array_pop($path);                                 // a scalar opens nothing
        $block = null;
      }
      $skip = null;
    }

    $body = ltrim($line, ' ');

    // A sequence item. Everything at or below it belongs to the sequence.
    if (strncmp($body, '- ', 2) === 0 || $body === '-') { $skip = max(0, $indent - 1); continue; }

    if (!preg_match('/^("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^:]+):(?:\s+(.*))?$/', $body, $m)) {
      continue;
    }

    $key = trim($m[1]);
    if (strlen($key) > 1 && ($key[0] === '"' || $key[0] === "'")) {
      $key = substr($key, 1, -1);
    }
    $value = isset($m[2]) ? trim($m[2]) : '';

    // Close every level this line has stepped back out of.
    while ($path && end($path)[0] >= $indent) array_pop($path);
    $path[] = [$indent, $key];

    if ($value === '') continue;                          // a nested mapping

    // A block scalar (`|` literal or `>` folded, with any chomping or indent
    // suffix). Its lines are gathered above rather than dropped: the "fill in
    // this stack's details" chooser reads x-unraid.overview, which converted
    // files write this way, and dropping it made the chooser see an empty
    // description and then refuse to write over the one already there.
    // $path stays open until the block ends, exactly as a nested mapping's does.
    if (preg_match('/^[|>][+-]?\d*$/', $value)) { $skip = $indent; $block = []; continue; }

    if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'")) {
      $value = substr($value, 1, -1);
    }

    $out[implode("\0", array_column($path, 1))] = $value;
    array_pop($path);                                     // a scalar opens nothing
  }

  // A block scalar can be the last thing in the file, with no following line
  // to notice it has ended. Closed out here instead.
  if ($block !== null) {
    $text = staxx_flatten_block($block);
    if ($text !== '') $out[implode("\0", array_column($path, 1))] = $text;
  }

  return $out;
}

/**
 * One block scalar's gathered lines, reduced to the single line of prose
 * every reader of such a value actually wants — nothing here cares about the
 * literal-versus-folded distinction or about preserved line breaks, so the
 * lines are trimmed and rejoined with one space rather than reproduced.
 *
 * Cut in CHARACTERS, not bytes, for the same reason staxx_detail_collapse()
 * is: this answer is json_encode'd into the on-disk meta cache, and a
 * byte-wise cut through the middle of a multi-byte character produces text
 * json_encode() refuses outright — losing the whole stack's cached answer
 * rather than shortening one description. An accented description is not
 * unusual. The cap itself exists because an author's free text has no length
 * limit of its own and this is written to disk once per stack.
 */
function staxx_flatten_block(array $block): string {
  $text = trim((string)preg_replace('/\s+/', ' ', implode(' ', array_map('trim', $block))));
  return mb_strlen($text, 'UTF-8') <= 4096 ? $text : mb_substr($text, 0, 4096, 'UTF-8');
}

/**
 * Every profile name each service's `profiles:` list names, read from the
 * same compose text staxx_compose_meta() already has in hand.
 *
 * staxx_yaml_flatten() SKIPS every sequence on purpose (see its own $skip
 * handling), so a plain list like `profiles:` is invisible to it — the same
 * reason staxx_first_ports() is a separate pass rather than a widened
 * flattener. Unlike ports, every item is read, not just the first: PLAN_69
 * needs the whole set a service can be tagged with, not one representative
 * value. A one-line flow list (`profiles: [a, b]`) is read too, since a
 * hand-edited file may use it even where `docker compose config` itself
 * always normalises to the block form below.
 *
 *   services:
 *     a:
 *       profiles:
 *         - opt-a
 *         - opt-b
 *
 * @return array<string, string[]> service name => its profile names, in the
 *         order the file names them. A service with no profiles: has no key.
 */
function staxx_service_profiles(string $yaml): array {
  $out = [];

  $atServices    = false;
  $service       = null;
  $serviceIndent = null;
  $inProfiles    = false;
  $profilesIndent = null;

  $strip = function (string $v): string {
    $v = trim($v);
    if (strlen($v) > 1 && ($v[0] === '"' || $v[0] === "'")) $v = substr($v, 1, -1);
    return $v;
  };

  foreach (explode("\n", $yaml) as $raw) {
    $line = rtrim($raw, "\r");
    if (trim($line) === '' || preg_match('/^\s*#/', $line)) continue;

    $indent = strlen($line) - strlen(ltrim($line, ' '));
    $body   = ltrim($line, ' ');

    if (!$atServices) {
      if ($indent === 0 && $body === 'services:') $atServices = true;
      continue;
    }

    if ($indent === 0) break;   // a sibling of services: — done

    if ($serviceIndent === null) $serviceIndent = $indent;

    if ($indent === $serviceIndent) {
      $service = rtrim($body, ':');
      $inProfiles = false; $profilesIndent = null;
      continue;
    }

    if ($service === null) continue;

    if ($indent === $serviceIndent + 2) {
      $inProfiles = false;
      if (preg_match('/^profiles\s*:\s*(.*)$/', $body, $m)) {
        $rest = trim($m[1]);
        if ($rest === '') {
          $inProfiles = true; $profilesIndent = $indent;
        } elseif ($rest !== '[]' && $rest[0] === '[' && substr($rest, -1) === ']') {
          // The flow-style one-liner — split on commas, tolerating a quoted
          // or bare name either side of each one.
          foreach (explode(',', substr($rest, 1, -1)) as $item) {
            $name = $strip($item);
            if ($name !== '') $out[$service][] = $name;
          }
        }
      }
      continue;
    }

    if (!$inProfiles || $indent <= $profilesIndent) continue;

    if (strncmp($body, '- ', 2) === 0 || $body === '-') {
      $name = $strip(ltrim(substr($body, 1)));
      if ($name !== '') $out[$service][] = $name;
    }
  }

  foreach ($out as $service => $names) $out[$service] = array_values(array_unique($names));
  return $out;
}

/**
 * The first published port of every service, read from the same
 * `docker compose config` text staxx_compose_meta() already has in hand.
 *
 * staxx_yaml_flatten() SKIPS every sequence on purpose (see its own $skip
 * handling), so a `ports:` list is invisible to it — and extending it to read
 * one would affect every caller that relies on sequences being skipped. This
 * is a second, narrow pass over the same text instead, understanding nothing
 * except the one shape `docker compose config` always normalises a port to:
 *
 *   ports:
 *     - mode: host
 *       host_ip: 127.0.0.1
 *       target: 80
 *       published: "15114"
 *       protocol: tcp
 *     - mode: ingress
 *       target: 443
 *
 * Only the first entry under each service is read; the rest are skipped once
 * found, deliberately — see PLAN_39 for why the first port is the one that
 * matters. They are still COUNTED, though (PLAN_84): a guess at a web
 * address is only safe when the port it names is the service's only one.
 *
 * @return array<string, array{target:string, published:string, count:int}>
 *         service name => its first port, plus how many it publishes in all.
 *         A service that publishes none has no entry.
 */
function staxx_first_ports(string $yaml): array {
  $out = [];

  $atServices    = false;   // have we reached the top-level services: block
  $service       = null;    // the service whose ports: is being read
  $serviceIndent = null;    // indent of a service's own key, e.g. 2

  $inPorts     = false;     // inside THIS service's ports: sequence
  $portsIndent = null;      // indent of the 'ports:' key itself
  $itemIndent  = null;      // indent of the '- ' that opened the first item
  $donePorts   = false;     // first item already read; ignore any more
  $count       = 0;         // how many items this service's ports: holds
  $target = ''; $published = '';

  // Saved whenever we are about to leave the ports block, however that
  // happens — a sibling key, the next service, or the end of services: — so
  // it only needs writing in one place.
  $save = function () use (&$out, &$service, &$target, &$published, &$count) {
    if ($service !== null && $target !== '') {
      $out[$service] = ['target' => $target, 'published' => $published, 'count' => $count];
    }
  };

  foreach (explode("\n", $yaml) as $raw) {
    $line = rtrim($raw, "\r");
    if (trim($line) === '' || preg_match('/^\s*#/', $line)) continue;

    $indent = strlen($line) - strlen(ltrim($line, ' '));
    $body   = ltrim($line, ' ');

    if (!$atServices) {
      if ($indent === 0 && $body === 'services:') $atServices = true;
      continue;
    }

    if ($indent === 0) { $save(); break; }   // a sibling of services: — done

    if ($serviceIndent === null) $serviceIndent = $indent;

    if ($indent === $serviceIndent) {
      $save();
      $service     = rtrim($body, ':');
      $inPorts     = false; $portsIndent = null; $itemIndent = null;
      $donePorts   = false; $count = 0; $target = ''; $published = '';
      continue;
    }

    if ($service === null) continue;

    if ($indent === $serviceIndent + 2) {
      // A direct property of the service — only 'ports:' matters here.
      $save();
      $inPorts     = ($body === 'ports:');
      $portsIndent = $indent;
      $itemIndent  = null; $donePorts = false; $count = 0;
      $target = ''; $published = '';
      continue;
    }

    if (!$inPorts || $indent <= $portsIndent) continue;

    $isItem = strncmp($body, '- ', 2) === 0 || $body === '-';

    // Counting continues past the first item even though reading stops
    // there: PLAN_84's web-address guess needs to know whether the port it
    // found is the ONLY one, and a service publishing two is exactly the
    // coin toss that rule refuses. Tallied here rather than by a second
    // walk of the same text — one reader, one answer.
    if ($isItem && ($itemIndent === null || $indent === $itemIndent)) $count++;
    if ($donePorts) continue;

    if ($isItem) {
      if ($itemIndent === null) {
        $itemIndent = $indent;               // the first item — read it
      } elseif ($indent === $itemIndent) {
        $donePorts = true;                   // a second item — stop reading
        continue;
      }
      $body = ltrim(substr($body, 1));       // drop the leading '-'
    }

    if (preg_match('/^(target|published)\s*:\s*(.*)$/', $body, $m)) {
      $value = trim($m[2]);
      if (strlen($value) > 1 && ($value[0] === '"' || $value[0] === "'")) {
        $value = substr($value, 1, -1);
      }
      if ($m[1] === 'target') $target = $value; else $published = $value;
    }
  }

  $save();   // services: was the last thing in the file — nothing dedented to catch it

  return $out;
}

// Bumped whenever the parsing below changes shape. Folded into every cache
// key, so a plugin update cannot serve an answer the old parser computed —
// without this a stale shape would sit there looking valid forever, since
// nothing else about the compose file need have changed.
const STAXX_META_VERSION = 10;   // 10: a service's `webuiNets` (PLAN_252); 9: a profiled service's own fields are read too (PLAN_178 F5)

/**
 * A hash of everything that can change what compose would report for a
 * stack: the main file's contents, the override's if there is one, its
 * .env if there is one, and STAXX_META_VERSION.
 *
 * Contents, not size-and-mtime. Stacks live on the flash drive's vfat
 * filesystem, which only records a modified time to the nearest two
 * seconds — an edit inside that window that happened to keep the same
 * length would be invisible to a timestamp check. Every file here is a few
 * kilobytes at most, so reading them costs nothing next to the `docker
 * compose` call this cache exists to avoid.
 *
 * Returns null to mean "never cache this stack": when any file mentions
 * `include:` or `extends:`, the answer depends on a file this key cannot
 * see, because compose does not report what it read in.
 */
function staxx_meta_cache_key(array $files): ?string {
  $parts = [(string)STAXX_META_VERSION];

  foreach ($files as $f) {
    $text = @file_get_contents($f);
    if ($text === false) return null;
    if (preg_match('/(?:^|\n)\s*(?:include|extends)\s*:/', $text)) return null;
    $parts[] = md5($text);
  }

  $envFile = dirname($files[0]).'/.env';
  $envText = is_file($envFile) ? @file_get_contents($envFile) : '';
  $parts[] = md5((string)$envText);

  return md5(implode("\0", $parts));
}

/**
 * Write a stack's remembered answer, temp-then-rename so a reader never
 * sees half a file — same pattern the stats snapshots use. Every step is
 * guarded: a cache that cannot be written must fall back to asking compose
 * again, silently, never fail the page.
 */
function staxx_meta_cache_write(string $path, string $key, array $meta): void {
  if (!is_dir(STAXX_META_DIR) && !@mkdir(STAXX_META_DIR, 0755, true)) return;

  $json = json_encode(['key' => $key, 'meta' => $meta]);
  if ($json === false) return;

  staxx_atomic_write($path, $json);
}

/** The blank shape a service's meta starts from before anything is read
 *  from the compose file, keys in the order every cached copy expects. */
function staxx_meta_blank_service(): array {
  return ['image' => '', 'container_name' => '', 'x' => [],
          'fixedIp' => '', 'firstPort' => [], 'netMode' => '',
          'networks' => [], 'healthcheck' => false, 'profiles' => [], 'build' => false];
}

/**
 * Everything this plugin needs to know from a compose file.
 *
 * One `docker compose config` per stack, which costs the same 60ms the old
 * `config --services` did while answering three questions instead of one: which
 * services exist, what image each one runs, and what `x-unraid` says about them.
 *
 * The image matters for more than display. A service that has never been
 * started has no container, so `docker ps` knows nothing about it — reading it
 * from the compose file is the only way such a row can have an icon before it
 * has ever run.
 *
 * Answers are also remembered on disk between page loads (see
 * STAXX_META_DIR) — one file per stack, so the cache cannot grow past the
 * number of stacks and never needs pruning. A content hash decides whether
 * the remembered answer still applies; see staxx_meta_cache_key().
 *
 * @return array{ok:bool, error:?string, x:array<string,string>,
 *                services:array<string,array{image:string, container_name:string,
 *                                            x:array<string,string>, fixedIp:string,
 *                                            firstPort:array{target?:string,published?:string,count?:int},
 *                                            netMode:string, networks:string[], healthcheck:bool,
 *                                            build:bool}>}
 */
function staxx_compose_meta(string $file, ?string &$error = null, bool $reset = false): array {
  static $cache = [];
  // $reset empties the in-process memory for a caller that has just changed
  // a file mid-request — the import back-fill — and needs the next read to
  // see it. The on-disk copy needs nothing: it is keyed on the contents.
  if ($reset) $cache = [];

  // Keyed on the whole pair, not just $file, so an override's settings are
  // reflected in what this reports. Safe as a cache key: for a single file
  // it IS the path, byte for byte, so every existing entry still resolves
  // identically — and "\0" can never appear in a path, so a pair can never
  // collide with a lone file's own key.
  $files = staxx_compose_files($file);
  $key   = implode("\0", $files);
  if (isset($cache[$key])) { $error = $cache[$key]['error']; return $cache[$key]; }

  // The remembered-on-disk answer, checked before shelling out at all.
  // $diskPath is named after the MAIN file, so a stack always has exactly
  // one entry regardless of how many times its override comes and goes.
  $diskPath = $files !== [] ? STAXX_META_DIR.'/'.md5($files[0]).'.json' : '';
  $metaKey  = $files !== [] ? staxx_meta_cache_key($files) : null;

  if ($diskPath !== '' && $metaKey !== null) {
    $stored = @json_decode((string)@file_get_contents($diskPath), true);
    if (is_array($stored) && ($stored['key'] ?? null) === $metaKey && is_array($stored['meta'] ?? null)) {
      $error = $stored['meta']['error'] ?? null;
      return $cache[$key] = $stored['meta'];
    }
  }

  $meta = ['ok' => false, 'error' => null, 'x' => [], 'services' => []];

  $cmd  = staxx_compose_cmd();
  $yaml = '';

  // PLAN_178 F5 — `config` with no profile active drops every profiled
  // service from its own output (see the profiles pass below, which found
  // this on 2026-09-11 for the profiles: field itself). That silently took
  // a retired stack's icon, image and ports with it too: a merge marks each
  // source service "retired" so plain `compose up` starts nothing, and that
  // is a profile like any other. Passing every profile the file(s) declare
  // keeps `config` from hiding a service just because nothing switched its
  // profile on — a service still not running has always been read from what
  // the file declares, never from what is currently active.
  // Read once, before the config call: staxx_service_profiles() is run
  // over each file's raw text here and again for the rawProfiles pass
  // below, so both share this one read and parse per file.
  $perFile = array_map(fn($f) => staxx_service_profiles((string)@file_get_contents($f)), $files);

  $declaredProfileNames = [];
  foreach ($perFile as $profilesByService) {
    foreach ($profilesByService as $profiles) {
      foreach ($profiles as $p) $declaredProfileNames[$p] = true;
    }
  }
  $profileArgs = implode(' ', array_map(
    fn($p) => '--profile '.escapeshellarg($p), array_keys($declaredProfileNames)
  ));

  if ($cmd !== '') {
    $code = 1;
    $out  = staxx_sh($cmd.' '.staxx_compose_file_args($files)
                      .($profileArgs !== '' ? ' '.$profileArgs : '').' config 2>&1', 15, $code);
    if ($code !== 0) {
      // Compose is installed and it rejected the file. Report that rather than
      // falling through to the rough read below — guessing at a broken file
      // produces a list of things that are not services, which reads as though
      // the file were fine. Never written to disk: only an answer compose
      // actually produced is worth remembering.
      $meta['error'] = trim($out) !== '' ? trim($out) : 'Compose could not read this file.';
      $error = $meta['error'];
      return $cache[$key] = $meta;
    }
    $yaml = $out;
    $meta['ok'] = true;
  } else {
    // Compose is not installed. Read the file directly so the list still says
    // something useful, and accept that a file using anchors or flow style will
    // be read poorly — there is nothing better available on such a system.
    $yaml = (string)@file_get_contents($file);
    $meta['ok'] = $yaml !== '';
  }

  // Top-level `networks.<key>.name:` — the Docker name a file's network key
  // really has (compose config writes it out resolved, project prefix and
  // all), kept for resolving a service's `webui-network` tick below.
  $netNames = [];

  foreach (staxx_yaml_flatten($yaml) as $path => $value) {
    $parts = explode("\0", $path);

    if ($parts[0] === 'networks' && count($parts) === 3 && $parts[2] === 'name' && $value !== '') {
      $netNames[$parts[1]] = $value;
      continue;
    }
    if ($parts[0] === 'x-unraid' && count($parts) === 2) {
      $meta['x'][$parts[1]] = $value;
      continue;
    }
    // One level deeper than a flat key — a block such as `update: {mode, delay}`
    // — arrives dotted rather than being silently dropped, e.g. `update.mode`.
    if ($parts[0] === 'x-unraid' && count($parts) === 3) {
      $meta['x'][$parts[1].'.'.$parts[2]] = $value;
      continue;
    }
    // PLAN_154 — `update.notify` can itself be an object (`{found, installed,
    // failed}`) rather than a plain boolean, so one more level has to widen
    // the same way, e.g. `update.notify.found`.
    if ($parts[0] === 'x-unraid' && count($parts) === 4) {
      $meta['x'][$parts[1].'.'.$parts[2].'.'.$parts[3]] = $value;
      continue;
    }

    if ($parts[0] !== 'services' || count($parts) < 3) continue;
    $service = $parts[1];
    if (!isset($meta['services'][$service])) {
      $meta['services'][$service] = staxx_meta_blank_service();
    }

    // Which networks this service names, regardless of what else is nested
    // under each one (an ipv4_address, aliases, …) — `docker compose config`
    // always writes a service's networks: as a mapping keyed by network name,
    // so parts[3] is that name whatever comes after it. Recorded here, apart
    // from the elseif chain below, because a path can match this AND (for
    // ipv4_address) that chain's own branch — the two are not alternatives.
    if ($parts[2] === 'networks' && count($parts) >= 4 && $parts[3] !== ''
        && !in_array($parts[3], $meta['services'][$service]['networks'], true)) {
      $meta['services'][$service]['networks'][] = $parts[3];
    }

    // profiles: is read in a separate pass below, same reason as ports: — a
    // plain sequence never reaches this loop at all, see staxx_yaml_flatten()'s
    // own comment on why a sequence is skipped rather than flattened.

    if ($parts[2] === 'image' && count($parts) === 3) {
      $meta['services'][$service]['image'] = $value;
    } elseif ($parts[2] === 'container_name' && count($parts) === 3) {
      // What a one-service stack is named after. Only present when the file
      // sets it — compose does not invent one here, it makes the runtime name
      // up at start time instead.
      $meta['services'][$service]['container_name'] = $value;
    } elseif ($parts[2] === 'x-unraid' && count($parts) === 4) {
      $meta['services'][$service]['x'][$parts[3]] = $value;
    } elseif ($parts[2] === 'x-unraid' && count($parts) === 5) {
      // Same one-level widening as the stack-scope block above, e.g.
      // services.<name>.x-unraid.update.mode arrives as x['update.mode'].
      $meta['services'][$service]['x'][$parts[3].'.'.$parts[4]] = $value;
    } elseif ($parts[2] === 'x-unraid' && count($parts) === 6) {
      // PLAN_154 — the same second level of widening as the stack scope above,
      // for a service's own `update.notify.<event>`.
      $meta['services'][$service]['x'][$parts[3].'.'.$parts[4].'.'.$parts[5]] = $value;
    } elseif ($parts[2] === 'networks' && count($parts) === 5 && $parts[4] === 'ipv4_address') {
      // A service on more than one network with more than one fixed address
      // is not a case worth ranking — the first one found wins.
      if ($meta['services'][$service]['fixedIp'] === '') {
        $meta['services'][$service]['fixedIp'] = $value;
      }
    } elseif ($parts[2] === 'network_mode' && count($parts) === 3) {
      // The file's only word on which kind of network a never-started service
      // is on — staxx_service_net_kind() falls back to this when there is no
      // running container to ask instead.
      $meta['services'][$service]['netMode'] = $value;
    } elseif ($parts[2] === 'healthcheck' && count($parts) >= 4 && $parts[3] === 'test') {
      // PLAN_108 — only a real test command counts as "already has one";
      // `healthcheck: {disable: true}` on its own is not that, the same
      // reading applied to an image's own ["NONE"].
      $meta['services'][$service]['healthcheck'] = true;
    } elseif ($parts[2] === 'build') {
      // PLAN_150 phase 6 — whether this service builds its own image, whether
      // written as a bare path (`build: ./app`, count 3) or a mapping
      // (`build: {context: ...}`, count >= 4). Riding along on this loop
      // rather than a second read: the row mark needs to tell "no image and
      // no build, so nothing here can ever update" apart from a build-only
      // service, which genuinely can (it rebuilds when its base image moves).
      $meta['services'][$service]['build'] = true;
    }
  }

  // The Docker names a service's ticked "web page opens here" network can go
  // by: the name as the file writes it, and what compose resolved it to.
  // Only present when the service has the tick.
  foreach ($meta['services'] as $service => &$svc) {
    $tick = trim((string)($svc['x']['webui-network'] ?? ''));
    if ($tick === '') continue;
    $svc['webuiNets'] = array_values(array_unique(array_filter([$tick, $netNames[$tick] ?? ''])));
  }
  unset($svc);

  // A separate pass: ports live in a sequence, which the flattener above
  // never sees at all (see staxx_first_ports()'s own comment for why).
  foreach (staxx_first_ports($yaml) as $service => $port) {
    if (!isset($meta['services'][$service])) {
      $meta['services'][$service] = staxx_meta_blank_service();
    }
    $meta['services'][$service]['firstPort'] = $port;
  }

  // Another separate pass, same reason as ports just above: profiles: is
  // also a plain sequence, invisible to the flattener. Read from the files
  // on disk, NOT from $yaml: `compose config` with no --profile active drops
  // every profiled service from its output entirely, so the rendered text
  // is exactly the one place a profile can never be found (measured on the
  // box, 2026-09-11 — a two-profile file rendered as one service).
  $rawProfiles = [];
  foreach ($perFile as $profilesByService) {
    foreach ($profilesByService as $service => $profiles) {
      $rawProfiles[$service] = array_values(array_unique(array_merge($rawProfiles[$service] ?? [], $profiles)));
    }
  }
  foreach ($rawProfiles as $service => $profiles) {
    if (!isset($meta['services'][$service])) {
      $meta['services'][$service] = staxx_meta_blank_service();
    }
    $meta['services'][$service]['profiles'] = $profiles;
  }

  // Only a real, compose-produced answer is remembered — never the
  // file_get_contents fallback above, which is a guess for when compose
  // itself is missing.
  if ($diskPath !== '' && $metaKey !== null && $cmd !== '') {
    staxx_meta_cache_write($diskPath, $metaKey, $meta);
  }

  $error = null;
  return $cache[$key] = $meta;
}

/**
 * Service names declared in a compose file.
 *
 * Kept as its own function because most callers want nothing else; the reading
 * itself happens once, in staxx_compose_meta(), and is cached there.
 *
 * @return string[]
 */
function staxx_service_names(string $file, ?string &$error = null): array {
  return array_keys(staxx_compose_meta($file, $error)['services']);
}

/**
 * Every profile name any service in this file declares, sorted and de-
 * duplicated. This is the file's own list — PLAN_69's authority for which
 * saved profile names in the record are still real, and for what a set
 * request is allowed to name.
 *
 * @return string[]
 */
function staxx_declared_profiles(string $file, ?string &$error = null): array {
  $names = [];
  foreach (staxx_compose_meta($file, $error)['services'] as $svc) {
    foreach ($svc['profiles'] as $p) {
      if (!in_array($p, $names, true)) $names[] = $p;
    }
  }
  sort($names);
  return $names;
}

/**
 * Which of a compose file's own top-level networks are marked external but
 * do not exist on this box, and the nearest server network to offer instead
 * — see PLAN_140. Only the top-level `networks:` block is read; a service's
 * own `networks:` list says which of these it *uses*, not whether any of
 * them actually exists here.
 *
 * Reads the raw file text with staxx_yaml_flatten() rather than going
 * through staxx_compose_meta(): the file can be perfectly valid and still
 * name a network this box has renamed or never had, which is exactly the
 * case this exists to catch — routing it back through compose's own
 * resolution would either answer the same question the long way round or,
 * once compose itself refuses the file for the missing network, answer it
 * not at all.
 *
 * $networks lets a test hand in a made-up list instead of this box's real
 * one; left null it is read fresh, and a $networks of null with Docker down
 * is a non-answer — nothing is reported, never everything reported missing.
 *
 * @param ?array<int,array{name:string,driver:string,project?:string}> $networks
 * @return array<string,string> missing name => nearest existing name, or ''
 */
function staxx_missing_external_networks(string $composeText, ?array $networks = null): array {
  if ($networks === null) {
    if (!staxx_docker_running()) return [];
    $networks = staxx_docker_networks();
  }

  $have = [];
  foreach ($networks as $n) $have[$n['name']] = $n['driver'];

  // One pass to gather what each declared network says about itself —
  // external/name/driver can arrive on any line in any order — then a
  // second pass below to judge each one now that its whole shape is known.
  $decl = [];
  foreach (staxx_yaml_flatten($composeText) as $path => $value) {
    $parts = explode("\0", $path);
    if ($parts[0] !== 'networks' || count($parts) < 3) continue;
    $key = $parts[1];
    if (!isset($decl[$key])) {
      $decl[$key] = ['external' => false, 'name' => null, 'extname' => null, 'driver' => null];
    }

    if ($parts[2] === 'external' && count($parts) === 3) {
      $decl[$key]['external'] = strtolower(trim($value)) === 'true';
    } elseif ($parts[2] === 'external' && count($parts) === 4 && $parts[3] === 'name') {
      // The legacy `external: name: X` form — superseded by a plain `name:`
      // beside `external: true`, but still written by older files.
      $decl[$key]['external'] = true;
      $decl[$key]['extname']  = $value;
    } elseif ($parts[2] === 'name' && count($parts) === 3) {
      $decl[$key]['name'] = $value;
    } elseif ($parts[2] === 'driver' && count($parts) === 3) {
      $decl[$key]['driver'] = $value;
    }
  }

  $missing = [];
  foreach ($decl as $key => $info) {
    if (!$info['external']) continue;
    $name = $info['extname'] ?? $info['name'] ?? $key;
    if (isset($have[$name])) continue;

    // A name with no dot never gets a guessed match — the suffix rule below
    // only means something for the interface-renamed-to-bridge case PLAN_140
    // was written for (eth0.2 -> br0.2).
    $closest = '';
    $dot = strrpos($name, '.');
    if ($dot !== false) {
      $suffix = substr($name, $dot + 1);
      foreach ($have as $candName => $candDriver) {
        $candDot = strrpos($candName, '.');
        if ($candDot === false || substr($candName, $candDot + 1) !== $suffix) continue;
        if ($info['driver'] !== null && $candDriver !== $info['driver']) continue;
        $closest = $candName;
        break;
      }
    }
    $missing[$name] = $closest;
  }

  return $missing;
}

/**
 * PLAN_71 Stage 2 — one stack's resolved config fingerprints, service =>
 * 64-hex hash, straight from `compose config --hash='*'`. This is the "file
 * side" that a container's own `com.docker.compose.config-hash` label is
 * compared against to say whether a restart is pending.
 *
 * Null means "unknown", never "everything agrees": compose not installed, a
 * non-zero exit, or output nothing here recognises. An empty array is never
 * returned for a failure, because downstream a match set with nothing in it
 * reads as "nothing has changed".
 *
 * Cached the same way staxx_compose_meta() is — in memory for the request,
 * and on disk under STAXX_META_DIR keyed by staxx_meta_cache_key(), so a
 * touched-but-unchanged file costs nothing and only a real edit pays the
 * ~66ms `compose config` takes. A distinct filename suffix (.hash.json)
 * keeps this record from colliding with staxx_compose_meta()'s own.
 */
function staxx_service_hashes(string $file, bool $withLabels = false): ?array {
  static $cache = [];

  $files = staxx_compose_files($file);
  if ($files === []) return null;
  $suffix = '.hash.json';
  $extra  = '';
  if ($withLabels) {
    // The hash a container gets once StaXX's labels are part of it (PLAN_236).
    // The labels file's own content joins the cache key, so an edit to a WebUI
    // or an icon is never answered from a stale record.
    $labels = staxx_labels_file($file);
    if ($labels === '') return staxx_service_hashes($file);   // no labels: same hash as without
    $files[] = $labels;
    $suffix  = '.hashl.json';
    $extra   = md5((string)@file_get_contents($labels));
  }
  $key = implode("\0", $files).$extra;
  if (isset($cache[$key])) return $cache[$key];

  $diskPath = STAXX_META_DIR.'/'.md5($files[0]).$suffix;
  // Without the labels file: it sits outside the stack and is covered by $extra.
  $metaKey  = staxx_meta_cache_key($withLabels ? array_slice($files, 0, -1) : $files);
  if ($metaKey !== null && $extra !== '') $metaKey = md5($metaKey.$extra);

  if ($metaKey !== null) {
    $stored = @json_decode((string)@file_get_contents($diskPath), true);
    if (is_array($stored) && ($stored['key'] ?? null) === $metaKey && is_array($stored['meta'] ?? null)) {
      return $cache[$key] = $stored['meta'];
    }
  }

  $cmd = staxx_compose_cmd();
  if ($cmd === '') return $cache[$key] = null;

  $code = 1;
  $out  = staxx_sh($cmd.' '.staxx_compose_file_args($files)." config --hash='*' 2>&1", 15, $code);
  if ($code !== 0) return $cache[$key] = null;

  $hashes = [];
  foreach (explode("\n", $out) as $line) {
    // "<service><whitespace><64-hex-hash>" — anything else on a line (a
    // warning compose printed to stdout, a blank line) is ignored rather
    // than treated as a service with a malformed name.
    if (preg_match('/^(\S+)\s+([0-9a-f]{64})$/', trim($line), $m)) {
      $hashes[$m[1]] = $m[2];
    }
  }
  if ($hashes === []) return $cache[$key] = null;   // nothing parsed: unknown, not empty

  if ($metaKey !== null) staxx_meta_cache_write($diskPath, $metaKey, $hashes);
  return $cache[$key] = $hashes;
}

/**
 * The newest modification time across every file that feeds this stack's
 * config (main file, plus override if there is one) — "when the file was
 * last changed", for the restart-pending panel.
 */
function staxx_compose_files_mtime(string $file): int {
  $newest = 0;
  foreach (staxx_compose_files($file) as $f) {
    $mtime = @filemtime($f);
    if ($mtime !== false && $mtime > $newest) $newest = $mtime;
  }
  return $newest;
}

/* ----------------------------------------------------------------- stacks -- */

/**
 * Every stack on disk, with whatever compose knows about its state.
 *
 * `name` is the folder on disk and is the stack's identity — every command, the
 * folders file and every selector on the page are keyed on it. `leaf` is what
 * the row is labelled with: the stack's name IS its directory, full stop —
 * there is no separate display-name override any more.
 *
 * @return array<int, array{name:string, leaf:string, dir:string, file:string,
 *                          filename:string, services:string[], x:array<string,string>,
 *                          project:string, status:string, running:bool, hasFile:bool,
 *                          parses:bool, error:?string, review:bool, handover:bool,
 *                          takeover:bool, clash:string[]}>
 */
function staxx_list_stacks(): array {
  $stacks = [];
  $clashes = staxx_project_clashes();
  $scan = array_column(staxx_scan_stacks()['stacks'], null, 'rel');

  foreach (staxx_stack_compose_map() as $rel => $file) {
    $found  = $scan[$rel];
    $dir    = $found['dir'];
    $clash  = $clashes[$found['rel']] ?? [];
    // Locked stacks report no state — same reasoning, and the same one-line
    // guard, as staxx_stack_states(); see its comment for why a green row on
    // an unreviewed import is the hazard rather than a cosmetic problem.
    // Both paths need it: this one draws the row, that one repaints it on
    // every poll, so guarding only one leaves the row turning green seconds
    // after it is drawn.
    $locked = staxx_review_file($dir) !== '';
    $state  = $locked ? null : staxx_state_for($file, $found['leaf'], $clash !== []);
    $status = $state['status'] ?? '';

    $parseError = null;
    $meta       = $file !== ''
      ? staxx_compose_meta($file, $parseError)
      : ['ok' => false, 'error' => null, 'x' => [], 'services' => []];
    $services   = array_keys($meta['services']);

    // PLAN_69 — which profiles this file declares, and which of them are
    // currently switched on. [] for the overwhelming majority of stacks that
    // declare none, so the row menu and the Manage tab both know to offer
    // nothing without a second read of the file.
    $declaredProfiles = $file !== '' ? staxx_declared_profiles($file) : [];
    $activeProfiles   = $declaredProfiles !== [] ? staxx_profiles_active($found['rel'], $declaredProfiles) : [];

    $stacks[] = [
      // The stack's identity is its path under the root — "jellyfin" at the
      // top, or "Media/jellyfin" one folder down. Every command, every DOM
      // attribute and every selector on the page is keyed on it.
      'name'     => $found['rel'],
      'folder'   => $found['folder'],
      'leaf'     => $found['leaf'],
      'dir'      => $dir,
      'file'     => $file,
      'filename' => $file !== '' ? basename($file) : '',
      'services' => $services,
      // The stack's own x-unraid block: display name, icon, category and so on.
      'x'        => $meta['x'],
      'project'  => $state['name'] ?? '',
      'status'   => $status,
      // compose reports things like "running(3)" or "exited(1)".
      'running'  => stripos($status, 'running') !== false,
      // Two separate questions. A file that exists but does not parse still
      // needs an Edit button — that is the only way to fix it — but must not
      // offer Start.
      'hasFile'  => $file !== '',
      'parses'   => $file !== '' && $parseError === null,
      'error'    => $parseError,
      // Imported and not yet reviewed — see the "review lock" section below.
      'review'   => $locked,
      // Waiting to be confirmed after a handover — see the "handover"
      // section below. Never true at the same time as 'review' in the
      // steady state: starting a handover moves the review note aside, and
      // only a failed undo writes a fresh one back, at which point the
      // state file is what the job removes last.
      'handover' => staxx_handover_file($dir) !== '',
      // What the browser's menu uses to decide whether to offer "Take over
      // and start" — cheap for the same reason staxx_foreign_holders()'s own
      // docblock gives: both reads behind it are statically cached.
      'takeover' => staxx_foreign_holders($found['rel']) !== [],
      // PLAN_118 — the other stacks that would run as this same compose
      // project, or [] when this one is not part of a clash.
      'clash'    => $clash,
      // PLAN_69 — see the comment above where these are computed.
      'profiles'       => $declaredProfiles,
      'profilesActive' => $activeProfiles,
      // PLAN_148 phase 4 — {host, at} once a merge has folded this stack
      // into another, else null. Read straight from this stack's own
      // record; see staxx_record_merged_into()'s own comment in Record.php.
      // This is the whole of what the leftover row marker and its Remove
      // button have to draw from.
      'mergedInto' => staxx_record_merged_into($found['rel']),
    ];
  }

  // Already in display order: staxx_stack_compose_map() owns the sort.
  return $stacks;
}

/**
 * Every compose-managed container on the machine, indexed two ways.
 *
 * This is what fills the rows underneath a stack. One `docker ps -a` covers the
 * whole machine and costs about 16 milliseconds even with eighty containers on
 * it, which is cheap enough to refresh on every state check rather than cache
 * and risk showing a container that has since been recreated.
 *
 * `-a` on purpose. A stopped container is still part of its stack and still
 * needs a row — hiding it would make a half-failed stack look like a smaller
 * one that is working. Containers that have never been created do not appear
 * here at all; those rows come from the compose file's service list instead.
 *
 * INDEXED BY COMPOSE FILE, not just by project name. Compose stamps every
 * container it creates with the file it came from, and that is the same key
 * this plugin already identifies a stack by. Matching on the project name
 * instead would need the name, which is only knowable from `compose ls` while
 * the project still exists — and would go wrong for any compose file that sets
 * its own `name:`, which is exactly when the folder name is not the project.
 *
 * @return array{byFile: array<string,array>, byProject: array<string,array>}
 */
function staxx_container_index(): array {
  static $index = null;
  if ($index !== null) return $index;

  $index = ['byFile' => [], 'byProject' => []];

  // staxx_docker_ps_raw() (Defines.php) is the one `docker ps -a` this and
  // staxx_containers_by_project() and staxx_docker_container_names() all
  // read from, rather than each running its own — StacksPage.php used to
  // trigger three separate ones in consecutive lines.
  foreach (staxx_docker_ps_raw() as $r) {
    if ($r['project'] === '') continue;             // not compose-managed

    $row = [
      'id'         => $r['id'],
      'name'       => $r['name'],
      'state'      => $r['state'],
      'status'     => $r['status'],
      'image'      => $r['image'],
      'project'    => $r['project'],
      'service'    => $r['service'],
      'configHash' => $r['configHash'] ?? '',
      'health'     => $r['health'] ?? 'none',
      // Carried raw so staxx_stack_containers() can tell a moved stack's own
      // leftover container from a twin stack's, by checking whether the file
      // this label names still exists.
      'configFiles' => $r['configFiles'],
    ];

    $index['byProject'][$row['project']][] = $row;

    // A project can be built from several files ("a.yml,b.yml"); it is listed
    // under each, the same way staxx_compose_state()['byFile'] does it.
    foreach (explode(',', $r['configFiles']) as $file) {
      $file = trim($file);
      if ($file !== '') $index['byFile'][$file][] = $row;
    }
  }

  $sort = fn(&$lists) => array_walk($lists, function (&$list) {
    usort($list, fn($a, $b) => strnatcasecmp($a['service'].'/'.$a['name'],
                                             $b['service'].'/'.$b['name']));
  });
  $sort($index['byFile']);
  $sort($index['byProject']);

  return $index;
}

/**
 * This server's own address, for turning a published port into somewhere you
 * could actually type.
 *
 * A port bound to 0.0.0.0 is listening on every address the machine has, which
 * is true but useless to read. Unraid records the real one, so that is shown
 * instead. Empty if it cannot be determined, in which case ports are shown
 * without an address rather than with a wrong one.
 */
function staxx_host_ip(): string {
  static $ip = null;
  if ($ip !== null) return $ip;

  $ini = @parse_ini_file('/var/local/emhttp/network.ini') ?: [];
  // The interface index is part of the key: IPADDR:0 is the first address.
  foreach (['IPADDR:0', 'IPADDR', 'IPADDR:1'] as $key) {
    $value = trim((string)($ini[$key] ?? ''));
    if ($value !== '') return $ip = $value;
  }
  return $ip = '';
}

/**
 * What kind of network a service is reachable on: 'bridge', 'host' or
 * 'other' (macvlan/ipvlan — a real address of its own, same as host for the
 * purpose of which port answers).
 *
 * Best evidence first. A running container's own driver settles it outright;
 * failing that, `network_mode` from the compose file is the next best thing;
 * failing that — a service that has never been started and declares no mode
 * — bridge, compose's own default. The unknown case always falls to bridge,
 * never to "other": guessing "other" for what is actually a bridge sends the
 * link to the container's own port, which is behind a private address nobody
 * outside the container can reach and so simply does not work.
 *
 * Deliberately NOT consulted: the service's own `networks:` list. Resolving
 * a network name to a driver needs staxx_network_drivers(), which is keyed
 * by the DOCKER network name — compose prefixes a project name onto
 * whatever the file calls it, so the file's name is not a safe lookup key.
 * The browser has the full live list and can do this properly; server-side,
 * only a container that has actually run can answer, and a macvlan service
 * that has never started is the one case this leaves imperfect.
 *
 * @param array  $service     one entry of staxx_compose_meta()['services']
 * @param string $liveMode    staxx_container_net()[id]['mode'], or '' when none
 * @param string $liveDriver  staxx_container_net()[id]['driver'], or '' when none
 */
function staxx_service_net_kind(array $service, string $liveMode = '', string $liveDriver = ''): string {
  if ($liveDriver !== '') {
    if ($liveDriver === 'host') return 'host';
    if ($liveDriver === 'macvlan' || $liveDriver === 'ipvlan') return 'other';
    return 'bridge';
  }

  if ($liveMode !== '') {
    if ($liveMode === 'host') return 'host';
    // A mode this cannot resolve a driver for (a custom network name, most
    // often) must not be guessed as anything other than bridge — guessing
    // "other" here would send a working bridge link to the wrong port.
    return 'bridge';
  }

  $netMode = (string)($service['netMode'] ?? '');
  if ($netMode === 'host') return 'host';
  return 'bridge';   // covers 'none' too — no link either way, so it does not matter
}

/**
 * Pull the port out of a web address's authority part (the bit between
 * `scheme://` and the first `/`), or '' when that part has no port.
 *
 * The scheme's own `://` must never be mistaken for a port separator, so it
 * is stripped first. Anything after the first `/` is a path, not part of the
 * host, so a colon or digits inside it (e.g. a path ending `/8080`, or one
 * containing a colon) must never be read as a port — that slash is cut off
 * before the colon search ever runs.
 *
 * @param string $address a webui address with `[IP]` already substituted
 */
function staxx_webui_literal_port(string $address): string {
  $rest      = preg_replace('#^https?://#i', '', $address);
  $authority = strstr($rest, '/', true);
  if ($authority === false) $authority = $rest;

  // The LAST colon, not the first. An IPv6 address is written in brackets and
  // is full of colons of its own — `[::1]:80` — so searching forwards would
  // find one inside the brackets and read the rest as a port.
  $pos = strrpos($authority, ':');
  if ($pos === false) return '';

  $port = substr($authority, $pos + 1);
  return ctype_digit($port) ? $port : '';
}

/**
 * Which of a container's addresses a service's web page should use, when it
 * has more than one on different networks; null leaves the choice to the
 * caller's single-address rule (the server's own address, or the fixed one).
 *
 * Best first: the ticked network (`x-unraid.webui-network`, resolved to
 * Docker's name by staxx_compose_meta() as `webuiNets`, with the compose
 * project prefix tried too); else an address on a macvlan or ipvlan network,
 * and with several the one matching the file's fixed address, else the first
 * (the list is sorted by network name). A bridge address is never picked
 * here: unpublished, it is a private 172.x nothing outside can reach.
 *
 * @param array $service one entry of staxx_compose_meta()['services']
 * @param array $liveNet staxx_container_net()[id]
 * @return ?array{ip:string,net:string,driver:string}
 */
function staxx_webui_pick(array $service, array $liveNet): ?array {
  $addrs = (array)($liveNet['addresses'] ?? []);
  if (!$addrs) return null;

  $names = (array)($service['webuiNets'] ?? []);
  if ($names) {
    $project = (string)($liveNet['project'] ?? '');
    if ($project !== '') foreach ($names as $n) $names[] = $project.'_'.$n;
    foreach ($addrs as $a) {
      if (($a['net'] ?? '') === '' || ($a['ip'] ?? '') === '' || !in_array($a['net'], $names, true)) continue;
      // A tick on a bridge-type network means "through the server", since an
      // unpublished bridge address is private: the caller sends it to the
      // server's own address and published port rather than to this ip.
      return in_array($a['driver'] ?? '', ['macvlan', 'ipvlan'], true) ? $a : ['ip' => '', 'net' => $a['net'], 'driver' => 'bridge'];
    }
  }

  $fixedIp = (string)($service['fixedIp'] ?? '');
  $lan = array_values(array_filter($addrs, fn($a) =>
    in_array($a['driver'] ?? '', ['macvlan', 'ipvlan'], true) && ($a['ip'] ?? '') !== ''));
  foreach ($lan as $a) {
    if ($fixedIp !== '' && $a['ip'] === $fixedIp) return $a;
  }
  return $lan[0] ?? null;
}

/**
 * The host part of a service's web address and the kind of network it
 * resolved on, shared by the web button (staxx_webui_url()) and the reverse
 * proxy's forward target so the two cannot disagree.
 *
 * @return array{0:string,1:string} [address, kind as staxx_service_net_kind() names it]
 */
function staxx_webui_address(
  array $service, string $hostIp, string $liveIp, string $liveMode, string $liveDriver, array $liveNet = []
): array {
  $fixedIp = (string)($service['fixedIp'] ?? '');
  $kind    = staxx_service_net_kind($service, $liveMode, $liveDriver);

  // A picked address is the container's own on a network the page can be
  // reached through, so it is read like a macvlan one: container-side port.
  $pick = staxx_webui_pick($service, $liveNet);
  if ($pick !== null && $pick['ip'] === '') return [$hostIp, 'bridge'];
  if ($pick !== null) { $kind = 'other'; $liveIp = $pick['ip']; }

  // The live address is only ever worth taking on a network that gives the
  // container an address of its own. A bridge container's live address is a
  // published binding, which is this server — and if that binding names one
  // interface rather than all of them, it can be 127.0.0.1, which would send
  // the link to a loopback that answers nowhere but the server itself.
  $address = ($kind === 'other' && $liveIp !== '' && $liveIp !== $hostIp) ? $liveIp
           : ($fixedIp !== '' ? $fixedIp : $hostIp);
  return [$address, $kind];
}

/**
 * The address that opens a service's own web page, or '' when there is none
 * to open.
 *
 * `x-unraid.webui` supplies the scheme, address and port, and any path —
 * `https://`, a trailing `/admin`. A literal port written in the address —
 * `http://[IP]:80/` — is taken exactly as written; no mapping is consulted,
 * because the address is now the whole truth. This is what the compose
 * editor's web-page-port field writes, and what fixes a container whose port
 * mapping is left over from a different network and no longer means anything.
 *
 * A `[PORT:nnn]` token is the older shape, from before that field existed,
 * and still means "work it out" rather than "here is the number" — checked
 * against 64 real templates the number inside it names the host port 10
 * times, the container port 15 times, and neither 3 times, so it is ignored
 * whenever the ports list can answer instead. This path only exists to keep
 * a file nobody has edited yet working until it is: mazanoke's address still
 * says `[PORT:80]` while its mapping is `8686:80`, and its link needs 8686,
 * so reading the token's own number would break it. But a service with no
 * ports list at all — a macvlan/ipvlan or host-network container imported
 * from a template, which publishes nothing — has no other number to offer,
 * so there the marker's own number is taken, matching what the compose
 * editor's Web page port field already shows for such a service.
 *
 * An address that uses the `[IP]` placeholder and has no port anywhere —
 * literal or token — has nothing for the button to open (`http://[IP]/` would
 * only open this server's own webGUI), so it resolves to ''. An address that
 * names its own host, such as `https://app.example.com/`, opens as written:
 * the scheme's default port applies.
 *
 * The address itself: the live container's address on the network the author
 * ticked ("Web page opens here"), else its address on a macvlan or ipvlan
 * network, which is the only kind worth having — and only the live container
 * can supply it, since DHCP means the file may not even mention one. Failing
 * that, the fixed address written into the file, if any. Failing that, this
 * server's address. An address on a bridge network that nothing publishes is
 * private to the host and is never chosen.
 *
 * @param array  $service    one entry of staxx_compose_meta()['services']
 * @param string $hostIp     staxx_host_ip()
 * @param string $liveIp     staxx_container_net()[id]['addresses'][0]['ip'], or '' when none
 * @param string $liveMode   staxx_container_net()[id]['mode'], or '' when none
 * @param string $liveDriver staxx_container_net()[id]['driver'], or '' when none
 * @param array  $liveNet    the whole staxx_container_net()[id] record; lets the tick and a
 *                           second macvlan network be told apart. [] keeps the single-address rule.
 */
function staxx_webui_url(
  array $service, string $hostIp,
  string $liveIp = '', string $liveMode = '', string $liveDriver = '',
  array $liveNet = []
): string {
  $raw = trim((string)($service['x']['webui'] ?? ''));
  if ($raw === '') return '';

  [$address, $kind] = staxx_webui_address($service, $hostIp, $liveIp, $liveMode, $liveDriver, $liveNet);

  $usesIp = strpos($raw, '[IP]') !== false;
  if ($usesIp) {
    if ($address === '') return '';
    $raw = str_replace('[IP]', $address, $raw);
  }

  if (strpos($raw, '[PORT:') !== false) {
    // Migration path for a file nobody has edited yet — see the doc comment
    // above for why the token's own number cannot be trusted.
    $firstPort = $service['firstPort'] ?? [];
    // Bridge reads the server-side half of the mapping; host and macvlan/ipvlan
    // publish nothing, so only the container-side half can ever answer there.
    $port = $kind === 'bridge'
      ? (string)($firstPort['published'] ?? '')
      : (string)($firstPort['target'] ?? '');
    // No ports list at all — a macvlan/ipvlan or host-network service imported
    // from a template publishes nothing — so the marker's own number is the
    // only one there is. Only when the list is EMPTY, though: a bridge entry
    // with just a container side gets a random server-side port, and the
    // marker's number would then open the wrong place, so that stays ''.
    if ($port === '' && $firstPort === [] && preg_match('/\[PORT:(\d+)\]/', $raw, $m)) $port = $m[1];
    if ($port === '') return '';
    $raw = preg_replace('/\[PORT:[^\]]*\]/', $port, $raw);
  } elseif ($usesIp && staxx_webui_literal_port($raw) === '') {
    // [IP] with no token and no literal port — it would open the Unraid
    // webGUI itself. An address naming its own host is left as written.
    return '';
  }

  // Whatever came out has to actually be a web address. Without this check a
  // webui typed by hand — or one left with a stray token nothing replaced —
  // could turn a row button into something other than a link.
  if (!preg_match('/^https?:\/\//i', $raw)) return '';

  // Pi-hole on, Nginx off: the domain name answers at the same address and
  // port, so the button opens the name rather than the bare address.
  $x = (array)($service['x'] ?? []);
  $domain = trim((string)($x['expose.domain'] ?? ''));
  if ($domain !== '' && preg_match('/^[A-Za-z0-9.-]+$/', $domain)
      && staxx_expose_flag($x, 'expose.dns', false)
      && !staxx_expose_flag($x, 'expose.enabled', true)) {
    $raw = preg_replace('#^(https?://)[^/:?\#]+#i', '${1}'.$domain, $raw, 1);
  }
  return $raw;
}

/**
 * One boolean out of a service's flattened x-unraid keys. The compose reader
 * hands scalars over as the text written in the file, so `false` arrives as
 * the string "false", which a plain (bool) cast reads as true; only the YAML
 * spellings of false count as off.
 */
function staxx_expose_flag(array $x, string $key, bool $absent): bool {
  if (!array_key_exists($key, $x)) return $absent;
  $v = $x[$key];
  if (is_bool($v)) return $v;
  return !in_array(strtolower(trim((string)$v)), ['false', 'no', 'off', '0', ''], true);
}

/**
 * Correct the Address column when it would show a port the application does
 * not actually listen on.
 *
 * The image's declared (EXPOSE'd) ports are only ever a fallback, used when
 * nothing is published — and they can simply be wrong: a `PORT`-style
 * environment variable can move the running application onto a different
 * port than the one baked into the image, and Docker has no way to notice,
 * because EXPOSE is a label on the image, not a fact about what is running.
 * The compose file's own web address (resolved by staxx_webui_url()) is an
 * explicit statement of a port that answers, so when the two disagree here,
 * the web address wins.
 *
 * Deliberately narrow: only when nothing was published, since a real binding
 * is hard fact about where the server forwards traffic and is never
 * second-guessed. staxx_container_net() no longer prints an unpublished
 * container's declared ports at all — see its own comment — so this is now
 * the ONLY source of a port on such a row, and the whole of that row's port
 * list, not a merge with anything already there: an unpublished container
 * has nothing else printed to double up with. When the web address names no
 * port (a plain default of 80 or 443), no port is shown.
 *
 * @param array<int,array{ip:string,label:string,ports:string[]}> $addresses
 * @param bool     $published whether staxx_container_net()[id]['published'] found a real binding
 * @param string   $webuiUrl  staxx_webui_url()'s result for this container, or '' when none
 * @param string[] $exposed   staxx_container_net()[id]['exposed'] — unused now that an
 *                            unpublished row has no printed ports to avoid duplicating,
 *                            kept only so callers need not change their call sites
 * @return array<int,array{ip:string,label:string,ports:string[]}>
 */
function staxx_address_webui_override(array $addresses, bool $published, string $webuiUrl, array $exposed): array {
  if ($published || $webuiUrl === '') return $addresses;

  $port = staxx_webui_literal_port($webuiUrl);
  if ($port === '') return $addresses;

  foreach ($addresses as &$a) {
    $a['ports'] = [$port];
  }
  unset($a);

  return $addresses;
}

/**
 * Resolve one running service's web address, exactly as its row's link does —
 * so "Test web page" and the row button can never disagree about where a
 * click would go.
 *
 * @param string $rel     stack path, e.g. "jellyfin" or "Media/jellyfin"
 * @param string $service the compose service name
 * @param string $error   set to a full-sentence refusal when '' comes back
 */
function staxx_webui_for(string $rel, string $service, string &$error): string {
  if (!staxx_valid_path($rel)) {
    $error = 'That stack name is not valid.';
    return '';
  }

  $dir  = staxx_stack_dir($rel);
  $file = staxx_find_compose_file($dir);
  if ($file === '') {
    $error = 'No compose file was found for that stack.';
    return '';
  }

  $meta = staxx_compose_meta($file);
  if (!isset($meta['services'][$service])) {
    $error = 'That service is not declared in this stack\'s compose file.';
    return '';
  }

  $s = [
    'name' => $rel, 'file' => $file, 'leaf' => staxx_path_leaf($rel), 'project' => '',
  ];
  $container = null;
  foreach (staxx_stack_containers($s) as $c) {
    $matched = $c['service'] !== '' ? $c['service'] : $c['name'];
    if ($matched === $service) { $container = $c; break; }
  }

  if ($container === null) {
    $error = 'That service has no container yet — start it first.';
    return '';
  }
  if ($container['state'] !== 'running') {
    $error = 'That container is not running, so it has nothing to answer with.';
    return '';
  }

  $net  = staxx_container_net()[$container['id']] ?? [];
  $url  = staxx_webui_url(
    $meta['services'][$service], staxx_host_ip(),
    (string)($net['addresses'][0]['ip'] ?? ''), (string)($net['mode'] ?? ''), (string)($net['driver'] ?? ''), $net
  );

  if ($url === '') {
    $error = 'This file has no web address, or its address names no port — add one in the web page port field.';
    return '';
  }
  return $url;
}

/**
 * Ask whether a resolved web address answers at all, without following where
 * it might redirect to — a redirect answering is itself proof something is
 * there, and chasing it could send this server somewhere unintended.
 *
 * Modelled on staxx_hub_json(): curl's own --max-time is set below the
 * staxx_sh() budget so curl reports the failure itself rather than being
 * killed mid-flight.
 *
 * @param int|null $code set to the HTTP status curl reported, or 0 when
 *                       nothing answered within the time limit
 */
function staxx_webui_try(string $url, ?int &$code = null): bool {
  $code = 0;
  // Belt and braces on top of staxx_webui_url()'s own guard — this is the
  // function that hands the string to a shell.
  if (!preg_match('~^https?://~i', $url)) return false;

  $cmd = 'curl -s -o /dev/null -w \'%{http_code}\' --max-time 4 '.escapeshellarg($url);
  $out = trim(staxx_sh($cmd, 7));

  $code = ctype_digit($out) ? (int)$out : 0;
  return $code >= 100;
}

/**
 * What kind of network each docker network is, by name.
 *
 * The distinction that matters is bridge or not. A bridge keeps its containers
 * on a private address the rest of the LAN cannot reach, so the useful thing to
 * name is the network itself. Anything else — Unraid's br0.x macvlan networks,
 * or host networking — puts the container somewhere you can actually type, so
 * the address is the useful thing.
 *
 * One call, about ten milliseconds, and the answer cannot be inferred from the
 * container: the driver belongs to the network, not to the thing attached to it.
 *
 * @return array<string,string> network name => driver
 */
function staxx_network_drivers(): array {
  // staxx_docker_networks() already runs and remembers the same
  // `docker network ls`; a repeated name keeps the last driver seen either
  // way, so array_column() gives the same map this used to build itself.
  return array_column(staxx_docker_networks(), 'driver', 'name');
}

/**
 * Where each container can be reached, keyed by container id.
 *
 * Two quite different situations, and the difference is the whole point:
 *
 *   published ports   The container sits on a docker bridge with a private
 *                     address nobody outside can use, and a port on the SERVER
 *                     forwards to it. What you type is the server's address.
 *
 *   its own address   Unraid's br0.x networks give a container a real address
 *                     on your LAN, or the container sits on host networking.
 *                     Nothing is forwarded and nothing is published, so no
 *                     port is recorded here for it — an image's declared
 *                     ports are a note for the person editing the form, not
 *                     proof anything outside can reach them. The one port
 *                     worth stating, the one a service's web page answers on,
 *                     is filled in afterwards by
 *                     staxx_address_webui_override().
 *
 * Reporting only the first would leave every br0.x container looking like it
 * has no way in, which is the opposite of the truth.
 *
 * `exposed` is kept for every container, not only ones with no published
 * binding — the port-row suggestion in the compose form reads it (carried
 * over on the state snapshot), so it has to survive even when a published
 * binding already exists.
 *
 * `published` records which of the two situations above actually happened —
 * true only when a real binding was found — so a caller can tell "nothing
 * was published, this is a guess from the image's declared ports" apart from
 * "this is a real forwarded port", without re-deriving it from the addresses.
 *
 * Addresses are ordered best first (macvlan/ipvlan, then this server's own,
 * then unpublished bridge addresses); each carries the `net` it is on ('' for
 * this server's own address) and that network's `driver`. `project` is the
 * compose project label, for resolving a stack file's network name.
 *
 * @return array<string, array{mode:string, driver:string, exposed:string[], published:bool, project:string, addresses:array<int,array{ip:string, label:string, ports:string[], net:string, driver:string}>}>
 */
function staxx_container_net(): array {
  static $net = null;
  if ($net !== null) return $net;

  $net = [];
  if (!staxx_docker_running()) return $net;

  $hostIp = staxx_host_ip();

  // The first five of staxx_docker_inspect_rows()'s ten fields are this
  // function's own template, unchanged — see that function's docblock for
  // the traps (the real tab, `index` over dotted access, the trailing
  // "end" field) recorded there rather than twice.
  foreach (staxx_docker_inspect_rows() as $c) {
    [$id, $mode, $ips, $bindings, $exposed] = $c;
    $project = $c[8];

    // Field 2 is `network=address,` per attached network. A network is kept
    // with its address so the choice between two of them can be made by what
    // each network is, not by how the address happens to sort as text.
    $nets = [];
    foreach (explode(',', $ips) as $pair) {
      $pair = trim($pair);
      if ($pair === '') continue;
      $eq   = strpos($pair, '=');
      $name = $eq === false ? '' : substr($pair, 0, $eq);
      $ip   = $eq === false ? $pair : substr($pair, $eq + 1);
      // Docker prints the literal string "invalid IP" for a container whose
      // address is unset. It is not an address and must not be shown.
      if ($ip === '' || $ip === 'invalid IP') continue;
      $nets[$name] = $ip;
    }

    // ---- ports forwarded from this server ----
    $byIp = [];
    foreach (preg_split('/\s+/', trim($bindings)) as $bind) {
      if ($bind === '') continue;
      // Split on the LAST colon: an IPv6 host address contains colons of its own.
      $at = strrpos($bind, ':');
      if ($at === false) continue;
      $ip   = substr($bind, 0, $at);
      $port = substr($bind, $at + 1);
      if ($port === '') continue;

      // 0.0.0.0 and :: both mean "every address on this machine", and docker
      // reports the same port under both. Folding them together is what stops
      // every port appearing twice.
      if ($ip === '0.0.0.0' || $ip === '::' || $ip === '') $ip = $hostIp;
      $byIp[$ip][$port] = true;
    }

    // Parsed once, used two ways: the fallback below (when nothing is
    // published) and the per-container `exposed` list kept regardless.
    $exposedPorts = [];
    foreach (explode(',', $exposed) as $p) {
      $p = trim($p);
      if ($p === '') continue;
      $exposedPorts[strtok($p, '/')] = true;      // "8083/tcp" -> "8083"
    }

    // Recorded before the fallback below can fill $byIp in from the exposed
    // list — otherwise a container with nothing published would look exactly
    // like one with a real binding, and the two are told apart nowhere else.
    $published = (bool)$byIp;

    // ---- or the container's own address ----
    //
    // An address is still recorded here even though nothing was published —
    // host networking and Unraid's br0.x macvlan/ipvlan networks give the
    // container somewhere real to be reached at, and that is worth stating.
    // But its port list is left EMPTY: an exposed port that nothing forwards
    // to is a note on the image for the person editing the form, not a
    // promise that anything outside can reach it, so printing it here would
    // say something false. The one exception — the port a service's web page
    // actually answers on — is filled in afterwards by
    // staxx_address_webui_override(), which is why `exposed` is still kept
    // above regardless of this.
    if (!$byIp && $mode === 'host') {
      if ($hostIp !== '') $byIp[$hostIp] = [];
    }

    // What goes in front of the ports.
    //
    // Bridge and host networking both come out at the same place: THIS server's
    // address. A bridge keeps the container on a private 172.x nobody else can
    // reach and forwards a port from the server; host networking puts the
    // container directly on the server. Either way the address is the one you
    // are already reading this page at, so printing it puts the same string
    // down the whole column and crowds out the part that differs. The NETWORK
    // is what differs — mybridge, a stack's own compose network, or host — so
    // that is named instead, and the address stays on hover.
    //
    // Anything else, Unraid's br0.x macvlan networks above all, gives the
    // container a real address of its own. That address IS the surprising part
    // and is exactly what you would type, so there it leads.
    $drivers = staxx_network_drivers();
    $driver  = $drivers[$mode] ?? '';
    $onHostAddress = in_array($driver, ['bridge', 'host'], true)
                  || in_array($mode, ['default', 'bridge', 'host'], true);
    $isLan = fn(string $d) => in_array($d, ['macvlan', 'ipvlan'], true);

    // Each entry also records the network it is on and that network's driver
    // ('' for this server's own address), so the web button can choose
    // between addresses without re-deriving which is which.
    $addresses = [];
    foreach ($byIp as $ip => $ports) {
      $list = array_keys($ports);
      sort($list, SORT_NUMERIC);

      // The second test is a backstop for any driver not thought of here: if
      // whatever we resolved is simply this server's address, it is hidden for
      // the same reason, whatever kind of network produced it.
      $useName = $onHostAddress || ($hostIp !== '' && $ip === $hostIp);

      // A published binding is this server's address, reached through the
      // container's bridge network; with a macvlan network beside it the main
      // network's name would mislead, so the bridge network is named instead.
      $label = $mode;
      if ($isLan($driver)) {
        foreach (array_keys($nets) as $n) {
          if (!$isLan($drivers[$n] ?? '')) { $label = $n; break; }
        }
      }

      $addresses[] = [
        'ip'     => (string)$ip,
        'label'  => $useName ? $label : (string)$ip,
        'ports'  => array_map('strval', $list),
        'net'    => '',
        'driver' => '',
      ];
    }

    // The container's own address on each network: every network when nothing
    // is published, and only the macvlan/ipvlan ones when a binding already
    // stands for the bridge side (a mixed container's real address is worth
    // showing beside it). A bridge-type address is labelled with its network's
    // name; with one network, that is the container's mode as it always was.
    foreach ($nets as $name => $ip) {
      if ($mode === 'host') continue;
      $nd  = $drivers[$name] ?? '';
      $lan = $isLan($nd);
      if ($published && !$lan) continue;
      $bridgey = in_array($nd, ['bridge', 'host'], true) || in_array($name, ['default', 'bridge', 'host'], true);
      $useName = $bridgey || ($hostIp !== '' && $ip === $hostIp);
      $addresses[] = [
        'ip'     => $ip,
        'label'  => $useName ? (count($nets) === 1 ? $mode : $name) : $ip,
        'ports'  => [],
        'net'    => $name,
        'driver' => $nd,
      ];
    }

    // Best first: an address on a macvlan/ipvlan network (the container's own,
    // reachable from the LAN), then this server's own address, then a
    // bridge-type address that nothing publishes. Ties go by network name,
    // then label, so the order is stable.
    usort($addresses, function ($a, $b) use ($hostIp, $isLan) {
      $rank = fn($x) => $isLan($x['driver']) ? 0 : ($x['ip'] === $hostIp ? 1 : 2);
      return $rank($a) <=> $rank($b) ?: strcmp($a['net'], $b['net']) ?: strcmp($a['label'], $b['label']);
    });

    $exposedList = array_keys($exposedPorts);
    sort($exposedList, SORT_NUMERIC);

    $net[$id] = [
      'mode'      => $mode,
      'driver'    => $driver,
      'exposed'   => array_map('strval', $exposedList),
      'published' => $published,
      'project'   => $project,
      'addresses' => $addresses,
    ];
  }

  return $net;
}

/**
 * The containers belonging to one stack.
 *
 * Its compose file is asked for first, because that ties a container to THIS
 * folder rather than to a name that another stack could also be using. The
 * project name is the fallback for a stack whose file has moved. A sibling
 * container that compose has not recreated since the move still carries the
 * OLD path in its own label, so the file match is topped up with any same-
 * project container whose label names no file that still exists on disk.
 *
 * @param array $s one entry from staxx_list_stacks()
 */
function staxx_stack_containers(array $s): array {
  // Memoised on the stack's name — StacksTable.php's full render and cheap
  // refresh both ask for the same stack's containers more than once within
  // one request, and nothing here can change under a stack mid-request, so
  // the repeat calls are free rather than re-filtering staxx_container_index().
  static $memo = [];
  $key = $s['name'] ?? null;
  if ($key !== null && isset($memo[$key])) return $memo[$key];

  // A stack awaiting review owns nothing, by definition — it was imported and
  // nobody has confirmed what it refers to. The project-name fallback below
  // would otherwise hand it the LIVE containers of whatever it was copied
  // from, and the row would then show their state, address, processor and
  // memory as though the import were already working. Guarded here rather
  // than at each of the three call sites so the full render and the cheap
  // state refresh cannot disagree about it.
  if ($key !== null && staxx_review_locked((string)$key)) {
    return $memo[$key] = [];
  }

  $index = staxx_container_index();

  if ($s['file'] !== '' && isset($index['byFile'][$s['file']])) {
    $result = $index['byFile'][$s['file']];

    // A relocated store or a stack filed into a folder changes the path this
    // stack is matched on, but a container compose has not recreated since
    // still carries the OLD path in its own label — it vanishes from the row
    // the moment ANY sibling service recreates and starts matching here first,
    // even though it is still running. Compose itself treats it as part of
    // the project (it will relabel it on its next recreate), so top the file
    // match up with same-project containers not already found this way. Only
    // ones whose label names NO file that still exists: a container whose
    // label names a file that DOES exist may belong to a twin stack using the
    // same project name elsewhere, and that clash is exactly what matching on
    // the file first, rather than the project, is here to guard against.
    $project = $result[0]['project'] ?? '';
    $seen    = array_column($result, null, 'id');
    foreach (($index['byProject'][$project] ?? []) as $row) {
      if (isset($seen[$row['id']])) continue;
      $stale = true;
      foreach (explode(',', $row['configFiles']) as $file) {
        $file = trim($file);
        if ($file !== '' && file_exists($file)) { $stale = false; break; }
      }
      if ($stale) $result[] = $row;
    }
    usort($result, fn($a, $b) => strnatcasecmp($a['service'].'/'.$a['name'],
                                                $b['service'].'/'.$b['name']));

    if ($key !== null) $memo[$key] = $result;
    return $result;
  }

  // The LEAF, never the full path. Compose names a project after the directory
  // holding the file, so a stack in a folder is still "jellyfin" and never
  // "media/jellyfin" — matching on the path would find nothing the moment a
  // stack was filed.
  $leaf    = $s['leaf'] ?? staxx_path_leaf($s['name']);
  $project = $s['project'] !== '' ? $s['project'] : staxx_project_name($leaf);
  $result  = $index['byProject'][$project] ?? [];
  if ($key !== null) $memo[$key] = $result;
  return $result;
}

/**
 * PLAN_107 — rolls a stack's containers up into one health word, a running
 * count and a checked count, and the names of anything running and
 * unhealthy, all from one pass over the containers rather than three
 * separate loops each caller ran over the same list. Considers only
 * containers actually running: a stopped container's stale health means
 * nothing, and is already covered by the ordinary running/stopped colour.
 * Unhealthy outranks starting outranks healthy, so one bad container is
 * never hidden behind another that is still coming up. A stack row shows
 * one "checked" figure for the lot, so without it "says it is working"
 * would quietly speak for containers nothing has ever asked — the exact
 * overclaim PLAN_107 exists to stop. The unhealthy names are what the
 * tooltip on a sick stack row shows, service name if there is one, else the
 * container name.
 *
 * Computed only where the caller already has the containers in hand — never
 * from staxx_stack_states(), which is deliberately one `compose ls` and no
 * file reads (see its own docblock).
 *
 * @return array{health:string, unhealthy:string[], running:int, checked:int}
 */
function staxx_stack_health_summary(array $containers): array {
  $any     = ['unhealthy' => false, 'starting' => false, 'healthy' => false];
  $running = 0;
  $checked = 0;
  $unhealthy = [];
  foreach ($containers as $c) {
    if (strtolower((string)($c['state'] ?? '')) !== 'running') continue;
    $running++;
    $h = $c['health'] ?? 'none';
    if ($h !== 'none') $checked++;
    if (isset($any[$h])) $any[$h] = true;
    if ($h === 'unhealthy') $unhealthy[] = (string)(($c['service'] ?? '') !== '' ? $c['service'] : ($c['name'] ?? ''));
  }

  $health = $any['unhealthy'] ? 'unhealthy' : ($any['starting'] ? 'starting' : ($any['healthy'] ? 'healthy' : 'none'));

  return ['health' => $health, 'unhealthy' => $unhealthy, 'running' => $running, 'checked' => $checked];
}

/**
 * PLAN_71 Stage 3 — "restart pending": does what is running still match what
 * the file now says, service by service. Never a guess — state is '' (no
 * chip) for every case this cannot judge, not just the ones it can prove
 * match: a stopped stack, an unknown file, containers with no fingerprint.
 *
 * @param array $s one entry from staxx_list_stacks() (needs name, file)
 * @return array{state:string, changed:string[], absent:string[], leftover:string[],
 *               edited:int, services:array<string,string>}
 */
function staxx_restart_pending(array $s): array {
  static $memo = [];
  // Unlike staxx_stack_containers(), every caller here already has a real
  // stack row, so the name is never absent — no null-key special case needed.
  $key = (string)($s['name'] ?? '');
  if (isset($memo[$key])) return $memo[$key];

  $empty = ['state' => '', 'changed' => [], 'absent' => [], 'leftover' => [],
            'edited' => 0, 'services' => []];

  $containers = staxx_stack_containers($s);
  $running = false;
  foreach ($containers as $c) {
    if (strtolower($c['state']) === 'running') { $running = true; break; }
  }
  // Nothing running means nothing can be running the wrong settings —
  // no chip, by decision, not "no chip because it's unknown".
  if (!$running) return $memo[$key] = $empty;

  $hashes = $s['file'] !== '' ? staxx_service_hashes($s['file']) : null;
  if ($hashes === null) return $memo[$key] = $empty;   // unknown, never a match
  // Both fingerprints count as a match: a container made before StaXX wrote
  // Unraid's labels carries the one without them, and must not light up as
  // "restart to apply" for that alone. It picks the labels up at its next
  // update or edit (PLAN_236, option B).
  $hashesL = staxx_service_hashes($s['file'], true) ?? [];

  $services = [];
  $changed  = [];
  $absent   = [];
  $leftover = [];

  $seen = [];   // services a container was found for, so absent can be found by elimination
  foreach ($containers as $c) {
    $svc = (string)$c['service'];
    if ($svc === '') {
      // A container with no service label at all cannot be matched to a
      // declared service; it is leftover noise this stack cannot name.
      continue;
    }
    // A service running more than one copy (replicas) has a container each,
    // all carrying the same fingerprint. The verdict is the service's, not the
    // container's, so the first copy settles it and the rest are skipped —
    // otherwise the panel names the same service twice.
    if (isset($seen[$svc])) continue;
    $seen[$svc] = true;

    if (!array_key_exists($svc, $hashes)) {
      $leftover[] = $svc;
      $services[$svc] = 'leftover';
      continue;
    }

    $fileHash = (string)$hashes[$svc];
    $liveHash = (string)($c['configHash'] ?? '');
    if ($fileHash === '' || $liveHash === '') {
      $services[$svc] = 'unknown';
    } elseif ($fileHash !== $liveHash && ($hashesL[$svc] ?? '') !== $liveHash) {
      $changed[] = $svc;
      $services[$svc] = 'changed';
    } else {
      $services[$svc] = 'match';
    }
  }

  foreach (array_keys($hashes) as $svc) {
    if (!isset($seen[$svc])) {
      $absent[] = $svc;
      $services[$svc] = 'absent';
    }
  }

  $state = ($changed !== [] || $absent !== [] || $leftover !== []) ? 'pending' : '';

  return $memo[$key] = [
    'state'    => $state,
    'changed'  => $changed,
    'absent'   => $absent,
    'leftover' => $leftover,
    'edited'   => staxx_compose_files_mtime($s['file']),
    'services' => $services,
  ];
}

/** Can anything actually be started? Both halves have to be true. */
function staxx_can_run(): bool {
  return staxx_compose()['available'] && staxx_docker_running();
}

/**
 * The running state of every stack, and nothing else.
 *
 * This is staxx_list_stacks() with the expensive half removed. That function
 * runs `compose config --services` once per stack to list its services, which
 * on a server with a dozen stacks is a dozen separate compose invocations. None
 * of that can change when a stack is started or stopped, so answering "is it
 * up?" is one `compose ls` for the whole machine and no file reads at all.
 *
 * @return array<string, array{name:string, file:string, project:string,
 *                             status:string, running:bool, clash:string[]}>
 */
function staxx_stack_states(): array {
  $out     = [];
  $clashes = staxx_project_clashes();
  $scan = array_column(staxx_scan_stacks()['stacks'], null, 'rel');

  foreach (staxx_stack_compose_map() as $rel => $file) {
    $found = $scan[$rel];
    $clash = $clashes[$found['rel']] ?? [];
    // A locked stack is reported as having no state at all, and deliberately.
    // staxx_state_for() falls back to matching on the project name, which
    // compose derives from the folder — so an imported copy sitting in a
    // folder named after the project it came from matches the LIVE one and
    // the row goes green for containers that are not ours. That green row is
    // the mechanism of the whole hazard the review lock exists to stop, so it
    // must not appear even though the verbs behind it are already refused.
    // A stack in a project-name clash (PLAN_118) gets the same restriction:
    // staxx_state_for()'s fallbacks would just as happily match its twin.
    $state  = staxx_review_file($found['dir']) !== '' ? null
                                                     : staxx_state_for($file, $found['leaf'], $clash !== []);
    $status = (string)($state['status'] ?? '');

    $out[$found['rel']] = [
      // name, leaf and file are carried so this can be handed straight to
      // staxx_stack_containers(), which needs all three to find them.
      'name'    => $found['rel'],
      'leaf'    => $found['leaf'],
      'folder'  => $found['folder'],
      'file'    => $file,
      'project' => (string)($state['name'] ?? ''),
      'status'  => $status,
      'running' => stripos($status, 'running') !== false,
      'clash'   => $clash,
    ];
  }

  return $out;
}

/* ------------------------------------------------------------ read/write -- */

function staxx_read_stack(string $name, string &$error): ?string {
  $error = '';
  if (!staxx_valid_path($name)) { $error = 'Invalid stack name.'; return null; }
  $file = staxx_find_compose_file(staxx_stack_dir($name));
  if ($file === '') { $error = 'No compose file found in this stack.'; return null; }
  $body = @file_get_contents($file);
  if ($body === false) { $error = 'Could not read '.$file; return null; }
  return $body;
}

/**
 * A content hash of the compose file as it stands on disk right now, so a
 * save can be refused if the file changed after the editor opened it —
 * another tab, the image updater, or a hand edit on the server. Same
 * md5-of-bytes idiom as the meta cache (staxx_meta_cache_key()) rather than
 * a second one, but not that function itself: this has to stay '' only when
 * there is truly no file yet, never because an unrelated .env or an
 * include:/extends: line is present, which would make an in-progress edit
 * unsaveable. Returns '' when the stack has no compose file yet.
 */
function staxx_stack_fingerprint(string $name): string {
  if (!staxx_valid_path($name)) return '';
  $file = staxx_find_compose_file(staxx_stack_dir($name));
  if ($file === '') return '';
  $body = @file_get_contents($file);
  return $body === false ? '' : md5($body);
}

/**
 * Check a compose file the only way that means anything: hand it to compose.
 *
 * The text is written to a scratch file and `config -q` is run over it, which
 * parses it fully and says nothing if it is fine. The error text compose
 * produces is far better than anything we would write, so it is passed
 * straight through to the user.
 *
 * $dir is the stack's real folder. When it exists, it is passed to compose as
 * `--project-directory` so a relative `env_file:` or a `.env` sitting beside
 * the real compose file can resolve — measured on the test box, without this
 * an ordinary file using env_file: was refused with "env file not found"
 * even though it was perfectly valid. A new stack has no folder yet, so $dir
 * is '' and the flag is simply omitted.
 *
 * There is no local "does this look like a compose file" check any more — an
 * include:-only file with no services: key is valid and compose accepts it,
 * so a services: gate was refusing good files. That means the guard below
 * (nothing to validate with, so accept) now waves through ANY non-empty text
 * when compose cannot be found, where previously the services: check still
 * caught some nonsense in that case. Compose missing is already a broken
 * install, so this trade only matters on a server in that state.
 *
 * $warnings, if passed by reference, is filled with compose's own advisory
 * notes on a file that PASSES — e.g. an unset variable defaulting to blank.
 * These are informational only and never turn a pass into a failure.
 *
 * $before and $after are real, already-on-disk files placed before/after the
 * text under test in the `-f` sequence — the companion half of a two-file
 * stack. Neither half of a pair is ever validated alone, because the pair is
 * what compose actually runs; the caller decides which slot the text under
 * test belongs in (main file being checked -> its override, if any, goes in
 * $after; an override being checked -> the real main file goes in $before).
 */
// $warnings is ?array, not array: PHP 8.4 (which Unraid 7.2 ships) deprecates
// implicitly nullable parameters, and a deprecation notice on every save would
// land inside action.php's JSON reply.
function staxx_validate_compose(string $yaml, string &$error, string $dir = '', ?array &$warnings = null,
                                 string $before = '', string $after = ''): bool {
  $error = '';
  $warnings = [];

  if (trim($yaml) === '') { $error = 'The compose file is empty.'; return false; }

  $cmd = staxx_compose_cmd();
  if ($cmd === '') return true;   // Nothing to check with; accept and warn elsewhere.

  $tmpdir = @tempnam(sys_get_temp_dir(), 'staxx');
  if ($tmpdir === false) {
    $error = 'Could not create a scratch file to check this against, so it was not validated. Nothing was saved.';
    return false;
  }
  @unlink($tmpdir);
  if (!@mkdir($tmpdir, 0700)) {
    $error = 'Could not create a scratch folder to check this against, so it was not validated. Nothing was saved.';
    return false;
  }

  $tmpfile = $tmpdir.'/compose.yaml';
  $written = @file_put_contents($tmpfile, str_replace("\r\n", "\n", $yaml));
  if ($written === false) {
    @rmdir($tmpdir);
    $error = 'Could not write the scratch file to check this against, so it was not validated. Nothing was saved.';
    return false;
  }

  $projectFlag = ($dir !== '' && is_dir($dir))
    ? '--project-directory '.escapeshellarg($dir).' '
    : '';

  // The temp file's own place in the sequence is what makes it the main
  // file or the override under test — with both empty this reproduces the
  // exact command a single-file stack has always run.
  $fileArgs = '';
  if ($before !== '') $fileArgs .= '-f '.escapeshellarg($before).' ';
  $fileArgs .= '-f '.escapeshellarg($tmpfile).' ';
  if ($after !== '') $fileArgs .= '-f '.escapeshellarg($after).' ';

  // Judge this on the exit code, not on whether anything was printed. Compose
  // writes deprecation notices and other warnings to stderr for files that are
  // perfectly valid; treating any output as failure would reject them.
  // The trailing 2>&1 is inside the command staxx_sh() runs, so compose's own
  // warnings survive; staxx_sh() otherwise discards stderr with its outer
  // 2>/dev/null, and its timeout still exits 124, which is tested below.
  $code = 1;
  $out  = staxx_sh($cmd.' '.$projectFlag.$fileArgs.'config -q 2>&1', 20, $code);
  $lines = $out === '' ? [] : explode("\n", $out);

  @unlink($tmpfile);
  @rmdir($tmpdir);

  if ($code === 0) {
    // Compose still writes advisory notes to stderr for a file it accepts —
    // logfmt, one per line. Pull the msg="…" payload out of the warning lines
    // only; anything that does not match this shape is never shown, so raw
    // logfmt never reaches a user.
    foreach ($lines as $line) {
      if (preg_match('/level=warning msg="((?:[^"\\\\]|\\\\.)*)"/', $line, $m)) {
        $warnings[] = str_replace('\\"', '"', $m[1]);
      }
    }
    return true;
  }
  if ($code === 124) {
    $error = 'Compose took too long to read this file and was stopped. '
           . 'The file was not saved.';
    return false;
  }

  // Strip the scratch path out of the message; it means nothing to the user.
  // When $before is set, the text under test IS the override, so the message
  // has to say so rather than call it "your compose file".
  $out = trim(str_replace(
    [$tmpfile, $tmpdir],
    [$before !== '' ? 'your override file' : 'your compose file', ''],
    implode("\n", $lines)
  ));
  $error = $out !== '' ? $out : 'Compose rejected this file (exit code '.$code.').';
  return false;
}

/**
 * Answers "why did nothing happen?" with facts rather than guesses.
 *
 * Reaching this at all proves the endpoint is served and PHP is running. The
 * rest checks the things that silently stop a save: a missing folder, a folder
 * that cannot be written to, a filesystem that is full or mounted read-only.
 *
 * Kept cheap on purpose. A diagnostic that hangs for the same reason as the
 * thing it is diagnosing is useless, so this counts folders itself rather than
 * calling out to compose for each one.
 */
function staxx_selftest(): array {
  $root  = staxx_stack_root();
  $probe = $root.'/.staxx-write-test';

  $scan  = staxx_scan_stacks();
  $dirs  = count($scan['stacks']);
  $folds = count($scan['folders']);

  // PLAN_68 Part C: a self-test that reports "0 stacks" while the array is
  // down is a healthy nothing dressed up as a fact. $scan['ok'] is false for
  // exactly the case an empty count cannot tell apart from a genuinely empty
  // stack folder, so every count built from the scan below says so plainly
  // instead of reporting zero.
  $seen = $scan['ok'];

  // Pure PHP, like everything else here — no external command, so this stays
  // instant and checkable from the server with no browser.
  $awaitingReview = 0;
  // PLAN_155 C5 — a folder holding more than one of the four override names
  // is not refused (Compose itself just warns and picks one), but StaXX runs
  // exactly the one Compose would and must say which one it ignored rather
  // than leave the other sitting there looking live.
  $ignoredOverrides = [];
  foreach ($scan['stacks'] as $found) {
    if (staxx_review_file($found['dir']) !== '') $awaitingReview++;
    $present = array_values(array_filter(staxx_override_names(),
      fn($name) => is_file($found['dir'].'/'.$name)));
    if (count($present) > 1) {
      $ignoredOverrides[] = $found['rel'].': using '.$present[0].', ignoring '
                          . implode(', ', array_slice($present, 1));
    }
  }

  // PLAN_61 stage 4 — reads the update-check state file staxx_updates_moved_
  // for_stack() already caches; no network of its own. Guarded because this
  // file is loadable on its own (see the troubleshooting one-liner in
  // stacks.js), and Updates.php is then not necessarily loaded.
  $movedLines = function_exists('staxx_updates_moved_report') ? staxx_updates_moved_report() : null;
  $movedReport = $movedLines === null
    ? 'not checked — the update-checking module did not load'
    : ($movedLines === []
        ? 'none — every catalogued image is still pulling from where its template currently publishes'
        : implode("\n  ", $movedLines));

  /* Is the data store in anybody's backup? Nothing backs it up by default —
   * the Appdata Backup plugin works from each container's volume mappings,
   * and a plugin's own store is not one — so a store nobody has named is a
   * store that quietly is not covered. staxx_backup_owned_paths() names the
   * one folder that matters (the whole store: stacks, archives and config
   * together), so this reads and reports on a single path, not several.
   *
   * Guarded like the update-check line above, because this file is loadable on
   * its own (see the troubleshooting one-liner in stacks.js) and Backup.php is
   * then not necessarily loaded. Silence from it is a real answer and is
   * reported as such: it means no claim could be made, never "not listed".
   */
  $backupReport = 'not checked — the backup module did not load';
  if (function_exists('staxx_backup_coverage')) {
    if (!staxx_backup_plugin_installed()) {
      $backupReport = 'the Appdata Backup plugin is not installed, so there is nothing to check '
                    . 'against — back this folder up some other way: '
                    . implode(', ', staxx_backup_owned_paths());
    } else {
      $cov = staxx_backup_coverage();
      if ($cov === null) {
        $backupReport = 'the Appdata Backup plugin is installed, but its settings could not be '
                      . 'read, so nothing can be said either way';
      } elseif ($cov['missing'] === []) {
        // Deliberately not "backed up": that a folder is named in the list is
        // all this can see. Whether a run succeeds depends on their schedule
        // and an off-box destination that may not even be reachable.
        $backupReport = 'listed in the Appdata Backup plugin, under extra files — '
                      . implode(', ', $cov['listed'])
                      . ' (listed, which is not the same as proven to have been backed up)';
      } else {
        $backupReport = 'NOT listed in the Appdata Backup plugin, under extra files: '
                      . implode(', ', $cov['missing'])
                      . ' — add it there, or StaXX\'s settings and compose files are in no backup';
      }
    }
  }

  $canWrite = false;
  $writeErr = '';
  if (!is_dir($root)) {
    $writeErr = 'The stack folder does not exist.';
  } elseif (@file_put_contents($probe, "ok\n") === false) {
    $writeErr = 'The stack folder exists but could not be written to.';
  } else {
    $canWrite = true;
    @unlink($probe);
  }

  // Deliberately runs NO external commands. Everything here is answered by PHP
  // itself, so this reply cannot hang. Anything needing docker or compose is a
  // probe instead — see staxx_probes() — run one at a time so a command
  // that never returns can be identified rather than just suspected.
  $composePath = staxx_compose_found_path();

  $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));

  /* What could be imported, counted the only way this function is allowed to
   * count anything: by looking at the disk.
   *
   * NOT by calling Import.php's own readers. Those ask docker which containers
   * exist and compose what each project holds — and this function's whole
   * promise is that it runs no external command and therefore cannot hang,
   * because it is what you reach for WHEN docker is hanging. A self-test that
   * blocks on the thing being diagnosed is worse than no self-test.
   *
   * So these are file counts, and they are honest about being file counts: a
   * template here is an .xml on disk, not one that has been parsed. The
   * "belongs to neither" figure has no disk answer at all — it needs to ask
   * docker what is running — so it is named as unavailable rather than
   * quietly reported as zero. Paths are spelled out rather than read from
   * Import.php's constants, which are not defined when only this file is
   * loaded (see the troubleshooting one-liner in stacks.js). */
  $tplDir  = '/boot/config/plugins/dockerMan/templates-user';
  $projDir = '/boot/config/plugins/compose.manager/projects';

  $templatesReport = is_dir($tplDir)
    ? (string)count((array)@glob($tplDir.'/*.xml'))
    : 'none — no Unraid template folder on this server';

  // Resolved the same two disk-only ways staxx_import_resolve_project_file()
  // tries first — an 'indirect' file naming the real folder, or the
  // project's own folder — but never its third way, which asks Docker which
  // running container's label points at the file. That means a project only
  // findable through a running container's label counts as unresolved here,
  // which is an honest gap rather than a wrong answer: it is what "no
  // external command" costs.
  $projectsResolved   = 0;
  $projectsUnresolved = 0;
  if (is_dir($projDir)) {
    foreach ((array)@scandir($projDir) as $entry) {
      if ($entry === '.' || $entry === '..') continue;
      $dir = $projDir.'/'.$entry;
      if (!is_dir($dir)) continue;

      $indirect = $dir.'/indirect';
      $file     = '';
      if (is_file($indirect)) {
        $target = rtrim(trim((string)@file_get_contents($indirect)), '/');
        if ($target !== '') $file = staxx_find_compose_file($target);
      } else {
        $file = staxx_find_compose_file($dir);
      }

      if ($file !== '' && is_readable($file)) $projectsResolved++;
      else $projectsUnresolved++;
    }
  }
  $projectsReport = is_dir($projDir)
    ? $projectsResolved.' resolve to a readable compose file, '.$projectsUnresolved.' do not '
      . '(a project only found by asking Docker counts as "do not" here, since this check never does)'
    : 'none — Compose Manager is not installed';

  // PLAN_152 Phase 1c — facts Adrian asked to see that were never in the
  // report before, above all the version, since "what am I even running?" is
  // the first question anyone asks. Every one of these is a file read or a
  // PHP builtin, same rule as everything else here: no external command, so
  // this stays instant and answers even when the box is sick.
  $manifest = staxx_manifest_facts();
  $noManifest = 'development copy, not installed from a manifest';
  $staxxVersion  = $manifest['version'] !== '' ? $manifest['version'] : $noManifest;
  $updateChannel = $manifest['branch'] !== ''
    ? $manifest['branch'].' ('.($manifest['branch'] === 'main' ? 'stable' : 'development').')'
    : $noManifest;

  $varIni = @parse_ini_file('/var/local/emhttp/var.ini') ?: [];
  $unraidVersion = (string)($varIni['version'] ?? '') !== '' ? (string)$varIni['version'] : 'unknown';

  $storeRoot = staxx_store_root();
  if ($storeRoot === '') {
    $storeLocation = 'no data store chosen yet';
  } elseif (preg_match('#^/mnt/user/#', $storeRoot)) {
    $storeLocation = $storeRoot." — goes through Unraid's combined-share layer";
  } elseif (preg_match('#^/mnt/[^/]+/#', $storeRoot)) {
    $storeLocation = $storeRoot.' — a cache pool directly, not the combined-share layer';
  } else {
    $storeLocation = $storeRoot;
  }

  $flashFree = @disk_free_space('/boot');
  $flashFreeMiB = $flashFree !== false ? $flashFree / 1048576 : null;
  $flashFreeBad = $flashFreeMiB !== null && $flashFreeMiB < 32;
  $flashFreeDetail = $flashFreeMiB !== null ? round($flashFreeMiB).' MiB free on the flash drive' : 'unknown';

  // PLAN_136 — the marker ensure-compose leaves beside the copy it installed.
  // Its absence just means whatever answered the compose probe was already
  // on this server; that is not a fault, so it is never a verdict.
  $composeMarker = '/usr/local/lib/docker/cli-plugins/docker-compose.staxx';
  $composeSelfInstalled = is_file($composeMarker)
    ? 'yes — StaXX installed its own copy'
    : 'no — using what was already on this server';

  $clockDetail = date('Y-m-d H:i:s').' ('.date_default_timezone_get().')';

  // Same two marker files the .page Cond expressions test — see
  // STAXX_MARKER_HEADER_MENU / STAXX_MARKER_TAKEOVER_DOCKER_TAB in
  // Defines.php — reported as which page results, not which marker is set.
  $pageDetail = (is_file(STAXX_MARKER_HEADER_MENU) || is_file(STAXX_MARKER_TAKEOVER_DOCKER_TAB))
    ? 'its own button in the top navigation bar'
    : 'a tab under Docker, alongside the stock Docker Containers tab';

  // Updates.php requires this file, so this file cannot require it back —
  // and the standalone `php -r 'require Stacks.php; print_r(staxx_selftest());'`
  // route loads this file alone. Same guard, and the same reason, as the
  // moved-registry report above: report the fact when it is reachable, say
  // so plainly when it is not, and never fatal in the one place a person
  // reaches for when the webGUI itself is the broken thing.
  $updateState   = function_exists('staxx_update_state') ? staxx_update_state() : null;
  $updatesPaused = $updateState !== null && !empty($updateState['paused']);
  $checkedTs     = (int)($updateState['checked'] ?? 0);
  $updatesDetail = $updateState === null
    ? 'unknown — the update layer is not loaded in this context'
    : ($updatesPaused ? 'paused' : 'running normally')
      . ' — last checked ' . ($checkedTs > 0 ? date('Y-m-d H:i:s', $checkedTs) : 'never');

  // PLAN_163 part 2 — same guard as the update-state line above: this file
  // is loadable on its own (see the troubleshooting one-liner at the top of
  // stacks.js) and Detail.php is then not necessarily loaded.
  $turnedAway = function_exists('staxx_health_turned_away_summary') ? staxx_health_turned_away_summary() : null;
  $turnedAwayDetail = $turnedAway === null
    ? 'none recorded'
    : 'Published health checks turned away since '.$turnedAway['first'].': '
      . $turnedAway['sightings'].' sightings, '.$turnedAway['shapes'].' shapes.';

  // Deliberately absent from every entry below: the server's own name or
  // address, and anything about the Docker Hub token beyond whether one is
  // signed in. This report is built to be pasted somewhere public.
  $movedBad = $movedLines !== null && $movedLines !== [];
  $reviewBad = $seen && $awaitingReview > 0;

  $entry = static fn(string $detail, string $state = 'plain'): array
    => ['detail' => $detail, 'state' => $state];

  return [
    'endpoint reachable'  => $entry('yes — you are reading its reply'),
    'StaXX version'       => $entry($staxxVersion),
    'update channel'      => $entry($updateChannel),
    'Unraid version'      => $entry($unraidVersion),
    'where the store lives' => $entry($storeLocation),
    'flash free space'    => $entry($flashFreeDetail, $flashFreeBad ? 'bad' : 'plain'),
    'compose installed by StaXX' => $entry($composeSelfInstalled),
    'server clock'        => $entry($clockDetail),
    'which page is live'  => $entry($pageDetail),
    'updates paused'      => $entry($updatesDetail, $updatesPaused ? 'bad' : 'plain'),
    'php version'         => $entry(PHP_VERSION),
    'php interface'       => $entry(PHP_SAPI),
    'running as'          => $entry((function_exists('posix_getpwuid') && function_exists('posix_geteuid'))
                               ? (posix_getpwuid(posix_geteuid())['name'] ?? '?')
                               : get_current_user()),
    'max execution time'  => $entry((string)ini_get('max_execution_time').' s'),
    'stack folder'        => $entry($root),
    'folder exists'       => $entry(is_dir($root) ? 'yes' : 'NO', is_dir($root) ? 'good' : 'bad'),
    'folder writable'     => $entry($canWrite ? 'yes' : 'NO — '.$writeErr, $canWrite ? 'good' : 'bad'),
    'free space'          => $entry(is_dir($root) && ($free = @disk_free_space($root)) !== false
                               ? round($free / 1048576).' MB'
                               : 'unknown'),
    'stacks found'        => $entry($seen ? (string)$dirs : 'UNKNOWN — '.$scan['error']),
    'folders found'       => $entry($seen ? (string)$folds : 'UNKNOWN — '.$scan['error']),
    'stacks awaiting review' => $entry(
                               $seen ? (string)$awaitingReview : 'UNKNOWN — the stacks could not be seen',
                               $reviewBad ? 'bad' : 'plain'),
    'stacks with more than one override file' => $entry(
                               $ignoredOverrides === [] ? 'none' : implode("\n  ", $ignoredOverrides),
                               $ignoredOverrides === [] ? 'plain' : 'bad'),
    'images pulling from a registry their template has left' => $entry($movedReport, $movedBad ? 'bad' : 'plain'),
    'unraid templates on disk'  => $entry($templatesReport),
    'compose manager projects on disk' => $entry($projectsReport),
    'containers matching neither' => $entry('needs docker — see the Import panel, not this list'),
    'dockerd pid file'    => $entry(is_file('/var/run/dockerd.pid') ? 'present' : 'MISSING',
                               is_file('/var/run/dockerd.pid') ? 'good' : 'bad'),
    'compose on disk'     => $entry($composePath !== '' ? $composePath : 'not found in known locations'),
    'docker on disk'      => $entry(staxx_docker_bin()),
    'timeout command'     => $entry(is_file('/usr/bin/timeout') ? '/usr/bin/timeout' : 'NOT FOUND',
                               is_file('/usr/bin/timeout') ? 'good' : 'bad'),
    'exec() available'    => $entry(function_exists('exec') && !in_array('exec', $disabled, true)
                               ? 'yes' : 'NO — nothing can be run',
                               (function_exists('exec') && !in_array('exec', $disabled, true)) ? 'good' : 'bad'),
    'job folder'          => $entry(STAXX_JOB_DIR),
    'data store in a backup' => $entry($backupReport),
    'published health checks turned away' => $entry($turnedAwayDetail),
  ];
}

/**
 * StaXX's own version and update channel, read from the installed manifest
 * rather than the repository's copy — a dev-deployed box has no manifest at
 * all (see the fallback in staxx_selftest()), so both come back '' rather
 * than a guess when the entities cannot be found.
 *
 * A regex rather than an XML parser: the file is a DTD-style manifest with
 * custom `<!ENTITY>` declarations, which is more trouble than it is worth to
 * parse properly for two plain strings that only ever look like this.
 *
 * @return array{version:string, branch:string}
 */
function staxx_manifest_facts(): array {
  $raw = @file_get_contents('/boot/config/plugins/staxx.plg');
  if ($raw === false) return ['version' => '', 'branch' => ''];

  $version = '';
  $branch  = '';
  if (preg_match('/<!ENTITY\s+version\s+"([^"]*)"/', $raw, $m)) $version = $m[1];
  if (preg_match('/<!ENTITY\s+branch\s+"([^"]*)"/', $raw, $m))  $branch  = $m[1];
  return ['version' => $version, 'branch' => $branch];
}

/**
 * PLAN_152 Phase 2b — what the settings tab's Environment section shows,
 * read fresh every time it is asked for rather than carried over from
 * page-load markup (which would be stale the moment the page had been open
 * a while). Runs `docker`/`compose`, unlike staxx_selftest(), which is why
 * it is its own endpoint and never folded into `ping` — see action.php.
 *
 * @return array{
 *   rows: list<array{label:string, ok:bool, detail:string}>,
 *   projects: array<string, string[]>,
 *   dockerVersion: string,
 *   composeVersion: string,
 * }
 */
function staxx_environment(): array {
  $compose       = staxx_compose();
  $dockerRunning = staxx_docker_running();
  $projects      = staxx_containers_by_project();
  $root          = staxx_stack_root();
  $stackCount    = count(array_filter(array_keys($projects), fn($p) => $p !== ''));

  // Same command shape as the 'daemon' probe in staxx_probes() — the client
  // version alone ('docker --version') answers even with the daemon down,
  // which the self-test's own probe already tells you; this wants the
  // daemon's own version, since that is what "which Docker is this" means.
  $dockerVersion = $dockerRunning
    ? trim(staxx_sh(escapeshellarg(staxx_docker_bin()).' info --format "{{.ServerVersion}}"', 8))
    : '';

  $rows = [
    [
      'label'  => 'Docker service',
      'ok'     => $dockerRunning,
      'detail' => $dockerRunning ? 'Running' : 'Not running',
    ],
    [
      'label'  => 'Compose available',
      'ok'     => $compose['available'],
      'detail' => $compose['available']
        ? sprintf(
            $compose['form'] === 'standalone'
              ? 'v%s — standalone `docker-compose` command'
              : 'v%s — `docker compose` CLI plugin',
            $compose['version'] ?: '?'
          )
        : 'Not found. Unraid does not ship compose — install the Docker Compose '
          . 'Manager plugin from Community Applications, then reload this page.',
    ],
    [
      'label'  => 'Compose location',
      'ok'     => $compose['path'] !== '',
      'detail' => $compose['path'] !== ''
        ? $compose['path']
        : ($compose['available']
            ? 'Runs, but not in any known location — please report where it lives.'
            : 'Nothing to locate.'),
    ],
    [
      'label'  => 'Stack folder',
      'ok'     => is_dir($root),
      'detail' => is_dir($root) ? $root : sprintf('%s does not exist yet', $root),
    ],
    [
      'label'  => 'Compose project labels',
      'ok'     => $stackCount > 0,
      'detail' => $stackCount > 0
        ? sprintf('%d compose stack(s) detected via com.docker.compose.project', $stackCount)
        : 'No compose-managed containers found yet.',
    ],
  ];

  return [
    'rows'           => $rows,
    'projects'       => $projects,
    'dockerVersion'  => $dockerVersion !== '' ? $dockerVersion : 'unknown',
    'composeVersion' => $compose['version'] !== '' ? $compose['version'] : 'unknown',
  ];
}

/**
 * External commands the page depends on, each runnable on its own.
 *
 * "Something hangs" is not a diagnosis. Running these one at a time turns it
 * into "this command hangs", which is.
 *
 * @return array<string, array{label:string, cmd:string, timeout:int}>
 */
function staxx_probes(): array {
  $docker  = escapeshellarg(staxx_docker_bin());
  $fmt     = '{{.Names}}\t{{.Label "com.docker.compose.project"}}';

  return [
    'shell'   => ['label' => 'run a trivial command',   'cmd' => 'echo ok',                    'timeout' => 5],
    'timeout' => ['label' => 'timeout is usable',       'cmd' => 'timeout 2 echo ok',          'timeout' => 5],
    'docker'  => ['label' => 'docker client responds',  'cmd' => $docker.' --version',         'timeout' => 8],
    'daemon'  => ['label' => 'docker daemon responds',  'cmd' => $docker.' info --format "{{.ServerVersion}}"', 'timeout' => 10],
    'compose' => ['label' => 'compose responds',        'cmd' => $docker.' compose version --short', 'timeout' => 10],
    'ps'      => ['label' => 'list containers',         'cmd' => $docker.' ps -a --format '.escapeshellarg($fmt), 'timeout' => 10],
    'ls'      => ['label' => 'list compose projects',   'cmd' => $docker.' compose ls --all --format json', 'timeout' => 15],
  ];
}

/**
 * Run one probe and report how it went, including how long it took.
 *
 * @return array{key:string, label:string, ok:bool, ms:int, exit:int, output:string}
 */
function staxx_run_probe(string $key): array {
  $probes = staxx_probes();
  if (!isset($probes[$key])) {
    return ['key' => $key, 'label' => $key, 'ok' => false, 'ms' => 0,
            'exit' => -1, 'output' => 'Unknown probe.'];
  }

  $probe = $probes[$key];
  $lines = [];
  $code  = 1;
  $start = microtime(true);

  // No `timeout` wrapper here beyond what the probe itself specifies — the
  // point is to observe the raw behaviour, including a command that never
  // returns. The browser gives up on its own if this does not come back.
  @exec('timeout -k 2 '.$probe['timeout'].' '.$probe['cmd'].' </dev/null 2>&1', $lines, $code);

  $ms  = (int)round((microtime(true) - $start) * 1000);
  $out = trim(implode("\n", $lines));

  $output = $code === 124
              ? 'TIMED OUT after '.$probe['timeout'].'s — this is the one that hangs.'
              : ($out !== '' ? substr($out, 0, 400) : '(no output)');

  // The compose probe fails whenever nothing answers `docker compose` yet, and
  // ensure-compose already worked out why (no network, a bad checksum, an
  // unreadable flash copy) — read its own words rather than leaving the
  // administrator with only the bare command failure.
  if ($key === 'compose' && $code !== 0) {
    $state = @file_get_contents('/boot/config/plugins/staxx/compose/state');
    if ($state !== false) {
      $line = trim(strtok($state, "\n"));
      if (strpos($line, 'fail ') === 0) {
        $output .= "\n".substr($line, strlen('fail '));
      }
    }
  }

  return [
    'key'    => $key,
    'label'  => $probe['label'],
    'ok'     => $code === 0,
    'ms'     => $ms,
    'exit'   => $code,
    'output' => $output,
  ];
}

/**
 * Write a stack's compose file.
 *
 * The text is written exactly as given. No reformatting, no reordering, no
 * normalising — what you paste is what lands on disk, byte for byte. This is
 * the whole promise of the project and it is enforced here by simply not
 * touching the string.
 */
function staxx_save_stack(string $name, string $yaml, string &$error, ?string &$note = null,
                          bool $keepRefused = false, string &$needsFix = '', bool &$composeRefused = false): bool {
  $error = '';
  $composeRefused = false; // true only when compose itself refused the file (PLAN_212)
  $needsFix = '';

  if (!staxx_valid_path($name)) {
    $error = STAXX_NAME_RULE;
    return false;
  }
  // A stack may sit one folder down, but the folder has to be there already —
  // mkdir would otherwise invent a folder from a typo in a stack's name.
  $folder = staxx_path_folder($name);
  if ($folder !== '' && !is_dir(staxx_stack_root().'/'.$folder)) {
    $error = 'There is no folder called "'.$folder.'".';
    return false;
  }
  $dir = staxx_stack_dir($name);

  // PLAN_118 — only checked for a stack that does not exist yet. Saving an
  // edit to a stack already on disk must never trip on its own name, and a
  // stack that already clashes is Adrian's to rename or remove, not this
  // save's to refuse.
  if (!is_dir($dir) && !staxx_name_free(staxx_path_leaf($name), '', $clashError)) {
    $error = $clashError;
    return false;
  }

  // The stack's existing override, if it has one, has to be checked
  // alongside whatever is being saved here — a main file that is fine on
  // its own can still be broken once the override on disk is layered over
  // it. A brand new stack has neither a folder nor an override yet, so
  // $after comes back '' and this is a no-op for it.
  $after = staxx_compose_files(staxx_find_compose_file($dir))[1] ?? '';

  // Pass the stack's real folder so relative env_file: paths and a sibling
  // .env can resolve during validation — see staxx_validate_compose(). A
  // new stack's folder does not exist yet; that is fine, the flag is just
  // omitted for it.
  $warnings = null;
  if (!staxx_validate_compose($yaml, $error, $dir, $warnings, '', $after)) {
    // PLAN_212 — an arriving file compose refuses is kept and flagged, not
    // turned away (the author's work is never lost). Only compose's own
    // verdict counts: an empty file, a timeout or a scratch-folder failure
    // is still a refusal to save. Explaining it also queues an unknown shape
    // for the automatic report.
    $own = (bool)preg_match('/^(The compose file is empty|Compose took too long|Could not create)/', $error);
    if ($keepRefused && !$own) {
      $needsFix = staxx_compose_explain($error, true)['shape'];
      $error = '';
    } else {
      $composeRefused = !$own;
      if ($after !== '') {
        $error .= "\n\nThis stack has an override file, and the two are checked together.";
      }
      return false;
    }
  }

  if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
    $error = 'Could not create '.$dir;
    return false;
  }

  // Keep an existing file's name rather than imposing ours on it.
  $file = staxx_find_compose_file($dir);
  if ($file === '') $file = $dir.'/compose.yaml';

  // Keep whatever is on disk right now before it is overwritten — this has
  // to run after every check above (a refused save must not leave a version
  // behind) and before the write below (or the version worth keeping is
  // already gone). A failure here is never allowed to block the save itself;
  // it just means this one save has no undo, and the person is told so at
  // the time rather than finding out the day they go looking for it.
  $recordNote = '';
  // basename, not the path in $file — the record resolves the stack folder
  // itself, and handing it a full path silently finds no file and keeps
  // nothing while reporting success.
  if (!staxx_record_capture($name, basename($file), $recordNote) && $recordNote !== '') {
    if ($note !== null) $note = $recordNote;
    error_log('StaXX: history not kept for '.$name.': '.$recordNote);
  }

  // Temp-then-rename, same reasoning as staxx_settings_save(): a short write
  // on a full flash drive still reports success, so the byte count actually
  // written is checked against what was asked for before the file is put in
  // place. A reader — compose, or the next open of this stack — never sees a
  // half-written file either way.
  //
  // Owner-only: a compose file can hold every password the containers it
  // describes were given. This is moot on /boot — that filesystem takes its
  // mode from how it is mounted, whatever chmod says — but it matters the
  // moment the data store is pointed at an array share, which the setting invites.
  if (!staxx_atomic_write($file, $yaml, 0600, $failed)) {
    $error = $failed === 'write' ? 'Could not write '.$file
                                  : 'Could not save '.$file.' — the temporary file could not be put in place.';
    return false;
  }
  // Keep the file as it now stands too — not only as it stood before. The
  // before-save capture above is what catches an edit made on the server by
  // hand between two saves; without this second call the version just
  // written is never kept at all, so a save followed by a lost file loses
  // exactly the copy nobody else has. staxx_record_capture() already skips a
  // capture whose hash matches the newest one stored, so the version this
  // writes and the "before" version taken at the *next* save — the same
  // bytes — collapse into one kept version rather than two.
  $recordNote2 = '';
  if (!staxx_record_capture($name, basename($file), $recordNote2) && $recordNote2 !== '') {
    if ($note !== null && $note === '') $note = $recordNote2;
    error_log('StaXX: history not kept for '.$name.': '.$recordNote2);
  }

  // The flag goes in only now the record folder exists and the file is down.
  if ($needsFix !== '') staxx_record_set_needs_fix($dir, $needsFix);

  // The boot-drive shelf copy (PLAN_103). Same reasoning as the history
  // capture above: the save has already succeeded by this point, and a
  // failure to copy must never undo that — it is only ever logged, and
  // surfaced as a note the same way a history that could not be kept is.
  $bootNote = '';
  if (!staxx_boot_copy_stack($name, $bootNote) && $bootNote !== '') {
    if ($note !== null && $note === '') $note = $bootNote;
    error_log('StaXX: boot copy not written for '.$name.': '.$bootNote);
  }

  // A brand new stack just changed the tree's shape; see staxx_scan_stacks_reset().
  staxx_scan_stacks_reset();

  // Whatever the saved file says about proxy and DNS is applied, detached so
  // the save never waits on Nginx Proxy Manager or Pi-hole (PLAN_262).
  require_once __DIR__.'/Expose.php';
  staxx_expose_reconcile_start($name, 'saved in StaXX');
  return true;
}

/**
 * Everything in a stack's folder except its compose file, for the removal
 * confirmation — what is about to be archived. A subdirectory's count is how
 * many entries it holds one level down, so the confirmation can say "3
 * files" rather than just "a folder"; a plain file's count is always 0.
 *
 * @return array<int, array{name:string, size:int, dir:bool, count:int, link:bool}>|null
 */
function staxx_stack_extras(string $rel, string &$error): ?array {
  $error = '';
  if (!staxx_valid_path($rel)) { $error = 'Invalid stack name.'; return null; }
  $dir = @realpath(staxx_stack_dir($rel));
  if ($dir === false || !is_dir($dir)) {
    $error = 'There is no stack called "'.$rel.'".';
    return null;
  }

  // Derived from what is actually paired to this stack (staxx_compose_files(),
  // Compose's own four-name order — PLAN_155 C5), not a flat list of every
  // name compose could ever read: if two override files sit in this folder,
  // only the one Compose would use counts as part of the stack; the other is
  // a genuinely unrelated file and stays offered as an extra to archive.
  $composeNames = array_map('basename', staxx_compose_files(staxx_find_compose_file($dir)));

  $out = [];
  foreach ((array)@scandir($dir) as $name) {
    if ($name === '.' || $name === '..') continue;
    if (in_array($name, $composeNames, true)) continue;

    $path  = $dir.'/'.$name;
    $link  = is_link($path);
    $isDir = !$link && is_dir($path);
    $count = $isDir ? max(0, count((array)@scandir($path)) - 2) : 0;
    $st    = @lstat($path) ?: [];

    $out[] = [
      'name'  => $name,
      'size'  => $isDir ? 0 : (int)($st['size'] ?? 0),
      'dir'   => $isDir,
      'count' => $count,
      'link'  => $link,
    ];
  }

  usort($out, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
  return $out;
}

/**
 * The archive's own filename: the stack's path with slashes turned into
 * dashes (so "Media/jellyfin" and "jellyfin" can never collide) plus the
 * moment it was written, to a second — good enough that two archives of the
 * same stack cannot land on the same name without staxx_archive_stack()'s own
 * "-2" fallback ever being needed in practice.
 */
function staxx_archive_name(string $name): string {
  return str_replace('/', '-', $name).'-'.date('Ymd-His').'.zip';
}

/**
 * Match the Unraid user-share convention (nobody:users, 0777 for a
 * directory, 0666 for a file) so a path written under /mnt/ can be read,
 * written to or deleted by anything else on that share. Left to the web
 * server's own umask, a freshly created folder or file there comes out
 * root:root — fine for the process that made it, unreachable for everyone
 * and everything else that treats a user share as nobody:users.
 *
 * A no-op for anything not under /mnt/: the archive folder and the stack
 * root can both live on /boot instead, which is vfat and has no concept of
 * an owner, so chown there either fails outright or silently does nothing.
 * The check resolves the path first, because a path can reach /mnt/ by
 * symlink without its own text saying so.
 *
 * Every failure here is swallowed. A backup that was written but ended up
 * awkwardly owned is far better than a removal refused because a chown
 * failed on the way — this must never block an otherwise-good archive.
 */
function staxx_share_perms(string $path, bool $isDir): void {
  $real = @realpath($path);
  if ($real === false) return;
  // Strictly *under* /mnt, never /mnt itself: that is the mount root every
  // share hangs off, and handing it 0777 because an archive folder setting
  // resolved oddly would be a far worse bug than the one this fixes.
  if (strpos($real, '/mnt/') !== 0) return;

  @chown($real, 'nobody');
  @chgrp($real, 'users');
  @chmod($real, $isDir ? 0777 : 0666);
}

/**
 * PLAN_181 Part B — the (repository, digest) pairs a stack's own version
 * history holds, read while its folder still exists. The history lives in
 * the stack's own ".staxx" folder (staxx_record_read()), which the archive
 * step zips up and then deletes, so this has to be called BEFORE that
 * happens — both for the archive confirmation's dry run (asked before
 * anything is touched) and again, from the same values, for the real
 * removal once the archive has actually succeeded.
 *
 * function_exists() guards staxx_update_local_repo(): Stacks.php does not
 * require UpdateRun.php (that file requires this one, so the other
 * direction would be circular) — every caller that can reach an archive at
 * all goes through action.php, which requires both, but this stays honest
 * about the dependency rather than assuming it.
 */
function staxx_archive_stack_history_pairs(string $name): array {
  if (!staxx_valid_path($name) || !function_exists('staxx_update_local_repo')) return [];

  $file = staxx_find_compose_file(staxx_stack_dir($name));
  if ($file === '') return [];
  $meta = staxx_compose_meta($file);
  if (!$meta['ok']) return [];

  $images = staxx_record_read($name)['images'] ?? [];
  $pairs  = [];
  foreach ($images as $service => $list) {
    $ref = trim((string)($meta['services'][$service]['image'] ?? ''));
    if ($ref === '') continue;
    $repo = staxx_update_local_repo($ref);
    foreach ((array)$list as $entry) {
      $digest = (string)($entry['digest'] ?? '');
      if ($digest !== '') $pairs[] = ['repo' => $repo, 'digest' => $digest];
    }
  }
  return $pairs;
}

/**
 * Archive a stack's directory and take it out of the stacks tree.
 *
 * Removing a stack used to delete its folder outright, refusing outright if
 * it held anything beyond a compose file, a .env or the review lock — that
 * guard existed because everything else in the folder was about to be lost
 * for good. It no longer is: the whole folder, extras included, is zipped
 * into the archive folder first, and only removed from the stacks tree once
 * that zip is verified to have every file in it. Nothing here can end with
 * files gone and no archive to show for it — every failure path below
 * refuses before anything is touched, except the very last step, which only
 * removes the (now archived) folder.
 *
 * Unconfirmed, this only runs far enough to find out whether the folder holds
 * anything beyond the compose file — the caller (action.php's "archive" case)
 * uses that to show what is about to be zipped before asking for a "yes".
 * That is why $error is left empty on an unconfirmed return: there is nothing
 * wrong, the question just has not been answered yet.
 *
 * The containers are stopped first either way (once confirmed). Archiving
 * the folder while the stack is up would leave containers running that
 * nothing on this page can reach.
 *
 * @param string|null $archive set to the full path of the written zip on success
 * @param string|null $note PLAN_118 — set when the `down` step was skipped
 *                     because this folder's project is actually running from
 *                     a different stack; the caller shows it as part of a
 *                     successful reply, since nothing here has gone wrong
 */
function staxx_archive_stack(
  string $name, string &$error, bool $confirmed = false, ?string &$archive = null,
  ?string &$note = null
): bool {
  $note = '';
  $error = '';
  if (!staxx_valid_path($name)) { $error = 'Invalid stack name.'; return false; }

  $dir = staxx_stack_dir($name);
  if (!is_dir($dir)) { $error = 'No such stack.'; return false; }

  // A symlinked stack folder cannot be archived faithfully: zip stores the
  // link itself rather than its target's contents, while removing the
  // folder afterwards resolves through the link and deletes whatever it
  // points at instead. Refuse rather than guess which half the user wanted.
  if (is_link($dir)) {
    $error = 'This stack folder is a link to somewhere else, so it cannot be archived '
           . 'or removed safely. Remove the link by hand instead.';
    return false;
  }

  // A locked stack's containers, if anything answers to its name, belong to
  // whatever it was imported from — tearing them down is the exact accident
  // the review lock exists to prevent, so this skips straight to archiving
  // the folder for one, below.
  $locked = staxx_review_file($dir) !== '';

  // A handover has an old container set aside under another name, waiting for
  // an answer that only this stack's row can give. Archive the stack now and
  // that container is stranded with nothing left to say what it was called or
  // how to put it back — so the answer has to come first.
  if (staxx_handover_file($dir) !== '') {
    $error = staxx_handover_pending_notice($dir);
    return false;
  }

  // The confirmation dialog needs to know what is in the folder before the
  // user says yes, but nothing below this point may run before that "yes" —
  // see the docblock above.
  if (!$confirmed) return false;

  // PLAN_181 Part B — this stack's own version history, read now while its
  // ".staxx" folder still exists (the zip-and-delete below takes it with the
  // rest of the folder). Used after a successful archive to remove whatever
  // roll-back copies only this stack still needed; see the note near the end
  // of this function for why removal happens there and not here.
  $historyPairs = staxx_archive_stack_history_pairs($name);

  // Where the zip goes. Nothing has been touched yet, so a folder that
  // cannot be created or written refuses the whole thing up front.
  //
  // Built one level at a time rather than mkdir(..., true) in one call, so
  // every level this creates can be handed to staxx_share_perms() below —
  // otherwise a fresh /mnt/user/appdata/staxx/archives comes out root:root
  // and nothing on the network share can read or delete what lands in it.
  $root = staxx_archive_root();
  if (!is_dir($root)) {
    $built = '';
    foreach (explode('/', trim($root, '/')) as $part) {
      $built .= '/'.$part;
      if (is_dir($built)) continue;
      if (!@mkdir($built, 0755)) break;
      staxx_share_perms($built, true);
    }
  }
  if (!is_dir($root) || !is_writable($root)) {
    $error = 'The archive folder '.$root.' does not exist or cannot be written to. '
           . 'Check the archive folder setting and try again.';
    return false;
  }
  // Correct a folder made by an earlier version of this code, which left it
  // root:root — otherwise the fix looks like it did nothing on a box that
  // already has one of these lying around.
  staxx_share_perms($root, true);

  // Size guard. A stack folder is normally a few kilobytes; this page waits
  // while the zip is built, and the plugin caps anything it runs at two
  // minutes, so a folder holding, say, a disk image needs moving by hand
  // instead. A `du` that fails or times out is treated as "small enough" —
  // silence here must never block an otherwise-good removal.
  $duCode = 0;
  $duOut  = staxx_sh('du -sk '.escapeshellarg($dir), 20, $duCode);
  if ($duCode === 0 && preg_match('/^(\d+)/', trim($duOut), $m)) {
    $kib = (int)$m[1];
    if ($kib > 256000) {
      $error = 'This stack folder is '.round($kib / 1024).' MB. A stack folder is normally '
             . 'a few kilobytes, and this page waits while it is zipped — move the folder '
             . 'by hand instead.';
      return false;
    }
  }

  // Which of this stack's services start at boot, read now while its
  // containers still carry their live names: the zip records it (so a restore
  // turns boot start back on) and the lines come off Unraid's list once the
  // stack is really gone. A locked stack's names would match the containers
  // it was imported from, so it never touches the list.
  $bootPlan = ['services' => [], 'names' => []];
  if (!$locked && function_exists('staxx_autostart_archive_plan')) {
    $bootPlan = staxx_autostart_archive_plan($name);
  }

  // Both halves of the stack, in Docker's order — a stack running from a
  // compose file and its override must be torn down by naming both, or the
  // override's services are left up with nothing on this page able to reach
  // them. staxx_compose_file_args() on a single file is character-for-
  // character the '-f <file>' this used to write inline.
  $file  = staxx_find_compose_file($dir);
  $files = staxx_compose_files($file);

  $cmd  = staxx_compose_cmd();
  if (!$locked && $file !== '' && $cmd !== '' && staxx_docker_running()) {
    // PLAN_118 — two stacks can share a compose project name (one in a
    // folder, one not), and Docker holds only one project by that name: the
    // one whose `up` ran last. A plain `down` here resolves by project name,
    // so if this folder's file is not among that project's own config files,
    // the project belongs to some OTHER stack and `down` would stop and
    // remove containers that are not this stack's to touch. Skip it and
    // archive the folder only, exactly as if nothing were running at all.
    $leaf    = staxx_path_leaf($name);
    $project = staxx_stack_project_guess($file, $leaf);
    $running = staxx_compose_state()['byName'][$project] ?? null;
    $isMine  = staxx_state_for($file, $leaf, true) !== null;

    if ($running !== null && !$isMine) {
      $ownedBy = '';
      foreach (staxx_project_clashes()[$name] ?? [] as $sibling) {
        $siblingFile = staxx_find_compose_file(staxx_stack_dir($sibling));
        if ($siblingFile !== '' && staxx_state_for($siblingFile, staxx_path_leaf($sibling), true) !== null) {
          $ownedBy = $sibling;
          break;
        }
      }
      $note = $ownedBy !== ''
        ? 'Project "'.$project.'" is running from '.$ownedBy.', so its containers were left '
          .'alone; only this folder was archived.'
        : 'Project "'.$project.'" is running elsewhere, so its containers were left alone; '
          .'only this folder was archived.';
    } else {
      // Only run `down` when there is something to stop: compose reports the
      // project, or Docker holds a container under its label by some other
      // route. With neither there is nothing to orphan — and a file compose
      // cannot even parse (an undeclared network, say) can never have made
      // one, so refusing here would make an invalid, never-started stack
      // impossible to remove, which is exactly when a person wants it gone.
      if ($running !== null || staxx_project_containers($name) !== []) {
        $code = 1;
        $out  = staxx_sh(
          'cd '.escapeshellarg($dir).' && '.$cmd.' '.staxx_compose_file_args($files).' down 2>&1',
          120,
          $code
        );
        // Refuse if the containers are still up. Archiving the folder while its
        // containers run leaves them orphaned, with nothing in this UI able to
        // reach them again.
        if ($code !== 0) {
          $error = 'The containers could not be stopped, so nothing was archived or removed. '
                 . 'Stop the stack first, then try again.'
                 . ($out !== '' ? "\n\n".trim($out) : '');
          return false;
        }
      }
    }
  }

  // Build the final zip name, bumping past a collision rather than
  // overwriting an earlier archive of the same stack.
  $base = staxx_archive_name($name);
  $final = $root.'/'.$base;
  if (file_exists($final)) {
    $stem = substr($base, 0, -4); // strip ".zip"
    $n = 2;
    do {
      $final = $root.'/'.$stem.'-'.$n.'.zip';
      $n++;
    } while (file_exists($final) && $n <= 99);
    if (file_exists($final)) {
      $error = 'Could not find a free archive filename for "'.$name.'". Try again in a moment.';
      return false;
    }
  }

  $tmp = $root.'/.'.basename($final).'.tmp-'.getmypid();

  // The record goes into the folder just before it is zipped; every refusal
  // below takes it out again, so a stack that stays never carries one.
  $bootRecord = '';
  if ($bootPlan['services']) {
    $bootRecord = staxx_autostart_record_file($dir);
    @mkdir(dirname($bootRecord), 0755, true);
    if (@file_put_contents($bootRecord, json_encode(['services' => $bootPlan['services']])."\n") === false) {
      $error = 'Could not record which apps start at boot, so nothing was removed.';
      return false;
    }
  }

  // -y stores a symlink as a link rather than following it — a link inside
  // the folder must not be able to make the zip enormous or loop. The
  // integrity test runs in the same command so a failure never leaves a zip
  // that looks fine but silently isn't.
  $zipCode = 1;
  $zipOut  = staxx_sh(
    'cd '.escapeshellarg(dirname($dir)).' && '
    . 'zip -r -y -q '.escapeshellarg($tmp).' '.escapeshellarg(basename($dir)).' 2>&1 && '
    . 'unzip -tqq '.escapeshellarg($tmp).' 2>&1',
    100,
    $zipCode
  );
  if ($zipCode !== 0) {
    if ($bootRecord !== '') @unlink($bootRecord);
    @unlink($tmp);
    $error = 'Could not write the archive, so nothing was removed.'
           . ($zipOut !== '' ? "\n\n".trim($zipOut) : '');
    return false;
  }

  if (!@rename($tmp, $final)) {
    if ($bootRecord !== '') @unlink($bootRecord);
    @unlink($tmp);
    $error = 'The archive could not be put in place, so nothing was removed.';
    return false;
  }
  // Only the finished zip, never the ".tmp-" name — chown-ing that would be
  // wasted work on a file about to be renamed away from under it anyway.
  staxx_share_perms($final, false);

  $real = @realpath($dir);
  if ($real === false || !staxx_rmtree($real, $real)) {
    $error = 'The stack was archived to '.$final.', but its folder could not be removed. '
           . 'The archive is safe; remove the folder by hand.';
    return false;
  }

  // The stack is gone from the store, so its boot-drive shelf copy goes
  // with it (PLAN_103) — a shelf that quietly kept it would be a
  // resurrection waiting to happen, and this is what the archive above
  // exists for already. Nothing here can undo the archive that just
  // succeeded, so this only ever removes; it never reports a failure back.
  staxx_boot_remove_stack($name);

  // Its boot-start lines go too: a line for a container that will never exist
  // again is skipped by rc.docker without a word and left behind for good.
  if ($bootPlan['names']) {
    $bootErr = '';
    if (!staxx_autostart_remove_names($bootPlan['names'], $bootErr)) {
      $note = trim($note.' Its lines on Unraid\'s boot list could not be removed: '.$bootErr);
    }
  }

  staxx_scan_stacks_reset(); // the stack's directory is gone; see the function's own comment
  $archive = $final;

  // PLAN_181 Part B (decision 2, 2026-09-25) — the roll-back copies this
  // stack's own history held, now that it is the one thing that could ever
  // need them. staxx_archive_removable_images() re-checks against every
  // OTHER current stack's keep-set and against what is actually running, so
  // an image a sibling stack still names or still keeps for its own
  // roll-back is never touched. A removal failure here must never fail the
  // archive that already succeeded — it is reported in $note, appended to
  // whatever the "down" step above already put there, never returned as an
  // error. function_exists() guards the same way as the pairs read above.
  if ($historyPairs && function_exists('staxx_archive_removable_images')) {
    $rows = staxx_archive_removable_images($historyPairs, $name);
    if ($rows) {
      ob_start();
      staxx_images_do_remove($rows); // never docker rmi -f — see that function
      $log = (string)ob_get_clean();

      $removed = 0;
      if (preg_match('/^Removed (\d+) image/m', $log, $m)) $removed = (int)$m[1];
      $stayed = [];
      foreach (explode("\n", $log) as $line) {
        if (strncmp($line, 'Kept ', 5) === 0) $stayed[] = trim(substr($line, 5));
      }

      $imagesNote = '';
      if ($removed > 0) {
        $bytes = 0;
        foreach ($rows as $row) $bytes += (int)$row['size'];
        $imagesNote = 'Its saved earlier versions ('.$removed.' image'.($removed === 1 ? '' : 's')
                    . ', '.staxx_images_human_bytes($bytes).') were removed too.';
      }
      if ($stayed) {
        $imagesNote .= ($imagesNote !== '' ? ' ' : '')
          . (count($stayed) === 1 ? 'One saved version could not be removed: ' : count($stayed).' saved versions could not be removed: ')
          . implode('; ', $stayed);
      }
      if ($imagesNote !== '') $note = trim($note.' '.$imagesNote);
    }
  }

  return true;
}

/**
 * What is in the archive folder, newest first, for the settings panel.
 * Only the finished zips — a ".tmp-" one is still being written. A missing
 * folder is not an error here: it just means nothing has been archived yet.
 *
 * @return array<int, array{name:string, size:int, mtime:int}>
 */
function staxx_archive_list(): array {
  $root = staxx_archive_root();
  if (!is_dir($root)) return [];

  $out = [];
  foreach ((array)@scandir($root) as $name) {
    if ($name === '.' || $name === '..') continue;
    if (!str_ends_with($name, '.zip')) continue;
    $path = $root.'/'.$name;
    if (!is_file($path)) continue;
    $st = @stat($path) ?: [];
    $out[] = [
      'name'  => $name,
      'size'  => (int)($st['size'] ?? 0),
      'mtime' => (int)($st['mtime'] ?? 0),
    ];
  }

  usort($out, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
  return array_slice($out, 0, 100);
}

/**
 * Remove a directory tree. The most destructive code in the plugin, so every
 * step is guarded rather than trusted.
 *
 * $root is fixed for the whole walk — it is always the top of the tree being
 * deleted, never the current recursion's own directory — and every path
 * visited must resolve inside it. That is what stops a path from walking
 * this out of the stack folder.
 *
 * A link is dealt with BEFORE anything resolves the path, and is unlinked
 * rather than entered. Two separate reasons, both learned the hard way:
 *
 * - is_dir() follows a symlink, so testing that first would walk straight
 *   through a link inside the stack folder pointing at, say, /mnt/user, and
 *   delete a real share.
 * - realpath() follows one too, and a link's target is outside $root by
 *   definition — so resolving first turned "remove this link" into "refuse,
 *   that is outside the tree", and one link anywhere made the whole delete
 *   fail with nothing removed.
 *
 * Nothing below the link check can be reached by a link, which is also what
 * makes the containment test sound: every path realpath() sees here is a real
 * directory or file whose ancestors have each already been checked.
 */
function staxx_rmtree(string $path, string $root): bool {
  if (is_link($path)) return @unlink($path);

  $real = @realpath($path);
  if ($real === false) return false;
  if ($real !== $root && strpos($real, $root.'/') !== 0) return false;

  if (is_dir($real)) {
    foreach ((array)@scandir($real) as $entry) {
      if ($entry === '.' || $entry === '..') continue;
      if (!staxx_rmtree($real.'/'.$entry, $root)) return false;
    }
    return @rmdir($real);
  }

  return @unlink($real);
}

/* ----------------------------------------------------------- review lock --
 *
 * An imported stack (phase 2 of the importer) can share its identity with
 * containers somebody else already runs, so it is held "locked pending
 * review" until a human says otherwise: every run verb refused, and delete
 * removes only the folder rather than tearing down containers that might not
 * even be ours. The lock is a plain file in the stack's own folder rather
 * than an entry in settings, so it survives a rename or a folder move for
 * free and doubles as the note explaining the import to whoever opens it.
 */

// The review-lock file's name, sitting beside the compose file it guards.
define('STAXX_REVIEW_FILE', 'NEEDS-REVIEW.md');

/**
 * The review-lock file actually present in $dir, by its real name on disk, or
 * '' when there is none.
 *
 * Matched case-insensitively and the real name returned: the default stack
 * root is the flash drive, which is vfat and does not distinguish case, while
 * an appdata root does. A caller that goes on to delete this file needs the
 * name the filesystem actually holds, not the one we would have written.
 */
function staxx_review_file(string $dir): string {
  // Per-directory, for the render loop that asks this once per stack row and
  // once per container row — a scandir() each time on a 64-stack server adds
  // up. Safe to keep for the whole request: nothing that moves or removes
  // this file re-checks it afterwards in the same request (see
  // staxx_scan_stacks_reset()'s comment for why that pattern holds here).
  static $cache = [];
  if (array_key_exists($dir, $cache)) return $cache[$dir];

  $found = '';
  foreach ((array)@scandir($dir) as $entry) {
    if (strcasecmp($entry, STAXX_REVIEW_FILE) === 0 && is_file($dir.'/'.$entry)) {
      $found = $entry;
      break;
    }
  }
  return $cache[$dir] = $found;
}

/**
 * Is this stack still waiting to be reviewed after an import?
 *
 * Fails safe: an invalid path never resolves to a directory scandir() can
 * read, so this returns false rather than throwing — there is no path where
 * a locked stack quietly reads as unlocked, but there also isn't one where a
 * bad name reads as locked.
 */
function staxx_review_locked(string $rel): bool {
  if (!staxx_valid_path($rel)) return false;
  return staxx_review_file(staxx_stack_dir($rel)) !== '';
}

/**
 * The rel of the new stack this one was retired into by a merge (PLAN_155),
 * or '' when it was not. A merge locks its sources with the very same
 * NEEDS-REVIEW.md file an import uses, so staxx_review_locked() reads TRUE
 * for a retired stack too — every refusal built on that check must ask this
 * FIRST, since the merge mark is the true reason and "imported and not
 * reviewed" would be the wrong story to tell about a stack that was never
 * imported at all.
 */
function staxx_retired_into(string $rel): string {
  $mark = staxx_record_merged_into($rel);
  return (string)($mark['host'] ?? '');
}

/* ------------------------------------------------------------ handover ----
 *
 * An imported stack can ask for a container name an existing, hand-made
 * Unraid container already holds — that is exactly what the review lock is
 * there to catch. The handover is the way through it: switch the old
 * container off, rename it aside, bring the stack up under the original
 * name, and wait for a human to say whether it actually worked before the
 * old one is thrown away. See PLAN_42.
 *
 * Every stage is a rename, so every stage has an exact opposite — that is
 * what makes the undo real rather than best-effort. Nothing here ever
 * invents a name: the set-aside name is worked out on the server from a name
 * Docker already accepts, so there is no free text anywhere in what reaches
 * the shell.
 */

// The handover's own note, sitting beside the compose file the same way
// STAXX_REVIEW_FILE does. Present means a handover is waiting to be
// confirmed.
define('STAXX_HANDOVER_FILE', 'HANDOVER.md');

/* PLAN_165 — a taken-over container stays taken over.
 *
 * Both Unraid's own Auto Update Applications and Appdata Backup rebuild a
 * container by name from a template still sitting in templates-user/, with
 * no idea that StaXX's own container has taken that name over. A handover
 * has to take the template out of their reach, not just switch the old
 * container off, or the very next 05:00 update job puts it straight back.
 * See the plan for what was measured on Adrian's box.
 *
 * Both paths below are overridable by env the same way STAXX_AUTOSTART_FILE
 * is (see Autostart.php) — a test box has no /boot and no ca.update.
 * applications plugin, so tests/server/ points these at plain files under
 * /tmp instead.
 */
$staxx_unraid_templates_env = getenv('STAXX_UNRAID_TEMPLATES_DIR');
define('STAXX_UNRAID_TEMPLATES_DIR', ($staxx_unraid_templates_env !== false && $staxx_unraid_templates_env !== '')
  ? $staxx_unraid_templates_env
  : '/boot/config/plugins/dockerMan/templates-user');

$staxx_autoupdate_env = getenv('STAXX_AUTOUPDATE_FILE');
define('STAXX_AUTOUPDATE_FILE', ($staxx_autoupdate_env !== false && $staxx_autoupdate_env !== '')
  ? $staxx_autoupdate_env
  : '/boot/config/plugins/ca.update.applications/DockerUpdateSettings.json');

/* PLAN_211 — the Compose Manager add-on's settings folder and the folder its
 * plugin code lives in. The add-on counts as uninstalled when neither its
 * .plg (beside the settings folder) nor the plugin folder exists. Both are
 * overridable by env so tests/server/leftovers.php can point them at /tmp. */
$staxx_cm_env = getenv('STAXX_COMPOSE_MANAGER_DIR');
define('STAXX_COMPOSE_MANAGER_DIR', ($staxx_cm_env !== false && $staxx_cm_env !== '')
  ? $staxx_cm_env
  : '/boot/config/plugins/compose.manager');

$staxx_cm_plugin_env = getenv('STAXX_COMPOSE_MANAGER_PLUGIN_DIR');
define('STAXX_COMPOSE_MANAGER_PLUGIN_DIR', ($staxx_cm_plugin_env !== false && $staxx_cm_plugin_env !== '')
  ? $staxx_cm_plugin_env
  : '/usr/local/emhttp/plugins/compose.manager');

/** Where a held template lives once a handover or the §5 sweep has moved it
 * out of Unraid's reach — beside icons/ and updates.json, not a constant
 * because it depends on the store root, which is only known at runtime. */
function staxx_held_templates_dir(): string {
  return staxx_config_root().'/unraid-templates';
}

/**
 * The Unraid template(s) in STAXX_UNRAID_TEMPLATES_DIR whose <Name> equals
 * $containerName exactly (case-sensitive) — the same match Unraid's own
 * DockerTemplates::getUserTemplate() makes, which is what both Auto Update
 * and Appdata Backup's update_container go through to rebuild a container.
 * 'path' is only ever set when there is exactly one match; moving one of two
 * templates that both claim a name would be guessing which app it belongs
 * to, so the caller is left to decide what "at risk" means when count > 1.
 *
 * @return array{path:string, count:int}
 */
function staxx_unraid_template_for(string $containerName): array {
  $dir = STAXX_UNRAID_TEMPLATES_DIR;
  if (!is_dir($dir)) return ['path' => '', 'count' => 0];

  $matches = [];
  foreach (staxx_unraid_template_xml($dir) as $path => $xml) {
    if (trim((string)($xml->Name ?? '')) === $containerName) $matches[] = $path;
  }

  return ['path' => count($matches) === 1 ? $matches[0] : '', 'count' => count($matches)];
}

/**
 * STAXX_AUTOUPDATE_FILE decoded, or null if it exists but will not parse as
 * JSON — the "leave it untouched" case both staxx_autoupdate_entry_remove()
 * and the §5 sweep have to tell apart from "nothing to remove". A missing
 * file is not an error: nothing is on Auto Update's list at all, which reads
 * identically to an empty one.
 */
function staxx_autoupdate_read(): ?array {
  if (!is_file(STAXX_AUTOUPDATE_FILE)) return ['containers' => []];
  $raw = @file_get_contents(STAXX_AUTOUPDATE_FILE);
  if ($raw === false || trim($raw) === '') return ['containers' => []];
  $data = json_decode($raw, true);
  if (!is_array($data)) return null;
  if (!isset($data['containers']) || !is_array($data['containers'])) $data['containers'] = [];
  return $data;
}

/** Write $data back to STAXX_AUTOUPDATE_FILE, atomically — same write-to-
 * temp-then-rename shape staxx_autostart_store() already uses. */
function staxx_autoupdate_write(array $data): bool {
  $dir = dirname(STAXX_AUTOUPDATE_FILE);
  if (!is_dir($dir)) return false;
  $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
  if ($json === false) return false;

  return staxx_atomic_write(STAXX_AUTOUPDATE_FILE, $json);
}

/**
 * Remove containers[$name] from Auto Update Applications' own settings file,
 * so the next 05:00 job never considers rebuilding it. Returns the removed
 * object (kept verbatim so a later restore is exact), or null when there was
 * nothing to remove — either the file is absent, the key is absent (neither
 * an error: the plugin may not be installed, or this container was never on
 * the list), or the file exists but will not parse, which is left untouched
 * on purpose rather than risking a rewrite of something StaXX cannot read.
 * $unreadable, when passed, is set true only in that last case, so a caller
 * can tell "nothing to do" apart from "could not check" without a second
 * read of the file.
 */
function staxx_autoupdate_entry_remove(string $name, ?bool &$unreadable = null): ?array {
  $unreadable = false;
  $data = staxx_autoupdate_read();
  if ($data === null) { $unreadable = true; return null; }
  if (!isset($data['containers'][$name])) return null;

  $entry = $data['containers'][$name];
  unset($data['containers'][$name]);
  staxx_autoupdate_write($data);
  return is_array($entry) ? $entry : null;
}

/** Put $entry back under containers[$name] — the exact undo of the function
 * above, for "It does not" and nothing else. */
function staxx_autoupdate_entry_restore(string $name, array $entry): bool {
  $data = staxx_autoupdate_read();
  if ($data === null) return false;
  $data['containers'][$name] = $entry;
  return staxx_autoupdate_write($data);
}

/**
 * PLAN_165 §1: for each handover target, move its Unraid template out of
 * Unraid's reach and drop it off the Auto Update Applications list. $targets
 * only ever reads 'original' — the same shape staxx_start_handover() already
 * builds its $setasides array in, so nothing is remapped at the call site.
 *
 * Returns the per-target 'unraid' record staxx_handover_write() writes one
 * line of each, in the same order as $targets — or false the moment a
 * template move itself fails. That is a hard abort: the caller checks this
 * before writing anything else, so a failed move never leaves the handover
 * half-started. $notes collects the two human sentences from the plan's
 * "The messages" section, for staxx_handover_write() to fold into the note's
 * prose; nothing here writes to that file directly.
 *
 * @param array<int,array{original:string}> $targets
 * @param string[] $notes
 * @return array<int,array{template:string,held:string,autoupdate:?array}>|false
 */
function staxx_handover_unraid_hold(array $targets, array &$notes) {
  $records = [];
  foreach ($targets as $t) {
    $name = $t['original'];
    $found = staxx_unraid_template_for($name);

    $template = '';
    $held     = '';

    if ($found['count'] > 1) {
      $notes[] = 'Two Unraid templates both claim the name "'.$name.'", so neither was '
               . "moved; Unraid's own tools may still rebuild the old container. Check "
               . 'them under Docker → Add Container.';
    } elseif ($found['count'] === 1) {
      $dir = staxx_held_templates_dir();
      if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) return false;

      $dest = $dir.'/'.basename($found['path']);
      if (!@rename($found['path'], $dest)) return false;
      // The folder just changed under a name a later scan in this same
      // request must not still see — staxx_unraid_templates_at_risk() runs
      // straight after a handover, in the same review-note build.
      staxx_unraid_template_xml('', true);

      $template = $found['path'];
      $held     = $dest;
    }

    $unreadable = false;
    $autoupdate = staxx_autoupdate_entry_remove($name, $unreadable);
    if ($unreadable) {
      $notes[] = 'The Auto Update Applications settings file could not be read, so '
               . '"'.$name.'" may still be on its update list.';
    }

    $records[] = ['template' => $template, 'held' => $held, 'autoupdate' => $autoupdate];
  }
  return $records;
}

/**
 * PLAN_165 §3's "It does not" put-back for one target's 'unraid' record:
 * move its template back to where Unraid expects it, and put its Auto
 * Update entry back exactly as it was. Neither failing here fails the
 * handover — the worst either does is leave the held copy in place, which
 * is exactly where it already was doing no harm, and say so.
 *
 * @param array{template:string,held:string,autoupdate:?array} $unraid
 * @return string[] sentences for the review note
 */
function staxx_handover_unraid_release(array $unraid): array {
  $sentences = [];

  $template = (string)($unraid['template'] ?? '');
  $held     = (string)($unraid['held'] ?? '');
  if ($template !== '' && $held !== '' && is_file($held)) {
    if (is_file($template)) {
      // Something else has appeared at the old path in the meantime — never
      // overwrite it; the held copy is still safe where it is.
      $sentences[] = 'Its Unraid template is still in StaXX\'s own folder, because '
                   . 'another file has appeared at its old location since.';
    } elseif (@rename($held, $template)) {
      // Put back into the folder every scanner reads — a later scan in this
      // same request must see it there again.
      staxx_unraid_template_xml('', true);
      $sentences[] = 'Its Unraid template is back where it was.';
    } else {
      $sentences[] = 'Its Unraid template could not be moved back, and is still in '
                   . 'StaXX\'s own folder.';
    }
  }

  $autoupdate = $unraid['autoupdate'] ?? null;
  if (is_array($autoupdate)) {
    $name = (string)($autoupdate['name'] ?? '');
    if ($name !== '' && staxx_autoupdate_entry_restore($name, $autoupdate)) {
      $sentences[] = 'It is back on Auto Update Applications\' list.';
    }
  }

  return $sentences;
}

/**
 * PLAN_165 §3/§4: which of $targets' names are currently held by a
 * container that is not this stack's own — missing entirely, or belonging
 * to no project, or to a different one. Shared by staxx_finish_handover()'s
 * refusal (something rebuilt the container while the question was open) and
 * the handover-check reply's own warning shown before an answer is even
 * given, so the two can never disagree about what counts as "foreign".
 *
 * $targets accepts whichever shape a caller already has in hand: a plain
 * name, a staxx_handover_targets() row ('name'), or a stored handover
 * target ('original').
 *
 * @param array<int, string|array{name?:string, original?:string}> $targets
 * @param array<string,array{running:bool,project:string}>|null $containers
 * @return string[]
 */
function staxx_handover_foreign(string $rel, array $targets, ?array $containers = null): array {
  if (!staxx_valid_path($rel)) return [];
  $project = staxx_project_name(staxx_path_leaf($rel));
  if ($containers === null) $containers = staxx_docker_container_names();

  $foreign = [];
  foreach ($targets as $t) {
    $name = is_array($t) ? (string)($t['name'] ?? $t['original'] ?? '') : (string)$t;
    if ($name === '') continue;
    $held = $containers[$name] ?? null;
    if ($held === null || ($held['project'] ?? '') !== $project) $foreign[] = $name;
  }
  return $foreign;
}

/**
 * PLAN_166 §1/§2 — is the container currently holding one of this stack's
 * names (staxx_handover_foreign() found it foreign) actually running the
 * stack's own configuration? Almost always this is an Unraid rebuild —
 * Auto Update or Appdata Backup running `update_container` from a template
 * a handover begun before PLAN_165 could not yet move out of reach — and
 * asking whether it is *identical* is what lets staxx_finish_handover()
 * clear it away and carry on rather than always sending the reader to
 * Unraid's Docker page.
 *
 * Reuses staxx_pending_diff() (Pending.php) — the restart-pending panel's
 * own field-by-field comparison — so this and that panel can never disagree
 * about what "the same" means. Depends on Pending.php and CrossLinks.php
 * being loaded, the same one-directional relationship those two files
 * already have with this one (they require Stacks.php; it does not require
 * them back) — every real caller reaches this only through action.php,
 * which requires all three before dispatching.
 *
 * Fails closed throughout: a name no service claims is simply not this
 * stack's business ('known' => false); anything that could not actually be
 * read compares as different ('same' => false, 'unreadable' => true) —
 * "I could not tell" must never be read as "they match".
 *
 * PLAN_166 §3a — three dates ride along, purely informational: when the
 * container was built, when the stack's file last changed, and when the
 * Unraid template it may have been rebuilt from was last edited (only when
 * a handover under PLAN_165 §1 moved one aside for this target). None of
 * them is compared or decides anything here — recency never picks a side —
 * they are only ever shown, by the caller, next to what actually differs.
 * Each is 0 when it cannot be read.
 *
 * @return array{known:bool, same:bool, diff:array, service:string,
 *               unreadable:bool, builtAt:int, fileAt:int, templateAt:int}
 */
function staxx_intruder_compare(string $rel, string $containerName): array {
  $dates = ['builtAt' => 0, 'fileAt' => 0, 'templateAt' => 0];
  $miss  = ['known' => false, 'same' => false, 'diff' => [], 'service' => '', 'unreadable' => false] + $dates;
  if (!staxx_valid_path($rel)) return $miss;

  $dir  = staxx_stack_dir($rel);
  $file = staxx_find_compose_file($dir);
  if ($file === '') return $miss;

  $service = null;
  foreach (staxx_handover_targets($rel) as $t) {
    if ($t['name'] === $containerName) { $service = $t['service']; break; }
  }
  if ($service === null) return $miss;   // nothing in this stack claims that name

  // The file side and the template side are read up front — neither depends
  // on Docker answering, so a container that has stopped answering still
  // gets as much of the picture as can be had.
  $dates['fileAt']     = staxx_intruder_file_at($rel, $file);
  $dates['templateAt'] = staxx_intruder_template_at($dir, $containerName);

  $unreadable = ['known' => true, 'same' => false, 'diff' => [], 'service' => $service, 'unreadable' => true] + $dates;

  $id = staxx_docker_container_names()[$containerName]['id'] ?? '';
  if ($id === '') return $unreadable;   // Docker no longer knows the name at all

  $live = staxx_pending_inspect_container($id);
  if ($live === null) return $unreadable;   // docker inspect did not answer
  $dates['builtAt'] = $live['created'];
  $unreadable['builtAt'] = $dates['builtAt'];

  $yaml = staxx_crosslinks_config_yaml($file);
  if ($yaml === '') return $unreadable;   // compose unavailable, or the file no longer resolves

  $fileSvc = staxx_pending_parse_file($yaml, $dir)[$service] ?? null;
  if ($fileSvc === null) return $unreadable;

  $diff = staxx_pending_diff($live, $fileSvc);

  return [
    'known'      => true,
    'same'       => staxx_pending_diff_empty($diff),
    'diff'       => $diff,
    'service'    => $service,
    'unreadable' => false,
  ] + $dates;
}

/**
 * PLAN_166 §3a — when the stack's file last changed: the newest 'at' this
 * stack's version record carries, or the compose file's own mtime when
 * there is no record (never captured, or the file is unreadable). 0 when
 * neither is available.
 */
function staxx_intruder_file_at(string $rel, string $file): int {
  $versions = staxx_record_read($rel)['versions'] ?? [];
  $ats = array_column($versions, 'at');
  if ($ats) return (int)max($ats);
  $mtime = @filemtime($file);
  return $mtime !== false ? (int)$mtime : 0;
}

/**
 * PLAN_166 §3a — when Unraid's own template was last edited, for a target
 * whose handover moved one aside under PLAN_165 §1 ('held' in the note's
 * 'unraid' record). 0 when there is no active handover, no such target, no
 * template was moved, or the held file is no longer there.
 */
function staxx_intruder_template_at(string $dir, string $containerName): int {
  $state = staxx_handover_read($dir);
  if ($state === null) return 0;
  foreach ($state['targets'] as $t) {
    if ($t['original'] !== $containerName) continue;
    $held = $t['unraid']['held'] ?? '';
    if ($held === '') return 0;
    $mtime = @filemtime($held);
    return $mtime !== false ? (int)$mtime : 0;
  }
  return 0;
}

/**
 * Every container Docker knows about, by name — including ones with no
 * compose label at all. staxx_container_index() deliberately drops those,
 * which is exactly what a template's own container has, so this reads the
 * full, unfiltered scan too, off the same shared `docker ps -a` as the index
 * and staxx_containers_by_project() rather than running its own.
 * (Import.php has a near-identical one; a later pass can dedupe rather than
 * this file reaching into that one.)
 *
 * `id` (PLAN_166) rides along free — it is already a column of the one
 * `docker ps` call this is built from — so a caller needing the container's
 * id for a fresh `docker inspect` (staxx_intruder_compare()) never has to
 * shell out a second time just to look one up by name.
 *
 * @return array<string, array{id:string, running:bool, project:string}>
 */
function staxx_docker_container_names(): array {
  static $byName = null;
  if ($byName !== null) return $byName;

  $byName = [];
  foreach (staxx_docker_ps_raw() as $r) {
    if ($r['name'] === '') continue;
    $byName[$r['name']] = ['id' => $r['id'], 'running' => $r['state'] === 'running', 'project' => $r['project']];
  }
  return $byName;
}

/**
 * Which of this stack's own container names something on this server
 * actually answers to today. A service with no container_name cannot clash —
 * compose names it itself — so it is simply absent here, and Docker is never
 * even asked when nothing in the file could clash with anything.
 *
 * $containers is staxx_docker_container_names()'s shape, injectable so the
 * "nothing declared" path — and the matching logic once something is — can
 * be proven with no Docker in the room; every real caller leaves it at null
 * and gets the live list.
 *
 * @param array<string,array{running:bool,project:string}>|null $containers
 * @return array<int, array{service:string, name:string, running:bool}>
 */
function staxx_handover_targets(string $rel, ?array $containers = null): array {
  if (!staxx_valid_path($rel)) return [];
  $file = staxx_find_compose_file(staxx_stack_dir($rel));
  if ($file === '') return [];

  $wanted = [];
  foreach (staxx_compose_meta($file)['services'] as $service => $info) {
    $name = trim((string)($info['container_name'] ?? ''));
    if ($name !== '') $wanted[$service] = $name;
  }
  if (!$wanted) return [];

  if ($containers === null) $containers = staxx_docker_container_names();

  $targets = [];
  foreach ($wanted as $service => $name) {
    if (!isset($containers[$name])) continue;
    $targets[] = [
      'service' => $service,
      'name'    => $name,
      'running' => (bool)($containers[$name]['running'] ?? false),
    ];
  }
  return $targets;
}

/**
 * Which of this stack's handover targets a handover will actually accept —
 * the subset of staxx_handover_targets() whose container carries no
 * `com.docker.compose.project` label. Three callers need this exact question
 * answered (whether a takeover is on offer, and whether starting the stack
 * normally would collide with a template's own container) and must not drift
 * from what staxx_start_handover() itself allows further down. Both reads
 * behind it are statically cached, so this costs array lookups and no extra
 * shelling out.
 *
 * @return array<int, array{service:string, name:string, running:bool}>
 */
function staxx_foreign_holders(string $rel): array {
  $containers = staxx_docker_container_names();
  return array_values(array_filter(
    staxx_handover_targets($rel, $containers),
    fn($t) => ($containers[$t['name']]['project'] ?? '') === ''
  ));
}

/**
 * The name the old container is set aside under — worked out here, never
 * sent from the browser, so there is no free text anywhere in what reaches
 * the shell. Appending a fixed, safe suffix to a name Docker already
 * accepted keeps the result inside Docker's own naming rule automatically;
 * nothing here needs to re-validate the character set.
 *
 * $taken is every name already in use — staxx_docker_container_names()'s
 * keys — passed in rather than fetched here so the collision walk to "-2",
 * "-3" and so on can be tested with no Docker in the room.
 *
 * @param string[] $taken
 */
function staxx_handover_setaside_name(string $original, array $taken): string {
  $candidate = $original.'-before-staxx';
  if (!in_array($candidate, $taken, true)) return $candidate;

  // Bounded rather than open-ended: at most one collision per name already
  // taken, plus a little slack, so this cannot spin forever against a
  // pathological $taken. A random suffix past that bound still guarantees
  // termination and is astronomically unlikely to collide itself.
  $limit = count($taken) + 8;
  for ($n = 2; $n <= $limit; $n++) {
    $try = $candidate.'-'.$n;
    if (!in_array($try, $taken, true)) return $try;
  }
  return $candidate.'-'.bin2hex(random_bytes(4));
}

/**
 * Whether $name is a set-aside copy the function above would have made —
 * kept beside the name-maker so the naming rule and the recognising rule
 * cannot drift apart from each other.
 */
function staxx_handover_is_setaside(string $name): bool {
  return (bool)preg_match('/-before-staxx(-\d+)?$/', $name);
}

/**
 * The restart policy Docker holds for $original right now, read fresh at
 * handover time so either undo path can put it back exactly rather than
 * guessing. An empty or failed read records 'no' — what Docker itself treats
 * a missing policy as — since a hand-made container carrying 'always' is
 * the one case this exists to close: left alone, it would restart itself the
 * next time the daemon starts, straight into a port clash with the stack
 * that took its name over (PLAN_159 §2).
 */
function staxx_handover_restart_policy(string $original): string {
  $docker = escapeshellarg(staxx_docker_bin());
  $format = escapeshellarg('{{.HostConfig.RestartPolicy.Name}}');
  $policy = trim(staxx_sh($docker.' inspect --format '.$format.' '.escapeshellarg($original), 10));
  return $policy !== '' ? $policy : 'no';
}

/** The handover state file actually present in $dir, by its real name, or ''. */
function staxx_handover_file(string $dir): string {
  // Same per-directory memoisation and the same reasoning as
  // staxx_review_file() just above.
  static $cache = [];
  if (array_key_exists($dir, $cache)) return $cache[$dir];

  $found = '';
  foreach ((array)@scandir($dir) as $entry) {
    if (strcasecmp($entry, STAXX_HANDOVER_FILE) === 0 && is_file($dir.'/'.$entry)) {
      $found = $entry;
      break;
    }
  }
  return $cache[$dir] = $found;
}

/** Is a handover on this stack waiting to be confirmed right now? */
function staxx_handover_active(string $rel): bool {
  if (!staxx_valid_path($rel)) return false;
  return staxx_handover_file(staxx_stack_dir($rel)) !== '';
}

/**
 * Write the handover state file: prose for whoever opens it, then a short
 * list of Key-N: value lines a tiny reader parses back — the same trick the
 * review note uses. One target's original name, the name it was set aside
 * under, whether it had been running and its restart policy form a numbered
 * group, so more than one clashing service is represented as plainly as one.
 *
 * 'restart' defaults to 'no' when a caller omits it — every real caller
 * supplies it, but the fixtures in tests/server/handover.php predate this
 * field and this keeps them writing a valid file rather than a PHP notice.
 *
 * 'unraid', when present on a target, is PLAN_165 §2's record of what §1
 * moved out of Unraid's reach — written as one JSON object on its own
 * "Unraid-N:" line, mirrored by staxx_handover_read() below. $notes carries
 * the two human sentences staxx_handover_unraid_hold() may have collected
 * (two templates sharing a name; an unreadable Auto Update file); a note
 * written before this plan simply has none of either and reads exactly as
 * it always did.
 *
 * @param array<int,array{original:string,setaside:string,wasRunning:bool,restart?:string,unraid?:array}> $targets
 * @param string[] $notes
 */
function staxx_handover_write(string $dir, array $targets, string $when, array $notes = []): bool {
  $names = implode(' and ', array_map(fn($t) => '"'.$t['original'].'"', $targets));

  $anyMoved = false;
  foreach ($targets as $t) {
    if (!empty($t['unraid']['template'])) { $anyMoved = true; break; }
  }

  $body = "# Handover in progress\n\n"
        . "This stack is now running in place of $names. The old container has "
        . "been switched off and set aside under a new name — nothing has been "
        . "deleted.";
  if ($anyMoved) {
    $body .= " Its Unraid template has been moved into StaXX's own folder so "
           . "nothing on this server can rebuild the old container while you decide.";
  }
  foreach ($notes as $note) $body .= ' '.$note;
  $body .= "\n\n"
        . "Check that the app works, then answer the question on the stack's "
        . "row:\n\n"
        . "- **It works** — the old container is cleared away for good.\n"
        . "- **It does not** — everything goes back exactly as it was, running "
        . "again, within seconds.\n\n---\n";

  foreach ($targets as $i => $t) {
    $n = $i + 1;
    $body .= "Original-$n: {$t['original']}\n";
    $body .= "SetAside-$n: {$t['setaside']}\n";
    $body .= 'WasRunning-'.$n.': '.($t['wasRunning'] ? 'yes' : 'no')."\n";
    $body .= 'Restart-'.$n.': '.($t['restart'] ?? 'no')."\n";
    if (isset($t['unraid'])) {
      $body .= 'Unraid-'.$n.': '.json_encode($t['unraid'], JSON_UNESCAPED_SLASHES)."\n";
    }
  }
  $body .= "When: $when\n";

  return @file_put_contents($dir.'/'.STAXX_HANDOVER_FILE, $body) !== false;
}

/**
 * Read the handover state file back into a plain array, or null if there is
 * none. One regex over the lines is enough: every field line is a bare word
 * immediately followed by ":", which none of the prose above it ever is.
 *
 * @return array{targets:array<int,array{original:string,setaside:string,wasRunning:bool,restart:string}>, when:string}|null
 */
function staxx_handover_read(string $dir): ?array {
  $name = staxx_handover_file($dir);
  if ($name === '') return null;

  $fields = [];
  foreach (explode("\n", (string)@file_get_contents($dir.'/'.$name)) as $line) {
    if (preg_match('/^([A-Za-z]+)(?:-(\d+))?:\s*(.*)$/', trim($line), $m)) {
      $idx = $m[2] !== '' ? (int)$m[2] : 0;
      $fields[$m[1]][$idx] = trim($m[3]);
    }
  }

  $originals = $fields['Original'] ?? [];
  ksort($originals);

  $targets = [];
  foreach ($originals as $idx => $original) {
    // Absent on a file written before PLAN_165 §2 — read as null, meaning
    // "nothing to put back", which is true for it: nothing was moved.
    $unraid    = null;
    $unraidRaw = $fields['Unraid'][$idx] ?? null;
    if ($unraidRaw !== null) {
      $decoded = json_decode($unraidRaw, true);
      if (is_array($decoded)) {
        $unraid = [
          'template'   => (string)($decoded['template'] ?? ''),
          'held'       => (string)($decoded['held'] ?? ''),
          'autoupdate' => is_array($decoded['autoupdate'] ?? null) ? $decoded['autoupdate'] : null,
        ];
      }
    }

    $targets[] = [
      'original'   => $original,
      'setaside'   => $fields['SetAside'][$idx] ?? '',
      'wasRunning' => ($fields['WasRunning'][$idx] ?? '') === 'yes',
      // Absent on a file written before PLAN_159 §2 — 'no' is what Docker
      // itself treats a missing policy as, so an old file reads exactly as
      // it always behaved rather than as a policy it never actually had.
      'restart'    => $fields['Restart'][$idx] ?? 'no',
      'unraid'     => $unraid,
    ];
  }

  return ['targets' => $targets, 'when' => $fields['When'][0] ?? ''];
}

/**
 * Which of a pending handover's set-aside containers are running again right
 * now — a hand start from the Docker page, or an appdata-backup "start what
 * I stopped" that ran across the rename, can both do that without StaXX ever
 * being asked (PLAN_159 §2). Shared by the archive refusal below and the
 * "does it work?" dialog's own check (action.php's handover-check), so the
 * two can never disagree about what is actually running. $psRows is
 * staxx_docker_ps_raw()'s own shape, injectable so this can be tested with
 * no Docker in the room.
 *
 * @param array<int,array{name:string,state:string}>|null $psRows
 * @return string[] the set-aside names (not the originals) found running
 */
function staxx_handover_running_again(string $dir, ?array $psRows = null): array {
  $state = staxx_handover_read($dir);
  if ($state === null) return [];

  if ($psRows === null) $psRows = staxx_docker_ps_raw();

  $running = [];
  foreach ($state['targets'] as $t) {
    foreach ($psRows as $row) {
      if (($row['name'] ?? '') === $t['setaside'] && ($row['state'] ?? '') === 'running') {
        $running[] = $t['setaside'];
        break;
      }
    }
  }
  return $running;
}

/**
 * The sentence shown while a handover is waiting for its answer, extended
 * (PLAN_159 §2) with one sentence per set-aside staxx_handover_running_again()
 * finds running. $psRows is passed straight through to it, injectable for
 * the same reason.
 *
 * @param array<int,array{name:string,state:string}>|null $psRows
 */
function staxx_handover_pending_notice(string $dir, ?array $psRows = null): string {
  $base = 'This stack has just taken over from another container, and that '
        . 'container is set aside waiting for you to say whether the new one '
        . 'works. Answer that first — nothing can be removed until it is '
        . 'either cleared away or put back.';

  foreach (staxx_handover_running_again($dir, $psRows) as $name) {
    $base .= ' The old container "'.$name.'" is running again beside the new '
           . 'stack; switch it off from the Docker page before answering, or the two '
           . 'will fight over the same ports.';
  }

  return $base;
}

/**
 * Build (but do not run) the shell script one handover executes.
 *
 * Kept apart from staxx_start_handover() so its exact text can be asserted
 * on with no Docker anywhere near the test — see tests/server/handover.php.
 * Every name goes through escapeshellarg(), including inside undo() and
 * fail(), on the assumption that whatever reaches here might be hostile even
 * though every real caller only ever hands it a name Docker itself reported.
 *
 * @param string[] $files main compose file, plus its override if it has one —
 *                         see staxx_compose_files()
 * @param array<int,array{original:string,setaside:string,wasRunning:bool,restart:string}> $targets
 */
function staxx_handover_script(
  string $composeCmd, array $files, string $dir, array $targets,
  string $heldReviewPath, string $reviewPath, string $stateFilePath
): string {
  $docker    = escapeshellarg(staxx_docker_bin());
  $fileArgs  = staxx_compose_file_args($files);

  // Every stage below is a rename, so undo is simply every stage reversed —
  // it attempts every reversal regardless of how far the run got, and
  // ignores anything that has nothing to reverse. That is what lets it run
  // safely no matter which step actually failed.
  $undo = ['undo() {'];
  // The exact opposite of the `up -d` below, and it has to come FIRST. A start
  // that fails partway can still have created some of this stack's containers,
  // and those hold the ports and the fixed address the old container needs —
  // so renaming it back and starting it without clearing them first fails on
  // whichever of ours got there. `down` is a no-op when nothing came up.
  $undo[] = '  cd '.escapeshellarg($dir).' 2>/dev/null && '
          . $composeCmd.' '.$fileArgs.' down 2>/dev/null || true';
  foreach ($targets as $t) {
    $orig    = escapeshellarg($t['original']);
    $aside   = escapeshellarg($t['setaside']);
    $restart = escapeshellarg($t['restart']);
    $undo[] = '  '.$docker.' rename '.$aside.' '.$orig.' 2>/dev/null || true';
    if ($t['wasRunning']) {
      // Before the start, not after — the container must come up under its
      // own recorded policy rather than the 'no' this handover set on the
      // set-aside a moment ago, or a restart racing the daemon could still
      // catch it the wrong way round.
      $undo[] = '  '.$docker.' update --restart='.$restart.' '.$orig.' 2>/dev/null || true';
      $undo[] = '  '.$docker.' start '.$orig.' 2>/dev/null || true';
    }
  }
  // Nothing to put back when there was no review note to begin with, which
  // is the common case: a handover started from an unlocked stack.
  if ($heldReviewPath !== '') {
    $undo[] = '  mv '.escapeshellarg($heldReviewPath).' '.escapeshellarg($reviewPath).' 2>/dev/null || true';
  }
  $undo[] = '  rm -f '.escapeshellarg($stateFilePath).' 2>/dev/null || true';
  $undo[] = '  echo "Nothing was changed — the stack is back exactly as it was."';
  $undo[] = '}';

  // Every step's failure goes through here: say what broke, undo everything,
  // then still print the sentinel so the page's poll ends instead of hanging
  // on a job that looks like it is still running.
  $fail = [
    'fail() {',
    '  echo "$1"',
    '  undo',
    '  echo "'.STAXX_JOB_END.' 1"',
    '  exit 1',
    '}',
  ];

  // Stop every target first, then rename every target aside, then bring the
  // stack up — see PLAN_42's "the sequence" for why this order, not
  // interleaved per-target, is what makes a partial failure's undo simple.
  $steps = [];
  foreach ($targets as $t) {
    $orig = escapeshellarg($t['original']);
    $steps[] = $docker.' stop '.$orig.' 2>&1 || fail '
             . escapeshellarg('Could not switch off '.$t['original'].'.');
  }
  foreach ($targets as $t) {
    $orig  = escapeshellarg($t['original']);
    $aside = escapeshellarg($t['setaside']);
    $steps[] = $docker.' rename '.$orig.' '.$aside.' 2>&1 || fail '
             . escapeshellarg('Could not set '.$t['original'].' aside.');
    // A set-aside must never come back on its own. The rename already
    // succeeded and the stack is about to come up, so a failure here must
    // not fail the whole handover — it only means the set-aside keeps
    // whatever policy it already had (harmless for the common template
    // case, which is already 'no').
    $steps[] = $docker.' update --restart=no '.$aside.' 2>&1 || true';
  }
  $steps[] = 'cd '.escapeshellarg($dir).' 2>&1 || fail '
           . escapeshellarg('Could not reach the stack folder.');
  $steps[] = $composeCmd.' '.$fileArgs.' up -d --remove-orphans 2>&1 || fail '
           . escapeshellarg('The stack could not be started.');
  if ($heldReviewPath !== '') {
    $steps[] = 'rm -f '.escapeshellarg($heldReviewPath).' 2>&1';
  }
  $steps[] = 'echo "Handed over. Check that the app works, then answer the question on the stack row." 2>&1';
  $steps[] = 'echo "'.STAXX_JOB_END.' 0"';

  return implode("\n", $undo)."\n\n".implode("\n", $fail)."\n\n".implode("\n", $steps)."\n";
}

/**
 * Start a handover: switch off, rename aside and start the new stack in its
 * place. Returns a job id for the existing job poller, or '' with a sentence
 * explaining the refusal — every one of these is checked before anything is
 * written, so a refusal never leaves so much as the state file behind.
 */
function staxx_start_handover(string $rel, string &$error): string {
  $error = '';

  if (!staxx_valid_path($rel)) { $error = 'Invalid stack name.'; return ''; }

  $dir = staxx_stack_dir($rel);
  if (!is_dir($dir)) { $error = 'There is no stack called "'.$rel.'".'; return ''; }

  $file = staxx_find_compose_file($dir);
  if ($file === '') { $error = 'No compose file found in this stack.'; return ''; }
  $files = staxx_compose_files($file);

  // Checked before the lock itself: starting a handover moves the review
  // note aside rather than deleting it, so a stack mid-handover no longer
  // carries the exact review-lock name — staxx_review_locked() would read it
  // as "never was locked" and give a confusing answer. The state file is
  // what actually distinguishes the two, so it is asked first.
  if (staxx_handover_active($rel)) {
    $error = 'A handover for this stack is already waiting to be confirmed. '
           . 'Answer whether it worked before starting another.';
    return '';
  }

  // The review lock is deliberately not consulted. What decides whether a
  // handover is safe is the foreign-project refusal below: only a container
  // belonging to no compose project can be taken over, which is exactly a
  // template's own. Requiring the lock on top of that would make this the
  // one way out of a state the lock itself can be cleared from, since
  // clearing it does nothing about the container holding the name.
  $cmd = staxx_compose_cmd();
  if ($cmd === '') { $error = 'Compose is not installed, so nothing can be run.'; return ''; }
  if (!staxx_docker_running()) { $error = 'The Docker service is not running.'; return ''; }

  $targets = staxx_handover_targets($rel);
  if (!$targets) {
    $error = 'Nothing on this server answers to a container name this stack asks for. '
           . 'Start the stack normally instead.';
    return '';
  }

  $containers = staxx_docker_container_names();
  foreach ($targets as $t) {
    $project = $containers[$t['name']]['project'] ?? '';
    if ($project !== '') {
      $error = 'The container "'.$t['name'].'" already belongs to another compose '
             . 'project ("'.$project.'"), so this is not a plain template container '
             . 'and a handover would be guessing. Sort that out by hand first.';
      return '';
    }
  }

  // A stack with no review note is the common case. $heldPath and
  // $reviewPath stay '' and every rename below skips itself, so the note is
  // held aside and restored only when there is one.
  $reviewName = staxx_review_file($dir);
  $heldPath   = $reviewName !== '' ? $dir.'/.'.$reviewName : '';
  $reviewPath = $reviewName !== '' ? $dir.'/'.$reviewName : '';

  $setasides = [];
  foreach ($targets as $t) {
    $setasides[] = [
      'original'   => $t['name'],
      'setaside'   => staxx_handover_setaside_name($t['name'], array_keys($containers)),
      'wasRunning' => $t['running'],
      // Recorded now, while $t['name'] is still the original container, so
      // either undo path can put it back exactly rather than assuming 'no'.
      'restart'    => staxx_handover_restart_policy($t['name']),
    ];
  }

  // PLAN_165 §1 — move each target's Unraid template out of Unraid's reach
  // and off Auto Update's list before anything else is written. A failed
  // move aborts outright: nothing has been renamed or started yet, so
  // nothing needs undoing.
  $unraidNotes = [];
  $unraidRecords = staxx_handover_unraid_hold($setasides, $unraidNotes);
  if ($unraidRecords === false) {
    $error = 'Could not set the Unraid template aside, so nothing was started.';
    return '';
  }
  foreach ($setasides as $i => &$setaside) $setaside['unraid'] = $unraidRecords[$i];
  unset($setaside);

  // Nothing has been written up to this point — every refusal above had to
  // come first, not just happen to.
  if (!staxx_handover_write($dir, $setasides, gmdate('c'), $unraidNotes)) {
    $error = 'Could not write the handover note, so nothing was started.';
    return '';
  }

  if ($reviewPath !== '' && !@rename($reviewPath, $heldPath)) {
    @unlink($dir.'/'.STAXX_HANDOVER_FILE);
    $error = 'Could not set the review note aside, so nothing was started.';
    return '';
  }

  $script = staxx_handover_script(
    $cmd, staxx_run_files($file), $dir, $setasides, $heldPath, $reviewPath, $dir.'/'.STAXX_HANDOVER_FILE
  );

  $shownFiles = implode(' ', array_map(fn($f) => '-f '.basename($f), $files));
  $shown = implode(' && ', array_merge(
    array_map(fn($t) => 'docker stop '.$t['original'], $setasides),
    array_map(fn($t) => 'docker rename '.$t['original'].' '.$t['setaside'], $setasides),
    ['compose '.$shownFiles.' up -d --remove-orphans']
  ));

  $job = staxx_spawn_job($shown, $script, $error);
  if ($job === '') {
    // Put both files back — nothing should look started when nothing was.
    if ($reviewPath !== '') @rename($heldPath, $reviewPath);
    @unlink($dir.'/'.STAXX_HANDOVER_FILE);
    return '';
  }

  return $job;
}

/**
 * Finish a handover once a human has said whether it worked. Also a job id,
 * same machinery as every other run — refuses outright if there is nothing
 * to finish.
 *
 * PLAN_166 §2 replaces PLAN_165 §3's outright refusal on a rebuilt name.
 * Something outside StaXX rebuilding one of these names while the question
 * sat open is now compared against the file (staxx_intruder_compare())
 * rather than always sent to Unraid's Docker page: an identical rebuild is
 * removed as the first step of whichever job the answer already runs, and
 * the answer carries on; a different or unreadable one still refuses,
 * unless $force says to use this stack's version anyway (the reader chose
 * that after seeing what differs, in the handover-check reply).
 */
function staxx_finish_handover(string $rel, bool $worked, string &$error, bool $force = false): string {
  $error = '';

  if (!staxx_valid_path($rel) || !staxx_handover_active($rel)) {
    $error = 'There is no handover in progress for this stack.';
    return '';
  }

  $dir   = staxx_stack_dir($rel);
  $state = staxx_handover_read($dir);
  if ($state === null || !$state['targets']) {
    $error = 'The handover record could not be read, so nothing was changed.';
    return '';
  }

  // Which of this stack's names are currently held by something that is not
  // its own — almost always an Unraid rebuild. $force skips the comparison
  // and clears every one of them away; otherwise each is checked, and any
  // that differs (or could not be read) refuses both answers rather than
  // acting on a guess.
  $foreignRemove = [];
  $foreign = staxx_handover_foreign($rel, $state['targets']);
  if ($foreign) {
    if ($force) {
      $foreignRemove = $foreign;
    } else {
      $blockers = [];
      foreach ($foreign as $fname) {
        $cmp = staxx_intruder_compare($rel, $fname);
        if (($cmp['known'] ?? false) && ($cmp['same'] ?? false)) {
          $foreignRemove[] = $fname;
        } else {
          $blockers[] = $fname;
        }
      }
      if ($blockers) {
        $verb  = count($blockers) === 1 ? 'does not' : 'do not';
        $error = staxx_watch_join_names($blockers).' '.$verb.' match this stack\'s file. '
               . 'Answer again and choose whether to use this stack\'s version.';
        return '';
      }
    }
  }

  $docker    = escapeshellarg(staxx_docker_bin());
  $stateFile = escapeshellarg($dir.'/'.STAXX_HANDOVER_FILE);

  // The intruder's removal is the first thing either job script does — it
  // is what was blocking the name, so it has to be out of the way before
  // anything below even tries to touch that name.
  $foreignSteps = array_map(fn($n) => $docker.' rm -f '.escapeshellarg($n).' 2>&1', $foreignRemove);
  $foreignShown = array_map(fn($n) => 'docker rm -f '.$n, $foreignRemove);

  if ($worked) {
    // PLAN_165 §1 already moved the template and dropped the Auto Update
    // entry; "It works" leaves both exactly where they are — the template
    // is the route back, kept rather than deleted. Only the log's own
    // success line changes, and only when a template actually moved.
    $anyHeld = false;
    foreach ($state['targets'] as $t) {
      if (!empty($t['unraid']['template'])) { $anyHeld = true; break; }
    }
    $clearedMsg = $anyHeld
      ? 'The old container has been cleared away. Its Unraid template is kept in StaXX\'s own folder.'
      : 'The old container has been cleared away.';

    $steps = $foreignSteps;
    foreach ($state['targets'] as $t) {
      $steps[] = $docker.' rm -f '.escapeshellarg($t['setaside']).' 2>&1';
    }
    $shownParts = $foreignShown;
    foreach ($state['targets'] as $t) {
      $shownParts[] = 'docker rm -f '.$t['setaside'];
    }

    // PLAN_166 §2 — an intruder rebuilt from a template took the stack's own
    // container down with it when Docker made room for it under the same
    // name, so once it is cleared away the stack itself is not running any
    // more either. Bringing it back up is the last step here — only when an
    // intruder was actually removed; without one, nothing displaced the
    // stack and this step would be a needless extra restart.
    if ($foreignRemove) {
      $upCmd  = staxx_compose_cmd();
      $upFile = staxx_find_compose_file($dir);
      if ($upCmd !== '' && $upFile !== '') {
        $upFiles = staxx_compose_files($upFile);
        $steps[] = 'cd '.escapeshellarg($dir).' 2>&1';
        $steps[] = $upCmd.' '.staxx_compose_file_args(staxx_run_files($upFile)).' up -d --remove-orphans 2>&1';
        $shownFiles = implode(' ', array_map(fn($f) => '-f '.basename($f), $upFiles));
        $shownParts[] = 'compose '.$shownFiles.' up -d --remove-orphans';
      }
    }

    // Chained with && and the exit code caught straight away, not one echo
    // per line joined by newlines — that older shape always ran every step
    // regardless of whether an earlier one failed, and "$?" at the end was
    // always the echo's own exit status, so this job reported success no
    // matter what actually happened above it.
    $chain  = implode(' && ', $steps);
    $script = $chain.'; ec=$?; '
            . 'if [ "$ec" -eq 0 ]; then rm -f '.$stateFile.' 2>&1; '
            . 'echo "'.$clearedMsg.'"; fi; '
            . 'echo "'.STAXX_JOB_END.' $ec"';

    $shown = implode(' && ', $shownParts);
  } else {
    // PLAN_165 §3 — put back what §1 took, synchronously and before the job
    // script is even built: the template and the Auto Update entry are both
    // PHP-side renames/rewrites, not shell steps, so there is nothing for
    // the script itself to undo here.
    $releaseSentences = [];
    foreach ($state['targets'] as $t) {
      if (!empty($t['unraid'])) {
        $releaseSentences = array_merge($releaseSentences, staxx_handover_unraid_release($t['unraid']));
      }
    }

    // The moment the answer is "no", the stack must stop being runnable — and
    // that cannot wait for a background job, so the note goes back
    // synchronously, in PHP, before the job that undoes the rest is even
    // launched.
    $reviewBody = "# Imported, handed over, and put back\n\n"
      . "This stack was started in place of its original container and reported "
      . "not to work, so everything was put back as it was: the original "
      . "container has its own name again and is running, and this stack is "
      . "stopped and locked.";
    foreach ($releaseSentences as $sentence) $reviewBody .= ' '.$sentence;
    $reviewBody .= "\n\n"
      . "Nothing was lost. Look at the compose file, change whatever was wrong, "
      . "then choose \"Take over and start\" from this stack's menu to try "
      . "again.\n";

    @file_put_contents($dir.'/'.STAXX_REVIEW_FILE, $reviewBody);

    $composeCmd = staxx_compose_cmd();
    $file       = staxx_find_compose_file($dir);
    $files      = staxx_compose_files($file);

    // PLAN_166 §2 — an identical (or forced) intruder is cleared away first
    // here too: the rename below puts the set-aside copy back under the
    // original name, which is exactly the name the intruder is holding.
    $steps = $foreignSteps;
    if ($composeCmd !== '' && $file !== '') {
      $steps[] = 'cd '.escapeshellarg($dir).' 2>&1';
      $steps[] = $composeCmd.' '.staxx_compose_file_args($files).' down 2>&1';
    }
    foreach ($state['targets'] as $t) {
      $steps[] = $docker.' rename '.escapeshellarg($t['setaside']).' '.escapeshellarg($t['original']).' 2>&1';
      if ($t['wasRunning']) {
        // Put its own recorded policy back before it is asked to start, not
        // after — same ordering as staxx_handover_script()'s undo(), and
        // for the same reason: it must come up under its own policy, not
        // the 'no' the handover set on the set-aside a moment ago.
        $steps[] = $docker.' update --restart='.escapeshellarg($t['restart']).' '.escapeshellarg($t['original']).' 2>&1';
        $steps[] = $docker.' start '.escapeshellarg($t['original']).' 2>&1';
      }
    }

    // This is the dangerous direction: a real failure here leaves the
    // original container renamed aside and switched off, so it must never be
    // reported as "put back" — the state file (which is what makes this
    // stack's review lock read as "handover in progress") is only cleared,
    // and the reassuring line only printed, once the whole rename/start
    // chain actually succeeded.
    $chain  = implode(' && ', $steps);
    $script = $chain.'; ec=$?; '
            . 'if [ "$ec" -eq 0 ]; then rm -f '.$stateFile.' 2>&1; '
            . 'echo "Put back exactly as it was."; '
            . 'else echo "Could not fully put the original container back - see the output above. '
            . 'The handover note has been left in place; try again from the stack menu."; fi; '
            . 'echo "'.STAXX_JOB_END.' $ec"';

    $shownParts = array_merge($foreignShown, ['compose down'], array_map(
      fn($t) => 'docker rename '.$t['setaside'].' '.$t['original'], $state['targets']
    ));
    $shown = implode(' && ', $shownParts);
  }

  return staxx_spawn_job($shown, $script, $error);
}

/* -------------------------------------------------- PLAN_165 §5 sweep -----
 *
 * Every stack taken over before this plan left its template on flash, since
 * nothing removed it before now — so every existing user has the fault
 * PLAN_165 fixes waiting on the box. This is that backlog, surfaced on the
 * Settings page rather than acted on unasked.
 */

/**
 * Every StaXX stack's own declared container names, by name, first match
 * wins — the map staxx_unraid_templates_at_risk() needs to tell "this
 * template belongs to a stack" from "this template is nothing to do with
 * us". Not staxx_handover_targets(), which only ever looks at one stack.
 *
 * @return array<string,string> containerName => stack rel path
 */
function staxx_unraid_named_containers(): array {
  $map = [];
  foreach (staxx_stack_compose_map() as $rel => $file) {
    if ($file === '') continue;
    foreach (staxx_compose_meta($file)['services'] as $info) {
      $name = trim((string)($info['container_name'] ?? ''));
      if ($name === '' || isset($map[$name])) continue;
      $map[$name] = $rel;
    }
  }
  return $map;
}

/**
 * The Unraid templates still on flash that name a container a StaXX stack's
 * own compose file claims — see the plan's "What 'at risk' means, exactly".
 * 'state' is 'ours' (the name is StaXX's own container, so moving it is
 * safe and reversible exactly like a fresh handover), 'absent' (no such
 * container exists at all — moved too, since the stack file is the record
 * now), or 'unraid' (the name is still genuinely Unraid's — a "take the
 * stack over" case, never swept).
 *
 * $containers is staxx_docker_container_names()'s shape, injectable for the
 * same reason every other reader of it takes the same parameter.
 *
 * @return array<int,array{template:string,name:string,stack:string,autoupdate:bool,state:string}>
 */
function staxx_unraid_templates_at_risk(?array $containers = null): array {
  $dir = STAXX_UNRAID_TEMPLATES_DIR;
  if (!is_dir($dir)) return [];

  $named = staxx_unraid_named_containers();
  if ($named === []) return [];
  if ($containers === null) $containers = staxx_docker_container_names();
  $autoupdate = staxx_autoupdate_read();
  $onAutoupdate = is_array($autoupdate) ? array_keys($autoupdate['containers'] ?? []) : [];

  $rows = [];
  foreach (staxx_unraid_template_xml($dir) as $path => $xml) {
    $name = trim((string)($xml->Name ?? ''));
    if ($name === '' || !isset($named[$name])) continue;

    $rel     = $named[$name];
    $project = staxx_project_name(staxx_path_leaf($rel));
    $held    = $containers[$name] ?? null;

    if ($held === null) {
      $state = 'absent';
    } elseif (($held['project'] ?? '') === $project) {
      $state = 'ours';
    } else {
      $state = 'unraid';
    }

    $rows[] = [
      'template'   => $path,
      'name'       => $name,
      'stack'      => $rel,
      'autoupdate' => in_array($name, $onAutoupdate, true),
      'state'      => $state,
    ];
  }
  return $rows;
}

/**
 * Move the named templates (or every 'ours'/'absent' row when $names is
 * empty) into StaXX's own store, the same way and for the same reason §1
 * does at handover time — this just catches up on the ones §1 was never
 * there to catch. A 'unraid' row is never touched, by any name given here:
 * that template is still genuinely Unraid's own, and taking the stack over
 * is what moves it, not this. Returns the names actually moved.
 */
function staxx_unraid_templates_reclaim(array $names, string &$error, ?array $containers = null): array {
  $error = '';
  // The container list is injectable for the same reason at_risk()'s is: what
  // counts as still-Unraid's has to be decided from one reading of Docker, and
  // a suite has to be able to hand in a shape no real box would hold.
  $rows  = array_filter(staxx_unraid_templates_at_risk($containers), function ($r) use ($names) {
    if ($r['state'] === 'unraid') return false;
    return $names === [] || in_array($r['name'], $names, true);
  });

  $moved = [];
  foreach ($rows as $r) {
    $heldDir = staxx_held_templates_dir();
    if (!is_dir($heldDir) && !@mkdir($heldDir, 0755, true) && !is_dir($heldDir)) {
      $error = 'Could not create '.$heldDir.'.';
      continue;
    }
    $dest = $heldDir.'/'.basename($r['template']);
    if (!@rename($r['template'], $dest)) {
      $error = 'Could not move '.basename($r['template']).'.';
      continue;
    }
    // A later at_risk() scan in this same request — including the one
    // tests/server/unraid_templates.php runs straight after this — must
    // see the folder as it now is.
    staxx_unraid_template_xml('', true);
    staxx_autoupdate_entry_remove($r['name']);
    $moved[] = $r['name'];
  }
  return $moved;
}

/**
 * PLAN_165 §5 — how many templates a press of "Move them into StaXX" would
 * actually move. Deliberately not every at-risk row: a 'unraid' row's
 * container is still genuinely Unraid's, reclaim refuses to touch it, and
 * counting it would leave a pill that can never be cleared and a window
 * claiming more stacks than it moves.
 */
function staxx_unraid_templates_movable_count(?array $containers = null): int {
  $n = 0;
  foreach (staxx_unraid_templates_at_risk($containers) as $row) {
    if (($row['state'] ?? '') !== 'unraid') $n++;
  }
  return $n;
}

/**
 * PLAN_165 §6 — has the "Unraid templates found" window already been shown
 * on this store? A plain marker file, not a setting: it lives beside the
 * templates themselves so it is asked once per server, never once per
 * browser, and a fresh store with nothing at risk is never marked at all.
 */
function staxx_unraid_templates_asked(): bool {
  $root = staxx_config_root();
  return $root !== '' && is_file($root.'/unraid-templates.asked');
}

/** Write that marker. Content is irrelevant — only its existence is read. */
function staxx_unraid_templates_mark_asked(): bool {
  $root = staxx_config_root();
  if ($root === '') return false;
  if (!is_dir($root) && !@mkdir($root, 0755, true) && !is_dir($root)) return false;

  $path = $root.'/unraid-templates.asked';
  if (@file_put_contents($path, '') === false) return false;
  @chmod($path, 0644);
  return true;
}

/* ---------------------------------------------------------- leftovers ----
 *
 * PLAN_211 — clearing out what Unraid Docker and Compose Manager left behind:
 * templates whose container is gone, templates for a plain container the
 * person no longer wants (the container goes too), and the Compose Manager
 * settings folder once the add-on is uninstalled. Nothing is deleted: each
 * clear lands in <store>/archives/leftovers/<stamp>/ with a manifest, and can
 * be put back (a removed container cannot; its template comes back and
 * Unraid's Docker tab makes it again). Templates for a container a StaXX
 * stack declares are not listed here — "Move them into StaXX" owns those.
 *
 * PLAN_220 — when Docker refuses to remove a damaged app, the page offers to
 * restart Docker and try again (staxx_leftovers_restart_job()). The paths and
 * the wait are constants a suite can define first, so tests/server/leftovers.php
 * drives a stub instead of the real /etc/rc.d/rc.docker.
 */
if (!defined('STAXX_RC_DOCKER'))   define('STAXX_RC_DOCKER', '/etc/rc.d/rc.docker');
if (!defined('STAXX_DOCKERD_PID')) define('STAXX_DOCKERD_PID', '/var/run/dockerd.pid');
if (!defined('STAXX_DOCKER_WAIT')) define('STAXX_DOCKER_WAIT', 120); // seconds to wait for `docker info` after the start
if (!defined('STAXX_RESTART_LOCK')) define('STAXX_RESTART_LOCK', STAXX_JOB_DIR.'/docker-restart.lock');

/** Sets in <archives>/leftovers are named by this shape and no other. */
function staxx_leftovers_stamp_ok(string $stamp): bool {
  return (bool)preg_match('/^\d{8}-\d{6}$/', $stamp);
}

function staxx_leftovers_root(): string {
  $a = staxx_archive_root();
  return $a === '' ? '' : $a.'/leftovers';
}

/**
 * One read of every container, with the two labels this needs. null when
 * Docker cannot be asked: the caller then lists nothing, because "no
 * containers" would make every template look orphaned.
 *
 * @return ?array<int,array{id:string,name:string,state:string,image:string,project:string,workdir:string}>
 */
function staxx_leftovers_containers(): ?array {
  if (!staxx_docker_running()) return null;
  $fmt = '{{.ID}}\t{{.Names}}\t{{.State}}\t{{.Image}}\t'
       . '{{.Label "com.docker.compose.project"}}\t'
       . '{{.Label "com.docker.compose.project.working_dir"}}\tend';
  $code = 1;
  $out = staxx_sh(escapeshellarg(staxx_docker_bin()).' ps -a --no-trunc --format '.escapeshellarg($fmt), 15, $code);
  if ($code !== 0) return null;

  $rows = [];
  foreach (explode("\n", $out) as $line) {
    if (trim($line) === '') continue;
    $c = explode("\t", $line);
    if (count($c) < 6) continue;
    $rows[] = ['id' => $c[0], 'name' => $c[1], 'state' => $c[2], 'image' => $c[3],
               'project' => $c[4], 'workdir' => $c[5]];
  }
  return $rows;
}

/**
 * Containers run from inside the Compose Manager folder, counted per project.
 * Judged by the working_dir label, never the project name: an imported
 * project keeps its name while running from StaXX's own folder.
 *
 * @return array<string,int>
 */
function staxx_leftovers_cm_usage(array $rows): array {
  $dir = rtrim(STAXX_COMPOSE_MANAGER_DIR, '/');
  $use = [];
  foreach ($rows as $r) {
    $wd = rtrim((string)$r['workdir'], '/');
    if ($wd === '' || strpos($wd.'/', $dir.'/') !== 0) continue;
    $parts = explode('/', ltrim(substr($wd, strlen($dir)), '/'));
    $proj  = ($parts[0] === 'projects' && isset($parts[1])) ? $parts[1]
           : ((string)$r['project'] !== '' ? $r['project'] : 'compose.manager');
    $use[$proj] = ($use[$proj] ?? 0) + 1;
  }
  return $use;
}

/** Is the add-on gone while its settings folder is still there? */
function staxx_leftovers_cm_orphaned(): bool {
  $dir = rtrim(STAXX_COMPOSE_MANAGER_DIR, '/');
  return is_dir($dir) && !is_file($dir.'.plg') && !is_dir(STAXX_COMPOSE_MANAGER_PLUGIN_DIR);
}

function staxx_leftovers_manifest(string $stamp): ?array {
  if (!staxx_leftovers_stamp_ok($stamp) || staxx_leftovers_root() === '') return null;
  $raw = @file_get_contents(staxx_leftovers_root().'/'.$stamp.'/manifest.json');
  $m = $raw === false ? null : json_decode($raw, true);
  return is_array($m) && is_array($m['items'] ?? null) ? $m : null;
}

function staxx_leftovers_manifest_save(string $stamp, array $m): bool {
  return staxx_atomic_write(staxx_leftovers_root().'/'.$stamp.'/manifest.json',
    json_encode($m, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/** Can this kept item be put back right now? */
function staxx_leftovers_item_back(string $stamp, array $it): bool {
  if (!empty($it['restored'])) return false;
  $set = staxx_leftovers_root().'/'.$stamp;
  if (($it['kind'] ?? '') === 'compose-manager') {
    return is_dir($set.'/compose.manager') && !file_exists(rtrim(STAXX_COMPOSE_MANAGER_DIR, '/'));
  }
  $file = basename((string)($it['file'] ?? ''));
  return $file !== '' && is_file($set.'/templates/'.$file) && !file_exists(STAXX_UNRAID_TEMPLATES_DIR.'/'.$file);
}

/** @return array<int,array{stamp:string,items:array}> newest first */
function staxx_leftovers_kept(): array {
  $root = staxx_leftovers_root();
  if ($root === '') return [];
  $stamps = [];
  foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $d) {
    if (staxx_leftovers_stamp_ok(basename($d))) $stamps[] = basename($d);
  }
  rsort($stamps);

  $kept = [];
  foreach ($stamps as $stamp) {
    $m = staxx_leftovers_manifest($stamp);
    if ($m === null) continue;
    $items = [];
    foreach ($m['items'] as $it) {
      $items[] = ['kind' => (string)($it['kind'] ?? ''), 'name' => (string)($it['name'] ?? ''),
                  'back' => staxx_leftovers_item_back($stamp, $it)];
    }
    $kept[] = ['stamp' => $stamp, 'items' => $items];
  }
  return $kept;
}

/**
 * Which of these full container ids can Docker not describe? One
 * `docker inspect` over all of them prints each healthy id on its own line
 * and an error naming the full id for a damaged one. Empty input never
 * reaches Docker.
 *
 * @param string[] $ids full 64-character ids
 * @return string[] the damaged ids
 */
function staxx_leftovers_damaged(array $ids): array {
  $ids = array_values(array_filter($ids, fn($i) => preg_match('/^[0-9a-f]{64}$/', (string)$i)));
  if (!$ids) return [];
  $code = 0;
  $out = staxx_sh(escapeshellarg(staxx_docker_bin()).' inspect --format '.escapeshellarg('{{.Id}}').' '
                  . implode(' ', array_map('escapeshellarg', $ids)).' 2>&1', 20, $code);
  return staxx_leftovers_damaged_parse($ids, (string)$out);
}

/**
 * Pure half of staxx_leftovers_damaged(): damaged means the id is not echoed
 * back as a whole line AND an output line containing "Error" names it. An id
 * that is merely missing with no error (Docker vanishing mid-call) is not
 * called damaged.
 *
 * @param string[] $ids
 * @return string[]
 */
function staxx_leftovers_damaged_parse(array $ids, string $out): array {
  $lines = array_map('trim', explode("\n", $out));
  $bad = [];
  foreach ($ids as $id) {
    if (in_array($id, $lines, true)) continue;
    foreach ($lines as $l) {
      if (strpos($l, 'Error') !== false && strpos($l, $id) !== false) { $bad[] = $id; break; }
    }
  }
  return $bad;
}

/**
 * Names of the containers that are running now and will stay stopped after a
 * Docker restart: rc.docker only starts what Unraid's start-up list names, so
 * anything else that is running is not coming back by itself. A damaged app is
 * left out: the restart is meant to remove it.
 *
 * @param array<int,array> $rows       a Docker read, as staxx_leftovers_containers() returns
 * @param string[]         $listed     container names on the start-up list
 * @param string[]         $damagedIds ids Docker cannot describe
 * @return string[] sorted names
 */
function staxx_leftovers_stay_stopped(array $rows, array $listed, array $damagedIds): array {
  $listed = array_flip($listed);
  $bad    = array_flip($damagedIds);
  $names  = [];
  foreach ($rows as $r) {
    if ($r['state'] === 'running' && !isset($listed[$r['name']]) && !isset($bad[$r['id']])) $names[] = $r['name'];
  }
  sort($names, SORT_NATURAL | SORT_FLAG_CASE);
  return $names;
}

/**
 * What can be cleared right now, built fresh from the template folder and one
 * read of Docker ($rows is that read, $damaged the ids Docker cannot describe;
 * both injectable for the suite). A template's container carries `damaged`;
 * a damaged container with no template and no compose project goes in the
 * `damaged` key. The reply shape is the contract with leftovers.js.
 */
function staxx_leftovers(?array $rows = null, ?array $damaged = null): array {
  $out = ['templates' => [], 'composeManager' => null, 'damaged' => [], 'kept' => staxx_leftovers_kept(),
          'stayStopped' => []];
  if ($rows === null) $rows = staxx_leftovers_containers();
  if ($rows === null) return $out;
  if ($damaged === null) {
    $damaged = staxx_leftovers_damaged(array_column(array_filter($rows, fn($r) => $r['project'] === ''), 'id'));
  }
  $bad = array_flip($damaged);
  if ($damaged) {
    // The "will stay stopped" names for the restart offer; only worth reading
    // the start-up list when there is a damaged app to offer it for.
    require_once __DIR__.'/Autostart.php';
    $out['stayStopped'] = staxx_leftovers_stay_stopped($rows, array_column(staxx_autostart_read()['lines'], 'name'), $damaged);
  }
  $named = []; // containers some template names: not "Damaged apps" rows

  $byName = [];
  $shape  = [];
  foreach ($rows as $r) {
    $byName[$r['name']] = $r;
    $shape[$r['name']]  = ['id' => $r['id'], 'running' => $r['state'] === 'running', 'project' => $r['project']];
  }

  // A template naming a container a StaXX stack declares belongs to the
  // "Move them into StaXX" section, whatever state that container is in.
  $atRisk = [];
  foreach (staxx_unraid_templates_at_risk($shape) as $r) $atRisk[$r['template']] = true;

  if (is_dir(STAXX_UNRAID_TEMPLATES_DIR)) {
    foreach (staxx_unraid_template_xml(STAXX_UNRAID_TEMPLATES_DIR) as $path => $xml) {
      $name = trim((string)($xml->Name ?? ''));
      if ($name === '') continue;
      $named[$name] = true; // at-risk or not, a template names it
      if (isset($atRisk[$path])) continue;
      $c = $byName[$name] ?? null;
      if ($c !== null && $c['project'] !== '') continue; // a compose container: not Unraid's to clear
      $out['templates'][] = [
        'file'      => basename($path),
        'name'      => $name,
        'container' => $c === null ? null : ['id' => $c['id'], 'state' => $c['state'], 'image' => $c['image'],
                                             'damaged' => isset($bad[$c['id']])],
      ];
    }
    usort($out['templates'], fn($a, $b) => strcasecmp($a['name'], $b['name']));
  }

  foreach ($rows as $r) {
    if ($r['project'] === '' && isset($bad[$r['id']]) && !isset($named[$r['name']])) {
      $out['damaged'][] = ['id' => $r['id'], 'name' => $r['name'], 'state' => $r['state'], 'image' => $r['image']];
    }
  }

  if (staxx_leftovers_cm_orphaned()) {
    $dir = rtrim(STAXX_COMPOSE_MANAGER_DIR, '/');
    $use = staxx_leftovers_cm_usage($rows);
    $projects = [];
    foreach (glob($dir.'/projects/*', GLOB_ONLYDIR) ?: [] as $p) {
      $n = basename($p);
      $projects[] = ['name' => $n, 'containers' => $use[$n] ?? 0];
      unset($use[$n]);
    }
    foreach ($use as $n => $k) $projects[] = ['name' => (string)$n, 'containers' => $k];

    $blocked = [];
    foreach ($projects as $p) if ($p['containers'] > 0) $blocked[] = $p['name'];

    $du = staxx_sh('du -sb '.escapeshellarg($dir), 15);
    $out['composeManager'] = ['size' => (int)$du, 'projects' => $projects, 'blockedBy' => $blocked];
  }
  return $out;
}

/**
 * Starts the clear as a detached job (stopping a running container can take
 * seconds each). The caller's files are only names: each must be on a fresh
 * staxx_leftovers() list or it is dropped. Returns the job id, or '' with
 * $error set.
 *
 * @param string[] $files template file names
 * @param ?array   $rows  a Docker read, injectable for the suite as in staxx_leftovers()
 * @param string[] $damagedIds ids of template-less damaged containers; each is
 *                 kept only when it is on the fresh list's `damaged` key
 * @param ?array   $damaged the damaged ids for that fresh list, injectable for the suite
 */
function staxx_leftovers_clear_job(array $files, bool $composeManager, string &$error, ?array $rows = null,
                                   array $damagedIds = [], ?array $damaged = null): string {
  $error = '';
  if (staxx_leftovers_root() === '') {
    $error = 'No data store has been chosen yet, so there is nowhere to keep a copy.';
    return '';
  }
  $list = staxx_leftovers($rows, $damaged);

  $byFile = [];
  foreach ($list['templates'] as $t) $byFile[$t['file']] = $t;
  $items = [];
  foreach ($files as $f) {
    $f = (string)$f;
    if (!isset($byFile[$f]) || isset($items[$f])) continue;
    $t = $byFile[$f];
    $items[$f] = ['kind' => $t['container'] === null ? 'template' : 'container', 'name' => $t['name'], 'file' => $f]
               + ($t['container'] === null ? [] : ['id' => $t['container']['id'], 'damaged' => !empty($t['container']['damaged'])]);
  }

  $byId = [];
  foreach ($list['damaged'] as $d) $byId[$d['id']] = $d;
  foreach ($damagedIds as $id) {
    $id = (string)$id;
    if (!isset($byId[$id]) || isset($items['damaged:'.$id])) continue;
    $items['damaged:'.$id] = ['kind' => 'damaged', 'name' => $byId[$id]['name'], 'id' => $id];
  }

  $cm = $list['composeManager'];
  if ($composeManager && $cm !== null) {
    if ($cm['blockedBy']) {
      $error = 'Can\'t remove this yet: the project "'.$cm['blockedBy'][0].'" still has a container. '
             . 'Bring it into StaXX first, then come back.';
      return '';
    }
    $items['compose-manager'] = ['kind' => 'compose-manager', 'name' => 'compose.manager'];
  }

  if (!$items) {
    $error = 'None of the selected items could be cleared — this list may be out of date. Reload the list and try again.';
    return '';
  }

  $stamp = date('Ymd-His');
  for ($i = 1; is_dir(staxx_leftovers_root().'/'.$stamp); $i++) $stamp = date('Ymd-His', time() + $i);

  // Plain data through var_export(), the same pattern staxx_images_remove_job()
  // uses: nothing the caller typed reaches a shell argument.
  $php = staxx_php_bin().' -r '.escapeshellarg(
    'require '.var_export(__DIR__.'/Stacks.php', true).'; '
    .'exit(staxx_leftovers_do_clear('.var_export(array_values($items), true).', '.var_export($stamp, true).') ? 0 : 1);'
  );
  return staxx_spawn_job('clearing out leftovers', $php.' 2>&1; echo "'.STAXX_JOB_END.' $?"', $error);
}

/**
 * The plain-listing row for this id, only when its name still matches and it
 * carries no compose project. The last-moment check for a damaged container,
 * which `docker inspect` cannot describe.
 */
function staxx_leftovers_unlabelled_row(string $id, string $name): ?array {
  foreach (staxx_leftovers_containers() ?? [] as $r) {
    if ($r['id'] === $id) return ($r['name'] === $name && $r['project'] === '') ? $r : null;
  }
  return null;
}

/**
 * The job body. Per item, in this order so a failure leaves the more
 * recoverable state: container (docker inspect saved, then rm -f — never -v,
 * never the image), then the template moved into the set and its Auto Update
 * entry dropped; or the whole Compose Manager folder moved with mv (it crosses
 * from the flash drive to the cache pool, which a folder rename() cannot).
 * A damaged container (inspect fails) keeps its listing row instead of the
 * inspect output; if Docker refuses to remove it the template is still
 * cleared. A 'damaged' item is such a container with no template at all.
 * The manifest is rewritten after every item. $retry is the pass that follows a
 * Docker restart: it words the damaged-app lines for that and points nowhere else.
 */
function staxx_leftovers_do_clear(array $items, string $stamp, bool $retry = false): bool {
  if (!staxx_leftovers_stamp_ok($stamp) || staxx_leftovers_root() === '') return false;
  $set = staxx_leftovers_root().'/'.$stamp;
  if (!is_dir($set) && !@mkdir($set, 0755, true) && !is_dir($set)) { echo "Could not create $set.\n"; return false; }

  $docker = escapeshellarg(staxx_docker_bin());
  $m  = ['stamp' => $stamp, 'items' => []];
  $ok = true;

  foreach ($items as $it) {
    $kind = (string)$it['kind'];
    $name = (string)$it['name'];

    if ($kind === 'compose-manager') {
      $src  = rtrim(STAXX_COMPOSE_MANAGER_DIR, '/');
      $rows = staxx_leftovers_containers();
      if ($rows === null || !staxx_leftovers_cm_orphaned() || staxx_leftovers_cm_usage($rows)) {
        echo "Left Compose Manager's folder alone: it is in use, or Docker could not be asked.\n";
        $ok = false; continue;
      }
      echo "Moving Compose Manager's settings folder...\n";
      staxx_sh('mv -- '.escapeshellarg($src).' '.escapeshellarg($set.'/compose.manager').' 2>&1', 120);
      if (is_dir($src) || !is_dir($set.'/compose.manager')) {
        echo "Could not move Compose Manager's folder.\n";
        $ok = false; continue;
      }
      $m['items'][] = ['kind' => 'compose-manager', 'name' => 'compose.manager'];
      staxx_leftovers_manifest_save($stamp, $m);
      continue;
    }

    // A damaged app has no template: only the container goes.
    if ($kind === 'damaged') {
      $id = (string)($it['id'] ?? '');
      if (!preg_match('/^[0-9a-f]{64}$/', $id)) { echo "Skipped $name: not a container id.\n"; $ok = false; continue; }
      echo $retry ? "Trying $name again…\n" : "Removing the damaged app \"$name\"...\n";
      if (staxx_leftovers_unlabelled_row($id, $name) === null) {
        echo "Left \"$name\" alone: it has changed since the list was drawn.\n";
        $ok = false; continue;
      }
      $code = 1;
      staxx_sh($docker.' rm -f '.escapeshellarg($id).' 2>&1', 60, $code);
      if ($code !== 0) {
        // After a Docker restart there is no third thing to try from the page.
        echo $retry
          ? "Docker still would not remove $name. Restart the server, then clear it here from Damaged apps.\n"
          : "Docker would not remove the damaged app \"$name\".\n";
        $ok = false; continue;
      }
      $m['items'][] = ['kind' => 'damaged', 'name' => $name, 'id' => $id];
      staxx_leftovers_manifest_save($stamp, $m);
      echo $retry ? "Removed the damaged app $name.\n" : "Removed the damaged app \"$name\".\n";
      continue;
    }

    $file = basename((string)$it['file']);
    $src  = STAXX_UNRAID_TEMPLATES_DIR.'/'.$file;
    if (!is_file($src)) { echo "Skipped $file: it is no longer there.\n"; $ok = false; continue; }

    if ($kind === 'container') {
      $id = (string)($it['id'] ?? '');
      if (!preg_match('/^[0-9a-f]{64}$/', $id)) { echo "Skipped $name: not a container id.\n"; $ok = false; continue; }
      echo "Removing the app \"$name\" (stopping it first if it is running)...\n";

      $code = 1;
      $json = staxx_sh($docker.' inspect '.escapeshellarg($id), 20, $code);
      $info = $code === 0 ? json_decode($json, true) : null;
      $damaged = !empty($it['damaged']);
      if (!is_array($info)) {
        // Inspect fails on a damaged container, so fall back to the plain
        // listing: same id, same name, still no compose project.
        $row = staxx_leftovers_unlabelled_row($id, $name);
        if ($row === null) {
          echo "Left \"$name\" alone: it has changed since the list was drawn.\n";
          $ok = false; continue;
        }
        $damaged = true;
        $json = json_encode($row + ['damaged' => true], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
      } elseif (($info[0]['Name'] ?? '') !== '/'.$name
          || (($info[0]['Config']['Labels']['com.docker.compose.project'] ?? '') !== '')) {
        // Re-checked at the last moment: same name, still no compose project.
        echo "Left \"$name\" alone: it has changed since the list was drawn.\n";
        $ok = false; continue;
      }
      @mkdir($set.'/containers', 0755, true);
      if (@file_put_contents($set.'/containers/'.$file.'.json', $json) === false) {
        echo "Left \"$name\" alone: its settings could not be saved first.\n";
        $ok = false; continue;
      }
      staxx_sh($docker.' rm -f '.escapeshellarg($id).' 2>&1', 60, $code);
      if ($code !== 0) {
        if (!$damaged) { echo "Docker would not remove \"$name\".\n"; $ok = false; continue; }
        // Forced: the template is still cleared; the container waits under "Damaged apps".
        echo "Docker would not remove the damaged app \"$name\". Its template is cleared.\n";
      }
    }

    @mkdir($set.'/templates', 0755, true);
    if (!@rename($src, $set.'/templates/'.$file)) { echo "Could not move the template $file.\n"; $ok = false; continue; }
    staxx_unraid_template_xml('', true);
    $entry = staxx_autoupdate_entry_remove($name);
    $m['items'][] = ['kind' => $kind, 'name' => $name, 'file' => $file, 'autoupdate' => $entry];
    staxx_leftovers_manifest_save($stamp, $m);
    echo "Cleared $name; a copy is kept.\n";
  }
  return $ok;
}

/**
 * PLAN_220 — restarts Docker as a detached job, then tries the damaged-app
 * removal again. The page's window stays usable while the daemon is down (the
 * webGUI does not run in Docker). Returns the job id, or '' with $error set.
 *
 * The ids are only names for the server to look up: each must be on a fresh
 * staxx_leftovers() `damaged` list or it is dropped, and nothing is stopped if
 * none survive. One restart at a time, by a lock folder the job removes when it
 * ends (taken over when older than 15 minutes, which outlasts the longest
 * possible run). The job never reaches rc.docker through anything the caller
 * typed.
 *
 * @param string[] $damagedIds container ids from the page's Damaged apps rows
 * @param ?array   $rows       a Docker read, injectable for the suite
 * @param ?array   $damaged    the damaged ids for that read, injectable for the suite
 */
function staxx_leftovers_restart_job(array $damagedIds, string &$error, ?array $rows = null, ?array $damaged = null): string {
  $error = '';
  if (staxx_leftovers_root() === '') {
    $error = 'No data store has been chosen yet, so there is nowhere to keep a copy.';
    return '';
  }
  $byId = [];
  foreach (staxx_leftovers($rows, $damaged)['damaged'] as $d) $byId[$d['id']] = $d;
  $items = [];
  foreach ($damagedIds as $id) {
    $id = (string)$id;
    if (!isset($byId[$id]) || isset($items[$id])) continue;
    $items[$id] = ['kind' => 'damaged', 'name' => $byId[$id]['name'], 'id' => $id];
  }
  if (!$items) {
    $error = 'None of the selected apps could be found in the damaged list — it may be out of date. Reload the list and try again.';
    return '';
  }

  if (!staxx_private_dir(dirname(STAXX_RESTART_LOCK))) { $error = 'Could not create '.dirname(STAXX_RESTART_LOCK); return ''; }
  if (!staxx_mkdir_lock_stale(STAXX_RESTART_LOCK, 900)) {
    $error = 'Docker is already being restarted from another window.';
    return '';
  }

  $stamp = date('Ymd-His');
  for ($i = 1; is_dir(staxx_leftovers_root().'/'.$stamp); $i++) $stamp = date('Ymd-His', time() + $i);

  $php = staxx_php_bin().' -r '.escapeshellarg(
    'require '.var_export(__DIR__.'/Stacks.php', true).'; '
    .'exit(staxx_leftovers_do_restart('.var_export(array_values($items), true).', '.var_export($stamp, true).') ? 0 : 1);'
  );
  $job = staxx_spawn_job('restarting Docker', $php.' 2>&1; rc=$?; rmdir '.escapeshellarg(STAXX_RESTART_LOCK)
                        .' 2>/dev/null; echo "'.STAXX_JOB_END.' $rc"', $error);
  if ($job === '') @rmdir(STAXX_RESTART_LOCK);
  return $job;
}

/**
 * Whether Docker answers: the daemon's pid file is there and `docker info`
 * succeeds (the pid file alone shows up a moment before the socket does).
 */
function staxx_leftovers_docker_answers(): bool {
  if (!is_file(STAXX_DOCKERD_PID)) return false;
  $code = 1;
  staxx_sh(escapeshellarg(staxx_docker_bin()).' info 2>&1', 10, $code);
  return $code === 0;
}

/**
 * The job body for staxx_leftovers_restart_job(): stop Docker, start it, wait
 * for it to answer, then try the removal again. Nothing is left half-done: if
 * Docker does not stop the start is not attempted, and if it does not come
 * back the removal is not attempted. Everything it says goes to the job log.
 */
function staxx_leftovers_do_restart(array $items, string $stamp): bool {
  echo "Stopping Docker…\n";
  staxx_sh(escapeshellarg(STAXX_RC_DOCKER).' stop 2>&1', 300);
  for ($i = 0; $i < 10 && is_file(STAXX_DOCKERD_PID); $i++) sleep(1);
  if (is_file(STAXX_DOCKERD_PID)) {
    echo "Docker did not stop, so it was left as it was. Open Settings → Docker and check that Enable Docker is set to Yes.\n";
    return false;
  }

  echo "Starting Docker…\n";
  staxx_sh(escapeshellarg(STAXX_RC_DOCKER).' start 2>&1', 300);
  $deadline = time() + (int)STAXX_DOCKER_WAIT;
  while (!staxx_leftovers_docker_answers()) {
    if (time() >= $deadline) {
      echo "Docker did not start again. Open Settings → Docker and set Enable Docker to Yes.\n";
      return false;
    }
    sleep(1);
  }

  return staxx_leftovers_do_clear($items, $stamp, true);
}

/**
 * Put one kept item back. A container item restores its template only.
 * Refuses to overwrite anything that has appeared at the original place.
 * Original places are recomputed from the constants, never read from disk.
 */
function staxx_leftovers_restore(string $stamp, string $kind, string $name, string &$error): bool {
  $error = '';
  $m = staxx_leftovers_manifest($stamp);
  $idx = null;
  foreach (($m['items'] ?? []) as $i => $it) {
    if (($it['kind'] ?? '') === $kind && ($it['name'] ?? '') === $name) { $idx = $i; break; }
  }
  if ($idx === null) { $error = 'That kept copy is no longer listed. Reload the list and try again.'; return false; }
  $it  = $m['items'][$idx];
  $set = staxx_leftovers_root().'/'.$stamp;

  if (!staxx_leftovers_item_back($stamp, $it)) {
    $error = $kind === 'compose-manager'
      ? 'Compose Manager\'s folder cannot be put back: something is already at its old place.'
      : 'That template cannot be put back: another file is already at its old place.';
    return false;
  }

  if ($kind === 'compose-manager') {
    $dest = rtrim(STAXX_COMPOSE_MANAGER_DIR, '/');
    @mkdir(dirname($dest), 0755, true);
    staxx_sh('mv -- '.escapeshellarg($set.'/compose.manager').' '.escapeshellarg($dest).' 2>&1', 120);
    if (!is_dir($dest) || is_dir($set.'/compose.manager')) { $error = 'Could not move the folder back.'; return false; }
  } else {
    $file = basename((string)$it['file']);
    if (!@rename($set.'/templates/'.$file, STAXX_UNRAID_TEMPLATES_DIR.'/'.$file)) {
      $error = 'Could not move the template back.';
      return false;
    }
    staxx_unraid_template_xml('', true);
    if (is_array($it['autoupdate'] ?? null)) staxx_autoupdate_entry_restore($name, $it['autoupdate']);
  }

  $m['items'][$idx]['restored'] = true;
  staxx_leftovers_manifest_save($stamp, $m);
  return true;
}

/** Delete one kept set for good. */
function staxx_leftovers_forget(string $stamp, string &$error): bool {
  $error = '';
  $dir = staxx_leftovers_root().'/'.$stamp;
  if (!staxx_leftovers_stamp_ok($stamp) || !is_dir($dir)) {
    $error = 'That kept copy is no longer listed. Reload the list and try again.';
    return false;
  }
  staxx_sh('rm -rf -- '.escapeshellarg($dir), 60);
  if (is_dir($dir)) { $error = 'Could not delete that kept copy.'; return false; }
  return true;
}

/* ------------------------------------------------------------ takeover ----
 *
 * A Compose Manager import needs none of the handover's stopping, renaming
 * and undo state, because it deliberately carries the SAME project name the
 * running containers already have. Bringing the stack up is enough — Docker
 * finds those containers under its own label and rebuilds them in place. See
 * PLAN_46 Part D.
 */

/**
 * The containers Docker already runs under this stack's own project name —
 * what a takeover would rebuild. Read off staxx_container_index(), which
 * already costs one `docker ps -a` per request; nothing here shells out
 * again.
 *
 * @return array<int, array{name:string, running:bool}>
 */
function staxx_project_containers(string $rel): array {
  if (!staxx_valid_path($rel)) return [];

  $project = staxx_project_name(staxx_path_leaf($rel));
  if ($project === '') return [];

  $rows = staxx_container_index()['byProject'][$project] ?? [];
  // Lower-cased on the way past, as every other reader of this index does:
  // the state is whatever `docker ps` printed, and nothing here is worth
  // betting on its capitalisation.
  return array_map(fn($r) => [
    'name'    => $r['name'],
    'running' => strtolower($r['state']) === 'running',
  ], $rows);
}

/**
 * Start a takeover: bring the stack up so compose finds the containers a
 * Compose Manager project already runs under this same project name, and
 * rebuilds them in place. Returns a job id, or '' with a sentence explaining
 * the refusal.
 *
 * No renames, no set-aside containers, no state file and no follow-up
 * question — unlike a handover, nothing here is ever moved, so there is
 * nothing to undo and nothing for a human to confirm afterwards.
 */
function staxx_start_takeover(string $rel, string &$error): string {
  $error = '';

  if (!staxx_valid_path($rel)) { $error = 'Invalid stack name.'; return ''; }

  $dir = staxx_stack_dir($rel);
  if (!is_dir($dir)) { $error = 'There is no stack called "'.$rel.'".'; return ''; }

  // A handover already under way has containers renamed aside waiting on an
  // answer. Bringing this stack up on top of that would create its own
  // containers alongside them and leave the handover with nothing sane to
  // roll back to, so it is refused rather than raced.
  if (staxx_handover_active($rel)) {
    $error = 'A handover is already under way on this stack. Answer whether that one '
           . 'worked before starting anything else here.';
    return '';
  }

  // The review lock is not consulted here either, for the same reason a
  // handover does not consult it: the gate is staxx_project_containers()
  // below being non-empty, and requiring the lock as well would put this
  // route out of reach the moment someone cleared it.
  $cmd = staxx_compose_cmd();
  if ($cmd === '') { $error = 'Compose is not installed, so nothing can be run.'; return ''; }
  if (!staxx_docker_running()) { $error = 'The Docker service is not running.'; return ''; }

  if (!staxx_project_containers($rel)) {
    $error = 'Nothing on this server is running under this stack\'s project name, '
           . 'so there is nothing to take over. Start the stack normally instead.';
    return '';
  }

  $file = staxx_find_compose_file($dir);
  if ($file === '') { $error = 'No compose file found in this stack.'; return ''; }
  $files = staxx_compose_files($file);

  // A stack with no review note is the common case. $heldPath and
  // $reviewPath stay '' and both the rename and its rollback skip
  // themselves.
  $reviewName = staxx_review_file($dir);
  $heldPath   = $reviewName !== '' ? $dir.'/.'.$reviewName : '';
  $reviewPath = $reviewName !== '' ? $dir.'/'.$reviewName : '';

  // Held aside rather than deleted up front, the same as a handover, so the
  // stack is never briefly unlocked while the job runs.
  if ($reviewPath !== '' && !@rename($reviewPath, $heldPath)) {
    $error = 'Could not set the review note aside, so nothing was started.';
    return '';
  }

  // Built the same way staxx_start_job() builds its one 'up' step, so this is
  // not a new verb with its own prefix — just the one line the job runner
  // would already produce for `up`, run through the same detached machinery.
  $fileArgs = staxx_compose_file_args(staxx_run_files($file));
  $step     = $cmd.' '.$fileArgs.' up -d --remove-orphans 2>&1';

  $shownFiles = implode(' ', array_map(fn($f) => '-f '.basename($f), $files));
  $shown      = 'compose '.$shownFiles.' up -d --remove-orphans';

  // $? is captured into $ec straight after the one real step, before the
  // rollback's own commands get a chance to overwrite it — the same reason
  // staxx_start_job() puts its STAXX_JOB_END check right after the chain.
  // The rm/mv pair only makes sense when there was a note to hold aside —
  // with none, both branches would act on an empty path, so the whole
  // if/else is left out rather than guarded step by step.
  $restoreNote = $heldPath !== ''
    ? 'if [ "$ec" -eq 0 ]; then rm -f '.escapeshellarg($heldPath).' 2>&1; '
    . 'else mv '.escapeshellarg($heldPath).' '.escapeshellarg($reviewPath).' 2>/dev/null; fi; '
    : '';
  $script = 'cd '.escapeshellarg($dir).' && '.$step.'; ec=$?; '
          . $restoreNote
          . 'echo "'.STAXX_JOB_END.' $ec"';

  $job = staxx_spawn_job($shown, $script, $error);
  if ($job === '') {
    if ($reviewPath !== '') @rename($heldPath, $reviewPath);
    return '';
  }

  return $job;
}

/* ------------------------------------------------------- companion files --
 *
 * A stack folder may hold more than the compose file now: a .env, a
 * certificate, a config snippet the compose file reads with `configs:` or a
 * bind mount. These are "companion files" — everything below reads, writes,
 * renames or deletes one, always confined to a single stack's own folder.
 *
 * Every helper resolves its target through staxx_stack_file(), which
 * validates the stack's path AND the filename before touching disk, so none
 * of the checks below can drift out of step between one helper and another.
 */

/**
 * Resolve a companion file's path inside a stack, validating both halves.
 */
function staxx_stack_file(string $rel, string $file, string &$error): string {
  $error = '';
  if (!staxx_valid_path($rel)) { $error = 'Invalid stack name.'; return ''; }
  if (!staxx_valid_filename($file)) {
    $error = 'File names may contain letters, numbers, dots, dashes and underscores, '
           . 'must be 63 characters or fewer, and may not be a compose file.';
    return '';
  }
  // Compared case-sensitively, unlike a compose filename above: the risk
  // there was a near-miss upload becoming a second file compose might
  // actually read. Here the record directory's real path always comes from
  // the constant itself, so a differently-cased name is just an ordinary
  // file that happens to look similar — nothing to protect against.
  if ($file === STAXX_RECORD_DIR) {
    $error = 'That name is reserved for this stack\'s own history, and cannot be used here.';
    return '';
  }

  $dir = @realpath(staxx_stack_dir($rel));
  if ($dir === false || !is_dir($dir)) {
    $error = 'There is no stack called "'.$rel.'".';
    return '';
  }

  // Safe to concatenate: $file has just been through staxx_valid_filename(),
  // which forbids both a slash and "..", so it cannot name anything but a
  // direct child of $dir — and $dir has itself just been resolved with
  // realpath(). Neither half is trusted on its own; both checks have to pass.
  return $dir.'/'.$file;
}

/**
 * Everything in a stack's folder, compose file first and then alphabetical.
 *
 * @return array<int, array{name:string, size:int, mtime:int, compose:bool,
 *                           text:bool, dir:bool, link:bool, review:bool}>|null
 */
function staxx_list_files(string $rel, string &$error): ?array {
  $error = '';
  if (!staxx_valid_path($rel)) { $error = 'Invalid stack name.'; return null; }
  $dir = @realpath(staxx_stack_dir($rel));
  if ($dir === false || !is_dir($dir)) {
    $error = 'There is no stack called "'.$rel.'".';
    return null;
  }

  $out = [];
  foreach ((array)@scandir($dir) as $name) {
    if ($name === '.' || $name === '..') continue;
    // The history folder is bookkeeping, not a file anybody put there —
    // see STAXX_RECORD_DIR and staxx_stack_file().
    if ($name === STAXX_RECORD_DIR) continue;

    $path  = $dir.'/'.$name;
    $link  = is_link($path);
    $isDir = is_dir($path);
    $st    = @lstat($path) ?: [];

    $out[] = [
      'name'    => $name,
      'size'    => (int)($st['size'] ?? 0),
      'mtime'   => (int)($st['mtime'] ?? 0),
      'compose' => in_array($name, STAXX_COMPOSE_FILENAMES, true),
      // A directory or a link is never offered as editable text — a link is
      // listed but never followed for editing; see staxx_read_file().
      'text'    => (!$isDir && !$link) ? staxx_looks_text($path) : false,
      'dir'     => $isDir,
      'link'    => $link,
      // Matched case-insensitively, same as staxx_review_file() — this is the
      // per-entry flag the sort below uses to put it right after the compose
      // file, so it reads as the first thing worth opening.
      'review'  => strcasecmp($name, STAXX_REVIEW_FILE) === 0,
    ];
  }

  usort($out, function ($a, $b) {
    if ($a['compose'] !== $b['compose']) return $a['compose'] ? -1 : 1;
    // The review note sorts right after the compose file rather than
    // alphabetically among the companions, so it is the first thing seen —
    // it explains an import that nothing else in the folder does.
    if ($a['review']  !== $b['review'])  return $a['review']  ? -1 : 1;
    return strnatcasecmp($a['name'], $b['name']);
  });
  return $out;
}

/**
 * Does this look like a text file? The same test git uses: no NUL byte in
 * the first 8 KB. A UTF-16 file will be called binary, which is the safe way
 * round to get this wrong.
 */
function staxx_looks_text(string $path): bool {
  // A picture is never offered as editable text, even when it technically is
  // one: an SVG is plain text all the way down, so without this an icon
  // sitting in the stack's folder opens as a tab in the editor beside the
  // compose file, inviting an edit nobody wants to make there. It is still
  // listed, and still downloadable, like any other companion file.
  $ext = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
  if (in_array($ext, ['svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ico', 'bmp', 'avif'], true)) {
    return false;
  }

  $fh = @fopen($path, 'rb');
  if ($fh === false) return false;
  $chunk = fread($fh, 8192);
  fclose($fh);
  return $chunk !== false && strpos($chunk, "\0") === false;
}

/**
 * Read one companion file for the editor.
 *
 * @return array{text?:string, b64?:string, binary:bool}|null
 */
function staxx_read_file(string $rel, string $file, string &$error): ?array {
  $path = staxx_stack_file($rel, $file, $error);
  if ($path === '') return null;

  if (is_link($path)) {
    $error = 'That is a link, not a file. Links are shown but not edited here.';
    return null;
  }
  if (is_dir($path)) {
    $error = '"'.$file.'" is a folder, not a file.';
    return null;
  }
  if (!is_file($path)) {
    $error = 'There is no file called "'.$file.'" in this stack.';
    return null;
  }

  $size = @filesize($path);
  if ($size === false) {
    // Unknown size is refused rather than let through: the whole point of
    // this cap is to stop a huge file being read into memory, and a
    // filesystem error here is no reason to skip that check.
    $error = 'Could not determine the size of "'.$file.'", so it was not read.';
    return null;
  }
  if ($size > STAXX_FILE_MAX) {
    // ceil(), not round(): a file one byte over the cap rounds back down to
    // the cap itself, and "is 256 KiB, over the 256 KiB limit" reads as a
    // mistake rather than a rule.
    $error = '"'.$file.'" is '.ceil($size / 1024).' KiB, over the '
           . round(STAXX_FILE_MAX / 1024).' KiB limit for editing here.';
    return null;
  }

  $raw = @file_get_contents($path);
  if ($raw === false) { $error = 'Could not read '.$path; return null; }

  if (staxx_looks_text($path)) return ['text' => $raw, 'binary' => false];
  return ['b64' => base64_encode($raw), 'binary' => true];
}

/* ---------------------------------------------------------------------
 * PLAN_76 Phase 2 — sorting a stack's files for export.
 *
 * staxx_export_sort() is a pure function over one stack's folder: every
 * file, with a verdict (redactable / read / refused) and a reason a person
 * can act on. It is deliberately built on staxx_list_files() rather than
 * its own scan of the directory, so the hidden record folder is left out
 * for the one reason it is ever left out anywhere in this file — because
 * that helper already excludes it.
 * --------------------------------------------------------------------- */

/**
 * Does this file look like key material? This cannot rest on
 * staxx_looks_text()'s binary check — a private key in the usual PEM format
 * is plain text and sails straight through it. So both ends are checked:
 * the name (which catches the ordinary case) and the first line's marker
 * (which catches the same key renamed to something innocuous). Either one
 * is enough to refuse; neither passing is only "not obviously a key", which
 * is what the "read" kind is for rather than a licence to trust the file.
 *
 * @return string a reason to refuse, or '' if this check finds nothing.
 */
function staxx_key_material_reason(string $path, string $name): string {
  static $extensions = ['key', 'pem', 'crt', 'cer', 'der', 'pfx', 'p12', 'jks',
                         'keystore', 'kdbx', 'asc', 'gpg', 'ppk', 'csr'];
  static $bareNames  = ['id_rsa', 'id_dsa', 'id_ecdsa', 'id_ed25519',
                         'id_rsa.pub', 'id_dsa.pub', 'id_ecdsa.pub', 'id_ed25519.pub'];

  $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
  if (in_array($ext, $extensions, true) || in_array(strtolower($name), $bareNames, true)) {
    return '"'.$name.'" has the name of a key or certificate file, so it is never offered for export.';
  }

  // A small read, not the whole file — the marker that matters is always at
  // the very start. openssh-key-v1's magic is the one binary format here, so
  // it is looked for anywhere in the chunk rather than pinned to the first
  // line the way the two text markers are.
  $head = @file_get_contents($path, false, null, 0, 4096);
  if ($head !== false) {
    $firstLine = strtok($head, "\n");
    if ($firstLine === false) $firstLine = $head;
    if (str_starts_with($firstLine, '-----BEGIN')
        || str_starts_with($firstLine, 'PuTTY-User-Key-File')
        || strpos($head, 'openssh-key-v1') !== false) {
      return '"'.$name.'" starts with the marker of a private key, so it is never offered for export.';
    }
  }
  return '';
}

/**
 * Every x-unraid icon: value in the compose file that could plausibly be a
 * file — neither an http(s):// URL nor a Font Awesome glyph (fa-something),
 * since neither of those names anything on disk; see staxx_icon_resolve()'s
 * own checks for the same two shapes. Trimmed of quotes and whitespace. A
 * stack can carry more than one icon: line — one at the top level, one per
 * service — so every line is returned, not just the first.
 *
 * @return string[]
 */
function staxx_compose_icon_values(string $composeText): array {
  if ($composeText === '') return [];
  if (!preg_match_all('/^\s*icon:\s*["\']?([^"\'\r\n]*?)["\']?\s*$/mi', $composeText, $matches)) return [];
  $out = [];
  foreach ($matches[1] as $val) {
    $val = trim($val);
    if ($val === '') continue;
    if (preg_match('#^https?://#i', $val)) continue;
    if (preg_match('/^fa-[a-z0-9-]+$/i', $val)) continue;
    $out[] = $val;
  }
  return $out;
}

/**
 * Does the compose file actually name this companion file — through
 * env_file:, a configs:/secrets: "file:" source, a relative bind mount, or
 * x-unraid's own icon: value? A light text scan on purpose, not a second
 * compose parser: the model already exists elsewhere for anything that needs
 * the real structure, and this only has to answer one narrow question well
 * enough to inform a choice, never to make one.
 *
 * @return array{0:bool, 1:string} [needed, plain-English reason]
 */
function staxx_compose_names_file(string $composeText, string $filename): array {
  if ($composeText === '') return [false, ''];

  // Checked once over the whole file rather than inside the per-line loop
  // below, because an icon: value is a standalone key, not a marker that
  // introduces a following block of its own the way env_file: does.
  foreach (staxx_compose_icon_values($composeText) as $val) {
    $bareIcon = preg_replace('#^\.{1,2}/#', '', $val); // an optional leading ./ or ../
    if ($bareIcon === $filename) return [true, 'the compose file uses it as this stack\'s icon'];
  }

  $lines = preg_split('/\r\n|\r|\n/', $composeText);
  $q     = preg_quote($filename, '/');
  $bare  = '(?:\.\.?\/)?'.$q; // an optional leading ./ or ../

  foreach ($lines as $i => $line) {
    // env_file: as an inline scalar or single-item list on one line.
    if (preg_match('/env_file:\s*\[?\s*["\']?'.$bare.'["\']?\s*\]?\s*$/i', $line)) {
      return [true, 'the compose file loads it as an env_file'];
    }
    // env_file: as a multi-line list — walk the "- name" items under it.
    if (preg_match('/^\s*env_file:\s*$/i', $line)) {
      for ($j = $i + 1; $j < count($lines); $j++) {
        if (!preg_match('/^\s*-\s*["\']?([^"\'\s][^"\']*)["\']?\s*$/', $lines[$j], $m)) break;
        $item = trim($m[1]);
        if ($item === $filename || $item === './'.$filename || $item === '../'.$filename) {
          return [true, 'the compose file loads it as an env_file'];
        }
      }
    }
    // A configs:/secrets: entry names its source with a "file:" key —
    // that key has no other use in a compose file, so matching on it alone
    // is enough without tracking which top-level block it sits under.
    if (preg_match('/^\s*file:\s*["\']?'.$bare.'["\']?\s*$/i', $line)) {
      return [true, 'the compose file reads it as a config or secret source'];
    }
    // A relative bind mount: "- ./name:/target" or "- name:/target:ro".
    if (preg_match('/^\s*-\s*["\']?'.$bare.'["\']?:/', $line)) {
      return [true, 'the compose file mounts it into the container'];
    }
  }
  return [false, ''];
}

/**
 * Sort every file in a stack's folder into the four kinds PLAN_76 Phase 2
 * defines. The hidden record folder itself never appears here, because
 * staxx_list_files() has already left it out — except for one single
 * allowlisted exception appended at the very end; see the comment there.
 *
 * A refusal is settled first, for every file alike: a folder or a link
 * cannot travel as a single file, an oversized one cannot travel at all,
 * and key material is never offered whatever it is called. Only then are
 * the compose file and a .env called 'redactable' — their contents are
 * names and values, so they can be blanked field by field. What is left is
 * either ordinary text, which travels once it has been read, or something
 * that fails even the binary check, refused for the same reason a link is:
 * nothing here can vouch for it.
 *
 * @return array<int, array{name:string, kind:string, size:int, why:string,
 *                           needed:bool, needed_why:string, b64?:string}>|null
 */
function staxx_export_sort(string $rel, string &$error): ?array {
  $files = staxx_list_files($rel, $error);
  if ($files === null) return null;

  $dir         = staxx_stack_dir($rel);
  $composePath = staxx_find_compose_file($dir);
  $composeText = $composePath !== '' ? (string)@file_get_contents($composePath) : '';

  $out = [];
  foreach ($files as $f) {
    $path = $dir.'/'.$f['name'];
    [$needed, $neededWhy] = staxx_compose_names_file($composeText, $f['name']);
    if ($f['compose']) $needed = true; // the compose file always names itself

    // Refusals are settled before anything is called blankable, so a link
    // or an oversized file named ".env" — or a compose file that is itself a
    // link — is refused rather than quietly followed. Written the other way
    // round, the two kinds that can be blanked would have skipped every
    // refusal below, which is the one ordering mistake here that leaks a
    // file nobody chose.
    $refusal = '';
    if      ($f['link'])                  $refusal = '"'.$f['name'].'" is a link, so what it points to would leave rather than the file itself.';
    else if ($f['dir'])                   $refusal = '"'.$f['name'].'" is a folder, so it cannot travel as a single file.';
    else if ($f['size'] > STAXX_FILE_MAX) $refusal = '"'.$f['name'].'" is '.ceil($f['size'] / 1024).' KiB, over the '
                                                   . round(STAXX_FILE_MAX / 1024).' KiB limit for a file that leaves this way.';
    else                                  $refusal = staxx_key_material_reason($path, $f['name']);

    if ($refusal !== '') {
      $out[] = ['name' => $f['name'], 'kind' => 'refused', 'size' => $f['size'],
        'why' => $refusal, 'needed' => $needed, 'needed_why' => $neededWhy];
      continue;
    }

    if ($f['compose']) {
      $out[] = ['name' => $f['name'], 'kind' => 'redactable', 'size' => $f['size'],
        'why' => 'This is the stack\'s compose file, so its settings can be blanked one at a time.',
        'needed' => $needed, 'needed_why' => $neededWhy];
      continue;
    }
    if ($f['name'] === '.env') {
      $out[] = ['name' => $f['name'], 'kind' => 'redactable', 'size' => $f['size'],
        'why' => 'This holds names and values the same way the compose file does, '
               . 'so it can be blanked field by field.',
        'needed' => $needed, 'needed_why' => $neededWhy];
      continue;
    }
    if (!$f['text']) {
      $out[] = ['name' => $f['name'], 'kind' => 'refused', 'size' => $f['size'],
        'why' => '"'.$f['name'].'" looks like a binary file, so there is no safe way to check '
               . 'it for anything private before it leaves.',
        'needed' => $needed, 'needed_why' => $neededWhy];
      continue;
    }

    $out[] = ['name' => $f['name'], 'kind' => 'read', 'size' => $f['size'],
      'why' => 'This is a plain text file, so it can only leave once its contents have been shown.',
      'needed' => $needed, 'needed_why' => $neededWhy];
  }

  /* ---- the one allowlisted exception: the compose file's own icon -------
   *
   * The hidden record folder also holds history/ — full copies of every
   * past save, 54 of 114 of which hold a live password, secret or token on
   * this server today, which is precisely what exporting exists to strip —
   * and record.json, this installation's own rollback ledger, which a
   * rollback deliberately trusts only because it recorded it itself. Either
   * one leaving would either undo the redaction the export just performed,
   * or hand another machine a ledger entry it never earned.
   *
   * So this is an ALLOWLIST of exactly one file, not "the folder minus the
   * risky bits": the only thing ever taken out of the record folder is the
   * single picture the compose file's own x-unraid icon: names, found and
   * read here on the server — never a path the browser gets to ask for (see
   * staxx_stack_file(), which goes on refusing the record folder outright).
   * Anything else that ever lands in this folder in future stays home by
   * default; extending this to more of the folder's contents needs a new
   * conscious decision, not a wider glob.
   */
  foreach (staxx_compose_icon_values($composeText) as $val) {
    $bareIcon = preg_replace('#^\./#', '', $val); // only a single "./" — ".." never reaches here
    $prefix   = STAXX_RECORD_DIR.'/';
    if (strncmp($bareIcon, $prefix, strlen($prefix)) !== 0) continue;

    $inner = substr($bareIcon, strlen($prefix));
    if (!staxx_valid_filename($inner)) continue; // no slash, no "..", no history/ or record.json by shape

    $iconPath = $dir.'/'.STAXX_RECORD_DIR.'/'.$inner;
    if (is_link($iconPath) || !is_file($iconPath)) continue;
    $size = @filesize($iconPath);
    if ($size === false || $size > STAXX_FILE_MAX) continue;
    $body = @file_get_contents($iconPath);
    if ($body === false) continue;

    $out[] = ['name' => $bareIcon, 'kind' => 'icon', 'size' => (int)$size,
      'why' => 'This is the picture the compose file uses as this stack\'s icon.',
      'needed' => true, 'needed_why' => 'the compose file uses it as this stack\'s icon',
      'b64' => base64_encode($body)];
    break; // there is only ever one icon, however many icon: lines name it
  }

  return $out;
}

/* ---------------------------------------------------------------------
 * PLAN_76 Phase 5 — packing what leaves.
 * --------------------------------------------------------------------- */

/**
 * If $name is the one nested shape staxx_export_pack() accepts — ".staxx/"
 * plus a valid companion filename — return that inner filename; otherwise ''.
 * Kept as its own function so the check is worded identically everywhere it
 * is made, rather than three copies drifting apart over time.
 */
function staxx_export_pack_record_icon(string $name): string {
  $prefix = STAXX_RECORD_DIR.'/';
  if (strncmp($name, $prefix, strlen($prefix)) !== 0) return '';
  $inner = substr($name, strlen($prefix));
  return staxx_valid_filename($inner) ? $inner : '';
}

/**
 * Build a zip from name-and-contents pairs, and nothing else.
 *
 * $pairs is a list of ['name' => ..., 'content' => ...] — or, for the one
 * icon entry staxx_export_sort() ever hands back, ['name' => ..., 'b64' =>
 * ...], its raw bytes still base64 rather than run through a text decoder
 * that would corrupt anything that is not valid UTF-8 (most icons on a real
 * server are PNGs, not SVGs). A pair carries exactly one of the two —
 * action.php's own validation for "export-pack" already refuses one
 * carrying both or neither. That is the ONLY shape this function can read —
 * there is no parameter here that could carry a stack's folder, and nothing
 * inside calls anything that resolves one. This is the plan's strongest
 * rule, and it is enforced by shape rather than vigilance: the function is
 * not being careful not to look at the real stack, it has no way to,
 * whatever it is handed.
 *
 * $stackName is used only to name the zip for the person saving it — never to
 * find a folder, a file, or anything else on disk. The caller (action.php's
 * "export-pack") is the only place that ever puts a real stack's path into
 * it, and even there it never reaches this function's own filesystem work.
 *
 * Every name is checked by staxx_valid_filename(), the same rule a companion
 * file is written under, with two deliberate exceptions. First, that function
 * also refuses the compose filenames themselves, because a second file by
 * that name would collide with the real compose file already on disk. There
 * is no "already on disk" here — this zip is built from nothing — and the
 * compose file is exactly what belongs in an export, so a name is accepted
 * whenever it is either a valid companion name or one of the compose
 * filenames. Second, a name of exactly ".staxx/" followed by a valid
 * companion name is also accepted — see staxx_export_pack_record_icon() —
 * because that is the one shape staxx_export_sort()'s icon allowlist ever
 * hands back. Nothing else may nest: staxx_valid_filename() forbids both a
 * slash and "..", so the inner half can only ever name a direct child of the
 * one ".staxx" subfolder this function creates for it, never anything above
 * or beside the temporary folder these files are written into.
 *
 * Built in a private folder of its own under STAXX_CFILE_TMP, using the same
 * `zip` shell command staxx_archive_stack() already uses — there is only one
 * way this plugin makes a zip. That folder is removed whether packing
 * succeeded or not.
 *
 * @param array<int, array{name:string, content?:string, b64?:string}> $pairs
 * @return string the zip's raw bytes, or '' plus $error.
 */
function staxx_export_pack(array $pairs, string $stackName, string &$error): string {
  $error = '';

  if (count($pairs) === 0) { $error = 'There is nothing to export.'; return ''; }
  if (count($pairs) > STAXX_EXPORT_FILES_MAX) {
    $error = 'That is '.count($pairs).' files, over the '.STAXX_EXPORT_FILES_MAX
           . '-file limit for one export.';
    return '';
  }

  $total = 0;
  $seen  = [];
  foreach ($pairs as $p) {
    $name = is_string($p['name'] ?? null) ? $p['name'] : '';

    if (!staxx_valid_filename($name) && !in_array(strtolower($name), STAXX_COMPOSE_FILENAMES, true)
        && staxx_export_pack_record_icon($name) === '') {
      $error = '"'.$name.'" is not a name this can export.';
      return '';
    }
    if (isset($seen[strtolower($name)])) {
      $error = '"'.$name.'" was given twice.';
      return '';
    }
    $seen[strtolower($name)] = true;

    // A b64 pair (the icon — see staxx_export_pack_record_icon()) is counted
    // by its DECODED length, not the base64 text's own length, or the size
    // cap this accounts for would be wrong by roughly a third.
    if (is_string($p['b64'] ?? null)) {
      $decoded = base64_decode($p['b64'], true);
      if ($decoded === false) {
        $error = '"'.$name.'" did not arrive intact.';
        return '';
      }
      $total += strlen($decoded);
    } else {
      $total += strlen(is_string($p['content'] ?? null) ? $p['content'] : '');
    }
    if ($total > STAXX_EXPORT_MAX) {
      $error = 'That export is '.round($total / 1024).' KiB, over the '
             . round(STAXX_EXPORT_MAX / 1024).' KiB limit for one download.';
      return '';
    }
  }

  if (!staxx_private_dir(STAXX_CFILE_TMP)) {
    $error = 'Could not prepare a place to build the export.';
    return '';
  }

  $work = STAXX_CFILE_TMP.'/export-'.bin2hex(random_bytes(8));
  if (!@mkdir($work, 0700, true)) {
    $error = 'Could not prepare a place to build the export.';
    return '';
  }
  $real = @realpath($work);
  if ($real === false) {
    $error = 'Could not prepare a place to build the export.';
    return '';
  }

  $zipBytes = '';
  try {
    foreach ($pairs as $p) {
      $name = (string)$p['name'];

      // The icon arrives as base64 rather than text — decoded here, not in
      // the browser or the endpoint, so the bytes are never passed through a
      // text decoder that would corrupt anything that is not valid UTF-8
      // (most icons on a real server are PNGs, not SVGs).
      if (is_string($p['b64'] ?? null)) {
        $bytes = base64_decode($p['b64'], true);
        if ($bytes === false) {
          $error = '"'.$name.'" did not arrive intact.';
          return '';
        }
      } else {
        $bytes = is_string($p['content'] ?? null) ? $p['content'] : '';
      }

      // The only name shape with a directory in it — create that one
      // subfolder on first use. is_dir() after a failed mkdir() covers the
      // second such file in the same export finding it already there.
      if (staxx_export_pack_record_icon($name) !== ''
          && !@mkdir($real.'/'.STAXX_RECORD_DIR, 0700, true) && !is_dir($real.'/'.STAXX_RECORD_DIR)) {
        $error = 'Could not prepare a place to build the export.';
        return '';
      }
      if (@file_put_contents($real.'/'.$name, $bytes) === false) {
        $error = 'Could not write "'.$name.'" while building the export.';
        return '';
      }
    }

    // A version marker, written by this function alone rather than accepted
    // from the browser — a bundle cannot be produced without one. Once
    // bundles exist in the wild, an importer needs to know what shape it has
    // been handed; without this, a bundle written today could never say what
    // it is, and the importer would be left sniffing at its contents. It
    // carries no machine name, user name, path or timestamp — the covering
    // note already inside the compose file is the anonymous record of when
    // and where from, and this must stay just as anonymous. Written last and
    // unconditionally, overwriting rather than refusing on the one-in-never
    // chance a pair already claimed this exact name — a stack cannot
    // actually supply a file here (the icon is the only nested entry
    // staxx_export_sort() ever hands back, and it is named for the picture,
    // not this marker), and the format identity matters more than a name
    // nobody real would collide with.
    if (!@mkdir($real.'/'.STAXX_RECORD_DIR, 0700, true) && !is_dir($real.'/'.STAXX_RECORD_DIR)) {
      $error = 'Could not prepare a place to build the export.';
      return '';
    }
    $marker = json_encode(['format' => 'staxx-bundle', 'version' => 1], JSON_PRETTY_PRINT);
    if (@file_put_contents($real.'/'.STAXX_RECORD_DIR.'/bundle.json', $marker) === false) {
      $error = 'Could not write the bundle marker while building the export.';
      return '';
    }

    // $stackName's only use anywhere in this function: a label on the
    // temporary zip file itself, never a path segment resolved against
    // anything real. Scrubbed to a safe character set the same way
    // staxx_archive_name() scrubs a stack's path for its own zip name.
    $label = $stackName !== '' ? preg_replace('/[^A-Za-z0-9._-]/', '-', str_replace('/', '-', $stackName)) : 'export';
    $zipPath = STAXX_CFILE_TMP.'/'.$label.'-'.bin2hex(random_bytes(4)).'.zip';
    $zipCode = 1;
    $zipOut  = staxx_sh(
      'cd '.escapeshellarg($real).' && zip -r -y -q '.escapeshellarg($zipPath).' . 2>&1',
      60,
      $zipCode
    );
    if ($zipCode !== 0 || !is_file($zipPath)) {
      @unlink($zipPath);
      $error = 'Could not build the export.'.($zipOut !== '' ? "\n\n".trim($zipOut) : '');
      return '';
    }

    $bytes = @file_get_contents($zipPath);
    @unlink($zipPath);
    if ($bytes === false) {
      $error = 'Could not read back the export once it was built.';
      return '';
    }
    $zipBytes = $bytes;
    return $zipBytes;
  } finally {
    // Removed on every path out of this function, success or refusal alike —
    // nothing this builds is worth keeping once the reply is on its way.
    staxx_rmtree($real, $real);
  }
}

/* ------------------------------------------------------- PLAN_101 — import --
 *
 * Reading a bundle back is the mirror image of staxx_export_pack() above,
 * with the direction of trust reversed. Exporting, StaXX wrote every byte in
 * the zip. Importing, the zip is a claim from somewhere else, and every name
 * inside it is untrusted until this has checked it — so nothing is extracted
 * until every name has passed, and what actually lands is checked again from
 * scratch rather than trusting the listing to have predicted it.
 */

/**
 * Walk an already-extracted bundle folder, refusing a symlink, a directory
 * other than the one record folder, or anything that resolves outside
 * $root. Returns the plain file paths found, relative to $root with forward
 * slashes, or null with $error set.
 *
 * Kept separate from staxx_bundle_read() only because it recurses one level
 * into the record folder — nothing here is reused anywhere else.
 *
 * @return string[]|null
 */
function staxx_bundle_walk(string $dir, string $root, string &$error): ?array {
  $entries = @scandir($dir);
  if ($entries === false) {
    $error = 'That bundle could not be read back after unpacking.';
    return null;
  }

  $out = [];
  foreach ($entries as $entry) {
    if ($entry === '.' || $entry === '..') continue;
    $path = $dir.'/'.$entry;

    // A link is refused before anything resolves it, same reasoning as
    // staxx_rmtree(): resolving first would either follow it somewhere real
    // (is_dir()) or report "outside the tree" for a target that is outside
    // by definition (realpath()) — neither is the right refusal to give.
    if (is_link($path)) {
      $error = 'This bundle contains a link, which is not something a bundle StaXX made would ever hold.';
      return null;
    }

    $rel = substr($path, strlen($root) + 1);

    if (is_dir($path)) {
      if ($rel !== rtrim(STAXX_RECORD_DIR, '/')) {
        $error = '"'.$rel.'" is a folder this bundle should not contain.';
        return null;
      }
      $real = @realpath($path);
      if ($real === false || ($real !== $root && strpos($real, $root.'/') !== 0)) {
        $error = 'This bundle tries to reach outside itself.';
        return null;
      }
      $sub = staxx_bundle_walk($path, $root, $error);
      if ($sub === null) return null;
      $out = array_merge($out, $sub);
      continue;
    }

    $real = @realpath($path);
    if ($real === false || ($real !== $root && strpos($real, $root.'/') !== 0)) {
      $error = 'This bundle tries to reach outside itself.';
      return null;
    }
    $out[] = $rel;
  }
  return $out;
}

/**
 * Validate and unpack an uploaded ".staxx" bundle. Writes nothing outside a
 * throwaway folder under STAXX_CFILE_TMP, which is removed on every path out
 * of this function, refusal included.
 *
 * The order below IS the safety, in the same sense staxx_rmtree()'s own
 * docblock means it: every entry's name is checked before anything is
 * extracted, so a crafted zip never gets as far as having a single byte of
 * itself written to disk; only then is it extracted; and only then is what
 * actually landed checked again from scratch, belt and braces against unzip
 * behaving differently from its own listing.
 *
 * @return array{compose:array{name:string,text:string},
 *               files:array<int,array{name:string,text:string,size:int}>,
 *               icon:?array{name:string,bytes:string,size:int},
 *               version:int, marked:bool}|null
 */
function staxx_bundle_read(string $bytes, string &$error): ?array {
  $error = '';

  if ($bytes === '') { $error = 'That bundle is empty.'; return null; }
  if (strlen($bytes) > STAXX_BUNDLE_MAX) {
    // Rounded UP, and in KiB the way staxx_export_pack() words its own caps:
    // a bundle one byte over 4 MiB rounds to "4 MiB, over the 4 MiB limit",
    // which reads like the code is wrong rather than the file being too big.
    $error = 'That bundle is '.ceil(strlen($bytes) / 1024).' KiB, over the '
           . round(STAXX_BUNDLE_MAX / 1024).' KiB limit for one bundle.';
    return null;
  }

  if (!staxx_private_dir(STAXX_CFILE_TMP)) {
    $error = 'Could not prepare a place to read the bundle.';
    return null;
  }
  $work = STAXX_CFILE_TMP.'/bundle-'.bin2hex(random_bytes(8));
  if (!@mkdir($work, 0700, true)) {
    $error = 'Could not prepare a place to read the bundle.';
    return null;
  }
  $real = @realpath($work);
  if ($real === false) {
    $error = 'Could not prepare a place to read the bundle.';
    return null;
  }

  try {
    $zipPath = $real.'/bundle.zip';
    if (@file_put_contents($zipPath, $bytes) === false) {
      $error = 'Could not write the bundle to a scratch file.';
      return null;
    }

    // Step 1: list the entries without extracting anything.
    $listCode = 1;
    $listOut  = staxx_sh('unzip -Z1 '.escapeshellarg($zipPath).' 2>&1', 20, $listCode);
    if ($listCode !== 0) {
      $error = 'That file is not a bundle StaXX can read.';
      return null;
    }
    $names = array_values(array_filter(explode("\n", $listOut), fn($n) => $n !== ''));
    if ($names === []) {
      $error = 'That bundle is empty.';
      return null;
    }
    if (count($names) > STAXX_EXPORT_FILES_MAX) {
      $error = 'That bundle holds '.count($names).' entries, over the '.STAXX_EXPORT_FILES_MAX
             . '-entry limit for one bundle.';
      return null;
    }

    // Step 2: every name checked before anything is extracted, and the WHOLE
    // bundle refused on the first bad one. An unrecognised entry means this
    // is not a bundle StaXX made, and guessing at what to do with it is
    // exactly how something unexpected ends up written to disk.
    $composeName    = '';
    $fileNames      = [];
    $iconName       = '';
    $markerSeen     = false;
    $recordDirEntry = STAXX_RECORD_DIR.'/';

    foreach ($names as $entry) {
      if ($entry[0] === '/' || $entry[0] === '\\') {
        $error = '"'.$entry.'" is not a name a bundle StaXX made would ever hold.';
        return null;
      }
      if (strpos($entry, '\\') !== false) {
        $error = '"'.$entry.'" holds a backslash, which is not a name a bundle StaXX made would ever hold.';
        return null;
      }
      if (strpos($entry, '..') !== false) {
        $error = '"'.$entry.'" tries to step outside the bundle, so the whole bundle is refused.';
        return null;
      }
      if (preg_match('/^[A-Za-z]:/', $entry)) {
        $error = '"'.$entry.'" names a drive, which is not a name a bundle StaXX made would ever hold.';
        return null;
      }
      if (substr($entry, -1) === '/') {
        // A bare directory entry is ordinary in a zip — the only one a
        // bundle StaXX made ever holds is the record folder itself.
        if ($entry === $recordDirEntry) continue;
        $error = '"'.$entry.'" is a folder this bundle should not contain.';
        return null;
      }

      if (in_array(strtolower($entry), STAXX_COMPOSE_FILENAMES, true)) {
        if ($composeName !== '') {
          $error = 'This bundle holds more than one compose file, so it is not clear which one to import.';
          return null;
        }
        $composeName = $entry;
        continue;
      }
      if ($entry === $recordDirEntry.'bundle.json') {
        $markerSeen = true;
        continue;
      }
      // The record folder's ONE permitted entry beyond the marker is the
      // picture, and it is recognised by its extension as well as its shape.
      // Without the extension test a flat ".staxx/record.json" reads as a
      // candidate picture and is only stopped later, when its bytes turn out
      // not to be any picture format — which works, but leaves the allowlist
      // resting on a check two steps away. A planted record file has to be
      // refused by its NAME.
      if (staxx_export_pack_record_icon($entry) !== ''
          && in_array(strtolower((string)pathinfo($entry, PATHINFO_EXTENSION)), STAXX_ICON_EXTS, true)) {
        if ($iconName !== '') {
          $error = 'This bundle holds more than one picture, so it is not clear which one is this stack\'s icon.';
          return null;
        }
        $iconName = $entry;
        continue;
      }
      if (staxx_valid_filename($entry)) {
        $fileNames[] = $entry;
        continue;
      }

      $error = '"'.$entry.'" is not a name this can import.';
      return null;
    }

    if ($composeName === '') {
      $error = 'This bundle has no compose file, so there is nothing to import.';
      return null;
    }

    // Step 3: extract, only now that every name has passed.
    $extractDir = $real.'/x';
    if (!@mkdir($extractDir, 0700, true)) {
      $error = 'Could not prepare a place to unpack the bundle.';
      return null;
    }
    $unzipCode = 1;
    staxx_sh('unzip -qq -o '.escapeshellarg($zipPath).' -d '.escapeshellarg($extractDir).' 2>&1', 30, $unzipCode);
    if ($unzipCode !== 0) {
      $error = 'That bundle could not be unpacked.';
      return null;
    }

    // Step 4: check what actually landed, rather than trusting the listing
    // above to have predicted it.
    $extractReal = @realpath($extractDir);
    if ($extractReal === false) {
      $error = 'That bundle could not be unpacked.';
      return null;
    }
    $expected = array_merge(
      [$composeName],
      $fileNames,
      $iconName !== '' ? [$iconName] : [],
      $markerSeen ? [$recordDirEntry.'bundle.json'] : []
    );
    $landed = staxx_bundle_walk($extractReal, $extractReal, $error);
    if ($landed === null) return null;
    foreach ($landed as $foundPath) {
      if (!in_array($foundPath, $expected, true)) {
        $error = '"'.$foundPath.'" was not in the bundle\'s own listing, so the bundle is refused.';
        return null;
      }
    }

    // Step 5: read. The compose file is validated exactly the way
    // staxx_save_stack() validates one before writing it — $extractReal is
    // passed as the project directory so a relative env_file: can resolve
    // against the companion files that were just unpacked alongside it.
    $composePath = $extractReal.'/'.$composeName;
    if (!is_file($composePath)) {
      $error = 'This bundle\'s compose file could not be found after unpacking.';
      return null;
    }
    $composeText = (string)@file_get_contents($composePath);
    $validateError = '';
    $warnings = null;
    if (!staxx_validate_compose($composeText, $validateError, $extractReal, $warnings)) {
      $error = 'This bundle\'s compose file is not valid: '.$validateError;
      return null;
    }

    $files = [];
    foreach ($fileNames as $fn) {
      $fp = $extractReal.'/'.$fn;
      if (!is_file($fp)) {
        $error = '"'.$fn.'" could not be found after unpacking.';
        return null;
      }
      $size = (int)@filesize($fp);
      if ($size > STAXX_FILE_MAX) {
        $error = '"'.$fn.'" is '.ceil($size / 1024).' KiB, over the '.round(STAXX_FILE_MAX / 1024)
               . ' KiB limit for a companion file.';
        return null;
      }
      // No bundle StaXX made ever carries a binary companion file — export
      // refuses to pack one in the first place — so one turning up here
      // means this bundle was not made by StaXX, whatever it claims.
      if (!staxx_looks_text($fp)) {
        $error = '"'.$fn.'" looks like a binary file, so it is refused rather than trusted.';
        return null;
      }
      $files[] = ['name' => $fn, 'text' => (string)@file_get_contents($fp), 'size' => $size];
    }

    $icon = null;
    if ($iconName !== '') {
      $ip = $extractReal.'/'.$iconName;
      if (!is_file($ip)) {
        $error = 'This bundle\'s picture could not be found after unpacking.';
        return null;
      }
      $iconSize = (int)@filesize($ip);
      if ($iconSize > STAXX_FILE_MAX) {
        $error = 'This bundle\'s picture is over the '.round(STAXX_FILE_MAX / 1024).' KiB limit.';
        return null;
      }
      $iconBody = (string)@file_get_contents($ip);
      $ext      = strtolower((string)pathinfo($iconName, PATHINFO_EXTENSION));
      if (!staxx_icon_is_picture($ext, $iconBody)) {
        $error = 'This bundle\'s picture is not actually a picture.';
        return null;
      }
      $icon = ['name' => basename($iconName), 'bytes' => $iconBody, 'size' => $iconSize];
    }

    // Step 6: the marker. Absent is accepted as version 1 — the only bundles
    // without one predate the marker existing at all.
    $version = 1;
    $marked  = false;
    if ($markerSeen) {
      $markerRaw  = (string)@file_get_contents($extractReal.'/'.STAXX_RECORD_DIR.'/bundle.json');
      $markerData = @json_decode($markerRaw, true);
      if (!is_array($markerData) || ($markerData['format'] ?? '') !== 'staxx-bundle'
          || !is_int($markerData['version'] ?? null)) {
        $error = 'This bundle\'s marker file is not one StaXX wrote, so the bundle is refused.';
        return null;
      }
      $version = (int)$markerData['version'];
      if ($version > 1) {
        $error = 'This bundle was made by a newer version of StaXX than the one on this server.';
        return null;
      }
      $marked = true;
    }

    return [
      'compose' => ['name' => $composeName, 'text' => $composeText],
      'files'   => $files,
      'icon'    => $icon,
      'version' => $version,
      'marked'  => $marked,
    ];
  } finally {
    // Removed on every path out, success or refusal alike — nothing this
    // reads is worth keeping once the reply is on its way.
    staxx_rmtree($real, $real);
  }
}

/**
 * How many values in a bundle's compose file still need filling in.
 *
 * Comment lines are skipped: the covering note an export writes names the
 * placeholder twice while explaining it, so counting the whole file reports
 * two more outstanding values than the file actually has.
 */
function staxx_bundle_placeholders(string $composeText): int {
  $n = 0;
  foreach (explode("
", $composeText) as $line) {
    if (substr(ltrim($line), 0, 1) === '#') continue;
    $n += substr_count($line, STAXX_PLACEHOLDER);
  }
  return $n;
}

/**
 * Create a new stack from a bundle staxx_bundle_read() already validated.
 * Never merges into or overwrites an existing stack — staxx_create_refusal()
 * is the same gate "Add stack" uses, called the same way it always refuses a
 * name already in use.
 *
 * Only ever writes the compose file (through staxx_save_stack(), so it gets
 * exactly the same validation and history capture an ordinary save gets),
 * the companion files (through staxx_write_file()) and the picture (through
 * staxx_icon_write(), straight into the new stack's own record folder).
 * The bundle marker is never written — it describes the bundle, not the
 * stack — and nothing else ever reaches the record folder, by allowlist
 * rather than by filter: a crafted bundle must not be able to plant a false
 * history or a rollback record naming an image this machine has never run.
 *
 * The stack is created stopped, full stop. This never leans on the
 * REPLACE-ME start guard — it simply never starts anything.
 *
 * A failure part-way through is reported plainly, saying what did land; it
 * never attempts a rollback, which could delete more than this call created.
 */
function staxx_bundle_write(array $bundle, string $rel, string &$error): bool {
  $error = '';

  if (!staxx_valid_path($rel)) {
    $error = STAXX_NAME_RULE;
    return false;
  }
  $refusal = staxx_create_refusal($rel, false);
  if ($refusal !== '') { $error = $refusal; return false; }

  $composeText = (string)($bundle['compose']['text'] ?? '');
  $saveError   = '';
  if (!staxx_save_stack($rel, $composeText, $saveError)) {
    $error = 'The compose file could not be written: '.$saveError;
    return false;
  }

  foreach ((array)($bundle['files'] ?? []) as $f) {
    $fname     = (string)($f['name'] ?? '');
    $ftext     = (string)($f['text'] ?? '');
    $fileError = '';
    if (!staxx_write_file($rel, $fname, $ftext, true, $fileError)) {
      $error = 'The stack was created, but "'.$fname.'" could not be written: '.$fileError;
      return false;
    }
  }

  $icon = $bundle['icon'] ?? null;
  if (is_array($icon)) {
    $iname  = (string)($icon['name'] ?? '');
    $ibytes = (string)($icon['bytes'] ?? '');
    // Checked again here rather than trusted from the caller: this function
    // is what turns a name into a path, so it is where the name has to be
    // proved safe, whatever validated it upstream.
    if (!staxx_valid_filename($iname)) {
      $error = 'The stack was created, but its picture is not named something this can write.';
      return false;
    }
    $target = staxx_stack_dir($rel).'/'.STAXX_RECORD_DIR.'/'.$iname;
    if (!staxx_icon_write($target, $ibytes)) {
      $error = 'The stack was created, but its picture could not be written.';
      return false;
    }
  }

  return true;
}

/**
 * Write one companion file, text or binary.
 *
 * Written to a temp file in the same directory and rename()'d into place, so
 * a reader never sees half a file — the same reasoning staxx_save_stack()
 * uses for the compose file itself.
 *
 * The bytes go down exactly as sent, text or binary alike. A file's own line
 * endings are the editor's to keep — a browser textarea hands its value back
 * as LF whatever went into it, so the page puts CRLF back for a file that had
 * it, and normalising here would undo that and reformat the file instead.
 * $isText no longer changes what is written; it stays because every caller
 * knows which kind it is holding and the reader reports the same distinction.
 */
function staxx_write_file(string $rel, string $file, string $body, bool $isText, string &$error): bool {
  $path = staxx_stack_file($rel, $file, $error);
  if ($path === '') return false;

  if (is_link($path)) {
    $error = 'That is a link, not a file. Links are shown but not edited here.';
    return false;
  }
  if (is_dir($path)) {
    $error = '"'.$file.'" is a folder, not a file.';
    return false;
  }

  if (strlen($body) > STAXX_FILE_MAX) {
    $error = 'That file is over the '.round(STAXX_FILE_MAX / 1024).' KiB limit for a companion file.';
    return false;
  }

  // The compose file itself never reaches here — staxx_valid_filename()
  // refuses those four names outright, so the editor cannot open it and the
  // form's own save is the only door to it. What does reach here is the
  // override, which is compose configuration every bit as much as the main
  // file: it is authored by hand, saved straight over the top, and had no
  // way back before this. Anything else in the folder is a companion file
  // and is not this stack's compose history.
  $mainPath = staxx_find_compose_file(dirname($path));
  if ($mainPath !== '' && staxx_is_override_name($file)) {
    $recordNote = '';
    if (!staxx_record_capture($rel, $file, $recordNote) && $recordNote !== '') {
      error_log('StaXX: history not kept for '.$rel.'/'.$file.': '.$recordNote);
    }
  }

  if (!staxx_atomic_write($path, $body, 0644, $failed)) {
    $error = $failed === 'write' ? 'Could not write '.$path
                                  : 'Could not save "'.$file.'" — the temporary file could not be put in place.';
    return false;
  }

  // The boot-drive shelf copy (PLAN_103) mirrors the stack's definition and
  // nothing else: the compose file, its override, and — since PLAN_129 — its
  // .env, without which a file full of ${PLACEHOLDERS} defines nothing. Any
  // other companion (a certificate, a script) never belongs on the shelf.
  if ($file === '.env' || ($mainPath !== '' && staxx_is_override_name($file))) {
    $bootNote = '';
    if (!staxx_boot_copy_stack($rel, $bootNote) && $bootNote !== '') {
      error_log('StaXX: boot copy not written for '.$rel.': '.$bootNote);
    }
  }
  return true;
}

/**
 * Delete one companion file. A link is unlinked, never followed; a directory
 * is refused — the caller means the stack's own delete for that.
 */
function staxx_delete_file(string $rel, string $file, string &$error): bool {
  $path = staxx_stack_file($rel, $file, $error);
  if ($path === '') return false;

  // Whether this is the override or the .env, checked before it is gone —
  // deleting either is a change to the stack's own definition, so the shelf
  // copy (PLAN_103) has to lose it too, the same as staxx_write_file() gives
  // it one. The variable keeps its old name; it means "part of the definition".
  $mainPath = staxx_find_compose_file(dirname($path));
  $isOverride = $file === '.env'
             || ($mainPath !== '' && staxx_is_override_name($file));

  if (is_link($path)) {
    if (!@unlink($path)) { $error = 'Could not delete "'.$file.'".'; return false; }
    if ($isOverride) staxx_boot_sync_after_delete($rel);
    return true;
  }
  if (is_dir($path)) {
    $error = '"'.$file.'" is a folder. Delete the stack itself if you want the folder gone.';
    return false;
  }
  if (!is_file($path)) {
    $error = 'There is no file called "'.$file.'" in this stack.';
    return false;
  }
  if (!@unlink($path)) {
    $error = 'Could not delete "'.$file.'".';
    return false;
  }
  if ($isOverride) staxx_boot_sync_after_delete($rel);
  return true;
}

/**
 * Re-run the shelf copy after an override is deleted, so PLAN_103's boot
 * copy drops the override it no longer needs to hold rather than going on
 * showing one that was just removed. staxx_boot_copy_stack() already skips
 * writing an override that is no longer on disk and unlinks a stale one
 * left over from an earlier copy — this just gives it the same chance
 * staxx_write_file() and staxx_save_stack() get, without a second version
 * of that logic here. A failure is only ever logged, same as every other
 * boot-copy call site — the delete this follows has already succeeded.
 */
function staxx_boot_sync_after_delete(string $rel): void {
  $bootNote = '';
  if (!staxx_boot_copy_stack($rel, $bootNote) && $bootNote !== '') {
    error_log('StaXX: boot copy not updated for '.$rel.': '.$bootNote);
  }
}

/** Rename one companion file within its own folder. */
function staxx_rename_file(string $rel, string $from, string $to, string &$error): bool {
  $fromPath = staxx_stack_file($rel, $from, $error);
  if ($fromPath === '') return false;
  $toPath = staxx_stack_file($rel, $to, $error);
  if ($toPath === '') return false;

  if (!file_exists($fromPath) && !is_link($fromPath)) {
    $error = 'There is no file called "'.$from.'" in this stack.';
    return false;
  }
  if (file_exists($toPath) || is_link($toPath)) {
    $error = 'There is already a file called "'.$to.'" in this stack.';
    return false;
  }
  if (!@rename($fromPath, $toPath)) {
    $error = 'Could not rename "'.$from.'" to "'.$to.'".';
    return false;
  }
  return true;
}

/**
 * Rename a stack — move its own directory to a new leaf name, without
 * changing which folder (if any) it sits in.
 *
 * The same shape as staxx_folder_assign(): validate, check the target is
 * not already taken, rename() on disk, return the new rel so the caller can
 * re-key itself. The collision check is staxx_folder_taken()'s logic
 * inlined rather than called — Stacks.php sits below Folders.php in the
 * include order and must not depend on it.
 */
function staxx_rename_stack(string $rel, string $newLeaf, ?string &$error = null): string {
  $error   = '';
  $newLeaf = trim($newLeaf);

  if (!staxx_valid_path($rel)) { $error = 'Invalid stack name.'; return ''; }
  if (!staxx_valid_name($newLeaf)) {
    $error = STAXX_NAME_RULE;
    return '';
  }

  $from = staxx_stack_dir($rel);
  if (!is_dir($from)) {
    $error = 'That stack is no longer there. Refresh the page and try again.';
    return '';
  }

  $folder = staxx_path_folder($rel);
  $newRel = $folder === '' ? $newLeaf : $folder.'/'.$newLeaf;
  if ($newRel === $rel) return $rel;

  $scan = staxx_scan_stacks();

  // A stack at the top level shares its namespace with folders — "jellyfin"
  // could be either — so only a top-level rename needs to check both. A
  // stack filed in a folder only has to avoid its siblings inside that same
  // folder; it cannot collide with a folder name at all, since its new path
  // sits one level below one.
  if ($folder === '') {
    foreach ($scan['folders'] as $f) {
      if (strcasecmp($f, $newLeaf) === 0) {
        $error = 'There is already a folder called "'.$newLeaf.'".';
        return '';
      }
    }
  }
  foreach ($scan['stacks'] as $s) {
    if ($s['rel'] === $rel) continue;                    // itself
    if ($s['folder'] !== $folder) continue;
    if (strcasecmp($s['leaf'], $newLeaf) === 0) {
      $error = 'There is already a stack called "'.$newLeaf.'"'
             . ($folder === '' ? '.' : ' in "'.$folder.'".');
      return '';
    }
  }

  // The scan above only knows about stacks and folders. A stray empty directory
  // is neither, and rename() onto an empty directory *succeeds* on Linux — so
  // without this the stray would be silently swallowed.
  $to = staxx_stack_root().'/'.$newRel;
  if (file_exists($to)) {
    $error = 'Something called "'.$newLeaf.'" is already there. Pick another name.';
    return '';
  }
  // PLAN_118 — the checks above only catch a leaf collision in the SAME
  // folder; a rename can just as easily produce the compose project name a
  // stack in some other folder already claims. $rel excludes this stack's
  // own current entry from the search, since it is the one being renamed.
  if (!staxx_name_free($newLeaf, $rel, $clashError)) {
    $error = $clashError;
    return '';
  }
  if (!@rename($from, $to)) {
    $error = 'Could not rename the stack on disk. Check the permissions on '.$from.'.';
    return '';
  }

  // The shelf copy (PLAN_103) is keyed by the same rel path as the store, so
  // a rename moves it there too: drop the copy filed under the old name and
  // write one under the new — never left both, and never overwrite either
  // silently. Both are logged-only failures; the rename on disk has already
  // succeeded and nothing here may undo it.
  staxx_boot_remove_stack($rel);
  $bootNote = '';
  if (!staxx_boot_copy_stack($newRel, $bootNote) && $bootNote !== '') {
    error_log('StaXX: boot copy not written for '.$newRel.': '.$bootNote);
  }

  staxx_scan_stacks_reset(); // moved the directory; see the function's own comment
  return $newRel;
}

/* -------------------------------------------------------------- run jobs -- */

/**
 * Compose commands this plugin is willing to run, and how.
 *
 * An allowlist rather than anything assembled from user input: the verb comes
 * from a button, and only these exist.
 *
 * Most verbs carry two argument strings: `args` for the whole stack and `svc`
 * for a single service. Either one can instead be an array of command
 * strings — a short sequence, run in order — rather than a single string; see
 * `restart` and `update` below and staxx_start_job(), which is what actually
 * walks that array. Every other verb uses a single string. Four of these
 * pairs are not the obvious mirror of each other:
 *
 *   stop      is the Stop button: `compose stop`, containers kept. `down` is
 *             the same at service scope and, at stack scope, removes them.
 *
 *   down/svc  is `stop`, not `down <service>`. `compose down` tears down the
 *             whole project's containers, networks and default volumes; it
 *             has no per-service meaning. `stop` leaves the container in
 *             place, so a later Start puts it back without recreating it.
 *
 *   up/svc    deliberately drops `--remove-orphans` — that flag is about
 *             containers whose service no longer exists in the file at all,
 *             which has nothing to do with scoping to one service — and just
 *             as deliberately keeps compose's own dependency behaviour:
 *             `up -d demo-frontend` also starts whatever it `depends_on`,
 *             because a front end started without its database is a
 *             container that immediately falls over.
 *
 *   restart   is not `compose restart` on its own. That command stops and
 *             starts the container that already exists, and a container's
 *             settings — its published ports above all — are fixed when it
 *             is built, so an edited compose file has no effect on it
 *             whatsoever. Someone who adds a port, presses Restart and finds
 *             the port missing has been told the change was applied when it
 *             was not. Unraid's own Apply on a template rebuilds the
 *             container, and Restart here means the same thing.
 *
 *             So it is two steps: `up -d` and then `restart`. Compose stamps
 *             each container with a hash of the settings it was built from
 *             and compares it, so `up -d` rebuilds exactly the containers
 *             whose settings changed and returns in milliseconds when none
 *             did — there is nothing for this plugin to track. `restart`
 *             then bounces the rest, which is the half `up -d` will not do
 *             on its own.
 *
 *             Not `up -d --force-recreate`, which would be one step and does
 *             both jobs at once: it rebuilds every container in the stack
 *             whether or not anything about it changed, and rebuilding
 *             throws away a container's logs. Restart is what you press when
 *             something is misbehaving, so destroying the evidence is the
 *             worst possible moment. Measured on a four-container stack:
 *             force-recreate 20.9s, this pair 10.5s when nothing changed.
 *
 *             `up -d` goes first for a second reason. The steps are chained
 *             with `&&`, so a file compose rejects fails there having
 *             disturbed nothing, rather than after the whole stack has
 *             already been bounced. The cost of the pair is that a container
 *             that DID change is started by the rebuild and then bounced
 *             again by the restart — wasted, but only for the ones that
 *             changed, and cheaper than the alternative for all the rest.
 *
 *   recreate  is the separate, honest verb for when the rebuild IS what you
 *             want, at either scope: `up -d --force-recreate`. It exists so
 *             the choice above is never quietly overridden — Restart keeps
 *             every guarantee described above, and this is the button you
 *             press instead when you actually want the logs gone.
 *
 *   remove    exists only at service scope; `down` already IS the stack-scope
 *             version of removing containers, so a second stack-scope entry
 *             would just be `down` under another name.
 *
 *   pull      fetches the new image onto disk and leaves everything running
 *             on what it already has — nothing about a live container
 *             changes. On its own, at either scope.
 *
 *   update    fetches the new image AND rebuilds the container on it: two
 *             commands run in sequence, `pull` then `up -d`, at both scopes.
 *             The pull half only fetches the new image onto disk — it does
 *             not touch the running container, which keeps using whatever
 *             image ID it already started with. `up -d` is the step that
 *             notices the service's tag now resolves to a different image ID
 *             and recreates the container on it, which is the only reason it
 *             is here at all: without it, "update" would just be `pull`
 *             wearing a more promising name.
 *
 * `config` has no service form because nothing in the menu ever asks for one
 * — "resolved settings" is a whole-file question.
 */
function staxx_job_verbs(): array {
  return [
    'up'       => ['args' => 'up -d --remove-orphans', 'svc' => 'up -d',             'label' => 'Start'],
    // Stop keeps the containers (a later Start brings them back as they were,
    // and Unraid's boot start can still find them). `down` removes them, so it
    // is never labelled Stop and no button sends it; renaming, archiving and
    // merging run it themselves.
    'stop'     => ['args' => 'stop',                   'svc' => 'stop',              'label' => 'Stop'],
    'down'     => ['args' => 'down',                   'svc' => 'stop',              'label' => 'Take down'],
    'restart'  => ['args' => ['up -d --remove-orphans', 'restart'],
                   'svc'  => ['up -d', 'restart'],                                   'label' => 'Restart'],
    'recreate' => ['args' => 'up -d --force-recreate --remove-orphans',
                   'svc'  => 'up -d --force-recreate',                              'label' => 'Recreate'],
    'pull'     => ['args' => 'pull',                   'svc' => 'pull',              'label' => 'Pull images'],
    'logs'     => ['args' => 'logs --tail 200',        'svc' => 'logs --tail 200',   'label' => 'Logs'],
    'config'   => ['args' => 'config',                                               'label' => 'Resolved settings'],
    'remove'   => [                                    'svc' => 'rm --stop --force', 'label' => 'Remove container'],
    'update'   => ['args' => ['pull', 'up -d --remove-orphans'],
                   'svc'  => ['pull', 'up -d'],                                      'label' => 'Update'],
    'rebuild'  => ['args' => ['build --pull', 'up -d --remove-orphans'],
                   'svc'  => ['build --pull', 'up -d'],                              'label' => 'Rebuild'],
    // PLAN_181 Part C — a roll-back whose target version is not on disk any
    // more (UPDATE_KEEP_IMAGES set to "no"). Service scope only: rollback
    // always names the services it is pointing back at, never the whole
    // stack. An explicit `pull` ahead of the recreate, rather than trusting
    // `up`'s own default "pull if missing" policy, so a registry that no
    // longer has this exact digest fails on the step named for it in the
    // job's own log, before anything is recreated.
    'rollback-pull' => ['svc' => ['pull', 'up -d --force-recreate'],                  'label' => 'Roll back'],
  ];
}

/**
 * PLAN_69 — the `--profile <name>` flags a stack-scope compose invocation
 * must carry, one per active profile, or '' when there is nothing to add.
 *
 * Only for the verbs that bring containers up or take them down — `pull`,
 * `logs`, `config` and `remove` need no profile to do their job. And only at
 * stack scope: naming a service starts or stops it regardless of its
 * profiles, which is compose's own rule, so a non-empty $names always
 * answers ''. `stop` must carry the same flags as `up` — compose reads
 * `--profile` when deciding which containers a command's arguments even
 * refer to, so an inactive profile's service would otherwise not be seen at
 * `stop` and `down` either, and appear to survive it.
 *
 * Split out of staxx_start_job() so it can be proved directly, without
 * detaching a real command — see tests/server/console.php.
 */
function staxx_profile_flags(string $rel, string $verb, array $names, string $file): string {
  if ($names) return '';
  if (!in_array($verb, ['up', 'stop', 'down', 'restart', 'recreate', 'update'], true)) return '';

  $declared = staxx_declared_profiles($file);
  if (!$declared) return '';

  $flags = '';
  foreach (staxx_profiles_active($rel, $declared) as $p) {
    $flags .= ' --profile '.escapeshellarg($p);
  }
  return $flags;
}

/**
 * Which settings in a compose file are still waiting to be filled in.
 *
 * A plain text search for STAXX_PLACEHOLDER, then a line-by-line reading of
 * the file to say WHICH setting each occurrence sits on — a raw grep for the
 * token tells nobody anything they can act on.
 *
 * This deliberately does not go through staxx_compose_meta(): that shells out
 * to `compose config`, and a placeholder sitting in a slot compose expects to
 * parse as a number or a mapping (a port, for instance) can make the whole
 * file fail to resolve, which would report nothing at all rather than the one
 * thing this function exists to report. A light line-scan of the raw text,
 * tracking nesting by indentation the way the file is actually written, reads
 * every case compose itself would refuse.
 *
 * Only the main file is read — an override reintroducing the placeholder in
 * a value the main file already fills is a corner case this stage does not
 * chase, and staxx_compose_files() is not consulted here.
 *
 * @return string[] human-readable descriptions, in the order found, deduplicated
 */
function staxx_placeholders(string $file): array {
  if ($file === '') return [];
  $text = @file_get_contents($file);
  if ($text === false || $text === '') return [];
  if (strpos($text, STAXX_PLACEHOLDER) === false) return [];

  // A short table of the enclosing key names worth a friendlier name than
  // their own, for the case where the line itself carries no name of its own
  // (a bare "- REPLACE-ME" list entry rather than "KEY=REPLACE-ME" or
  // "key: REPLACE-ME").
  $generic = [
    'ports'    => 'a port',
    'expose'   => 'a port',
    'volumes'  => 'a folder path',
    'networks' => 'a network setting',
    'secrets'  => 'a secret',
    'configs'  => 'a value',
  ];

  $describe = function (string $key) : string {
    $words = strtolower(str_replace(['_', '-'], ' ', $key));
    $words = trim(preg_replace('/\s+/', ' ', $words));
    return $words === '' ? 'a value' : 'the '.$words;
  };

  $found  = [];   // description => true, so insertion order survives dedup
  $stack  = [];   // [[indent, key], ...] — the ancestor chain, most specific last
  $currentService = '';
  $serviceIndent  = null;

  foreach (explode("\n", $text) as $line) {
    $trimmed = ltrim($line, " \t");
    if ($trimmed === '' || $trimmed[0] === '#') continue;
    $indent = strlen($line) - strlen($trimmed);

    // A leading "- " (a sequence item) is read one level in, so
    // "- key: value" tracks the same as "key: value" a step deeper.
    $body = $trimmed;
    if (substr($body, 0, 2) === '- ') { $body = substr($body, 2); $indent += 2; }

    $key = null;
    if (preg_match('/^([A-Za-z0-9_.\-]+)\s*:(.*)$/', $body, $m)) {
      $key   = $m[1];
      $value = $m[2];

      while ($stack && $stack[count($stack) - 1][0] >= $indent) array_pop($stack);
      $parent = $stack ? $stack[count($stack) - 1][1] : '';
      if ($parent === 'services') { $currentService = $key; $serviceIndent = $indent; }
      elseif ($serviceIndent !== null && $indent <= $serviceIndent) {
        $currentService = ''; $serviceIndent = null;
      }
      $stack[] = [$indent, $key];

      if (strpos($value, STAXX_PLACEHOLDER) === false) continue;
      $desc = $describe($key);
    } else {
      if (strpos($body, STAXX_PLACEHOLDER) === false) continue;
      // A bare list entry. "NAME=REPLACE-ME" (an environment-style line)
      // names itself; otherwise fall back to whichever key this list sits
      // under (e.g. "ports"), or "a value" if even that is unclear.
      if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\s*=/', $body, $m2)) {
        $desc = $describe($m2[1]);
      } else {
        while ($stack && $stack[count($stack) - 1][0] >= $indent) array_pop($stack);
        $parent = $stack ? $stack[count($stack) - 1][1] : '';
        $desc = $generic[$parent] ?? 'a value';
      }
    }

    if ($currentService !== '') $desc .= ' (in service '.$currentService.')';
    $found[$desc] = true;
  }

  return array_keys($found);
}

/** The retired or review-lock refusal for acting on $stack, or '' when
 *  neither applies. $purpose ends the review sentence ("starting it"). */
function staxx_stack_locked(string $stack, string $purpose): string {
  $retiredInto = staxx_retired_into($stack);
  if ($retiredInto !== '') {
    return 'This stack was retired into "'.$retiredInto.'" and cannot be started. Remove it '
         . 'from its row once the new stack is confirmed working, or delete NEEDS-REVIEW.md '
         . 'and the "retired" profile lines to bring it back.';
  }
  if (staxx_review_locked($stack)) {
    return 'This stack was imported and has not been reviewed yet. Open it, read '
         . STAXX_REVIEW_FILE . ', then choose "Take over and start" or "Clear the lock only"'
         . ' before '.$purpose.'.';
  }
  return '';
}

/** Every check a per-stack command shares, in the order they refuse: a
 *  valid name, the $off refusal when a setting has the feature switched
 *  off, the retired and review locks, compose and Docker present, a compose
 *  file, and $service a member of it ('' skips that). Returns the compose
 *  file, or '' with $error set. */
function staxx_stack_gate(string $stack, string $purpose, string $service, string &$error, string $off = ''): string {
  if (!staxx_valid_path($stack)) { $error = 'Invalid stack name.'; return ''; }
  if ($off !== '') { $error = $off; return ''; }
  $error = staxx_stack_locked($stack, $purpose);
  if ($error !== '') return '';
  if (staxx_compose_cmd() === '') { $error = 'Compose is not installed, so nothing can be run.'; return ''; }
  if (!staxx_docker_running()) { $error = 'The Docker service is not running.'; return ''; }
  $file = staxx_find_compose_file(staxx_stack_dir($stack));
  if ($file === '') { $error = 'No compose file found in this stack.'; return ''; }
  if ($service !== '' && !isset(staxx_compose_meta($file)['services'][$service])) {
    $error = 'No service called "'.$service.'" in this stack.';
    return '';
  }
  return $file;
}

/* ------------------------------------------------ host-network port clashes -- */

/**
 * Which of a stack's services (limited to $only when given) say
 * `network_mode: host`. Such a service has no `ports:` for StaXX or Docker's
 * own check to read — the app picks its port inside itself — so a clash only
 * shows once it has started and exited.
 *
 * @param  string[] $only
 * @return string[]
 */
function staxx_hostport_services(string $file, array $only = []): array {
  $found = [];
  foreach (staxx_compose_meta($file)['services'] as $svc => $meta) {
    if (($meta['netMode'] ?? '') !== 'host') continue;
    if ($only && !in_array((string)$svc, $only, true)) continue;
    $found[] = (string)$svc;
  }
  return $found;
}

/**
 * The port a log line says it could not open, or 0 when no line in $log
 * reports an address already in use with a port beside it. Covers nginx
 * (`bind() to 0.0.0.0:80 failed (98: Address in use)`), Go (`listen tcp
 * :8080: bind: address already in use`) and Node (`EADDRINUSE: address already
 * in use :::3000`). The port is the `:digits` nearest the phrase, because a
 * timestamp's `12:34` sits on the same line and must never win.
 */
function staxx_hostport_log_port(string $log): int {
  foreach (preg_split('/\R/', $log) as $line) {
    if (!preg_match('/address (?:already )?in use/i', $line, $m, PREG_OFFSET_CAPTURE)) continue;
    $from = $m[0][1];
    $to   = $from + strlen($m[0][0]);
    if (!preg_match_all('/:(\d{1,5})(?!\d)/', $line, $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) continue;
    $best = 0;
    $gap  = PHP_INT_MAX;
    foreach ($all as $c) {
      $port = (int)$c[1][0];
      if ($port < 1 || $port > 65535) continue;
      $s = $c[0][1];
      $e = $s + strlen($c[0][0]);
      $d = $e <= $from ? $from - $e : ($s >= $to ? $s - $to : 0);
      if ($d < $gap) { $gap = $d; $best = $port; }
    }
    if ($best > 0) return $best;
  }
  return 0;
}

/**
 * One sentence saying who holds $port. $ss (`ss -ltnpH` output for that port),
 * $cgroup (that process's /proc/<pid>/cgroup text) and $dockerName (the
 * container's name) are read from the server when null; a suite hands them
 * in so no real port is needed.
 */
function staxx_hostport_owner(int $port, ?string $ss = null, ?string $cgroup = null, ?string $dockerName = null): string {
  if ($ss === null) {
    $ss = staxx_sh('ss -ltnpH '.escapeshellarg('( sport = :'.$port.' )'), 5);
  }
  if (!preg_match('/users:\(\("([^"]+)",pid=(\d+)/', $ss, $m)) {
    return 'Port '.$port.' was in use when it started.';
  }
  $proc = preg_replace('/[^A-Za-z0-9._-]/', '', $m[1]);
  if ($cgroup === null) $cgroup = (string)@file_get_contents('/proc/'.(int)$m[2].'/cgroup');

  // Checked first: a container's own nginx is not Unraid's web page.
  if (preg_match('/[0-9a-f]{64}/', $cgroup, $c)) {
    $who = $dockerName;
    if ($who === null) {
      $who = trim(staxx_sh(escapeshellarg(staxx_docker_bin()).' inspect -f '
                           .escapeshellarg('{{.Name}}').' '.escapeshellarg($c[0]), 5));
    }
    $who = ltrim($who, '/');
    if ($who === '') $who = substr($c[0], 0, 12);
    return 'Port '.$port.' is already used by the app '.$who.'.';
  }
  if ($proc === 'nginx' || $proc === 'emhttpd') {
    return 'Port '.$port.' is already used by Unraid\'s own web page.';
  }
  return 'Port '.$port.' is already used by '.($proc !== '' ? $proc : 'another program').' on the server.';
}

/**
 * After a start: for each of this stack's host-network containers (limited to
 * the services in $only when given) that has exited or is restarting, read
 * its recent log and print one plain sentence per port clash, into the job
 * log. Returns how many clashes were found; the job turns that into a failed
 * exit. $rows, $ss and $cgroup are injectable for the suite: $rows is a list
 * of ['name', 'service', 'mode', 'state', 'log'].
 *
 * @param  string[] $only
 * @param  ?array   $rows
 */
function staxx_hostport_check(string $name, array $only = [], ?array $rows = null, ?string $ss = null, ?string $cgroup = null): int {
  if ($rows === null) {
    $rows = [];
    $file = staxx_find_compose_file(staxx_stack_dir($name));
    $project = staxx_stack_project_guess($file, staxx_path_leaf($name));
    if ($project === '') return 0;
    $docker = escapeshellarg(staxx_docker_bin());
    $ids = preg_split('/\s+/', trim(staxx_sh($docker.' ps -aq --filter '
             .escapeshellarg('label=com.docker.compose.project='.$project), 10)), -1, PREG_SPLIT_NO_EMPTY);
    $ids = array_values(array_filter($ids, fn($i) => preg_match('/^[0-9a-f]{12,64}$/', $i)));
    if (!$ids) return 0;
    // A real tab between the fields: `docker inspect --format` must never be
    // given the two characters \t (see staxx_appwatch_snapshot()'s comment).
    $fmt = implode("\t", ['{{.Name}}', '{{index .Config.Labels "com.docker.compose.service"}}',
                          '{{.HostConfig.NetworkMode}}', '{{.State.Status}}', '{{.Id}}']);
    $out = staxx_sh($docker.' inspect --format '.escapeshellarg($fmt).' '
                    .implode(' ', array_map('escapeshellarg', $ids)), 15);
    foreach (explode("\n", $out) as $line) {
      $f = explode("\t", $line);
      if (count($f) < 5) continue;
      $rows[] = ['name' => ltrim($f[0], '/'), 'service' => $f[1], 'mode' => $f[2],
                 'state' => $f[3], 'id' => $f[4], 'log' => null];
    }
  }

  $found = 0;
  foreach ($rows as $r) {
    if (($r['mode'] ?? '') !== 'host') continue;
    if (!in_array($r['state'] ?? '', ['exited', 'restarting'], true)) continue;
    if ($only && !in_array((string)($r['service'] ?? ''), $only, true)) continue;
    // --since keeps a restarted container's older failures from an earlier
    // start from being read as this one's.
    $log = $r['log'] ?? staxx_sh(escapeshellarg(staxx_docker_bin()).' logs --tail 50 --since 2m '
                                 .escapeshellarg((string)$r['id']).' 2>&1', 10);
    $port = staxx_hostport_log_port($log);
    if ($port === 0) continue;
    echo $r['name'].' stopped straight away: it could not open port '.$port.'. '
       . staxx_hostport_owner($port, $ss, $cgroup)
       . " Change the port this app listens on, then start it again.\n";
    $found++;
  }
  return $found;
}

/**
 * The shell command that runs the check above for one stack, as its own
 * `php -r`, built the way staxx_leftovers_restart_job() builds its own: every
 * value goes through var_export, never spliced raw.
 *
 * @param string[] $only
 */
function staxx_hostport_step(string $name, array $only): string {
  return staxx_php_bin().' -r '.escapeshellarg(
    'require '.var_export(__DIR__.'/Stacks.php', true).'; '
    .'exit(staxx_hostport_check('.var_export($name, true).', '.var_export(array_values($only), true).') > 0 ? 1 : 0);'
  ).' 2>&1';
}

/**
 * After a start (PLAN_251): for each of this stack's containers (limited to
 * the services in $only when given) that is restarting, or has exited with a
 * non-zero code, print a plain block into the job log saying it stopped again
 * and quoting the app's own last complaint, then return how many there were;
 * the job turns that into a failed exit. A host-network container that died on
 * a taken port is left to staxx_hostport_check(), which says more about it.
 * $rows is injectable for the suite: a list of ['name', 'service', 'mode',
 * 'state', 'exit', 'log'].
 *
 * @param  string[] $only
 * @param  ?array   $rows
 */
function staxx_crash_check(string $name, array $only = [], ?array $rows = null): int {
  if ($rows === null) {
    $rows = [];
    $file = staxx_find_compose_file(staxx_stack_dir($name));
    $project = staxx_stack_project_guess($file, staxx_path_leaf($name));
    if ($project === '') return 0;
    $docker = escapeshellarg(staxx_docker_bin());
    $ids = preg_split('/\s+/', trim(staxx_sh($docker.' ps -aq --filter '
             .escapeshellarg('label=com.docker.compose.project='.$project), 10)), -1, PREG_SPLIT_NO_EMPTY);
    $ids = array_values(array_filter($ids, fn($i) => preg_match('/^[0-9a-f]{12,64}$/', $i)));
    if (!$ids) return 0;
    // A real tab between the fields, as in staxx_hostport_check().
    $fmt = implode("\t", ['{{.Name}}', '{{index .Config.Labels "com.docker.compose.service"}}',
                          '{{.HostConfig.NetworkMode}}', '{{.State.Status}}', '{{.State.ExitCode}}', '{{.Id}}']);
    $out = staxx_sh($docker.' inspect --format '.escapeshellarg($fmt).' '
                    .implode(' ', array_map('escapeshellarg', $ids)), 15);
    foreach (explode("\n", $out) as $line) {
      $f = explode("\t", $line);
      if (count($f) < 6) continue;
      $rows[] = ['name' => ltrim($f[0], '/'), 'service' => $f[1], 'mode' => $f[2],
                 'state' => $f[3], 'exit' => (int)$f[4], 'id' => $f[5], 'log' => null];
    }
  }

  $found = 0;
  foreach ($rows as $r) {
    $restarting = ($r['state'] ?? '') === 'restarting';
    if (!$restarting && !(($r['state'] ?? '') === 'exited' && (int)($r['exit'] ?? 0) !== 0)) continue;
    if ($only && !in_array((string)($r['service'] ?? ''), $only, true)) continue;
    $log = $r['log'] ?? staxx_sh(escapeshellarg(staxx_docker_bin()).' logs --tail 40 '
                                 .escapeshellarg((string)$r['id']).' 2>&1', 10);
    if (($r['mode'] ?? '') === 'host' && staxx_hostport_log_port($log) > 0) continue;

    // The last line that reads like a complaint, else the last line at all.
    $lines = array_values(array_filter(array_map(
      fn($l) => trim(preg_replace('/\x1b\[[0-9;]*m/', '', $l)), preg_split('/\R/', $log)), 'strlen'));
    $pick = '';
    foreach ($lines as $l) if (preg_match('/error|fatal|failed|cannot|unable|invalid/i', $l)) $pick = $l;
    if ($pick === '' && $lines) $pick = end($lines);
    if (strlen($pick) > 200) $pick = substr($pick, 0, 200);

    echo $r['name'].' started, then stopped again straight away'.($restarting ? ' and keeps restarting' : '').".\n";
    echo $pick !== ''
      ? "Its last message: '".$pick."'\nThis is the app's own complaint, not something StaXX changed. Open its log for more.\n"
      : "It printed no message before it stopped. Open its log for more.\n";
    $found++;
  }
  return $found;
}

/**
 * The shell command that runs the crash check above for one stack, as its own
 * `php -r` like staxx_hostport_step(). It waits five seconds first; the job
 * has already waited five, so the look comes ten seconds after the start.
 *
 * @param string[] $only
 */
function staxx_crash_step(string $name, array $only): string {
  return staxx_php_bin().' -r '.escapeshellarg(
    'require '.var_export(__DIR__.'/Stacks.php', true).'; sleep(5); '
    .'exit(staxx_crash_check('.var_export($name, true).', '.var_export(array_values($only), true).') > 0 ? 1 : 0);'
  ).' 2>&1';
}

/**
 * The detached shell command for a job: enter $dir, run $chain, report the
 * chain's exit code. With a $check (a host-network stack that starts
 * something) and a chain that succeeded, it waits five seconds for a bad port
 * to make the app exit, runs the check, and reports 1 when the check found a
 * clash. A chain that failed keeps its own code, and a check that merely
 * crashed (not exit 1) never fails a start that worked.
 */
function staxx_job_inner(string $dir, string $chain, string $check = '', string $after = ''): string {
  $head = 'cd '.escapeshellarg($dir).' && '.$chain;
  // $after is a best-effort step that runs only when the chain succeeded and
  // never changes the reported code (the proxy and DNS step after a start).
  $tail = $after === '' ? '' : ' if [ "$rc" -eq 0 ]; then '.$after.' || true; fi;';
  if ($check === '') return $head.'; rc=$?;'.$tail.' echo "'.STAXX_JOB_END.' $rc"';
  return $head.'; rc=$?; if [ "$rc" -eq 0 ]; then sleep 5; '.$check
       .'; [ "$?" -ne 1 ] || rc=1; fi;'.$tail.' echo "'.STAXX_JOB_END.' $rc"';
}

/**
 * Start a compose command in the background and return a job id.
 *
 * These commands are slow — pulling an image can take minutes — and a web
 * request that waits for them will simply time out. So the command is detached
 * and its output collected in a file, which the page then follows.
 *
 * @param string|array $service '' (or an empty list) for the whole stack, one
 *                               compose service name, or a list of several —
 *                               a rollback across several services needs one
 *                               job naming all of them, not several racing
 *                               each other against the same project.
 */
function staxx_start_job(string $name, string $verb, string &$error, $service = ''): string {
  $error = '';

  // Normalise to a list once, up front, so every check and every step below
  // reads $names rather than juggling the string-or-array shape itself.
  // An empty list means whole-stack scope, exactly as '' always has.
  $names = is_array($service) ? array_values($service) : ($service === '' ? [] : [$service]);

  $verbs = staxx_job_verbs();
  if (!isset($verbs[$verb]))       { $error = 'Unknown action.';     return ''; }
  if (!staxx_valid_path($name)) { $error = 'Invalid stack name.'; return ''; }

  // Checked before anything about the environment, and before the scope
  // split below, so a locked stack is refused for the right reason — and at
  // every scope, whole-stack or single-service — even when compose or docker
  // also happen to be unavailable.
  $error = staxx_stack_locked($name, 'starting it');
  if ($error !== '') return '';

  // A container Docker knows under a name this stack pins, and belonging to
  // no compose project, is a template's own container: compose cannot create
  // ours beside it, so `up` fails on Docker's raw "name already in use" and
  // says nothing about the way out. Read off the verb table rather than a
  // list of verb names, so a verb added later that brings containers up is
  // covered without anyone remembering to come back here.
  //
  // Whole-stack scope only. A single service can only ever collide with this
  // stack's own container, which carries this project's compose label and so
  // is never among the holders below.
  $brings = $verbs[$verb]['args'] ?? '';
  $brings = is_array($brings) ? $brings : [$brings];
  $startsSomething = false;
  foreach ($brings as $step) if (strpos($step, 'up ') === 0) $startsSomething = true;

  if (!$names && $startsSomething) {
    $holders = array_map(fn($t) => $t['name'], staxx_foreign_holders($name));
    if ($holders) {
      $error = (count($holders) === 1
                 ? 'The container '.$holders[0].' is'
                 : 'The containers '.implode(' and ', $holders).' are')
             . ' already using a name this stack needs, so starting it would fail. '
             . 'Choose "Take over and start" from this stack\'s menu instead — it sets '
             . 'that container aside and starts this stack in its place.';
      return '';
    }
  }

  $cmd = staxx_compose_cmd();
  if ($cmd === '') { $error = 'Compose is not installed, so nothing can be run.'; return ''; }
  if (!staxx_docker_running()) { $error = 'The Docker service is not running.'; return ''; }

  // Pick the scope-appropriate argument string, and fail loudly rather than
  // silently falling back to the other scope — running the wrong one of
  // these against the wrong target is exactly the kind of mistake this
  // allowlist exists to make impossible. Deliberately ahead of the compose
  // file lookup below: it depends on nothing but the verb table itself, so a
  // request for the wrong scope is refused for that reason even when the
  // stack does not exist on disk either — which is what lets
  // tests/server/console.php prove the scope rule with a made-up stack name
  // and never go anywhere near a real compose file.
  $args = $names ? ($verbs[$verb]['svc'] ?? '') : ($verbs[$verb]['args'] ?? '');
  // A verb with no form for a given scope simply has no key for it — `remove`
  // carries no `args` at all, `config` no `svc` — so the `?? ''` above is what
  // actually catches those. The `[]` test alongside it is
  // belt and braces for a verb that one day declares an explicitly empty
  // list of steps rather than omitting the key: an empty chain would
  // otherwise build a command that runs nothing and then reports success.
  if ($args === '' || $args === []) {
    $error = $names
      ? 'That action cannot be run against a single container.'
      : 'That action cannot be run against a whole stack.';
    return '';
  }
  // Normalise to a list of steps. Most verbs supply a single string, which
  // becomes a one-element list here and behaves exactly as it always has;
  // `restart` and `update` supply their pair of steps already.
  $steps = is_array($args) ? $args : [$args];

  $dir  = staxx_stack_dir($name);
  $file = staxx_find_compose_file($dir);
  if ($file === '') { $error = 'No compose file found in this stack.'; return ''; }
  $files = staxx_compose_files($file);

  // Catches a compose file dropped into this folder by hand and started
  // without ever being opened here first — the one window the editor's own
  // seed call cannot cover. A no-op once any history exists, so this can
  // only ever do real work on the very first run against such a stack.
  // Never blocks the run itself: a job is what was asked for, not a history
  // entry.
  $seedNote = '';
  if (!staxx_record_seed($name, $seedNote) && $seedNote !== '') {
    error_log('StaXX: history not seeded for '.$name.': '.$seedNote);
  }

  // A file still holding STAXX_PLACEHOLDER cannot be started — half-filled
  // either way, so this applies at both whole-stack and single-service scope.
  // Only for a verb that actually brings something up: `down`, `logs` and the
  // like are harmless against a file nobody has finished filling in yet.
  if ($startsSomething) {
    $waiting = staxx_placeholders($file);
    if ($waiting) {
      $shown = array_slice($waiting, 0, 6);
      $more  = count($waiting) - count($shown);
      $list  = implode(', ', $shown).($more > 0 ? ', and '.$more.' more' : '');
      // Spelled out for small counts, the same way the rest of the plugin's
      // messages read as sentences rather than a number stapled to a noun.
      $words = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten'];
      $n     = count($waiting);
      $count = $words[$n] ?? (string)$n;
      $error = ($n === 1
                 ? $count.' value still needs filling in: '.$list.'. Open the stack and fill it in.'
                 : $count.' values still need filling in before this stack can start: '
                   .$list.'. Open the stack and fill them in.');
      return '';
    }
  }

  // A file naming a network this box does not have looks perfectly valid
  // and fails only at `up`, after whatever a `pull` step already downloaded
  // — see PLAN_140. $startsSomething already covers both scopes here: every
  // verb's whole-stack and per-service step lists agree on whether either
  // begins with `up `, so one flag answers for both. `pull` on its own never
  // reaches this at all, since fetching an image needs no network of the
  // stack's.
  if ($startsSomething) {
    $missingNets = staxx_missing_external_networks((string)@file_get_contents($file));
    if ($missingNets) {
      $missName = array_key_first($missingNets);
      $closest  = $missingNets[$missName];
      $error = 'This stack needs a network called "'.$missName.'", and this server has no '
             . 'network by that name.'
             . ($closest !== '' ? ' The nearest is "'.$closest.'".' : '')
             . ' Open the stack and change its network, then try again.';
      return '';
    }
  }

  if ($names) {
    // The allowlist for a service name: each must be a key of the services
    // the compose file itself declares, the same shape of guarantee
    // staxx_valid_name() gives for stack names. A regex on the shape of
    // the string would accept a service that simply does not exist in this
    // stack; this is a real membership check against the file.
    $services = staxx_compose_meta($file)['services'];
    foreach ($names as $one) {
      if (!isset($services[$one])) {
        $error = 'No service called "'.$one.'" in this stack.';
        return '';
      }
    }
    // Belt and braces on top of that allowlist: even a validated name is
    // quoted before it reaches the shell, rather than trusted to already be
    // shell-safe. Every step gets every name appended, not just the
    // first — a multi-step verb like `update` runs `pull` and `up -d` as two
    // separate compose invocations, and both have to be scoped to the same
    // services or the second would quietly act on the whole stack instead.
    // Several names on one step (`compose up -d --force-recreate a b`) is
    // also what lets a multi-service rollback recreate every chosen service
    // in one job, rather than several racing each other on the same project.
    $quoted = implode(' ', array_map('escapeshellarg', $names));
    $steps  = array_map(fn($step) => $step.' '.$quoted, $steps);
  }

  // Each step becomes its own `compose -f <file> <step>` invocation, and the
  // chain below is what actually runs — `restart` is `up -d` and `restart`
  // back to back in the same shell command, not two separate jobs. Two things
  // about how they are joined matter enough to spell out:
  //
  // `2>&1` is attached to EVERY step here, not once at the end of the chain.
  // In `A && B 2>&1` the redirect binds only to B — a shell redirection
  // attaches to the command it trails, not to the whole `&&` list — so a
  // failing A would send its error straight to the real stderr, which
  // nothing here is reading, and the output panel would show an empty log
  // for exactly the case the user most needs to read: the pull that failed.
  //
  // The steps are joined with `&&`, not `;`, just as deliberately. `;` would
  // run `up -d` regardless of whether `pull` succeeded, recreating the
  // container on whatever image it already has — doing nothing useful, but
  // reporting success while it does it. `&&` short-circuits on the first
  // failure, so `$?` right after the chain is that failing step's own exit
  // code, and the `STAXX_JOB_END $?` line below reports the real failure
  // instead of the exit code of a step that never ran.
  // PLAN_69 — compose's own global --profile flag has to come before the
  // subcommand, not after it, so it is spliced in here rather than appended
  // to $step. See staxx_profile_flags() for which verbs and which scope
  // this applies to.
  $profileFlags = staxx_profile_flags($name, $verb, $names, $file);

  // A verb that creates containers carries Unraid's labels as the last -f on
  // every one of its steps (so a pull + up pair stays one set of files). The
  // line shown below leaves the generated file out: it is not the author's.
  $runFiles = $startsSomething ? staxx_run_files($file) : $files;
  // A pull is tried once more, a minute later, when the registry answered
  // "toomanyrequests: retry-after" (ghcr.io does this for a moment at the top
  // of the hour). Docker Hub's quota refusal reads "You have reached your pull
  // rate limit" instead and is deliberately not matched: waiting a minute
  // would not help it. The grep reads the job's own log, which the pull wrote
  // to as it ran. If the retry fails too, or the failure was something else,
  // the group exits non-zero and the `&&` chain still stops before `up -d`.
  $invocations = array_map(function ($step) use ($cmd, $runFiles, $profileFlags) {
    $inv = $cmd.' '.staxx_compose_file_args($runFiles).$profileFlags.' '.$step.' 2>&1';
    if (!preg_match('/^pull(\s|$)/', $step)) return $inv;
    return $inv.' || { grep -q '.escapeshellarg('toomanyrequests: retry-after').' '.STAXX_LOG_MARK
      .' && echo '.escapeshellarg('The registry was busy for a moment. Trying again in a minute.')
      .' && sleep 60 && '.$inv.'; }';
  }, $steps);
  $chain = implode(' && ', $invocations);

  // A host-network service has no `ports:` for anything to check beforehand,
  // so after a start the job looks once at whether it stopped on a taken port.
  // Nothing about it is in $shown: the line shown is what compose ran.
  $hostSvcs = $startsSomething ? staxx_hostport_services($file, $names) : [];
  // After a start the whole stack's proxy and DNS entries are reconciled with
  // its file (a service's address is only known once its container runs).
  // Verbs that only start or recreate; not stop, pull or remove.
  // Expose.php is loaded here rather than relied on: the scheduled update run
  // (scripts/update-check) starts jobs without the endpoint's includes, and
  // an update is exactly when Docker can hand out a new address.
  $exposeStep = '';
  $starts = in_array($verb, ['up', 'restart', 'recreate', 'update', 'rebuild', 'rollback-pull'], true);
  if ($starts) require_once __DIR__.'/Expose.php';
  if ($starts && staxx_expose_has_work($name)) {
    $exposeStep = staxx_php_bin().' '.escapeshellarg(STAXX_ROOT.'/scripts/expose-sync').' '.escapeshellarg($name).' '.escapeshellarg('stack started').' 2>&1';
  }
  // After a start both looks run, one after the other; either finding
  // something fails the job (exit 1 from the group), a crash of the check
  // itself fails nothing. The group is a subshell so its `exit` ends only it.
  $check = '';
  if ($startsSomething) {
    $check = staxx_crash_step($name, $names);
    if ($hostSvcs) {
      $check = '( '.staxx_hostport_step($name, $hostSvcs).'; a=$?; '.$check
             . '; b=$?; if [ "$a" -eq 1 ] || [ "$b" -eq 1 ]; then exit 1; fi; exit 0 )';
    }
  }
  $inner = staxx_job_inner($dir, $chain, $check, $exposeStep);

  // The log's first line is what the output panel shows above the command's
  // own output, so it has to say what actually ran — service name included,
  // every file in play (a two-file stack's override is otherwise invisible
  // here), and every step of the chain for a multi-step verb, not just the
  // stack-scoped $verbs[$verb]['args']. Built from the same $steps that were
  // just turned into $invocations above, so the line shown and the command
  // run can never drift apart — e.g. for `update` on service "demo-cache":
  // `$ compose -f compose.yaml pull 'demo-cache' && compose -f compose.yaml up -d 'demo-cache'`.
  $shownFiles = implode(' ', array_map(fn($f) => '-f '.basename($f), $files));
  $shown = implode(' && ', array_map(fn($step) => 'compose '.$shownFiles.$profileFlags.' '.$step, $steps));

  // PLAN_103 addendum, Phase 2: a verb that puts this compose file into use
  // is the common case the shelf copy needs never be behind for — refreshing
  // it here means the copy is already current the moment the job starts,
  // rather than waiting for the next sweep or the live listener to notice.
  // Same rule as every other call site: a failure is only ever logged, never
  // allowed to fail the job it rode in on.
  if (in_array($verb, ['up', 'restart', 'recreate', 'update'], true)) {
    $bootNote = '';
    if (!staxx_boot_copy_stack($name, $bootNote) && $bootNote !== '') {
      error_log('StaXX: boot copy not written for '.$name.': '.$bootNote);
    }
  }

  return staxx_spawn_job($shown, $inner, $error);
}

/**
 * Read the bytes a job's log has gained since $offset — not the whole file,
 * so a poll every second or two on a busy folder is one small read rather
 * than re-sending everything already shown.
 *
 * @return array{text:string, offset:int, done:bool, exit:?int}
 */
function staxx_job_log(string $job, int $offset = 0): array {
  // An unknown or malformed id is reported as finished-with-no-exit-code
  // rather than as an error: the browser treats a null exit as a silent
  // finish, which is what stops a stale id (log already pruned, or a typo)
  // spinning its row for ever waiting on a reply that can never arrive.
  if (!preg_match('/^[0-9a-f]{16}$/', $job)) {
    return ['text' => '', 'offset' => 0, 'done' => true, 'exit' => null];
  }

  $log = STAXX_JOB_DIR.'/'.$job.'.log';
  if (!is_file($log)) return ['text' => '', 'offset' => 0, 'done' => true, 'exit' => null];

  // A negative offset is clamped to 0 rather than trusted — file_get_contents()
  // seeks backward from the end of the file for a negative one, which would
  // hand back an arbitrary tail instead of refusing outright. An offset past
  // the end of the file is left alone: that is simply "nothing new since the
  // last poll" and must read as an empty chunk, not be reset to 0 — resetting
  // it would re-send everything already shown on every poll after a job ends.
  if ($offset < 0) $offset = 0;

  // Capped: a first poll against a long-running `pull` used to hand back the
  // whole log in one go. $newOffset only ever advances by what was actually
  // read, so a capped chunk just means the next poll picks up where this one
  // left off rather than losing anything.
  $chunk = @file_get_contents($log, false, null, $offset, STAXX_LOG_CHUNK_MAX);
  if ($chunk === false) $chunk = '';
  // Measured on the raw chunk, before the sentinel below is stripped out of
  // $text — otherwise the offset would undercount by the sentinel's own
  // length and the next poll would re-read (and re-detect) it for ever.
  $newOffset = $offset + strlen($chunk);

  $done = false;
  $exit = null;
  $text = $chunk;
  if (preg_match('/^'.preg_quote(STAXX_JOB_END, '/').' (\d+)\s*$/m', $chunk, $m)) {
    $done = true;
    $exit = (int)$m[1];
    $text = preg_replace('/^'.preg_quote(STAXX_JOB_END, '/').' \d+\s*$/m', '', $chunk);
  }

  // Deliberately not trim()'d: this is only the new bytes since the caller's
  // last poll, appended to what it already has, so leading whitespace here is
  // not noise to tidy away — it can be the start of a new line and trimming
  // it would glue two lines together on the page.
  return ['text' => $text, 'offset' => $newOffset, 'done' => $done, 'exit' => $exit];
}

/** Remove job logs older than an hour, so /tmp does not fill up over time. */
function staxx_prune_jobs(): void {
  if (!is_dir(STAXX_JOB_DIR)) return;
  foreach ((array)@glob(STAXX_JOB_DIR.'/*.log') as $log) {
    if (@filemtime($log) >= time() - 3600) continue;

    // A log with no sentinel yet is still being appended to by a live job —
    // an hour is a long time for an ordinary command, but not for a slow
    // image pull, and deleting the file out from under `setsid` would make
    // that job vanish rather than finish. Reading the last line is enough:
    // the sentinel is always the final thing written.
    $tail = (string)@file_get_contents($log, false, null, max(0, (int)@filesize($log) - 64));
    if (strpos($tail, STAXX_JOB_END) === false) continue;

    @unlink($log);
  }
}

/* --------------------------------------------------------------- logs ----
 *
 * The log pane's server side: a detached `compose logs --follow` per
 * container-or-whole-stack, the same detach-and-poll-by-offset shape as a
 * job, but with a different lifetime. A job ends on its own; a follower does
 * not, so something has to end it instead — the heartbeat rule
 * scripts/stats-collector.sh already proved: the page touches a timestamp
 * every time it asks for more output, and the follower is reaped once that
 * goes stale. Close the tab and it stops on its own within STAXX_LOG_STALE
 * seconds, without anybody having to remember to clean it up.
 *
 * Three files per follower id, all under STAXX_LOG_DIR:
 *   <id>.log  the accumulated output, read by offset like a job's log
 *   <id>.pid  the process group id of the detached `compose logs`, so it can
 *             be found again and killed
 *   <id>.hb   the epoch second of the last poll — the heartbeat itself
 */

/**
 * Start a `compose logs --follow` for one stack, either scoped to a single
 * service or, with $service === '', interleaved across the whole stack.
 *
 * `compose logs`, not `docker logs`: compose already prefixes each line with
 * the service that said it, which is exactly what the *All* tab wants, and
 * it means one code path for both cases — a single service is the same
 * command with --no-log-prefix and the service named.
 */
function staxx_log_start(string $stack, string $service, string &$error): string {
  $error = '';

  // staxx_stack_gate() covers the valid-name check, the retired and review
  // locks, compose and Docker being present, the compose file and $service
  // being one of its actual services, in that order.
  $file = staxx_stack_gate($stack, 'viewing its logs', $service, $error);
  if ($file === '') return '';

  $cmd   = staxx_compose_cmd();
  $dir   = staxx_stack_dir($stack);
  $files = staxx_compose_files($file);

  $tail = 'logs --follow --tail 200 --timestamps';
  if ($service !== '') {
    // escapeshellarg() belt and braces on top of staxx_stack_gate()'s
    // membership check, same as staxx_start_job().
    $tail .= ' --no-log-prefix '.escapeshellarg($service);
  }

  // A crashed browser cannot leave a follower running forever: every action
  // that touches a follower reaps stale ones first, this one included, so a
  // stack of them cannot build up under someone who never closes a tab.
  staxx_log_reap();

  if (!staxx_private_dir(STAXX_LOG_DIR)) {
    $error = 'Could not create '.STAXX_LOG_DIR;
    return '';
  }

  $id      = bin2hex(random_bytes(8));
  $log     = STAXX_LOG_DIR.'/'.$id.'.log';
  $pidfile = STAXX_LOG_DIR.'/'.$id.'.pid';
  $hbfile  = STAXX_LOG_DIR.'/'.$id.'.hb';

  // Unlike a job's log, nothing here writes $log before the detached shell
  // starts — its own `>>` redirect is what creates the file. Created here
  // instead, empty, so the mode can be locked down before compose's output
  // (which can include a resolved environment variable) ever lands in it;
  // the shell's redirect then just appends to a file that already exists.
  @file_put_contents($log, '');
  @chmod($log, 0600);

  // The heartbeat is written before the follower even starts, so a poll that
  // lands in the gap between this call returning and the process actually
  // existing still sees a fresh timestamp rather than reading as stale.
  @file_put_contents($hbfile, (string)time());

  // `echo $$` runs inside the detached shell BEFORE `exec` replaces it with
  // compose, so it captures compose's own pid — and because setsid made this
  // shell the leader of a new session, that pid is also the process group id
  // the whole thing can later be killed by.
  $inner = 'cd '.escapeshellarg($dir).' && echo $$ > '.escapeshellarg($pidfile)
         . ' && exec '.$cmd.' '.staxx_compose_file_args($files).' '.$tail;

  // Deliberately NOT run through staxx_sh(): that helper wraps everything in
  // `timeout` on purpose, because a page that waits forever on Docker is
  // worse than one that fails. A follower is the opposite case — it is
  // MEANT to keep running for as long as somebody is watching — so its
  // lifetime is governed by the heartbeat above and staxx_log_reap() below,
  // never by a fixed clock. Do not "fix" this by adding a timeout.
  staxx_detach($inner, $log);

  return $id;
}

/**
 * Read the bytes a follower's log has gained since $offset — the same
 * offset contract as staxx_job_log(): only the new bytes, and the new offset
 * measured on the raw chunk. There is no sentinel and no exit code here — a
 * follower ends when the containers stop or when it is reaped, not on its
 * own schedule.
 *
 * Asking for more output IS the keep-alive signal, so this is the only place
 * the heartbeat file gets touched — there is no separate keep-alive action.
 *
 * @return array{text:string, offset:int, alive:bool}
 */
function staxx_log_read(string $id, int $offset): array {
  // Reaping runs on every read, not just on start, so a follower whose tab
  // was closed stops within one stale interval regardless of which other tab
  // happens to poll next.
  staxx_log_reap();

  if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
    return ['text' => '', 'offset' => 0, 'alive' => false];
  }

  $log = STAXX_LOG_DIR.'/'.$id.'.log';
  if (!is_file($log)) return ['text' => '', 'offset' => 0, 'alive' => false];

  // Same clamp as staxx_job_log(): a negative offset would seek backward from
  // the end of the file instead of being refused outright.
  if ($offset < 0) $offset = 0;

  // Capped for the same reason as staxx_job_log() — a first poll against a
  // follower nobody has read from in a while must not hand back everything
  // it has buffered in one reply.
  $chunk = @file_get_contents($log, false, null, $offset, STAXX_LOG_CHUNK_MAX);
  if ($chunk === false) $chunk = '';
  $newOffset = $offset + strlen($chunk);

  // The touch that keeps this follower alive. Written after the read, not
  // before, so a request that fails partway through never claims a poll that
  // did not actually happen.
  @file_put_contents(STAXX_LOG_DIR.'/'.$id.'.hb', (string)time());

  // The pid file can briefly not exist yet — staxx_log_start() writes it from
  // inside the detached shell, after this call has already returned an id —
  // so its absence reads as "still starting" rather than "gone", and only a
  // pid file naming a process that is no longer there means the follower
  // itself has ended.
  $pidfile = STAXX_LOG_DIR.'/'.$id.'.pid';
  if (!is_file($pidfile)) {
    $alive = true;
  } else {
    $pid = (int)trim((string)@file_get_contents($pidfile));
    $alive = $pid > 0 && is_dir('/proc/'.$pid);
  }

  return ['text' => $chunk, 'offset' => $newOffset, 'alive' => $alive];
}

/**
 * Stop one follower outright — the page closed the tab or switched to a
 * different container. Kills the process (if it is still going) and removes
 * all three of its files so staxx_log_reap() has nothing left to find.
 */
function staxx_log_stop(string $id): void {
  if (!preg_match('/^[0-9a-f]{16}$/', $id)) return;
  staxx_log_kill($id);
  foreach (['log', 'pid', 'hb'] as $ext) @unlink(STAXX_LOG_DIR.'/'.$id.'.'.$ext);
}

/**
 * Kill the follower named by $id, if its pid file names a process that is
 * still plausibly ours.
 *
 * Pid reuse on a long-running Linux box is a real, if narrow, risk — the
 * process this pid once named could in principle have exited and the number
 * been handed to something unrelated before this runs. So this is
 * deliberately defensive rather than trusting the pid file outright: it only
 * signals a pid whose own command line still contains both "compose" and
 * "logs", which is what every follower this function ever started looks
 * like. Even in the unlikely case a recycled pid still passes that check, it
 * can only belong to some OTHER `compose … logs` invocation — stopping a log
 * stream is not a destructive action, so the worst case of a false match is
 * harmless.
 */
function staxx_log_kill(string $id): void {
  $pid = (int)trim((string)@file_get_contents(STAXX_LOG_DIR.'/'.$id.'.pid'));
  if ($pid <= 0 || !is_dir('/proc/'.$pid)) return;

  $cmdline = str_replace("\0", ' ', (string)@file_get_contents('/proc/'.$pid.'/cmdline'));
  if (strpos($cmdline, 'compose') === false || strpos($cmdline, 'logs') === false) return;

  // setsid made this pid the leader of its own process group when the
  // follower started, so signalling the NEGATIVE pid reaches the whole
  // group — compose and anything it spawned — not just this one process.
  @exec('kill -TERM -'.$pid.' 2>/dev/null');
}

/**
 * Kill and remove every follower whose heartbeat has gone stale, and clear
 * out any log file left over from one already gone. Called at the top of
 * every log action, so a crashed browser can never leave a follower running
 * — nobody has to remember to close it.
 */
function staxx_log_reap(): void {
  if (!is_dir(STAXX_LOG_DIR)) return;

  foreach ((array)@glob(STAXX_LOG_DIR.'/*.hb') as $hb) {
    $id   = basename($hb, '.hb');
    $seen = (int)trim((string)@file_get_contents($hb));
    $log  = STAXX_LOG_DIR.'/'.$id.'.log';
    // A heartbeat this fresh means someone is still watching, so age alone
    // would never catch a follower stuck writing gigabytes to a live tab —
    // the size ceiling is the only thing that reaps that one.
    $tooBig = is_file($log) && (int)@filesize($log) > STAXX_LOG_SIZE_MAX;
    if ($tooBig || time() - $seen > STAXX_LOG_STALE) {
      staxx_log_kill($id);
      foreach (['log', 'pid', 'hb'] as $ext) @unlink(STAXX_LOG_DIR.'/'.$id.'.'.$ext);
    }
  }

  // Belt and braces, the same way staxx_prune_jobs() clears job logs: a log
  // file whose heartbeat is already gone (staxx_log_stop() already ran, or a
  // previous reap already caught it) but is simply old is cleared out too.
  foreach ((array)@glob(STAXX_LOG_DIR.'/*.log') as $log) {
    if (@filemtime($log) < time() - 3600) @unlink($log);
  }
}

/**
 * The whole current log as one string, for the "download all" control —
 * answered inline in the JSON reply rather than as a file download, since
 * this endpoint only ever answers JSON. Not detached: this runs once and
 * returns, so the ordinary time-limited runner is the right tool here,
 * unlike the live follower above.
 */
function staxx_log_download(string $stack, string $service, string &$error): string {
  $error = '';

  // staxx_stack_gate() covers the valid-name check, the retired and review
  // locks, compose and Docker being present, the compose file and $service
  // being one of its actual services, in that order.
  $file = staxx_stack_gate($stack, 'viewing its logs', $service, $error);
  if ($file === '') return '';

  $cmd   = staxx_compose_cmd();
  $files = staxx_compose_files($file);

  $args = 'logs --tail 2000 --timestamps';
  if ($service !== '') {
    $args .= ' --no-log-prefix '.escapeshellarg($service);
  }

  $text = staxx_sh($cmd.' '.staxx_compose_file_args($files).' '.$args, 30);

  if (strlen($text) > STAXX_LOG_DOWNLOAD_MAX) {
    $text = substr($text, -STAXX_LOG_DOWNLOAD_MAX)
          . "\n\n[... truncated to the last ".number_format(STAXX_LOG_DOWNLOAD_MAX)." bytes ...]";
  }

  return $text;
}

/* ========================================================== exec (D4) =====
 *
 * A real terminal inside a running container. See PLAN_44 section D4 and
 * PLAN_133. This is the one place in the plugin where user input reaches a
 * shell with no verb allowlist standing in front of it — docker exec runs
 * whatever the person inside the session types. Every guard below exists
 * because of that.
 *
 * The terminal itself is not ours: it is ttyd, the same terminal server
 * Unraid's own Console button starts (`/usr/local/sbin/ttyd-exec`, backed by
 * `/usr/bin/ttyd`), which nginx already proxies at `/logterminal/<tag>/…`
 * onto a unix socket, websocket included, and whose response headers already
 * allow a same-origin frame. So this section's only job is to start ttyd
 * against the right container and keep track of it — the terminal emulation,
 * the websocket handling and the browser-side rendering are all ttyd's, not
 * a client-side library this project would otherwise have had to add.
 *
 * Started with:
 *
 *   ttyd-exec -s9 -om1 -i /var/tmp/staxx-<id>.sock docker exec -it \
 *     '<container>' <shell>
 *
 * `-om1` is one client only and exit when it goes, `-i` names the unix
 * socket nginx proxies. A StaXX session gets its own socket, named
 * `staxx-<id>.sock` rather than Unraid's own `<container>.sock`: Unraid's is
 * one-client-only, so the Console button and this pane would otherwise fight
 * over the same socket, and the `staxx-` prefix is what lets
 * staxx_exec_kill() recognise a session as one this code started rather than
 * risk touching Unraid's own terminal.
 *
 * `ttyd-exec` backgrounds ttyd itself and returns immediately (its last line
 * is `exec ttyd … &`), so the pid it hands back is not ttyd's — the real pid
 * is found afterwards by asking the process table for whoever has this
 * session's socket path on its command line, the same "trust what the
 * process actually says, not what a wrapper claims" pattern
 * staxx_service_container() uses for the container name.
 *
 * Two files per session, under STAXX_EXEC_DIR/<id>/ — half the log
 * follower's shape, because there is no output to buffer or input to relay
 * any more:
 *   pid  ttyd's own pid, found after it starts, so it can be found again and
 *        killed
 *   hb   the epoch second of the last liveness poll — the same heartbeat
 *        rule staxx_log_reap() already proved; STAXX_LOG_STALE is reused
 *        rather than inventing a second number for the same idea
 * The socket itself lives at the fixed path nginx expects,
 * /var/tmp/staxx-<id>.sock, not under STAXX_EXEC_DIR — ttyd, not this code,
 * owns that file's lifetime.
 */

/**
 * The one real container behind a stack's service, resolved entirely from
 * what compose and docker themselves report — never from a name the browser
 * sent. staxx_state_for() recovers the project's current identity the same
 * way the row's own status column does (by file, then by tail, then by
 * project name, so a stack that has been moved is still found); docker's
 * own project/service labels then pick out the one container that actually
 * belongs to it. This is the difference between an allowlist and a hope: the
 * client sends a stack path and a service name, and nothing else it sends is
 * ever capable of naming a container.
 *
 * $runningOnly true is for a shell or file-manager session, which needs a
 * running container or nothing; false is for a caller such as the pin
 * resolver that wants whatever build a service's own container last ran,
 * running or not, and so refuses only when the stack has never been started
 * at all. Reads staxx_docker_ps_raw()
 * — already remembered for the request — instead of running its own
 * `docker ps -a`; a scaled service, or one restarted while an old exited
 * copy still lingers, can list more than one match for the same project and
 * service, so every row is checked before giving up, in Docker's own order.
 */
function staxx_service_container(string $file, string $leaf, string $service, bool $runningOnly, string &$error): string {
  $state   = staxx_state_for($file, $leaf);
  $project = $state['name'] ?? '';
  if ($project === '') {
    $error = 'This stack does not appear to be running.';
    return '';
  }

  $stopped = '';
  foreach (staxx_docker_ps_raw() as $row) {
    if ($row['project'] !== $project || $row['service'] !== $service) continue;
    if ($row['state'] === 'running') return $row['name'];
    if ($stopped === '') $stopped = $row['name'];   // the first Docker lists, its own default order
  }

  if (!$runningOnly && $stopped !== '') return $stopped;

  $error = $runningOnly && $stopped !== ''
    ? 'That container is not running, so there is nothing to open a shell into.'
    : 'No '.($runningOnly ? 'running ' : '').'container for service "'.$service.'" in this stack.';
  return '';
}

/**
 * Open a shell session in the running container behind one service of one
 * stack, and return its session id, or '' with $error set.
 *
 * Guarded, in order: a valid stack path; the SHELL_ENABLED setting, checked
 * here and not only hidden away in the browser, so a hand-built request is
 * refused exactly as a click would be; the review lock, same reason and same
 * order staxx_start_job() and staxx_log_start() use it; compose and docker
 * actually being available; the service being a real member of this stack's
 * own compose file, the same membership rule every other verb checks a
 * service name against; and finally a container that is both resolved
 * server-side (see staxx_service_container()) and actually running.
 */
function staxx_exec_start(string $stack, string $service, string &$error): string {
  $error = '';

  // staxx_stack_gate() covers the valid-name check, the shell-enabled
  // switch, the retired and review locks, compose and Docker being present,
  // the compose file and $service being one of its actual services, in
  // that order.
  $file = staxx_stack_gate(
    $stack, 'opening a shell', $service, $error,
    staxx_cfg_bool('SHELL_ENABLED') ? '' : 'Shell access to containers is turned off in Settings.'
  );
  if ($file === '') return '';

  $container = staxx_service_container($file, staxx_path_leaf($stack), $service, true, $error);
  if ($container === '') return ''; // $error already set

  // A crashed browser cannot leave a session running forever: every action
  // that touches one reaps stale sessions first, this one included.
  staxx_exec_reap();

  // Both ship with Unraid 7, but naming what is missing beats a blank frame
  // that gives no reason.
  if (!is_file('/usr/local/sbin/ttyd-exec')) {
    $error = 'Could not open a shell: /usr/local/sbin/ttyd-exec is missing.';
    return '';
  }
  if (!is_file('/usr/bin/ttyd')) {
    $error = 'Could not open a shell: /usr/bin/ttyd is missing.';
    return '';
  }

  if (!is_dir(STAXX_EXEC_DIR) && !@mkdir(STAXX_EXEC_DIR, 0755, true)) {
    $error = 'Could not create '.STAXX_EXEC_DIR;
    return '';
  }

  $id      = bin2hex(random_bytes(8));
  $sessDir = STAXX_EXEC_DIR.'/'.$id;
  if (!@mkdir($sessDir, 0700, true)) {
    $error = 'Could not create a session folder.';
    return '';
  }

  $pidFile = $sessDir.'/pid';
  $hb      = $sessDir.'/hb';
  $sock    = '/var/tmp/staxx-'.$id.'.sock';

  // Written before ttyd even starts, exactly as staxx_log_start() writes its
  // heartbeat first — a poll landing in the gap between this call returning
  // and ttyd actually listening still sees a fresh timestamp rather than
  // reading as stale.
  @file_put_contents($hb, (string)time());

  // Root inside the container, falling back to sh for an image with no bash.
  //
  // Written `exec bash || exec sh` this never fell back and every bash-less
  // image — which is most Alpine ones — got a session that died the instant
  // it started. A failed `exec` TERMINATES a non-interactive shell, so the
  // `||` branch is unreachable; measured on the server, `sh -c 'exec
  // nosuchcmd || exec echo ran'` prints the error and exits 127 without ever
  // running the echo. Asking first, with `command -v`, is what makes the
  // choice instead of hoping a failure is recoverable.
  //
  // If neither shell exists, docker exec itself fails and ttyd's terminal
  // shows its error text and then a closed session — the honest answer for
  // an image with no shell at all.
  $execCmd = escapeshellarg(staxx_docker_bin())
           . ' exec -u 0 -it '.escapeshellarg($container)
           . ' sh -c '.escapeshellarg('command -v bash >/dev/null 2>&1 && exec bash; exec sh');

  // ttyd-exec backgrounds ttyd itself and returns at once, so staxx_sh()'s
  // timeout never bites; setsid puts ttyd in a session of its own so it
  // outlives the wrapper shell cleanly, the same way staxx_start_job()
  // detaches a compose job. The pid has to be found afterwards — see the doc
  // block above.
  staxx_sh('setsid /usr/local/sbin/ttyd-exec -s9 -om1 -i '.escapeshellarg($sock).' '.$execCmd, 5);

  // Give ttyd a moment to fork and start listening before asking the process
  // table for it — the same 200ms gap the browser waits before loading the
  // frame, measured on the server as comfortably enough.
  //
  // `pgrep -f` matches every process whose command line carries the socket
  // path, and that includes the `sh -c` staxx_sh() wraps the pgrep itself in
  // — so the answer is read back from /proc and only a pid that is actually
  // ttyd is kept. Without that the pid file could name a shell that had
  // already exited, and staxx_exec_alive() would call the session dead the
  // moment it was born.
  usleep(200000);
  $pids = preg_split('/\s+/', trim(staxx_sh('pgrep -f '.escapeshellarg($sock), 5)), -1, PREG_SPLIT_NO_EMPTY);
  foreach ($pids as $candidate) {
    if (!ctype_digit($candidate)) continue;
    $cmdline = str_replace("\0", ' ', (string)@file_get_contents('/proc/'.$candidate.'/cmdline'));
    // The first word, not anywhere in the line: the docker exec inside
    // ttyd's own arguments carries an `sh -c` of its own, so "contains
    // ttyd and not sh -c" would exclude the very process wanted.
    if (preg_match('#^(?:/usr/bin/)?ttyd\s#', $cmdline)) {
      @file_put_contents($pidFile, $candidate);
      break;
    }
  }

  return $id;
}

/**
 * Whether a session's terminal is still there to reconnect to: the socket
 * ttyd listens on exists, and the pid recorded for it is still a running
 * ttyd naming that same socket on its command line — not some unrelated
 * process that has since been handed the same pid. Touches the heartbeat:
 * this is now the only thing the browser polls while a shell pane is open,
 * so it has to be what keeps staxx_exec_reap() from calling the session
 * stale, the same role staxx_log_read() plays for a log follower.
 */
function staxx_exec_alive(string $id): bool {
  staxx_exec_reap();

  if (!preg_match('/^[0-9a-f]{16}$/', $id)) return false;

  @file_put_contents(STAXX_EXEC_DIR.'/'.$id.'/hb', (string)time());

  if (!file_exists('/var/tmp/staxx-'.$id.'.sock')) return false;

  $pid = (int)trim((string)@file_get_contents(STAXX_EXEC_DIR.'/'.$id.'/pid'));
  if ($pid <= 0 || !is_dir('/proc/'.$pid)) return false;

  $cmdline = str_replace("\0", ' ', (string)@file_get_contents('/proc/'.$pid.'/cmdline'));
  return strpos($cmdline, 'ttyd') !== false && strpos($cmdline, 'staxx-'.$id.'.sock') !== false;
}

/**
 * Kill the session named by $id, if its pid file names a process that is
 * still plausibly ours — checked against both "ttyd" and this session's own
 * socket path, never against "ttyd" alone, so this can never reach out and
 * kill Unraid's own Console terminal, which is also a ttyd process, just
 * one listening on a different socket.
 */
function staxx_exec_kill(string $id): void {
  $sock = 'staxx-'.$id.'.sock';
  $pid  = (int)trim((string)@file_get_contents(STAXX_EXEC_DIR.'/'.$id.'/pid'));
  if ($pid > 0 && is_dir('/proc/'.$pid)) {
    $cmdline = str_replace("\0", ' ', (string)@file_get_contents('/proc/'.$pid.'/cmdline'));
    if (strpos($cmdline, 'ttyd') !== false && strpos($cmdline, $sock) !== false) {
      @exec('kill -TERM '.$pid.' 2>/dev/null');
    }
  }
  @unlink('/var/tmp/'.$sock);
}

/**
 * Stop one session outright — the editor closed, or the container tab
 * switched away and its shell is being ended for good, not merely left to
 * time out. Kills ttyd if it is still going and removes its socket, then
 * removes the whole session directory so staxx_exec_reap() has nothing left
 * to find.
 */
function staxx_exec_stop(string $id): void {
  if (!preg_match('/^[0-9a-f]{16}$/', $id)) return;
  staxx_exec_kill($id);
  staxx_rmtree(STAXX_EXEC_DIR.'/'.$id, realpath(STAXX_EXEC_DIR) ?: STAXX_EXEC_DIR);
}

/**
 * Kill and remove every session whose heartbeat has gone stale, reusing
 * STAXX_LOG_STALE rather than a second number for the same idea. Called at
 * the top of every exec action, so a crashed browser can never leave a shell
 * running in somebody's container — nobody has to remember to close it.
 */
function staxx_exec_reap(): void {
  if (!is_dir(STAXX_EXEC_DIR)) return;

  foreach ((array)@glob(STAXX_EXEC_DIR.'/*/hb') as $hb) {
    $seen = (int)trim((string)@file_get_contents($hb));
    if (time() - $seen > STAXX_LOG_STALE) {
      $sessDir = dirname($hb);
      staxx_exec_kill(basename($sessDir));
      staxx_rmtree($sessDir, realpath(STAXX_EXEC_DIR) ?: STAXX_EXEC_DIR);
    }
  }
}

/* ============================================================= container files ===
 *
 * A file manager for the inside of a running container, gated by its own
 * switch — FILES_ENABLED (PLAN_188 part C), checked through
 * staxx_files_enabled() (Defines.php) so it follows SHELL_ENABLED until
 * someone saves a value of its own. The shell above keeps SHELL_ENABLED;
 * turning one off no longer turns off the other.
 *
 * Listings and the small operations (rename, delete, mkdir) go through
 * `docker exec`, one short-lived command at a time. File *contents* go
 * through `docker cp` instead — it is binary-safe and needs no shell inside
 * the container at all, so an image that ships none still gets a working
 * editor and upload/download. Every command below is built with $path
 * arguments AFTER a literal `--`, so a name that happens to start with "-"
 * can never be read as a flag, and every one of those arguments is
 * escapeshellarg()'d regardless — belt and braces, the same as everywhere
 * else a path reaches a shell in this file.
 *
 * Command strings are built by small helpers rather than inline, purely so a
 * test can assert on the string itself without a real container to run it
 * against — see tests/server/console.php.
 */

/**
 * A path inside a container is data about a filesystem this host cannot see,
 * so there is no realpath() to resolve it against the way a stack's own
 * files are checked. It is refused instead of normalised: must be absolute,
 * must not contain a ".." segment anywhere, and kept to a sane length.
 */
function staxx_cfile_valid_path(string $path): bool {
  if ($path === '' || $path[0] !== '/' || strlen($path) > 4096) return false;
  foreach (explode('/', $path) as $seg) {
    if ($seg === '..') return false;
  }
  return true;
}

function staxx_cfile_ls_cmd(string $container, string $dir): string {
  return escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container)
       . ' ls -lAn -- '.escapeshellarg($dir);
}

function staxx_cfile_mv_cmd(string $container, string $from, string $to): string {
  return escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container)
       . ' mv -- '.escapeshellarg($from).' '.escapeshellarg($to);
}

function staxx_cfile_rm_cmd(string $container, string $path, bool $recurse): string {
  // Without -r, rm's own refusal on a directory ("Is a directory") is what
  // enforces "a directory needs the recurse flag" — there is no separate
  // stat call first to tell a file from a folder, rm already knows how.
  return escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container)
       . ' rm '.($recurse ? '-rf' : '-f').' -- '.escapeshellarg($path);
}

/**
 * Ownership, always recursive. On a single file -R means nothing; on a folder
 * it is what "fix the ownership" asks for, so there is no flag to get wrong.
 * The owner is validated as digits by staxx_cfile_chown() before it reaches
 * here, and escaped on top of that.
 */
function staxx_cfile_chown_cmd(string $container, string $owner, string $path): string {
  return escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container)
       . ' chown -R '.escapeshellarg($owner).' -- '.escapeshellarg($path);
}

/**
 * Permissions, recursive for the same reason ownership is. The mode is
 * validated as three or four octal digits by staxx_cfile_chmod() before it
 * reaches here, and escaped on top of that.
 */
function staxx_cfile_chmod_cmd(string $container, string $mode, string $path): string {
  return escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container)
       . ' chmod -R '.escapeshellarg($mode).' -- '.escapeshellarg($path);
}

function staxx_cfile_mkdir_cmd(string $container, string $path): string {
  return escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container)
       . ' mkdir -p -- '.escapeshellarg($path);
}

function staxx_cfile_cp_out_cmd(string $container, string $path, string $hostTemp): string {
  return escapeshellarg(staxx_docker_bin()).' cp -- '
       . escapeshellarg($container.':'.$path).' '.escapeshellarg($hostTemp);
}

function staxx_cfile_cp_in_cmd(string $container, string $hostTemp, string $path): string {
  return escapeshellarg(staxx_docker_bin()).' cp -- '
       . escapeshellarg($hostTemp).' '.escapeshellarg($container.':'.$path);
}

/* ============================================================= PLAN_108 health trial ===
 *
 * Working out whether a health check CAN be offered, never applying one —
 * that stays entirely a compose-file edit through the existing save route.
 * Both functions below take an already-resolved container name (the same
 * kind staxx_cfile_container() hands back, never a name typed by the
 * browser), and both share one short timeout so a hung candidate can never
 * hold a PHP worker open.
 */

// Long enough for a client tool to open a real connection and answer, short
// enough that a person waiting on the chooser is never left staring at it.
define('STAXX_HEALTH_TRIAL_TIMEOUT', 8);

/** Docker's own name rule, checked before a name reaches a shell on top of
 *  (not instead of) escapeshellarg() — the same belt-and-braces every other
 *  exec helper in this section applies. */
function staxx_health_valid_container(string $container): bool {
  return $container !== '' && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $container) === 1;
}

/**
 * Which of curl and wget exist inside a running container — the two tools
 * the web-ping source (PLAN_108 step 4) can reach for. One `docker exec`,
 * `command -v` rather than `which`, because `which` is itself missing from
 * plenty of minimal images.
 *
 * @return array{curl:bool, wget:bool}
 */
function staxx_health_tools(string $container, string &$why): array {
  $why = '';
  if (!staxx_health_valid_container($container)) { $why = 'That is not a valid container name.'; return []; }

  // The trailing `exit 0` is load-bearing, and its absence was measured on a
  // real container rather than reasoned about: a shell exits with the status
  // of its LAST command, so a container without wget made the final
  // `command -v` fail, short-circuit its `&&`, and hand back 127 — reported
  // as "could not ask this container anything" for a probe that in fact ran
  // perfectly and correctly found nothing. Since most images carry neither
  // tool, that silently retired the web-ping source almost everywhere. The
  // exit code here must say whether the QUESTION could be asked; what the
  // answer was is read from the output.
  $probe = 'command -v curl >/dev/null 2>&1 && echo CURL_YES; '
         . 'command -v wget >/dev/null 2>&1 && echo WGET_YES; '
         . 'exit 0';
  $code = null;
  $out = staxx_sh(
    escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container).' sh -c '.escapeshellarg($probe),
    5, $code
  );
  if ($code !== 0) { $why = 'Could not ask that container what tools it has inside it.'; return []; }

  return [
    'curl' => strpos($out, 'CURL_YES') !== false,
    'wget' => strpos($out, 'WGET_YES') !== false,
  ];
}

/**
 * What a `docker exec` exit code says about whether a candidate check CAN
 * run — '' for "it ran fine", a plain sentence otherwise. Split out as its
 * own pure function purely so the exit-code judgement can be tested with a
 * made-up number, the same reasoning staxx_parse_image_healthcheck() is
 * split out for, rather than needing a real container to produce one.
 */
function staxx_health_trial_verdict(int $code): string {
  if ($code === 0) return '';

  if ($code === 127) {
    return 'This image has nothing inside it to check with, so this check cannot be offered here.';
  }

  // 124 is `timeout`'s own "ran out of time"; 137 is what is left once the
  // grace period (`timeout -k 2`) has to finish the job with SIGKILL.
  if ($code === 124 || $code === 137) {
    return 'That command did not answer in time, so this check cannot be offered here.';
  }

  return 'That command failed just now, so this check cannot be offered here. '
       . 'The app may simply be busy at this moment, but the safe answer is not to offer a check that already failed once.';
}

/**
 * Undo compose's own `$$` -> `$` substitution — the one compose would have
 * done on the way from the YAML into the container. The trial runs the
 * candidate directly through `docker exec`, with compose nowhere in the
 * chain, so a recipe's `$$MYSQL_ROOT_PASSWORD` — written that way because
 * that IS the correct compose syntax for a literal dollar — would otherwise
 * reach the shell untouched, where the shell itself expands `$$` to its own
 * process id rather than leaving a variable name for the database's own
 * client to read. The command then fails for a reason that has nothing to
 * do with whether the check itself is right, and the trial would report a
 * perfectly good recipe as "failed just now" with no way to tell the two
 * apart. Only the trial does this substitution — nowhere else in this file
 * stands in for compose, so nowhere else should undo what compose does.
 *
 * str_replace() already pairs left to right, non-overlapping, which is the
 * same rule compose's own substitution follows: "$$$$" (two pairs) becomes
 * "$$", and a lone "$" with no partner is left exactly as it was.
 */
function staxx_health_collapse_dollars(string $s): string {
  return str_replace('$$', '$', $s);
}

/**
 * Run one CANDIDATE health-check command inside a running container, once,
 * and judge only whether it CAN run there — this never decides whether the
 * offer is a good idea, only whether the command has anything to execute.
 *
 * A refusal here always means "offer nothing", never "offer anyway" — see
 * PLAN_108's own framing: a check that cannot run reports unhealthy for
 * ever, which is worse than the blank box it would replace.
 *
 * One honest limit that cannot be designed around: a candidate can also
 * fail here because the app genuinely is unhealthy at this exact moment,
 * and this trial has no way to tell that apart from a command that cannot
 * run at all. Both read as "offer nothing" on purpose — it is the safe
 * direction, not a false negative worth chasing.
 */
function staxx_health_trial(string $container, $test, string &$why): bool {
  $why = '';

  $mode = is_array($test) ? (string)($test[0] ?? '') : '';
  if (!is_array($test) || ($mode !== 'CMD' && $mode !== 'CMD-SHELL')) {
    $why = 'That is not a health-check command StaXX understands.';
    return false;
  }

  $args = array_slice($test, 1);
  if ($args === []) {
    $why = 'That health-check command has no command in it, so there is nothing to try.';
    return false;
  }
  // Standing in for compose's own variable substitution — see
  // staxx_health_collapse_dollars()'s own comment for why this has to
  // happen here and nowhere else.
  $args = array_map('staxx_health_collapse_dollars', $args);

  if (!staxx_health_valid_container($container)) { $why = 'That is not a valid container name.'; return false; }

  $running = trim(staxx_sh(
    escapeshellarg(staxx_docker_bin()).' inspect -f '.escapeshellarg('{{.State.Running}}').' '.escapeshellarg($container),
    5
  ));
  if ($running !== 'true') {
    $why = 'That container is not running, so there is nothing to try a health check against.';
    return false;
  }

  $inner = $mode === 'CMD-SHELL'
    ? 'sh -c '.escapeshellarg((string)$args[0])
    : implode(' ', array_map('escapeshellarg', $args));

  $code = null;
  staxx_sh(
    escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container).' '.$inner,
    STAXX_HEALTH_TRIAL_TIMEOUT, $code
  );

  $why = staxx_health_trial_verdict((int)$code);
  return $why === '';
}

/**
 * Resolve the running container behind one service of one stack, gated by
 * the same order staxx_exec_start() uses for the shell, but its own switch:
 * valid stack path, the FILES_ENABLED switch (staxx_files_enabled()), the
 * review lock, compose and Docker present, the service actually named in the
 * compose file, then a container that both resolves and is running. Every
 * staxx_cfile_*() function below calls this first, so all of them share one
 * place these refusals are enforced.
 */
function staxx_cfile_container(string $stack, string $service, string &$error): string {
  $error = '';

  // staxx_stack_gate() covers the valid-name check, the files-enabled
  // switch, the retired and review locks, compose and Docker being present,
  // the compose file and $service being one of its actual services, in
  // that order.
  $file = staxx_stack_gate(
    $stack, 'browsing files inside a container', $service, $error,
    staxx_files_enabled() ? '' : 'Container file access is turned off in Settings.'
  );
  if ($file === '') return '';

  return staxx_service_container($file, staxx_path_leaf($stack), $service, true, $error);
}

/**
 * List one directory inside a running container.
 *
 * @return array{dir:string, entries:array<int, array{name:string, size:int,
 *               perms:string, uid:string, gid:string, dir:bool,
 *               link:bool}>, more:bool}|null
 */
function staxx_cfile_list(string $stack, string $service, string $dir, string &$error): ?array {
  $error = '';
  if (!staxx_cfile_valid_path($dir)) { $error = 'That is not a valid absolute path.'; return null; }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return null;

  $code = 1;
  $out  = staxx_sh(staxx_cfile_ls_cmd($container, $dir), 10, $code);
  if ($code !== 0) {
    // An image with no `ls` fails here with docker's own "executable file
    // not found" text — that is a true and plain-enough answer on its own,
    // so it is passed straight through rather than replaced.
    $error = trim($out) !== '' ? trim($out) : 'Could not list that folder inside the container.';
    return null;
  }

  $lines = explode("\n", trim($out));
  if (isset($lines[0]) && stripos($lines[0], 'total ') === 0) array_shift($lines); // ls -l's own summary line

  $entries = [];
  $more    = false;
  foreach ($lines as $line) {
    if ($line === '') continue;
    if (count($entries) >= STAXX_CFILE_LIST_MAX) { $more = true; break; }

    // ls -lAn columns, numeric owner/group so no name lookup is needed inside
    // the container: perms, link-count, uid, gid, size, month, day,
    // time-or-year, name. The name is everything after the eighth run of
    // whitespace, not a ninth split field, because it can itself hold spaces.
    if (!preg_match('/^(\S+)\s+\S+\s+(\S+)\s+(\S+)\s+(\S+)\s+\S+\s+\S+\s+\S+\s+(.*)$/', $line, $m)) continue;
    [, $perms, $uid, $gid, $size] = $m;
    $name = $m[5];
    if ($name === '.' || $name === '..') continue;

    $isLink = $perms[0] === 'l';
    if ($isLink) {
      // A symlink's ls -l entry reads "name -> target"; the arrow and target
      // are not part of the name.
      $arrow = strpos($name, ' -> ');
      if ($arrow !== false) $name = substr($name, 0, $arrow);
    }

    $entries[] = [
      'name'  => $name,
      'size'  => (int)$size,
      'perms' => $perms,
      'uid'   => $uid,
      'gid'   => $gid,
      'dir'   => $perms[0] === 'd',
      'link'  => $isLink,
    ];
  }

  return ['dir' => $dir, 'entries' => $entries, 'more' => $more];
}

/**
 * Read one file out of a running container via `docker cp` into a host temp
 * file, then hand it through exactly the same text/binary/size-cap rules
 * staxx_read_file() uses for a stack's own companion files — same contract,
 * a container just sits in front of it now.
 *
 * @return array{text?:string, b64?:string, binary:bool}|null
 */
function staxx_cfile_read(string $stack, string $service, string $path, string &$error): ?array {
  $error = '';
  if (!staxx_cfile_valid_path($path)) { $error = 'That is not a valid absolute path.'; return null; }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return null;

  if (!is_dir(STAXX_CFILE_TMP) && !@mkdir(STAXX_CFILE_TMP, 0700, true)) {
    $error = 'Could not create a temporary folder to copy the file into.';
    return null;
  }
  $tmp = STAXX_CFILE_TMP.'/'.bin2hex(random_bytes(8));

  $code = 1;
  $out  = staxx_sh(staxx_cfile_cp_out_cmd($container, $path, $tmp), 20, $code);
  if ($code !== 0 || !is_file($tmp)) {
    @unlink($tmp);
    $error = trim($out) !== '' ? trim($out) : 'Could not copy "'.$path.'" out of the container.';
    return null;
  }

  $size = @filesize($tmp);
  if ($size !== false && $size > STAXX_FILE_MAX) {
    @unlink($tmp);
    $error = '"'.basename($path).'" is '.ceil($size / 1024).' KiB, over the '
           . round(STAXX_FILE_MAX / 1024).' KiB limit for editing here.';
    return null;
  }

  // staxx_looks_text() is called before the temp file is removed, and its own
  // verdict is trusted rather than re-derived from $raw below — one test,
  // used everywhere a file's kind is decided.
  $isText = staxx_looks_text($tmp);
  $raw    = @file_get_contents($tmp);
  @unlink($tmp);
  if ($raw === false) { $error = 'Could not read the copied file.'; return null; }

  if ($isText) return ['text' => $raw, 'binary' => false];
  return ['b64' => base64_encode($raw), 'binary' => true];
}

/**
 * Write one file into a running container: a host temp file first, then
 * `docker cp` puts it in place — the same two-step shape staxx_write_file()
 * uses a rename() for, since a `docker cp` cannot write partially either way
 * but the temp file still means a failed copy never leaves a half-sent one
 * behind claiming to be the real thing.
 *
 * $isText does not change what is written — the bytes go down exactly as
 * sent either way, same reasoning as staxx_write_file(). It stays in the
 * signature because every caller already knows which kind it is holding.
 */
function staxx_cfile_write(string $stack, string $service, string $path, string $body, bool $isText, string &$error): bool {
  $error = '';
  if (!staxx_cfile_valid_path($path)) { $error = 'That is not a valid absolute path.'; return false; }

  if (strlen($body) > STAXX_FILE_MAX) {
    $error = 'That file is over the '.round(STAXX_FILE_MAX / 1024).' KiB limit for editing here.';
    return false;
  }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return false;

  if (!is_dir(STAXX_CFILE_TMP) && !@mkdir(STAXX_CFILE_TMP, 0700, true)) {
    $error = 'Could not create a temporary folder to copy the file through.';
    return false;
  }
  $tmp = STAXX_CFILE_TMP.'/'.bin2hex(random_bytes(8));
  if (@file_put_contents($tmp, $body) === false) {
    $error = 'Could not write a temporary copy of the file.';
    return false;
  }

  $code = 1;
  $out  = staxx_sh(staxx_cfile_cp_in_cmd($container, $tmp, $path), 20, $code);
  @unlink($tmp);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not copy "'.$path.'" into the container.';
    return false;
  }
  return true;
}

/** Rename (or move) one path inside a running container. */
function staxx_cfile_rename(string $stack, string $service, string $from, string $to, string &$error): bool {
  $error = '';
  if (!staxx_cfile_valid_path($from) || !staxx_cfile_valid_path($to)) {
    $error = 'That is not a valid absolute path.';
    return false;
  }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return false;

  $code = 1;
  $out  = staxx_sh(staxx_cfile_mv_cmd($container, $from, $to), 10, $code);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not rename "'.$from.'" to "'.$to.'".';
    return false;
  }
  return true;
}

/**
 * Delete one path inside a running container. $recurse must be true to
 * remove a directory — see staxx_cfile_rm_cmd() for how that is enforced by
 * rm itself rather than a separate check here.
 */
function staxx_cfile_delete(string $stack, string $service, string $path, bool $recurse, string &$error): bool {
  $error = '';
  if (!staxx_cfile_valid_path($path)) { $error = 'That is not a valid absolute path.'; return false; }
  if ($path === '/') { $error = 'Refusing to delete the container\'s whole filesystem.'; return false; }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return false;

  $code = 1;
  $out  = staxx_sh(staxx_cfile_rm_cmd($container, $path, $recurse), 15, $code);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not delete "'.$path.'".';
    return false;
  }
  return true;
}

/**
 * Is this a usable owner? Numeric, "99" or "99:100".
 *
 * Split out from staxx_cfile_chown() so the endpoint can check the owner AND
 * the permissions before running either command. Checked inside the change
 * itself it was still a valid refusal, but a bad mode alongside a good owner
 * had already changed the owner by the time it was reported — a refused
 * action that changed something is worse than either outcome on its own.
 */
function staxx_cfile_valid_owner(string $owner): bool {
  return (bool)preg_match('/^[0-9]+(:[0-9]+)?$/', $owner);
}

/** Is this a usable mode? Three or four octal digits. */
function staxx_cfile_valid_mode(string $mode): bool {
  return (bool)preg_match('/^[0-7]{3,4}$/', $mode);
}

/**
 * Change who owns a path inside a running container, right through a folder.
 *
 * The owner must be numeric — "99" or "99:100". A name is refused rather than
 * passed through, because the numbers are what the listing shows in the first
 * place and a name that exists on the host need not exist inside the
 * container, where the failure would read as a mystery. Numeric-only also
 * means there is nothing in the value a shell could find interesting, which
 * escapeshellarg then guarantees a second time.
 */
function staxx_cfile_chown(string $stack, string $service, string $path, string $owner, string &$error): bool {
  $error = '';
  if (!staxx_cfile_valid_path($path)) { $error = 'That is not a valid absolute path.'; return false; }
  if ($path === '/') { $error = 'Refusing to change the owner of the container\'s whole filesystem.'; return false; }
  if (!staxx_cfile_valid_owner($owner)) {
    $error = 'The owner has to be a number, or a pair like 99:100 — not a name.';
    return false;
  }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return false;

  $code = 1;
  $out  = staxx_sh(staxx_cfile_chown_cmd($container, $owner, $path), 30, $code);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not change the owner of "'.$path.'".';
    return false;
  }
  return true;
}

/**
 * Change the permissions on a path inside a running container, right through
 * a folder.
 *
 * Octal only — "755", or four digits with a leading special bit. A symbolic
 * mode like "u+x" is refused rather than passed through: the listing shows
 * permissions in neither notation, so accepting both would mean guessing
 * which one somebody meant, and octal is the one that says exactly what the
 * result will be.
 */
function staxx_cfile_chmod(string $stack, string $service, string $path, string $mode, string &$error): bool {
  $error = '';
  if (!staxx_cfile_valid_path($path)) { $error = 'That is not a valid absolute path.'; return false; }
  if ($path === '/') { $error = 'Refusing to change the permissions of the container\'s whole filesystem.'; return false; }
  if (!staxx_cfile_valid_mode($mode)) {
    $error = 'Permissions have to be three or four digits from 0 to 7, like 755 — not u+x.';
    return false;
  }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return false;

  $code = 1;
  $out  = staxx_sh(staxx_cfile_chmod_cmd($container, $mode, $path), 30, $code);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not change the permissions of "'.$path.'".';
    return false;
  }
  return true;
}

/** Make one folder inside a running container, including any missing parents. */
function staxx_cfile_mkdir(string $stack, string $service, string $path, string &$error): bool {
  $error = '';
  if (!staxx_cfile_valid_path($path)) { $error = 'That is not a valid absolute path.'; return false; }

  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return false;

  $code = 1;
  $out  = staxx_sh(staxx_cfile_mkdir_cmd($container, $path), 10, $code);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not create "'.$path.'".';
    return false;
  }
  return true;
}

/**
 * Where the file manager opens by default: the container's own working
 * directory, read from Docker's own image inspection rather than asked of
 * the container — an image with no shell still has this recorded, and
 * falling back to "/" matches what Docker itself does for one with none set.
 */
function staxx_cfile_home(string $stack, string $service, string &$error): string {
  $error = '';
  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return '';

  $out = trim(staxx_sh(
    escapeshellarg(staxx_docker_bin()).' inspect -f '.escapeshellarg('{{.Config.WorkingDir}}')
    . ' -- '.escapeshellarg($container),
    10
  ));
  return $out !== '' ? $out : '/';
}

/* ==================================================== PLAN_44 D6 jobs === *
 *
 * The one line above the panes (restart count and health), and the "show
 * the environment" one-press job. Both share staxx_cfile_container()'s gate
 * — FILES_ENABLED, the review lock and service-membership rule the file
 * manager already stands behind — because this is that same reach into a
 * running container answering two more small questions, not a capability of
 * its own. The third D6 job, "fix ownership", never reaches here at all: it
 * only builds a command string client-side and leaves it unrun in the
 * shell, so there is nothing for the server to do.
 */

/**
 * The command a restart-count/health check actually runs, kept as its own
 * function so a test can assert on the string without a real container to
 * point it at — see tests/server/console.php.
 *
 * The format flag MUST sit before the `--`: written the other way round, the
 * `--` swallows it and the whole JSON document comes back instead of the two
 * values asked for. Measured on the server, the hard way.
 */
function staxx_cstat_cmd(string $container): string {
  $fmt = '{{.RestartCount}}|{{if .State.Health}}{{.State.Health.Status}}{{else}}none{{end}}';
  return escapeshellarg(staxx_docker_bin()).' inspect --format '.escapeshellarg($fmt)
       . ' -- '.escapeshellarg($container);
}

/**
 * Restart count and health status for the container behind one service —
 * the "how long has it been up" half of D6's line comes free out of the
 * state snapshot the browser already holds (docker's own status text), so
 * this is only the one figure that snapshot does not carry.
 *
 * @return array{restarts:int, health:string}|null
 */
function staxx_cstat(string $stack, string $service, string &$error): ?array {
  $error = '';
  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return null;

  $code = 1;
  $out  = staxx_sh(staxx_cstat_cmd($container), 10, $code);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not read this container\'s restart count.';
    return null;
  }

  [$restarts, $health] = array_pad(explode('|', trim($out), 2), 2, '');
  return ['restarts' => (int)$restarts, 'health' => $health !== '' ? $health : 'none'];
}

/** See staxx_cstat_cmd()'s own reasoning for keeping the builder separate. */
function staxx_cenv_cmd(string $container): string {
  return escapeshellarg(staxx_docker_bin()).' exec '.escapeshellarg($container).' env';
}

/**
 * `env` inside the running container behind one service — read-only, and the
 * browser never names the container itself, same as every other exec-based
 * action in this file.
 */
function staxx_cenv(string $stack, string $service, string &$error): ?string {
  $error = '';
  $container = staxx_cfile_container($stack, $service, $error);
  if ($container === '') return null;

  $code = 1;
  $out  = staxx_sh(staxx_cenv_cmd($container), 10, $code);
  if ($code !== 0) {
    $error = trim($out) !== '' ? trim($out) : 'Could not read the environment inside this container.';
    return null;
  }
  return $out;
}
?>
