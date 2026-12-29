<?PHP
/* StaXX — the endpoint the Stacks page talks to.
 * Copyright 2026, StaXX contributors.
 *
 * Answers JSON, always. A PHP notice printed before the JSON would make the
 * reply unparseable and the page would report nothing useful, so output is
 * buffered and anything stray is handed back inside the reply where it can be
 * seen instead of silently breaking things.
 *
 * Every request must carry Unraid's CSRF token, which is what stops another
 * website in another browser tab from driving this page on your behalf. Every
 * action is named explicitly below — there is no path from user input to a
 * command that is not on this list.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
// Errors belong in the reply and the syslog, never printed into the JSON.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ob_start();

// A fatal error kills the script before any reply is sent, which the page sees
// as an empty response. Catch it on the way out and say what happened.
register_shutdown_function(function () {
  $fatal = error_get_last();
  if (!$fatal || !in_array($fatal['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
    return;
  }
  while (ob_get_level() > 0) ob_end_clean();
  if (!headers_sent()) {
    http_response_code(500);
    header('Content-Type: application/json');
  }
  echo json_encode([
    'ok'    => false,
    'error' => 'PHP error: '.$fatal['message']
             . ' (in '.basename($fatal['file']).' line '.$fatal['line'].')',
  ]);
});

require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Folders.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Autostart.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Stats.php';
require_once '/usr/local/emhttp/plugins/staxx/include/StacksTable.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Devices.php';
require_once '/usr/local/emhttp/plugins/staxx/include/CA.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Settings.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Import.php';
require_once '/usr/local/emhttp/plugins/staxx/include/NetMap.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Updates.php';
require_once '/usr/local/emhttp/plugins/staxx/include/UpdateRun.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Links.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Detail.php';
require_once '/usr/local/emhttp/plugins/staxx/include/CrossLinks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Pending.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Relocate.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Store.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Backup.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Record.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Merge.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Crypt.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Images.php';
require_once '/usr/local/emhttp/plugins/staxx/include/UpdateModeConvert.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Expose.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Dashboard.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Feedback.php';
require_once '/usr/local/emhttp/plugins/staxx/include/ComposeErrors.php';
require_once '/usr/local/emhttp/plugins/staxx/include/ErrorReports.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Webhooks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Access.php';

function staxx_reply(array $payload, int $status = 200): void {
  $stray = '';
  while (ob_get_level() > 0) $stray .= (string)ob_get_clean();
  $stray = trim($stray);
  if ($stray !== '') $payload['stray'] = $stray;

  http_response_code($status);
  header('Content-Type: application/json');
  header('Cache-Control: no-store');

  // Invalid UTF-8 anywhere in $payload — a binary file read back as text, a
  // log line from a container with no encoding discipline at all — used to
  // make json_encode() fail outright, and the reply this function exists to
  // guarantee became exactly the empty body its own file header promises
  // never to send. JSON_INVALID_UTF8_SUBSTITUTE swaps the bad bytes for U+FFFD
  // instead of giving up; the plain fallback below is only for whatever that
  // still cannot save (a resource, NAN/INF, a cycle).
  $json = json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE);
  if ($json === false) {
    $json = json_encode(['ok' => false, 'error' => 'The reply could not be encoded as JSON.']);
  }
  echo $json;
  exit;
}

// The endpoint's one shape for a refusal, and the guard nearly every case
// opens with — a valid stack name, or the same "Invalid stack name." reply
// every one of them already gave.
function staxx_fail(string $error): void { staxx_reply(['ok' => false, 'error' => $error]); }
function staxx_need_stack(string $name): void { if (!staxx_valid_path($name)) staxx_fail('Invalid stack name.'); }

/* ----------------------------------------------------------- events push -- */

define('STAXX_EVENTS_DIR', '/tmp/staxx/events');
define('STAXX_EVENTS_SCRIPT', STAXX_ROOT.'/scripts/events-watcher.sh');

/**
 * Whether push actually works here, checked for real rather than assumed.
 * The page decides whether to open an EventSource on this answer, so a box
 * without nchan — a future Unraid release, or nginx simply not up yet — has
 * to come back false rather than be reported as working: the socket has to
 * exist, and a GET to the publish endpoint (which reports the audience but
 * publishes nothing) has to actually answer.
 */
function staxx_events_available(): bool {
  if (!file_exists('/var/run/nginx.socket')) return false;

  $cmd  = 'curl -s -o /dev/null -w '.escapeshellarg('%{http_code}').' --max-time 4 '
        . '--unix-socket '.escapeshellarg('/var/run/nginx.socket').' '
        . escapeshellarg('http://localhost/pub/staxx?buffer_length=1');

  // 404 counts as available, and getting this wrong made push unavailable for
  // good: nchan answers 404 for a channel that does not exist, which is the
  // state on every boot until something subscribes or publishes. Requiring
  // 200 meant the page never subscribed, so the channel was never created, so
  // the answer stayed 404 — a deadlock that looked exactly like "this server
  // cannot do push". What is being asked here is whether the endpoint is
  // there and answering, and both codes prove that; anything else (a refused
  // connection, no reply at all) does not.
  $code = trim(staxx_sh($cmd, 6));
  return $code === '200' || $code === '404';
}

/** Same "is the pid in the file still alive" test staxx_stats_collector_running() uses. */
function staxx_events_watcher_running(): bool {
  $pidFile = STAXX_EVENTS_DIR.'/watcher.pid';
  if (!is_file($pidFile)) return false;
  $pid = (int)trim((string)@file_get_contents($pidFile));
  return $pid > 0 && is_dir('/proc/'.$pid);
}

/**
 * Start the watcher if nothing is watching already, following exactly how
 * staxx_stats_touch() starts the stats collector in Stats.php: `setsid`
 * detaches it, and stdin/stdout/stderr are all disconnected so it outlives
 * this request instead of dying when PHP finishes answering it.
 */
function staxx_events_watch_start(): void {
  if (staxx_events_watcher_running()) return;
  if (!is_file(STAXX_EVENTS_SCRIPT)) return;
  if (!is_dir(STAXX_EVENTS_DIR)) @mkdir(STAXX_EVENTS_DIR, 0755, true);

  @exec('setsid sh '.escapeshellarg(STAXX_EVENTS_SCRIPT).' '
        .escapeshellarg(STAXX_EVENTS_DIR).' </dev/null >/dev/null 2>&1 &');
}

/* ------------------------------------------------------- loose-container watch --
 *
 * Phase F's safety net: the doorway is the main route in, but if a future
 * Unraid or Community Applications release stops matching it, an install
 * quietly goes back to the old way and nothing would ever say so. This is
 * what notices — no new watcher, just a comparison run every time the rows
 * refresh already reads the world.
 *
 * staxx_import_loose() (Import.php) is the same "belongs to no stack, and
 * no template already claims it" list the import panel itself shows, so
 * a container left behind on purpose via the Phase D exit route is never
 * mistaken for one that arrived the old way.
 *
 * The stamp is a single file holding last look's names, sorted, one per
 * line — not a database of what was seen or dismissed, just enough to ask
 * "is this different from last time". It lives under /tmp rather than the
 * flash drive: this box's writes are worth avoiding for something this
 * cheap, and losing the stamp on reboot only means the next look quietly
 * re-establishes a baseline instead of wrongly calling every already-there
 * container new.
 */
define('STAXX_LOOSE_WATCH_FILE', '/tmp/staxx/loose-seen');

/** @return string[] names that are loose now but were not in the last stamp. */
function staxx_loose_watch_new(): array {
  $now = array_map(fn($row) => $row['name'], staxx_import_loose());
  sort($now);

  $prev = @file_get_contents(STAXX_LOOSE_WATCH_FILE);

  if (!is_dir('/tmp/staxx')) @mkdir('/tmp/staxx', 0755, true);
  @file_put_contents(STAXX_LOOSE_WATCH_FILE, implode("\n", $now));

  // No stamp yet: nothing to compare against, so this look just sets the
  // baseline rather than reporting every pre-existing loose container as a
  // fresh arrival.
  if ($prev === false) return [];

  $before = $prev === '' ? [] : explode("\n", $prev);
  return array_values(array_diff($now, $before));
}

/* ------------------------------------------------------------------ auth -- */

/*
 * The CSRF token is checked by Unraid, not here.
 *
 * /etc/php.ini sets auto_prepend_file to webGui/include/local_prepend.php,
 * which runs before every PHP script on the system. On any POST it requires a
 * valid csrf_token, kills the request outright if it is missing or wrong, and
 * then does this:
 *
 *     unset($_POST['csrf_token']);
 *
 * So by the time this file runs, a POST has already been verified and the
 * token is gone. Checking it again here cannot succeed — the field no longer
 * exists — which is a bug this plugin shipped with and which made every
 * request look rejected.
 *
 * The one thing that check DOES leave to us: Unraid only guards POST. A GET
 * request never passes through that gate at all, so accepting parameters from
 * the query string would hand anyone a way around it. Everything below is
 * POST-only for that reason.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  staxx_reply([
    'ok'    => false,
    'error' => 'This endpoint only accepts POST. Unraid\'s security check does not '
             . 'cover GET requests, so allowing them would bypass it.',
  ], 405);
}

/* --------------------------------------------------------------- actions -- */

$action = (string)($_POST['action'] ?? '');
$name   = (string)($_POST['name']   ?? '');
$error  = '';

// Clear away abandoned log followers and shell sessions on EVERY request, not
// only on the log and exec actions that create them. Both die by heartbeat —
// asking for their output is what says somebody is still watching — but that
// only collects them when something asks, and a browser that crashed or was
// closed mid-session asks for nothing ever again. Any StaXX page open anywhere
// polls for state every few seconds, so putting this here means a stale
// session is collected within seconds rather than waiting for the next person
// to open a log. Both are a directory glob over a handful of files, which is
// far cheaper than one root shell left attached to a container.
staxx_log_reap();
staxx_exec_reap();

/* PLAN_97 Phase 1 — nothing may run with an unchosen data store.
 *
 * Almost every action below eventually resolves a path under the stack root
 * or the archive root, and both are '' until STORE_ROOT is chosen. Rather
 * than teach every one of those call sites to cope with an empty root, one
 * refusal here stands in for all of them. The exceptions are actions that
 * never touch either folder: the settings panel itself (which is how a store
 * gets chosen in the first place), the folder picker and the general-purpose
 * lookups a stack editor also happens to use, and the crypt/self-test helpers,
 * which build their own throwaway container and read nothing from a stack's
 * folder.
 */
$staxxSafeWithoutStore = [
  'settings', 'settings-save', 'storage-options',
  'browse', 'browse-mkdir', 'timezones', 'devices', 'networks',
  'images', 'tags', 'hub-search', 'image-facts',
  'ca-refresh', 'ca-search', 'ca-home', 'ca-app',
  'probe', 'webui-test', 'ping', 'environment',
  'netmap',
  'crypt-state', 'crypt-build', 'crypt-rebuild', 'crypt-hash', 'crypt-recipe',
  // PLAN_97 Phase 2 — the first-run dialog's own actions. These are how a
  // store gets chosen in the first place, so they have to work before one
  // exists, same as 'settings-save' above.
  'store-check', 'store-inspect', 'store-create',
  // The bug button is on every screen, so its actions answer in their own
  // words ('Choose a data store first…') rather than the stacks refusal.
  'feedback-status', 'feedback-connect', 'feedback-poll', 'feedback-disconnect',
  'feedback-upload', 'feedback-send', 'feedback-details', 'feedback-attach',
];
if (!staxx_store_ready() && !in_array($action, $staxxSafeWithoutStore, true)) {
  staxx_reply([
    'ok'    => false,
    'error' => 'No data store has been chosen yet. Choose one on the settings panel before doing anything with stacks.',
  ]);
}

switch ($action) {

  // ---- read one stack's compose file, for the editor ----
  case 'read':
    $body = staxx_read_stack($name, $error);
    if ($body === null) staxx_fail($error);
    // PLAN_196 item 1 — the row menu's policy and pin writers want the file
    // and its fingerprint only. Everything below is for the editor opening;
    // each of those writers is followed by a save, which keeps the
    // before-copy itself (staxx_save_stack()), so skipping the seed here
    // loses nothing.
    if (($_POST['lite'] ?? '') === '1') {
      staxx_reply(['ok' => true, 'name' => $name, 'body' => $body, 'fingerprint' => md5($body)]);
    }
    // PLAN_102 5a — a compose file dropped into the folder by hand has no
    // history until something is saved over it, and until then the file is
    // its own only copy. Somebody opening the editor is the earliest moment
    // this can be kept that is still a person asking for something, rather
    // than a render doing it behind their back. A no-op once any version
    // exists, and never allowed to stand between them and their file.
    $seedNote = '';
    if (!staxx_record_seed($name, $seedNote) && $seedNote !== '') {
      error_log('StaXX: history not seeded for '.$name.': '.$seedNote);
    }
    $reply = ['ok' => true, 'name' => $name, 'body' => $body, 'fingerprint' => md5($body)];
    // PLAN_61 — the registry-move facts for this stack's services, if any.
    // Absent entirely when there is nothing to say, per the wire contract:
    // an empty array would encode as `[]`, not the `{}` the contract expects,
    // so the key itself is left out rather than sent empty.
    $moved = staxx_updates_moved_for_stack($name);
    if ($moved !== []) $reply['moved'] = $moved;
    // PLAN_62 Stage 3 — this stack's author-example findings, same omit-when-
    // empty wire contract as 'moved' just above.
    $watch = staxx_watch_for_stack($name);
    if ($watch['findings'] !== [] || $watch['notes'] !== []) $reply['watch'] = $watch;
    // PLAN_85 — one icon per service, same omit-when-empty wire contract.
    $icons = staxx_service_icons_for_stack($name);
    if ($icons !== []) $reply['icons'] = $icons;
    // PLAN_150 phase 7 — was this stack rewritten by the one-pass
    // update.mode conversion? Omitted entirely when false, same wire
    // contract as 'moved'/'watch'/'icons' just above.
    if (staxx_update_convert_was_converted($name)) $reply['convertedUpdateMode'] = true;
    staxx_reply($reply);

  // ---- create a new stack, or overwrite an existing one ----
  case 'save':
    $body        = (string)($_POST['body'] ?? '');
    $isNew       = ($_POST['new'] ?? '') === '1';
    $fingerprint = (string)($_POST['fingerprint'] ?? '');
    // PLAN_106 phase 5 gap: a caught install's own, unescaped wording — only
    // ever sent alongside a brand-new stack's first save (see stacks.js),
    // and read here unconditionally so an edit that somehow carried a stale
    // value along is still ignored below rather than acted on.
    $bodyAsIs    = (string)($_POST['bodyAsIs'] ?? '');

    // PLAN_102 — a create either lands on empty ground or is refused, and
    // the caller may claim it means to give an existing but fileless stack
    // folder its first compose file. The whole decision, refusals included,
    // is one function so a suite on the server can prove it; only the claim
    // itself is read here. An ordinary edit never reaches it.
    if ($isNew) {
      $refusal = staxx_create_refusal($name, ($_POST['adopt'] ?? '') === '1');
      if ($refusal !== '') staxx_reply(['ok' => false, 'error' => $refusal]);
    }

    // The last save always winning silently is the bug this closes: a save
    // that does not say what it started from is refused, and so is one that
    // started from a version this is no longer on disk — another tab, the
    // image updater, or a hand edit could all have landed in between. A new
    // stack is exempt, since there is nothing on disk yet to conflict with.
    if (!$isNew) {
      $onDisk = staxx_stack_fingerprint($name);
      if ($fingerprint === '' || ($onDisk !== '' && $onDisk !== $fingerprint)) {
        staxx_reply([
          'ok'       => false,
          'conflict' => true,
          'error'    => 'This file has changed since it was opened — by another tab, an image '
                      . 'update, or a hand edit on the server. Close the editor and open the '
                      . 'stack again to see the current version, then make your changes again.',
        ]);
      }
    }

    // PLAN_106 phase 5 gap — same shape as staxx_import_write()'s own as-is
    // save: only on a brand-new stack (an ordinary edit must never double-
    // save), and only when there is genuinely a different original wording
    // to keep. Saved first so it files as history version one and the real,
    // escaped write below files as version two — no rollback here if it
    // fails, since unlike the import path there is no folder this call
    // created to remove, and staxx_create_refusal() above has already
    // guaranteed the ground was empty.
    if ($isNew && $bodyAsIs !== '' && $bodyAsIs !== $body) {
      $asIsError = '';
      $asIsNote  = null;
      if (!staxx_save_stack($name, $bodyAsIs, $asIsError, $asIsNote, true)) {
        staxx_reply(['ok' => false, 'error' => $asIsError]);
      }
    }

    $historyNote = '';
    $composeRefused = false;
    // A new stack compose refuses is saved and flagged instead (PLAN_212); an
    // edit still answers with the explanation below.
    $newNeedsFix = '';
    if (!staxx_save_stack($name, $body, $error, $historyNote, $isNew, $newNeedsFix, $composeRefused)) {
      // Compose refusing the file gets the same plain-English explanation the
      // editor's check shows; any other refusal (a bad name, a full disk) is
      // not compose's and gets none.
      if ($composeRefused) {
        if (is_dir(staxx_stack_dir($name))) staxx_record_set_needs_fix(staxx_stack_dir($name), staxx_compose_shape($error));
        staxx_reply(['ok' => false, 'error' => $error, 'problem' => staxx_compose_explain($error, true)]);
      }
      staxx_fail($error);
    }
    if ($newNeedsFix === '') staxx_record_set_needs_fix(staxx_stack_dir($name), '');

    // Phase D — the exit route. Only a brand-new stack can be a caught
    // install, so an edit of an existing one never stamps a template even if
    // a stale 'handoff' field somehow arrived with it. Stamped only now that
    // the stack itself is confirmed on disk — a template for a save that
    // failed would be a lie — and a stamp failing must never fail the save
    // that is already sitting there working; it is reported, not rolled back.
    $templateNote = '';
    if ($isNew && ($_POST['handoff'] ?? '') !== '') {
      // staxx_import_stamp_template() reads the handoff through
      // staxx_handoff_read(), which is where the id's shape is actually
      // checked — a malformed id lands the same as one nothing wrote: no
      // template, no error, nothing to show.
      $templateError = '';
      $templatePath  = staxx_import_stamp_template((string)$_POST['handoff'], $templateError);
      if ($templatePath === '' && $templateError !== '') $templateNote = $templateError;
    }

    // Report back what actually landed on disk, so "saved" is a fact rather
    // than an assumption, and the fingerprint of what is now there so a
    // second save in the same session is not refused against its own write.
    $written = staxx_find_compose_file(staxx_stack_dir($name));
    $saveReply = [
      'ok'           => true,
      'name'         => $name,
      'file'         => $written,
      'bytes'        => $written !== '' ? (int)@filesize($written) : 0,
      'fingerprint'  => staxx_stack_fingerprint($name),
      'templateNote' => $templateNote,
      // Empty unless the previous version could not be kept — this save then
      // has no undo, which the person is entitled to know at the time.
      'historyNote'  => $historyNote,
    ];
    if ($newNeedsFix !== '') $saveReply['needsFix'] = $newNeedsFix;
    // PLAN_85 — one icon per service, so a saved icon shows without reopening
    // the editor. Same omit-when-empty wire contract as 'read' above; read
    // after the write is confirmed, so this always matches what is now on disk.
    $saveIcons = staxx_service_icons_for_stack($name);
    if ($saveIcons !== []) $saveReply['icons'] = $saveIcons;
    staxx_reply($saveReply);

  /* ---- what a fileless folder about to be adopted already holds ----
   *
   * PLAN_102 — adoption is still allowed when the folder holds an override
   * file, but writing a main file beside one changes what that override
   * applies to, so the editor asks this once before the person saves.
   *
   * There is no main file on disk yet, but staxx_compose_files() does not
   * need one to exist — it only reads the folder $main would sit in — so
   * this reads it the same way 'check' and 'file-save' do, aimed at the one
   * path this route will ever write into a fileless folder
   * (staxx_save_stack()'s own fallback, compose.yaml). Whichever of
   * Compose's four override names is found there is this stack's override
   * (PLAN_155 C5); nothing else sitting in the folder is.
   *
   * PLAN_102 5b — the same question also reports whether this stack has any
   * kept history at all (staxx_record_list() reads the hidden index only; it
   * never creates one), since a fileless folder usually still has one — the
   * file went missing, not the history beside it. Only the newest version's
   * number and timestamp go over the wire; the editor never needs the rest of
   * the list just to offer the last one.
   */
  case 'adopt-check':
    staxx_need_stack($name);
    $adoptDir      = staxx_stack_dir($name);
    $overridePath  = staxx_compose_files($adoptDir.'/compose.yaml')[1] ?? '';
    $overrideName  = $overridePath !== '' ? basename($overridePath) : '';
    $hasOverride   = $overrideName !== '';
    $versions      = staxx_record_list($name);
    $newest        = $versions[0] ?? null;
    staxx_reply([
      'ok'           => true,
      'hasOverride'  => $hasOverride,
      'overrideName' => $hasOverride ? $overrideName : '',
      'hasHistory'   => $newest !== null,
      'historyN'     => $newest !== null ? $newest['n'] : 0,
      'historyAt'    => $newest !== null ? $newest['at'] : 0,
    ]);

  /* ---- check a compose file without saving it ----
   *
   * Same function the save path itself runs, just earlier and without
   * writing anything. `ok` means the check ran at all; `valid` means compose
   * accepted the text — the two are not the same thing, and the caller
   * relies on that: a check that could not run must not read as a file that
   * failed. An unrecognised or missing name is not an error here, since
   * typing is exactly when the name may not exist yet or not resolve — the
   * check still runs, just without --project-directory.
   *
   * An optional `file` field says which of the stack's two files is being
   * typed. Absent (or '') means the main file, checked with its own override
   * (if it has one) layered after it. Anything else has to name the
   * stack's real override, if it already has one on disk, or — for a
   * stack's first-ever override save, when there is nothing on disk yet to
   * name — any of the four names Compose would ever pair (PLAN_155 C5);
   * anything else is refused outright rather than silently checked as if it
   * were the main file.
   */
  case 'check':
    $body   = (string)($_POST['body'] ?? '');
    $dir    = staxx_valid_path($name) ? staxx_stack_dir($name) : '';
    $target = (string)($_POST['file'] ?? '');

    $main = $dir !== '' ? staxx_find_compose_file($dir) : '';
    $pair = staxx_compose_files($main);

    $before = ''; $after = '';
    if ($target !== '') {
      // An override already on disk has to be checked under its own real
      // name — a second file under a different one of the four names would
      // not be the file Compose pairs, and must not be silently checked as
      // if it were. Only when none exists yet (this stack's first-ever
      // override save) does any of the four names pass, since there is
      // nothing on disk yet to hold it to one in particular.
      $existingOverride = isset($pair[1]) ? basename($pair[1]) : '';
      $validTarget = $existingOverride !== ''
        ? $target === $existingOverride
        : staxx_is_override_name($target);
      if (!$validTarget) {
        staxx_reply([
          'ok'    => true,
          'valid' => false,
          'error' => 'Only this stack\'s own override file can be checked here, '
                   . 'and this stack has none by that name.',
          'warnings' => [],
        ]);
      }
      $before = $main;          // checking the override: the real main file goes first
    } else {
      $after = $pair[1] ?? ''; // checking the main file: its override, if any, goes second
    }

    $ok = staxx_validate_compose($body, $error, $dir, $warnings, $before, $after);
    $checkReply = ['ok' => true, 'valid' => $ok, 'error' => $error, 'warnings' => $warnings];
    if (!$ok && $error !== '') $checkReply['problems'] = [staxx_compose_explain($error)];
    // This runs on unsaved text as the person types, so a check never sets
    // needsFix. It may clear it, but only when compose accepts exactly what is
    // on disk (a file fixed outside StaXX), never for text still being typed.
    if ($ok && $target === '' && $main !== '' && @file_get_contents($main) === $body) {
      staxx_record_set_needs_fix($dir, '');
    }
    staxx_reply($checkReply);

  /* ---- remove a stack: zip its folder, then take it out of the tree ----
   *
   * The confirmation is asked for here, not inside staxx_archive_stack().
   * What is about to be zipped and where it is going has to reach the user
   * BEFORE anything happens, and a function that both asks and acts cannot
   * do that — so this case looks first, always replies with the file list
   * and the planned archive folder, and only calls the archive once the
   * browser sends the same request back with confirm=1. Unlike the delete
   * this replaces, an empty file list still needs asking: there is no longer
   * a "nothing to lose" fast path, because containers always get stopped and
   * a zip always gets written.
   */
  case 'archive':
    $confirmed = ($_POST['confirm'] ?? '') === '1';
    if (!$confirmed) {
      $extras = staxx_stack_extras($name, $error);
      if ($extras === null) staxx_fail($error);

      // PLAN_181 Part B — the confirmation names the roll-back copies this
      // stack's own history holds that removing it will also remove, worked
      // out the same way the real removal (staxx_archive_stack()) will, so
      // the number shown here is the number that actually happens.
      // Read-only, best-effort: a problem here must never block the
      // confirmation itself, only leave the sentence out.
      $imagesPreview = null;
      if (function_exists('staxx_archive_removable_images')) {
        $pairs = staxx_archive_stack_history_pairs($name);
        $rows  = $pairs ? staxx_archive_removable_images($pairs, $name) : [];
        if ($rows) {
          $bytes = 0;
          foreach ($rows as $row) $bytes += (int)$row['size'];
          $imagesPreview = ['count' => count($rows), 'bytes' => $bytes, 'bytesHuman' => staxx_images_human_bytes($bytes)];
        }
      }

      staxx_reply([
        'ok'           => false,
        'needsConfirm' => true,
        'entries'      => $extras,
        'dir'          => staxx_archive_root(),
        'images'       => $imagesPreview,
      ]);
    }
    if (!staxx_archive_stack($name, $error, $confirmed, $archive, $note)) {
      staxx_fail($error);
    }

    // Nothing left on disk to keep a place for — drop the stack from the
    // stored order and its own service/wait entries with it. Same layering
    // reason as stack-rename above: this has to happen here, not inside
    // staxx_archive_stack().
    $folder = staxx_path_folder($name);
    $leaf   = staxx_path_leaf($name);
    staxx_folders_update(function (array $data) use ($folder, $leaf, $name): array {
      $start = $data['start'];
      $start['stacks'][$folder] = staxx_start_list_remove($start['stacks'][$folder] ?? [], $leaf);
      // A loose stack also has its own spot in the top-level order — gone
      // once the stack itself is, or a later stack could inherit its place.
      if ($folder === '') {
        $ridx = array_search('stack:'.$leaf, $start['root'], true);
        if ($ridx !== false) array_splice($start['root'], $ridx, 1);
      }
      staxx_start_drop($start, $name);
      $data['start'] = $start;
      return $data;
    });

    staxx_reply(['ok' => true, 'archive' => $archive, 'note' => (string)$note]);

  // ---- what has been archived, for the settings panel ----
  case 'archive-list':
    staxx_reply(['ok' => true, 'dir' => staxx_archive_root(), 'files' => staxx_archive_list()]);

  /* --------------------------------------------------- PLAN_155 — merge ----
   *
   * The wizard has already built the merged compose text, the joined .env
   * text, and each source's own retirement text (the "retired" profile
   * lines and a dated comment) in the browser, service by service, via
   * javascript/merge-write.js — the same rule as everywhere else on this
   * page: nothing that decides what a file should say happens here, only
   * what touches the filesystem. See Merge.php's own header, and
   * staxx_merge_stacks()'s, for the whole shape of what this does and the
   * order it happens in.
   *
   * $name is the NEW stack's rel and does not exist yet — nothing here
   * requires it to; staxx_merge_stacks() itself is what refuses one that
   * already does. 'sources' is a JSON array of the stacks being merged
   * (two or more); 'fingerprints' is a JSON object of source rel => the
   * fingerprint the wizard read that source at, guarding the same "changed
   * since it was opened" race 'save' already refuses on; 'body' is the
   * merged compose text; 'env' is the joined .env text, or omitted when
   * nothing carried settings; 'files' is a JSON array of
   * {from, path, to} companion-file copies ('to': null means "leave this
   * one behind"); 'retired' is a JSON object of source rel => that
   * source's own rewritten compose text; 'retiredOverride' is the same
   * shape for a source's paired OVERRIDE file (PLAN_155 C3) and is optional
   * — only a source that has one appears in it.
   */
  case 'merge':
    $sources = json_decode((string)($_POST['sources'] ?? ''), true);
    if (!is_array($sources) || $sources === [] || array_keys($sources) !== range(0, count($sources) - 1)) {
      staxx_reply(['ok' => false, 'error' => 'No stacks to merge arrived with this request.']);
    }
    foreach ($sources as $srcRel) {
      if (!is_string($srcRel) || $srcRel === '') {
        staxx_reply(['ok' => false, 'error' => 'The list of stacks to merge did not arrive as valid data.']);
      }
    }

    $fingerprints = json_decode((string)($_POST['fingerprints'] ?? ''), true);
    if (!is_array($fingerprints)) {
      staxx_reply(['ok' => false, 'error' => 'The fingerprint list did not arrive as valid data.']);
    }

    $mergedBody = (string)($_POST['body'] ?? '');
    $mergedEnv  = array_key_exists('env', $_POST) ? (string)$_POST['env'] : null;

    $mergeFiles = [];
    if (($_POST['files'] ?? '') !== '') {
      $decodedFiles = json_decode((string)$_POST['files'], true);
      if (!is_array($decodedFiles)) {
        staxx_reply(['ok' => false, 'error' => 'The file list did not arrive as valid data.']);
      }
      $mergeFiles = $decodedFiles;
    }

    $retired = json_decode((string)($_POST['retired'] ?? ''), true);
    if (!is_array($retired)) {
      staxx_reply(['ok' => false, 'error' => 'The retirement text did not arrive as valid data.']);
    }

    // Optional — only present for a source with a paired override
    // (PLAN_155 C3) — so a blank field is read as "none", not a refusal.
    $retiredOverride = [];
    if (($_POST['retiredOverride'] ?? '') !== '') {
      $decodedOverride = json_decode((string)$_POST['retiredOverride'], true);
      if (!is_array($decodedOverride)) {
        staxx_reply(['ok' => false, 'error' => 'The override retirement text did not arrive as valid data.']);
      }
      $retiredOverride = $decodedOverride;
    }

    // PLAN_155 "Step 6 as settled": the two consequences-column switches,
    // both off unless the browser sent exactly '1' — the safe reading for
    // anything else is "off", the same rule every other boolean flag on this
    // endpoint follows.
    $stop  = (string)($_POST['stop']  ?? '0') === '1';
    $start = (string)($_POST['start'] ?? '0') === '1';

    // PLAN_156 "0b": the only record of what the browser decided, written
    // before staxx_merge_stacks() runs so a refused merge is recorded too.
    // It overwrites itself every merge — no history, no rotation — and
    // lives in /tmp so a reboot clears it. Mode 0600 because the .env text
    // may hold settings a person considers private. Never allowed to stop
    // the merge, so every step here is silenced.
    @mkdir('/tmp/staxx', 0700, true);
    @file_put_contents('/tmp/staxx/merge-last.json', json_encode([
      'at' => date('c'), 'name' => $name, 'sources' => $sources,
      'fingerprints' => $fingerprints, 'body' => $mergedBody, 'env' => $mergedEnv,
      'files' => $mergeFiles, 'retired' => $retired, 'retiredOverride' => $retiredOverride,
      'stop' => $stop, 'start' => $start,
      // PLAN_160 B: stack-level x-unraid values declined on step 3 live here
      // and nowhere else — the file keeps the first source's value only.
      'declined' => json_decode((string)($_POST['declined'] ?? '[]'), true) ?: [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @chmod('/tmp/staxx/merge-last.json', 0600);

    $facts = null;
    if (!staxx_merge_stacks($name, $sources, $fingerprints, $mergedBody, $mergedEnv, $mergeFiles, $retired, $stop, $start, $error, $facts, $retiredOverride)) {
      // $facts carries ['conflict' => true] on a fingerprint mismatch — see
      // staxx_merge_stacks()'s own comment — and is otherwise empty, so
      // merging it in here costs nothing on every other refusal.
      staxx_reply(['ok' => false, 'error' => $error] + (array)$facts);
    }
    staxx_reply(['ok' => true] + (array)$facts);

  // ---- merge-files: everything one stack's own folder holds, nested, for
  // the merge wizard to offer as companion files worth carrying into a
  // brand new stack — see staxx_merge_files()'s own comment in Merge.php ----
  case 'merge-files':
    $listing = staxx_merge_files($name, $error);
    if ($listing === null) staxx_fail($error);
    staxx_reply([
      'ok' => true, 'files' => $listing['files'], 'large' => $listing['large'],
      'override' => $listing['override'],
      // PLAN_155 C18: what the stack's RUNNING containers were actually
      // started from, so the wizard can notice a file it cannot see.
      'runningFrom' => staxx_merge_running_from($name),
    ]);

  /* ---- merge-port-users: PLAN_170 — before the wizard asks "is anything
   * outside this merge still using this port?", this looks for the answer
   * itself. 'exclude' is a JSON array of the rels taking part in the merge
   * (so none of them can answer the question against itself); 'port' and
   * 'host' are the port and the address the calling service actually wrote.
   * See staxx_merge_port_users()'s own comment in Merge.php for what counts
   * as a match.
   */
  case 'merge-port-users':
    $exclude = json_decode((string)($_POST['exclude'] ?? ''), true);
    if (!is_array($exclude)) {
      staxx_reply(['ok' => false, 'error' => 'The list of stacks to exclude did not arrive as valid data.']);
    }
    foreach ($exclude as $excludeRel) {
      if (!is_string($excludeRel) || $excludeRel === '') {
        staxx_reply(['ok' => false, 'error' => 'The list of stacks to exclude did not arrive as valid data.']);
      }
    }

    $portUsersPort = (string)($_POST['port'] ?? '');
    if (!preg_match('/^\d{1,5}$/', $portUsersPort)) {
      staxx_reply(['ok' => false, 'error' => 'That is not a port number.']);
    }

    $portUsersHost = (string)($_POST['host'] ?? '');
    if ($portUsersHost === '') {
      staxx_reply(['ok' => false, 'error' => 'No address arrived with this request.']);
    }

    staxx_reply(['ok' => true, 'stacks' => staxx_merge_port_users($exclude, $portUsersPort, $portUsersHost)]);

  /* --------------------------------------------------- PLAN_76 — export ----
   *
   * 'export-sort' just reads and reports; 'export-pack' is where a person's
   * choices actually leave. See staxx_export_pack()'s own comment in
   * Stacks.php for why $name below can only ever name the zip, never find it
   * a folder.
   */
  case 'export-sort':
    $sorted = staxx_export_sort($name, $error);
    if ($sorted === null) staxx_fail($error);
    staxx_reply(['ok' => true, 'files' => $sorted]);

  /* ---- export-pack: build a zip from name-and-contents pairs, not a folder --
   *
   * The zip comes back base64-encoded inside this JSON reply rather than
   * from a download link, because this endpoint answers POST only, by
   * design (see the CSRF note near the top of this file). A download link
   * is a GET, and adding a GET route just to save one round trip is exactly
   * how that protection would get walked around.
   */
  case 'export-pack':
    $decoded = json_decode((string)($_POST['files'] ?? ''), true);
    if (!is_array($decoded)) {
      staxx_reply(['ok' => false, 'error' => 'The file list did not arrive as valid data.']);
    }
    foreach ($decoded as $pair) {
      // Exactly one of content (text) or b64 (the icon's raw bytes, still
      // base64 — see staxx_export_pack()'s own comment for why it is decoded
      // there rather than here) — never both, never neither.
      $hasContent = isset($pair['content']);
      $hasB64     = isset($pair['b64']);
      if (!is_array($pair) || !isset($pair['name']) || !is_string($pair['name'])
          || ($hasContent === $hasB64)
          || ($hasContent && !is_string($pair['content']))
          || ($hasB64 && !is_string($pair['b64']))) {
        staxx_reply(['ok' => false, 'error' => 'The file list did not arrive as valid data.']);
      }
    }

    $zip = staxx_export_pack($decoded, $name, $error);
    if ($zip === '') staxx_fail($error);

    // .staxx rather than .zip: this is an ordinary zip underneath (renaming
    // it back to .zip is how anyone can look inside), but the extension
    // gives the bundle a recognisable identity for a future importer to
    // check, rather than leaving it to guess at an arbitrary zip's contents.
    $filename = ($name !== '' ? str_replace('/', '-', $name) : 'export').'.staxx';
    staxx_reply(['ok' => true, 'filename' => $filename, 'zip' => base64_encode($zip)]);

  /* --------------------------------------------------- PLAN_101 — import ---
   *
   * The mirror of export-sort/export-pack above, in reverse: 'bundle-inspect'
   * only reads and reports what a dropped ".staxx" holds, writing nothing;
   * 'bundle-import' is where a person's confirmation actually creates a
   * stack. Both re-decode and re-validate the bundle from scratch — nothing
   * is held on the server between the two calls, so there is nothing here
   * that can go stale.
   */
  case 'bundle-inspect':
    $zipBytes = base64_decode((string)($_POST['zip'] ?? ''), true);
    if ($zipBytes === false) {
      staxx_reply(['ok' => false, 'error' => 'That bundle did not arrive intact.']);
    }
    $bundle = staxx_bundle_read($zipBytes, $error);
    if ($bundle === null) staxx_fail($error);

    // The covering note every export writes into its own compose file, read
    // back rather than re-summarised here — so the preview and the export
    // stay in step by construction instead of two lists drifting apart.
    // Trusted only when the very first line is the exact sentence
    // staxx_export writes; anything else is not the export's own words and
    // is left blank rather than guessed at.
    $note    = '';
    $suggest = '';
    $composeLines = explode("\n", $bundle['compose']['text']);
    if (isset($composeLines[0]) && str_starts_with($composeLines[0], '# Exported by StaXX on')) {
      $noteLines = [];
      foreach ($composeLines as $line) {
        if (!str_starts_with($line, '#')) break;
        $noteLines[] = $line;
      }
      $note = implode("\n", $noteLines);

      // Untrusted input like everything else in the bundle, so it is put
      // through the same scrub staxx_export_pack() applies to its own zip
      // label before being checked as a name at all.
      if (preg_match('/from the stack "(.*)"\.$/', $composeLines[0], $m)) {
        $candidate = preg_replace('/[^A-Za-z0-9._-]/', '-', $m[1]);
        if (staxx_valid_name($candidate)) $suggest = $candidate;
      }
    }

    staxx_reply([
      'ok'           => true,
      'compose'      => $bundle['compose'],
      'files'        => array_map(fn($f) => ['name' => $f['name'], 'size' => $f['size']], $bundle['files']),
      'icon'         => $bundle['icon'] !== null
                       ? ['name' => $bundle['icon']['name'], 'size' => $bundle['icon']['size']]
                       : null,
      'note'         => $note,
      'suggest'      => $suggest,
      'marked'       => $bundle['marked'],
      // Counted over the real lines only. The covering note names the
      // placeholder twice in its own explanation, so a plain count of the
      // whole file reports two more values needing filling in than there are.
      'placeholders' => staxx_bundle_placeholders($bundle['compose']['text']),
    ]);

  case 'bundle-import':
    $zipBytes = base64_decode((string)($_POST['zip'] ?? ''), true);
    if ($zipBytes === false) {
      staxx_reply(['ok' => false, 'error' => 'That bundle did not arrive intact.']);
    }
    // Read again from the raw bytes rather than trusting anything
    // 'bundle-inspect' reported earlier — that call's answer was shown to a
    // person who may have sat on it, and this is the point nothing may be
    // written on a stale or tampered say-so.
    $bundle = staxx_bundle_read($zipBytes, $error);
    if ($bundle === null) staxx_fail($error);

    if (!staxx_bundle_write($bundle, $name, $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true, 'name' => $name]);

  /* ------------------------------------------------------ companion files --
   *
   * A stack folder may hold more than its compose file now — a .env, a
   * certificate, a config snippet — and these five actions are how the
   * editor reaches them: list what's there, read one, save one, delete one,
   * rename one. Every helper below confines itself to the one stack's own
   * folder; see staxx_stack_file() in Stacks.php.
   */

  case 'files':
    $files = staxx_list_files($name, $error);
    if ($files === null) staxx_fail($error);
    staxx_reply(['ok' => true, 'files' => $files]);

  case 'file-read':
    $file = (string)($_POST['file'] ?? '');
    $read = staxx_read_file($name, $file, $error);
    if ($read === null) staxx_fail($error);
    staxx_reply(['ok' => true, 'name' => $name, 'file' => $file] + $read);

  case 'file-save':
    $file     = (string)($_POST['file'] ?? '');
    $body     = (string)($_POST['body'] ?? '');
    $encoding = (string)($_POST['encoding'] ?? '');

    if ($encoding === 'base64') {
      $decoded = base64_decode($body, true);
      if ($decoded === false) {
        staxx_reply([
          'ok'    => false,
          'error' => 'That file did not arrive intact. Try uploading it again.',
        ]);
      }
      $body = $decoded;
    }

    // The override is the one companion file this plugin actually runs, so
    // a save that would break it is refused the same way a bad main file's
    // save is — checked together with the real main file, never alone (see
    // staxx_validate_compose()). There is no lockout risk here: deleting a
    // companion file is always allowed, override included.
    $dir  = staxx_valid_path($name) ? staxx_stack_dir($name) : '';
    $main = $dir !== '' ? staxx_find_compose_file($dir) : '';
    $pair = staxx_compose_files($main);
    // An empty body is let through deliberately: the New file button creates
    // a file by saving nothing to it, and the validator rejects empty text
    // outright, so refusing this would leave no way to make an override at
    // all — the button would fail every time it was pressed. The live
    // check on its own tab says so immediately, and the stack's rows carry
    // compose's complaint until something valid is typed or the file is
    // deleted again — visible and reversible, which an impossible button is
    // not.
    // An override already on disk is recognised by its real name; a stack's
    // first-ever override save has nothing on disk yet to read off $pair, so
    // it is recognised by being one of the four names Compose would ever
    // pair (PLAN_155 C5) — without this, a first save under any name but
    // one specific guess skipped validation entirely.
    $existingOverride = isset($pair[1]) ? basename($pair[1]) : '';
    $isOverrideSave = $existingOverride !== '' ? $file === $existingOverride : staxx_is_override_name($file);
    if ($isOverrideSave && trim($body) !== '') {
      if (!staxx_validate_compose($body, $error, $dir, $warnings, $main, '')) {
        staxx_fail($error);
      }
    }

    if (!staxx_write_file($name, $file, $body, $encoding !== 'base64', $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'file-delete':
    if (!staxx_delete_file($name, (string)($_POST['file'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'file-rename':
    if (!staxx_rename_file($name, (string)($_POST['file'] ?? ''),
                              (string)($_POST['to'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  // ---- run a compose command in the background ----
  case 'run':
    $verb    = (string)($_POST['verb'] ?? '');
    $service = (string)($_POST['service'] ?? '');
    $job     = staxx_start_job($name, $verb, $error, $service);
    if ($job === '') staxx_fail($error);
    staxx_prune_jobs();
    staxx_reply([
      'ok'    => true,
      'job'   => $job,
      // Service scope names what was actually acted on, since that is what
      // the output panel's title shows: "Logs — multi-tier / demo-cache"
      // rather than a stack-scoped title that leaves out the one container
      // this command actually touched.
      'title' => (staxx_job_verbs()[$verb]['label'] ?? $verb).' — '.$name
               . ($service !== '' ? ' / '.$service : ''),
    ]);

  // ---- follow a running command's output ----
  //
  // Two shapes share this one action. `job`/`offset` is a single poll, kept
  // for anywhere only one job is ever in flight. `jobs`/`offsets` is a batch:
  // a folder can start one job per stack, and the page now follows every one
  // of them rather than only the last, so nine stacks would otherwise mean
  // nine requests a second where one now does.
  case 'job':
    if (isset($_POST['job'])) {
      staxx_reply(['ok' => true]
        + staxx_job_log((string)$_POST['job'], (int)($_POST['offset'] ?? 0)));
    }

    if (isset($_POST['jobs'])) {
      // Matched against the RAW, unfiltered lists so a blank or duplicate
      // entry earlier in `jobs` cannot shift every later id onto the wrong
      // offset — dropping and de-duplicating happens after the pairing, not
      // before it.
      $rawIds     = explode(',', (string)$_POST['jobs']);
      $rawOffsets = explode(',', (string)($_POST['offsets'] ?? ''));

      $jobs = [];
      $seen = [];
      foreach ($rawIds as $i => $id) {
        if ($id === '' || isset($seen[$id])) continue; // blank, or a duplicate already answered
        if (count($jobs) >= 64) break; // a crafted request cannot make this open thousands of logs
        $seen[$id] = true;
        // A missing or unparseable offset for this position reads as 0.
        // staxx_job_log() refuses an unknown or malformed id with its own
        // finished-with-null-exit answer rather than an error — every id
        // asked about gets an entry here for the same reason: the page is
        // waiting on an answer for each one, and a missing entry would leave
        // that one row polling for ever.
        $jobs[$id] = staxx_job_log($id, (int)($rawOffsets[$i] ?? 0));
      }
      staxx_reply(['ok' => true, 'jobs' => $jobs]);
    }

    staxx_reply(['ok' => true] + staxx_job_log(''));

  /* ---- the log pane: start, poll, stop and download a `compose logs` -----
   * follower. See staxx_log_start() in Stacks.php for the shape and why it
   * is not run through the usual timeout-wrapped helper. */
  case 'log-start':
    $service = (string)($_POST['service'] ?? '');
    $id      = staxx_log_start($name, $service, $error);
    if ($id === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'id' => $id]);

  case 'log-read':
    staxx_reply(['ok' => true]
      + staxx_log_read((string)($_POST['id'] ?? ''), (int)($_POST['offset'] ?? 0)));

  case 'log-stop':
    staxx_log_stop((string)($_POST['id'] ?? ''));
    staxx_reply(['ok' => true]);

  case 'log-download':
    $service = (string)($_POST['service'] ?? '');
    $text    = staxx_log_download($name, $service, $error);
    if ($text === '' && $error !== '') staxx_fail($error);
    staxx_reply(['ok' => true, 'text' => $text]);

  /* ---- the shell: open, poll and close a real terminal (ttyd) in a running
   * container. See the "exec" section of Stacks.php for the mechanism and the
   * security rules this depends on — the container name is resolved
   * server-side; only the stack path and service name ever arrive from the
   * browser, and neither reaches a shell unchecked. The browser talks to the
   * terminal itself through an iframe onto nginx's own /logterminal/ proxy,
   * not through this endpoint — exec-alive is only the liveness poll that
   * doubles as the session's keep-alive. */
  case 'exec-open':
    $service = (string)($_POST['service'] ?? '');
    $id      = staxx_exec_start($name, $service, $error);
    if ($id === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'id' => $id]);

  case 'exec-alive':
    staxx_reply(['ok' => true, 'alive' => staxx_exec_alive((string)($_POST['id'] ?? ''))]);

  case 'exec-close':
    staxx_exec_stop((string)($_POST['id'] ?? ''));
    staxx_reply(['ok' => true]);

  /* ---- the file manager: list, read, save, rename, delete and mkdir
   * inside a running container. See the "container files" section of
   * Stacks.php — its own FILES_ENABLED switch and the same
   * container-resolution rules as the shell above gate every one of these. */
  case 'cfile-list':
    $service = (string)($_POST['service'] ?? '');
    $dir     = (string)($_POST['dir'] ?? '');
    $listing = staxx_cfile_list($name, $service, $dir, $error);
    if ($listing === null) staxx_fail($error);
    staxx_reply(['ok' => true] + $listing);

  case 'cfile-read':
    $service = (string)($_POST['service'] ?? '');
    $path    = (string)($_POST['path'] ?? '');
    $read    = staxx_cfile_read($name, $service, $path, $error);
    if ($read === null) staxx_fail($error);
    staxx_reply(['ok' => true, 'path' => $path] + $read);

  case 'cfile-save':
    $service  = (string)($_POST['service'] ?? '');
    $path     = (string)($_POST['path'] ?? '');
    $body     = (string)($_POST['body'] ?? '');
    $encoding = (string)($_POST['encoding'] ?? '');

    if ($encoding === 'base64') {
      $decoded = base64_decode($body, true);
      if ($decoded === false) {
        staxx_reply([
          'ok'    => false,
          'error' => 'That file did not arrive intact. Try uploading it again.',
        ]);
      }
      $body = $decoded;
    }

    if (!staxx_cfile_write($name, $service, $path, $body, $encoding !== 'base64', $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'cfile-rename':
    $service = (string)($_POST['service'] ?? '');
    if (!staxx_cfile_rename($name, $service, (string)($_POST['path'] ?? ''),
                                (string)($_POST['to'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'cfile-delete':
    $service = (string)($_POST['service'] ?? '');
    $recurse = (string)($_POST['recurse'] ?? '') === '1';
    if (!staxx_cfile_delete($name, $service, (string)($_POST['path'] ?? ''), $recurse, $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  /* Owner and permissions in one action, because the button that asks for
   * them asks for both and either may be left alone. Two docker calls rather
   * than one combined command: each helper stays one job, and a chmod that
   * fails after a chown succeeded reports exactly that rather than hiding
   * behind a single exit code. */
  case 'cfile-chown':
    $service = (string)($_POST['service'] ?? '');
    $path    = (string)($_POST['path'] ?? '');
    $owner   = (string)($_POST['owner'] ?? '');
    $mode    = (string)($_POST['mode'] ?? '');
    if ($owner === '' && $mode === '') {
      staxx_reply(['ok' => false, 'error' => 'Nothing to change — give an owner, permissions, or both.']);
    }
    // Both answers are checked before either command runs. Left to the two
    // helpers' own checks, a bad mode alongside a good owner reported a
    // refusal that had already changed the owner.
    if ($owner !== '' && !staxx_cfile_valid_owner($owner)) {
      staxx_reply(['ok' => false, 'error' => 'The owner has to be a number, or a pair like 99:100 — not a name.']);
    }
    if ($mode !== '' && !staxx_cfile_valid_mode($mode)) {
      staxx_reply(['ok' => false, 'error' => 'Permissions have to be three or four digits from 0 to 7, like 755 — not u+x.']);
    }
    if ($owner !== '' && !staxx_cfile_chown($name, $service, $path, $owner, $error)) {
      staxx_fail($error);
    }
    if ($mode !== '' && !staxx_cfile_chmod($name, $service, $path, $mode, $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'cfile-mkdir':
    $service = (string)($_POST['service'] ?? '');
    if (!staxx_cfile_mkdir($name, $service, (string)($_POST['path'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'cfile-home':
    $service = (string)($_POST['service'] ?? '');
    $home    = staxx_cfile_home($name, $service, $error);
    if ($home === '' && $error !== '') staxx_fail($error);
    staxx_reply(['ok' => true, 'home' => $home]);

  /* ---- PLAN_44 D6: the line above the panes, and "show the environment" -
   * See the "PLAN_44 D6 jobs" section of Stacks.php — both share the file
   * manager's own container-resolution and FILES_ENABLED gate. The third D6
   * job, "fix ownership", never reaches the server at all; it only builds a
   * command string in the browser and leaves it unrun in the shell. */
  case 'cstat':
    $service = (string)($_POST['service'] ?? '');
    $stat    = staxx_cstat($name, $service, $error);
    if ($stat === null) staxx_fail($error);
    staxx_reply(['ok' => true] + $stat);

  case 'cenv':
    $service = (string)($_POST['service'] ?? '');
    $text    = staxx_cenv($name, $service, $error);
    if ($text === null) staxx_fail($error);
    staxx_reply(['ok' => true, 'text' => $text]);

  /* ---- PLAN_108 step 2 — the facts a health-check chooser needs ----
   *
   * Answers only, never a candidate check and never a trial of one — this
   * is what the browser reads before it offers anything. It shares the file
   * manager's own container resolution (FILES_ENABLED, the review lock, and
   * — critically — the service being a real member of this stack's compose
   * file, the same membership rule the job runner checks a service name
   * against), because working out what StaXX knows about a container's own
   * health check is the same "reach into a running container" capability,
   * wearing yet another hat.
   */
  case 'health-probe':
    $service = (string)($_POST['service'] ?? '');
    $container = staxx_cfile_container($name, $service, $error);
    if ($container === '') staxx_fail($error);

    $file = staxx_find_compose_file(staxx_stack_dir($name));
    $meta = staxx_compose_meta($file);
    $svc  = $meta['services'][$service] ?? ['image' => '', 'healthcheck' => false];

    $toolsWhy = '';
    $tools = staxx_health_tools($container, $toolsWhy);
    // staxx_health_tools() returns [] on failure, which json_encode()s as
    // [] — indistinguishable, to the browser, from an object whose fields
    // simply are not there yet, which is exactly the shape "nothing worth
    // asking this image" also has. Sending null instead is the only way
    // "could not find out" cannot be mistaken for "found out there is
    // nothing" — $toolsError stays alongside it either way.
    $toolsReply = $toolsWhy === '' ? $tools : null;

    $config   = staxx_local_image_config($svc['image']);
    $declared = (bool)($config['healthcheck']['declared'] ?? false);
    $inFile   = (bool)$svc['healthcheck'];

    // Source 2 (PLAN_108) — only worth the fetch when there is genuinely
    // nothing to offer without it; an image or file that already checks
    // itself has nothing this could add, so the network call is skipped.
    $published = (!$declared && !$inFile) ? staxx_health_published_check($svc['image']) : null;

    staxx_reply([
      'ok'          => true,
      'image'       => $svc['image'],
      'declared'    => $declared,
      'inFile'      => $inFile,
      'port'        => (int)staxx_detail_unique_declared_port($config),
      'tools'       => $toolsReply,
      'toolsError'  => $toolsWhy,
      'published'   => $published,
      // Said here, at the time, because working any of this out ran one
      // short command inside the container — see PLAN_108's own framing of
      // why that has to be admitted rather than done quietly.
      'note'        => 'Working this out ran one short command inside the running container.',
    ]);

  /* ---- PLAN_108 step 2 — actually try a candidate check ----
   *
   * This is the one action that runs a command the browser sent, inside a
   * container. That is only ever safe because it grants no capability that
   * is not already granted: it sits behind the identical door as the file
   * manager and the interactive console above — staxx_cfile_container()'s
   * own FILES_ENABLED switch, review lock and service-membership check —
   * and anyone who can reach any of those can already open a shell in that
   * same container and type whatever they like. The candidate is not
   * re-derived from the recipe table server-side on purpose: that would
   * mean a second copy of the browser's own selection logic, and two
   * places deciding which command a recipe means is worse than one.
   *
   * The shape check below is not redundant with staxx_health_trial()'s own
   * — it stops nonsense before it reaches that function, rather than
   * relying on a refusal happening to be the right one.
   */
  case 'health-try':
    $service = (string)($_POST['service'] ?? '');
    $test = json_decode((string)($_POST['test'] ?? ''), true);

    if (!is_array($test) || count($test) < 2) {
      staxx_reply(['ok' => false, 'error' => 'That is not a health-check command StaXX understands.']);
    }
    $mode = $test[0] ?? null;
    if ($mode !== 'CMD' && $mode !== 'CMD-SHELL') {
      staxx_reply(['ok' => false, 'error' => 'That is not a health-check command StaXX understands.']);
    }
    foreach ($test as $part) {
      if (!is_string($part)) {
        staxx_reply(['ok' => false, 'error' => 'That is not a health-check command StaXX understands.']);
      }
    }

    $container = staxx_cfile_container($name, $service, $error);
    if ($container === '') staxx_fail($error);

    $why = '';
    $canRun = staxx_health_trial($container, $test, $why);
    staxx_reply(['ok' => true, 'canRun' => $canRun, 'why' => $why]);

  /* ---- PLAN_163 part 2 — a published health check the browser's own
   * acceptPublishedCheck() turned away, counted rather than logged. Not
   * stack-scoped: health-offer.js calls this once per refusal, wherever the
   * decision happened, so no $name is read here. Fire-and-forget on the
   * browser's side — the reply is never awaited — so this always answers
   * 'ok' rather than risk a console error over what is only a tally.
   */
  case 'health-turned-away':
    staxx_health_turned_away_record('browser', (string)($_POST['why'] ?? 'shape-not-recognised'),
      substr((string)($_POST['test'] ?? ''), 0, STAXX_HEALTH_TURNED_AWAY_EXAMPLE_MAX),
      (string)($_POST['image'] ?? ''));
    staxx_reply(['ok' => true]);

  // ---- the bug button: connect to the feedback board, send a picture and a
  // report (PLAN_213). The picture arrives as base64 in this urlencoded post,
  // never multipart, which hangs on this box. ----
  case 'feedback-status':
    staxx_reply(staxx_feedback_status());
  case 'feedback-connect':
    staxx_reply(staxx_feedback_connect());
  case 'feedback-poll':
    staxx_reply(staxx_feedback_poll());
  case 'feedback-disconnect':
    staxx_reply(staxx_feedback_disconnect());
  case 'feedback-upload':
    staxx_reply(staxx_feedback_upload((string)($_POST['data'] ?? ''), (string)($_POST['type'] ?? '')));
  case 'feedback-details':
    staxx_reply(staxx_feedback_details((string)($_POST['stack'] ?? ''), (string)($_POST['errors'] ?? ''), (string)($_POST['browser'] ?? '')));
  case 'feedback-attach':
    staxx_reply(staxx_feedback_attach((string)($_POST['post'] ?? ''), (string)($_POST['file'] ?? ''), (string)($_POST['text'] ?? '')));
  case 'feedback-send':
    staxx_reply(staxx_feedback_send((string)($_POST['title'] ?? ''), (string)($_POST['content'] ?? ''), (string)($_POST['screen'] ?? ''), (string)($_POST['kind'] ?? 'bug')));

  /* ---------------------------------------------------------------------
   * The handover — taking over an imported stack's container name.
   *
   * Every command above is shaped as "compose, against this stack's own
   * file, do X". A handover cannot be said that way: switching off,
   * renaming and eventually deleting a container that belongs to no
   * compose file at all — the one Unraid's template built — needs its own
   * narrow route rather than a new entry on the run-verb list. Letting a
   * verb bring its own opening command would turn the one place here with
   * no path from typed input to an arbitrary command into a place with
   * several, so the three cases below call Stacks.php's own fixed sequence
   * instead of assembling anything themselves. See PLAN_42.
   * ------------------------------------------------------------------- */

  /* ---- what taking this stack over would do, and whether one is open ----
   *
   * Read-only: runs nothing beyond what staxx_project_containers(),
   * staxx_handover_targets() and staxx_handover_active() already do, so it is
   * safe to call just to draw the confirmation window.
   *
   * `mode` says which of the two routes applies, so the browser does not
   * have to guess from `targets` and `rebuild` itself:
   *   - 'rebuild'  a Compose Manager project is already running under this
   *                stack's own project name — bring it up in place.
   *   - 'handover' no project match, but a container holds a name this
   *                stack's file pins — stop it, rename it aside, start fresh.
   *   - 'none'     neither applies; nothing here can be taken over.
   *
   * A project match wins over container-name targets: the imports that pin
   * their own container_name would otherwise be refused by the handover's
   * "already belongs to another compose project" check, when in fact compose
   * will simply reuse those very containers.
   */
  case 'handover-check':
    $rebuild = staxx_project_containers($name);
    $targets = staxx_handover_targets($name);
    $active  = staxx_handover_active($name);
    // PLAN_166 §3/§3a — read once, shared by 'foreign' below and by
    // staxx_handover_foreign() itself, rather than re-reading the note twice.
    $handoverTargets = $active ? (staxx_handover_read(staxx_stack_dir($name))['targets'] ?? []) : [];
    staxx_reply([
      'ok'      => true,
      'mode'    => $rebuild ? 'rebuild' : ($targets ? 'handover' : 'none'),
      'targets' => $targets,
      'rebuild' => $rebuild,
      'project' => staxx_project_name(staxx_path_leaf($name)),
      'active'  => $active,
      // PLAN_159 §2 — named so the "does it work?" dialog can warn if the
      // old container has been started again behind StaXX's back, the same
      // check staxx_archive_stack()'s own refusal uses.
      'runningAgain' => $active ? staxx_handover_running_again(staxx_stack_dir($name)) : [],
      // PLAN_166 §3/§3a — named before either answer is given, per foreign
      // name: whether it compares identical to the file, the differences
      // (staxx_pending_diff() shape) when it does not, whether it could not
      // be read at all, and the three dates the dialog shows but never acts
      // on. staxx_finish_handover() decides on exactly the same comparison.
      'foreign' => $active
        ? array_map(
            function ($fname) use ($name) {
              $cmp = staxx_intruder_compare($name, $fname);
              return [
                'name'       => $fname,
                'same'       => (bool)($cmp['same'] ?? false),
                'unreadable' => (bool)($cmp['unreadable'] ?? false),
                'diff'       => $cmp['diff'] ?? [],
                'builtAt'    => (int)($cmp['builtAt'] ?? 0),
                'fileAt'     => (int)($cmp['fileAt'] ?? 0),
                'templateAt' => (int)($cmp['templateAt'] ?? 0),
              ];
            },
            staxx_handover_foreign($name, $handoverTargets)
          )
        : [],
    ]);

  // ---- begin a handover: set the old container aside, start this one ----
  case 'handover-start':
    $job = staxx_start_handover($name, $error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  // ---- begin a takeover: bring the stack up in place of a running project ----
  case 'takeover-start':
    $job = staxx_start_takeover($name, $error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  /* ---- answer whether the handover worked ----
   *
   * Read the same defensive way every other boolean here is read: anything
   * other than exactly '1' is treated as "no". That is the safe direction —
   * it is the branch that puts the old container back rather than the one
   * that deletes it. `force` (PLAN_166 §3) is the reader choosing "use this
   * stack's version" after seeing a foreign container that does not match
   * the file; without it a different or unreadable one still refuses.
   */
  case 'handover-finish':
    $worked = ($_POST['worked'] ?? '') === '1';
    $force  = ($_POST['force'] ?? '') === '1';
    $job    = staxx_finish_handover($name, $worked, $error, $force);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  /* ---- PLAN_165 §5 — the sweep for stacks taken over before this plan ----
   *
   * Read-only list, and the reclaim that moves a chosen subset (or every
   * safe row when none is named) into StaXX's own store. Neither pulls or
   * starts anything. Both read each stack's remembered compose metadata and
   * the template folder, and ask Docker for its container names only when
   * some stack names a container.
   */
  case 'unraid-templates':
    staxx_reply(['ok' => true, 'templates' => staxx_unraid_templates_at_risk()]);

  case 'unraid-templates-reclaim':
    $namesRaw = $_POST['names'] ?? [];
    $names    = is_array($namesRaw)
      ? array_values(array_filter(array_map('strval', $namesRaw), fn($n) => $n !== ''))
      : [];
    $moved = staxx_unraid_templates_reclaim($names, $error);
    staxx_reply(['ok' => true, 'moved' => $moved, 'error' => $error !== '' ? $error : null]);

  // ---- PLAN_165 §6 — the first-load window says it has been shown ----
  case 'unraid-templates-asked':
    staxx_reply(['ok' => staxx_unraid_templates_mark_asked()]);

  /* ---- PLAN_211 — clearing out what Unraid Docker and Compose Manager left behind ----
   *
   * `leftovers` is read-only. `leftovers-clear` starts a detached job (the page
   * follows `job`) for the ticked template files (`templates[]`), damaged apps with no
   * template (`damaged[]`, container ids) and, with
   * composeManager=1, the add-on's settings folder; the server re-derives the
   * list and drops anything not on it. Restore and forget act on a kept set
   * named by `stamp`.
   */
  case 'leftovers':
    staxx_reply(['ok' => true, 'leftovers' => staxx_leftovers()]);

  case 'leftovers-clear':
    $filesRaw = $_POST['templates'] ?? [];
    $files    = is_array($filesRaw)
      ? array_values(array_filter(array_map('strval', $filesRaw), fn($f) => $f !== ''))
      : [];
    $damagedRaw = $_POST['damaged'] ?? [];
    $damagedIds = is_array($damagedRaw)
      ? array_values(array_filter(array_map('strval', $damagedRaw), fn($f) => $f !== ''))
      : [];
    $job = staxx_leftovers_clear_job($files, ($_POST['composeManager'] ?? '') === '1', $error, null, $damagedIds);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  // PLAN_220 — after Docker refused a damaged app: restart Docker, then try again.
  // `damaged[]` is container ids, looked up afresh on the server like the clear.
  case 'leftovers-restart':
    $damagedRaw = $_POST['damaged'] ?? [];
    $damagedIds = is_array($damagedRaw)
      ? array_values(array_filter(array_map('strval', $damagedRaw), fn($f) => $f !== ''))
      : [];
    $job = staxx_leftovers_restart_job($damagedIds, $error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  case 'leftovers-restore':
    if (!staxx_leftovers_restore((string)($_POST['stamp'] ?? ''), (string)($_POST['kind'] ?? ''), $name, $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'leftovers-forget':
    if (!staxx_leftovers_forget((string)($_POST['stamp'] ?? ''), $error)) staxx_fail($error);
    staxx_reply(['ok' => true]);

  // ---- the stack table, re-rendered as data ----
  case 'list':
    staxx_reply(['ok' => true, 'stacks' => staxx_list_stacks()]);

  /* ---- refreshing the table without reloading the page ----
   *
   * Two sizes, because they cost very different amounts.
   *
   * `state` is the one used after every start, stop and restart. It costs a
   * single `compose ls` for the whole machine and returns only what can have
   * changed: whether each stack is up, what compose is calling the project, and
   * the ready-made contents of the State cell.
   *
   * `rows` re-renders the entire table body and is only needed when the set of
   * rows itself changes — a stack added or deleted, a folder created, renamed
   * or reordered. It re-reads every compose file, so it is the expensive one
   * and is not used for anything a start or a stop can do.
   */
  case 'state':
    staxx_reply([
      'ok' => true,
      // PLAN_165 §5/§6 — cheap (a directory scan plus what staxx_list_
      // stacks() already reads), so this rides the frequent refresh rather
      // than the expensive one; the header pill and the first-load window
      // both read it from here rather than asking on their own.
      'unraidTemplates'      => staxx_unraid_templates_movable_count(),
      'unraidTemplatesAsked' => staxx_unraid_templates_asked(),
    ] + staxx_state_snapshot());

  case 'rows':
    $stacks = staxx_list_stacks();
    // Reconcile with Unraid's boot list before drawing anything, so a switch
    // flipped on its own Docker page shows up here rather than being quietly
    // overwritten the next time something is dragged.
    staxx_autostart_sync($stacks);
    $reply = [
      'ok'      => true,
      'html'    => staxx_render_rows(staxx_folder_layout($stacks), staxx_can_run(), staxx_store_reachable()),
      // The "Move to folder" list in the context menu is built from this, so it
      // has to travel with the rows or it goes stale after a folder is added.
      // A folder's id IS its name — staxx_folder_names() returns plain
      // strings, so {id, name} is built here rather than indexed off one.
      'folders' => array_map(
        fn($f) => ['id' => $f, 'name' => $f],
        staxx_folder_names()
      ),
      // PLAN_65 — every host port and bind-mount path already taken by a
      // container, so the editor can warn about a clash. Rides this refresh
      // rather than 'state' (deliberately just one `compose ls`) or a new
      // action, because 'rows' already re-reads everything and is the one
      // meant to cost more.
      'taken'   => staxx_import_taken_facts(),
    ];
    // Phase F's safety net — see staxx_loose_watch_new() for why this rides
    // the expensive refresh rather than the cheap one. Left out entirely
    // when quiet, the same wire contract the 'read' action's 'moved' field
    // uses above.
    $looseNew = staxx_loose_watch_new();
    if ($looseNew !== []) $reply['looseNew'] = $looseNew;
    staxx_reply($reply);

  /* ---- PLAN_45 phase 3: every row's update pill, plus the summary line ----
   *
   * Cheap on purpose, so the page can ask on every poll: one read of the
   * update state file, plus the compose metadata staxx_compose_meta() already
   * caches to disk for the table itself. No registry or network call happens
   * here; the only Docker question is compose's own state list, asked once,
   * and only when a service is set to update automatically.
   * `rows` is keyed both by stack path ("Media/jellyfin") and by
   * "path::service" ("Media/jellyfin::jellyfin"), matching how the table
   * already addresses a service row; `folders` is keyed by folder name.
   */
  case 'updates':
    // The page names the stack it has just pulled, updated, rebuilt or
    // rolled back, so the pill it is about to repaint is compared against
    // what is on disk now rather than what was there before the job ran.
    // If the disk still disagrees with the remembered registry answer, that
    // half is re-asked too — a remembered digest can go stale between check
    // passes, and this is why the refresh stays scoped to the one stack the
    // page named rather than becoming a whole-machine sweep. Silent on
    // refusal: an invalid or unknown name here only means the pills stay as
    // they were, which is not worth failing a whole refresh over.
    $touched = (string)($_POST['stack'] ?? '');
    if ($touched !== '') staxx_update_refresh_after_run($touched, (string)($_POST['service'] ?? ''));

    // PLAN_144 — the table overlays a "N to look at" pill on whole-stack and
    // folder entries (staxx_watch_apply_pill()); doing the same here stops
    // this reply contradicting a pill the table already drew, which is what
    // was stripping every chip after the first refresh. Service rows are
    // left alone — the table never overlays those either.
    $rows = [];
    foreach (staxx_stack_compose_map() as $rel => $file) {
      $rows[$rel] = staxx_watch_apply_pill(staxx_updates_for_row($rel), staxx_watch_count_for_stack($rel));
      if ($file === '') continue;
      $meta = staxx_compose_meta($file);
      if (!$meta['ok']) continue;
      foreach (array_keys($meta['services']) as $svc) {
        $rows[$rel.'::'.$svc] = staxx_updates_for_row($rel, $svc);
      }
    }
    $folders = [];
    foreach (staxx_folder_names() as $f) {
      $folders[$f] = staxx_watch_apply_pill(staxx_updates_for_folder($f), staxx_watch_count_for_folder($f));
    }
    staxx_reply([
      'ok'      => true,
      'summary' => staxx_updates_summary(),
      'rows'    => $rows,
      'folders' => $folders,
      // The three additions from PLAN_45 phases 4-8: the pause switch, the
      // queue's current state (ticked here so a page left open still drives
      // it forward), and every clock that has already run out. staxx_update_due()
      // reads every stack's compose metadata, which is exactly what the loop
      // above already pays for, so nothing here costs a second sweep.
      'paused'  => (bool)(staxx_update_state()['paused'] ?? false),
      'queue'   => staxx_update_queue_tick(),
      'now'     => time(),
      'due'     => staxx_update_due(),
    ]);

  /* ---- PLAN_71 Stage 4b — "restart pending": what is running versus what
   * the file now says, for every stack, shaped like 'updates' above. A key
   * is emitted for every stack and every one of its declared services even
   * when the html is '' — the browser has to be told to clear a chip that
   * no longer applies, and a key that is simply missing cannot do that.
   */
  case 'pending':
    $rows = [];
    foreach (staxx_stack_states() as $rel => $s) {
      if ($s['file'] === '') continue;
      $s['services'] = array_keys(staxx_compose_meta($s['file'])['services']);

      $p = staxx_restart_pending($s);
      $p['stack'] = $s['name'];
      $rows[$s['name']] = [
        'html'     => staxx_pending_chip_html($p),
        'changed'  => $p['changed'],
        'absent'   => $p['absent'],
        'leftover' => $p['leftover'],
        'edited'   => $p['edited'],
      ];

      foreach ($s['services'] as $svc) {
        $kind = (string)($p['services'][$svc] ?? '');
        $rows[$s['name'].'::'.$svc] = [
          'html' => staxx_pending_service_chip_html($kind),
          'kind' => $kind,
        ];
      }
    }
    staxx_reply(['ok' => true, 'rows' => $rows]);

  // ---- "restart pending" panel: what actually changed, not just which service ----
  //
  // Deliberately separate from 'pending' above: that one runs for every row on
  // every render and only ever compares fingerprints, never containers. This
  // one runs once, when the panel is actually opened, and does the much more
  // expensive docker-inspect-per-service comparison. See Pending.php's own
  // header for why the two must never merge.
  case 'pending-detail':
    staxx_need_stack($name);
    staxx_reply(staxx_pending_detail($name));

  // ---- start a check pass; the page follows it with the existing 'job' action ----
  //
  // Always forced: a person pressing this button means "ask now", which is
  // the whole difference between this and the nightly pass — the remembered
  // six-hour answers exist to protect the registry's rate limit from an
  // automatic sweep, not from someone who deliberately asked again.
  case 'update-check':
    $scope = (string)($_POST['scope'] ?? 'all');
    if ($scope !== 'all' && !staxx_valid_path($scope)) {
      staxx_reply(['ok' => false, 'error' => 'Invalid scope.']);
    }
    $job = staxx_update_check_start($scope, true, $error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  /* ---- resolve one service's project and support links, for the row menu --
   *
   * Read-only and cheap: staxx_project_links() reads the compose metadata
   * already cached to disk, the update-check state file, and the Community
   * Applications index — no docker call and no network request happen here.
   * The service name is checked for membership in the compose file's own
   * services, the same real check staxx_start_job() runs, not just a shape
   * check on the string.
   */
  case 'links':
    $service = (string)($_POST['service'] ?? '');
    staxx_need_stack($name);
    $dir  = staxx_stack_dir($name);
    $file = staxx_find_compose_file($dir);
    if ($file === '') {
      staxx_reply(['ok' => false, 'error' => 'No compose file found in this stack.']);
    }
    $meta = staxx_compose_meta($file);
    if (!$meta['ok']) {
      staxx_reply(['ok' => false, 'error' => 'This stack\'s compose file could not be read.']);
    }
    if (!isset($meta['services'][$service])) {
      staxx_reply(['ok' => false, 'error' => 'No service called "'.$service.'" in this stack.']);
    }
    $image = (string)$meta['services'][$service]['image'];
    $links = staxx_project_links($image, $meta['x'], $meta['services'][$service]['x']);
    staxx_reply(['ok' => true, 'name' => $name, 'service' => $service] + $links);

  /* ---- PLAN_84 Phase 2 — "fill in this stack's details", discovery only ----
   *
   * Answers what the server can find out about a stack's presentation
   * fields (icon, description, category, author, links, web page address)
   * without writing anything. The write itself stays a separate call the
   * browser makes once the person has looked at the chooser and decided,
   * for three reasons: the compose-editing logic and its whole test corpus
   * live in the browser; the save path already carries the conflict check
   * and the history record every other write already goes through; and the
   * existing project-link feature (the 'links' case above) already proves
   * this exact discover-then-write pattern end to end. A second writer in
   * PHP here would be the "second, cruder reader" the codebase's own rules
   * (CLAUDE.md) explicitly refuse.
   *
   * Bounded because this may reach the network: staxx_detail_discover()
   * carries its own overall deadline, checked before every network step,
   * and every shell-out it makes goes through staxx_sh(), which already
   * wraps everything in `timeout` — a page that waits forever on docker is
   * worse than one that fails visibly.
   *
   * The 'links' case above is untouched and becomes dead once PLAN_84
   * Phase 5 removes the row-menu item that calls it — not removed here,
   * because stacks.js still calls it and another agent owns that file.
   */
  case 'detail':
    staxx_need_stack($name);
    staxx_reply(staxx_detail_discover($name));

  /* ---- PLAN_70 stage 5 — what could a typed value be pointing at? ----
   *
   * $name is the stack being edited, 'service' the one box's own service
   * (may be blank — see staxx_crosslinks_source_networks()), 'value' the
   * text as typed. Answers with names, stacks, networks and ports only —
   * never a value from another stack's file. See CrossLinks.php's own
   * header for the rule this exists to keep.
   */
  case 'link-match':
    $service = (string)($_POST['service'] ?? '');
    $value   = (string)($_POST['value']   ?? '');
    staxx_need_stack($name);
    staxx_reply(['ok' => true] + staxx_crosslinks_match($name, $service, $value));

  /* ---- PLAN_70 stage 5 — credentials for ONE confirmed target ----
   *
   * Deliberately separate from 'link-match': that action never returns a
   * value, this one returns values for exactly the stack and service named
   * here, and nothing else. 'stack' rather than 'name' on purpose — this is
   * the OTHER stack, not the one open in the editor.
   */
  case 'link-creds':
    $stack   = (string)($_POST['stack']   ?? '');
    $service = (string)($_POST['service'] ?? '');
    staxx_reply(staxx_crosslinks_credentials($stack, $service));

  /* ---- PLAN_70 stage 5 — teach StaXX one image's own settings ----
   *
   * The person points at the two boxes on a database whose image link-creds
   * just said it does not recognise — 'stack'/'service' name that same
   * target, 'user'/'password' the setting NAMES they picked (link-creds's
   * own settingNames reply, never a value typed by hand). Answers with the
   * same 'fields' shape link-creds gives for an already-known image, so the
   * click that teaches StaXX also answers what prompted it.
   */
  case 'link-learn':
    staxx_reply(staxx_crosslinks_learn(
      (string)($_POST['stack']   ?? ''),
      (string)($_POST['service'] ?? ''),
      ['user' => (string)($_POST['user'] ?? ''), 'password' => (string)($_POST['password'] ?? '')]
    ));

  // ---- dismiss the version currently on offer for one image ----
  case 'update-skip':
    if (!staxx_update_skip((string)($_POST['image'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  // ---- dismiss the registry-move hint currently on offer for one image ----
  case 'update-skip-move':
    if (!staxx_update_skip_move((string)($_POST['image'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  // ---- dismiss one author-example finding for one stack (PLAN_62 Stage 4) ----
  case 'watch-skip':
    staxx_need_stack($name);
    if (!staxx_watch_skip(
      $name,
      (string)($_POST['image'] ?? ''),
      (string)($_POST['service'] ?? ''),
      (string)($_POST['setting'] ?? ''),
      $error
    )) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  // ---- every undismissed author-example finding, across every stack ----
  // staxx_watch_report() already answers with its own 'ok', so this is a
  // plain pass-through — not '+'-merged with a second ['ok' => true], which
  // is exactly the left-wins-on-collision trap PLAN_62 caught elsewhere.
  case 'watch-report':
    staxx_reply(staxx_watch_report());

  // ---- the grid-wide switch: stop every clock without touching a single one ----
  case 'update-pause':
    $on = ($_POST['on'] ?? '') === '1';
    staxx_update_pause($on);
    staxx_reply(['ok' => true, 'paused' => $on]);

  /* ---- cancel, or un-cancel, the clock for one image ----
   *
   * Refuses an image the state file has never heard of, so a typo in the
   * reference cannot quietly create a new entry for nothing to ever match.
   */
  case 'update-hold':
    if (!staxx_update_hold((string)($_POST['image'] ?? ''), ($_POST['on'] ?? '') === '1', $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  /* ---- "update it now" — lined up behind any update already running --
   *
   * A whole stack when service is left out, one service when it is given.
   * Every update goes through the queue, so the page has one place to watch
   * and updates still run one stack at a time; the tick starts this one at
   * once when nothing else is running. staxx_update_verb_for() chooses
   * between update and pull, and staxx_start_job() checks the service name
   * against the stack's own compose services.
   */
  case 'update-apply':
    staxx_need_stack($name);
    if (!staxx_update_queue_add($name, (string)($_POST['service'] ?? ''), $error)) staxx_fail($error);
    staxx_prune_jobs();
    staxx_reply(['ok' => true, 'queue' => staxx_update_queue_tick(), 'now' => time()]);

  /* ---- "rebuild ready" — build fresh from the (moved-on) base, then come up --
   *
   * Records the base's current registry digest as the new baseline for
   * every affected service BEFORE the job starts, not after — otherwise this
   * exact rebuild would keep reporting itself as due for ever once it runs,
   * since nothing else ever clears staxx_rebuild_due()'s recorded answer.
   * Whole-stack when service is left out, one service when it is given, the
   * same shape every other verb here takes.
   */
  case 'update-rebuild':
    staxx_need_stack($name);
    $service = (string)($_POST['service'] ?? '');
    $dir  = staxx_stack_dir($name);
    $file = staxx_find_compose_file($dir);
    if ($file === '') {
      staxx_reply(['ok' => false, 'error' => 'No compose file found in this stack.']);
    }
    $meta = staxx_compose_meta($file);
    if (!$meta['ok']) {
      staxx_reply(['ok' => false, 'error' => 'This stack\'s compose file could not be read.']);
    }
    if ($service !== '' && !isset($meta['services'][$service])) {
      staxx_reply(['ok' => false, 'error' => 'No service called "'.$service.'" in this stack.']);
    }
    foreach (($service !== '' ? [$service] : array_keys($meta['services'])) as $svc) {
      staxx_rebuild_baseline_reset($name, $svc);
    }
    $job = staxx_start_job($name, 'rebuild', $error, $service);
    if ($job === '') staxx_fail($error);
    staxx_prune_jobs();
    staxx_reply(['ok' => true, 'job' => $job]);

  /* ---- put the previous image back, from this service's own history ----
   *
   * staxx_update_rollback() refuses outright when the digest history points
   * to has already been removed locally, rather than guessing at a pull.
   *
   * Two shapes reach here: the single "Put this back" button posts
   * `service`+`digest`, and the Versions tab's several-at-once mode posts
   * `services`+`digests` as ";"-joined lists of equal length. Either way it
   * becomes one service=>digest map, and one call, so several services roll
   * back in a single save and a single recreate job.
   */
  case 'update-rollback':
    staxx_need_stack($name);
    if (isset($_POST['services']) || isset($_POST['digests'])) {
      $svcList    = array_filter(explode(';', (string)($_POST['services'] ?? '')), fn($v) => $v !== '');
      $digestList = array_filter(explode(';', (string)($_POST['digests'] ?? '')), fn($v) => $v !== '');
      $svcList    = array_values($svcList);
      $digestList = array_values($digestList);
      if (!$svcList || count($svcList) !== count($digestList)) {
        staxx_reply(['ok' => false, 'error' => 'The list of services and the list of versions do not match, so nothing was changed.']);
      }
      $targets = array_combine($svcList, $digestList);
    } else {
      $targets = [(string)($_POST['service'] ?? '') => (string)($_POST['digest'] ?? '')];
    }
    $rbNote = '';
    $job = staxx_update_rollback(
      $name, $targets, $error, (string)($_POST['yaml'] ?? ''), $rbNote
    );
    if ($job === '') staxx_fail($error);
    // A pin is only acceptable because it can be undone from the file history,
    // so a save that kept no previous version cannot stay quiet about it.
    //
    // The fingerprint of what is now on disk goes back too. A pin rewrites the
    // compose file, so an editor still holding the stamp from before it would
    // have its next Save refused as somebody else's change — a safe failure,
    // but a baffling one when the change was this button.
    staxx_reply(['ok'          => true,
                 'job'         => $job,
                 'historyNote' => $rbNote,
                 'fingerprint' => staxx_stack_fingerprint($name)]);

  /* ---- PLAN_188 part D — what the Pinned choice needs before it writes ----
   *
   * Read-only: this never touches the compose file. The browser side turns
   * the digest into the pinned reference itself (compose-model.js's
   * pinnedImageRef()) and saves it the ordinary way through 'save', so the
   * change lands in History exactly like any other edit.
   */
  case 'pin-resolve':
    $pinRes = staxx_pin_resolve($name, (string)($_POST['service'] ?? ''), $error);
    if (!$pinRes['ok']) staxx_fail($error);
    staxx_reply(['ok' => true, 'digest' => $pinRes['digest']]);

  /* ---- what a stack's Versions tab needs: every service's image, what is on
   * disk for it now, and everything recorded that a rollback could target --
   *
   * $_POST['name'] on purpose, not 'stack' — every other stack action here
   * reads that key, and getting it wrong is a silent empty reply, not an error.
   */
  case 'image-versions':
    staxx_need_stack($name);
    $file = staxx_stack_compose_map()[$name] ?? '';
    if ($file === '') {
      staxx_reply(['ok' => false, 'error' => 'No compose file found in this stack.']);
    }
    $meta = staxx_compose_meta($file);
    if (!$meta['ok']) {
      staxx_reply(['ok' => false, 'error' => 'This stack\'s compose file could not be read.']);
    }
    $watchedImages = (array)(staxx_update_state()['images'] ?? []);
    $services = [];
    foreach ($meta['services'] as $svcName => $svc) {
      $image = trim((string)($svc['image'] ?? ''));
      if ($image === '') continue;
      $services[] = [
        'service' => (string)$svcName,
        'image'   => $image,
        'current' => (string)($watchedImages[$image]['local'] ?? ''),
        'watched' => array_key_exists($image, $watchedImages),
        'entries' => staxx_image_history($name, (string)$svcName),
      ];
    }
    staxx_reply(['ok' => true, 'services' => $services]);

  /* ---- start a queue over every stack in scope that actually has an update --
   *
   * $scope takes the same three shapes 'update-check' already accepts —
   * 'all', a folder name, or one stack's path — checked the same way.
   * staxx_update_queue_start() appends to a queue already running.
   */
  case 'update-queue-start':
    $scope = (string)($_POST['scope'] ?? 'all');
    if ($scope !== 'all' && !staxx_valid_path($scope)) {
      staxx_reply(['ok' => false, 'error' => 'Invalid scope.']);
    }
    $qid = staxx_update_queue_start($scope, ($_POST['stopped'] ?? '') === '1', $error);
    if ($qid === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'queue' => staxx_update_queue_state(), 'now' => time()]);

  // ---- advance the queue one step, and say where it now stands ----
  //
  // There is no daemon behind this: a page watching a running queue is what
  // moves it forward between cron passes, exactly like the check pass this
  // mirrors, so this is the one place that has to call tick() rather than
  // just reading the state back.
  case 'update-queue':
    staxx_reply(['ok' => true, 'queue' => staxx_update_queue_tick(), 'now' => time()]);

  // ---- let the running stack finish, then mark the rest skipped ----
  case 'update-queue-stop':
    staxx_update_queue_stop();
    staxx_reply(['ok' => true, 'queue' => staxx_update_queue_state(), 'now' => time()]);

  // ---- PLAN_180 Part 1 — "Scan stored images" on the Storage tab ----
  //
  // The list, grouped and already carrying every note the window shows.
  // See include/Images.php for the rules; the server decides everything
  // here, the page only ever displays what it is sent.
  case 'images_unused':
    $listing = staxx_images_unused($error);
    if (!$listing['ok']) staxx_fail($error);
    staxx_reply([
      'ok'      => true,
      'groups'  => $listing['groups'],
      'totals'  => $listing['totals'],
      'sizing'  => $listing['sizing'] ?? 'approximate',
      'layers'  => $listing['layers'] ?? [],
      'broken'  => $listing['broken'] ?? [],
      'storage' => $listing['storage'] ?? null,
      'buildCache' => $listing['buildCache'] ?? null,
    ]);

  // ---- removing the ticked images — a detached job, same shape as every other one ----
  case 'images_remove':
    $ids = [];
    foreach (explode(',', (string)($_POST['ids'] ?? '')) as $id) {
      $id = trim($id);
      if ($id !== '') $ids[] = $id;
    }
    $job = staxx_images_remove_job($ids, $error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  // ---- PLAN_259 — clearing Docker's build cache, a detached job ----
  case 'images_clear_build_cache':
    $job = staxx_build_cache_clear_job((string)($_POST['mode'] ?? ''), $error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  // ---- PLAN_181 item 10 — clearing one broken container's own record ----
  case 'images_remove_broken':
    $id = trim((string)($_POST['id'] ?? ''));
    if (!staxx_images_remove_broken($id, $error)) staxx_fail($error);
    staxx_reply(['ok' => true]);

  // ---- the browser saying an editor on this stack still has unsaved changes --
  //
  // Touched on a timer while the editor is open; a browser that vanished
  // simply stops touching it, and the mark goes stale on its own after 15
  // minutes rather than freezing the stack's clock for ever.
  case 'update-editing':
    staxx_need_stack($name);
    staxx_update_editing_mark($name);
    staxx_reply(['ok' => true]);

  /* ---- PLAN_86 — record an icon in the services that only ever guessed one ----
   *
   * `skip` names stacks the browser wants left alone this round (the editor
   * is open on one of them); each entry is validated the same way any other
   * stack path is, so a bad entry is dropped rather than widening what gets
   * touched. Nothing else about which file or service is named comes from
   * the request — the walk decides that itself, from each stack's own file.
   */
  case 'icon-todo':
    // Always on since PLAN_129: a matched icon is recorded in the compose
    // file so it travels with it. The former ICON_ADOPT switch is gone.
    //
    // PLAN_187 — this is also where the once-per-install move of every
    // existing stack's icon into its own .staxx folder runs from (see
    // staxx_icons_into_stacks_auto()): a single is_file() check once its
    // marker exists, so it costs nothing on every other call.
    staxx_icons_into_stacks_auto();
    // TEMPORARY (PLAN_226 — remove no earlier than 00.05.02): one-off fetch of
    // the light/dark drawings for logos picked before they were fetched at pick time.
    staxx_dash_icon_variants_backfill_auto();

    $skip = array_values(array_filter(
      explode(',', (string)($_POST['skip'] ?? '')),
      'staxx_valid_path'
    ));

    $done  = true;
    $items = staxx_icon_adopt_sweep($skip, 5, $done);
    staxx_reply(['ok' => true, 'items' => $items, 'done' => $done]);

  /* ---- PLAN_149 phase 3 — a picture dropped straight off the desktop ----
   *
   * The browser's own drop handler already checked the size and the
   * extension before reading the file at all; both are proved again here,
   * since a check made in the browser is a courtesy, never a guarantee.
   *
   * Sent as `data`, base64 text inside this same urlencoded post — never a
   * multipart upload, which hangs on this box — so decoding is this case's
   * own job, not staxx_icon_adopt_drop()'s: that function only ever sees
   * the real, decoded bytes, the same shape staxx_icon_is_picture() checks
   * everywhere else. A string that fails strict base64 decoding is treated
   * the same as one that decodes to something that is not a picture at all
   * — 'Not a picture' is right either way, since a corrupt upload and a
   * non-picture body both hand the person the same true fact: what arrived
   * cannot be used as an icon.
   *
   * Only the stack is named here — the service the icon belongs to is
   * never sent, because this writes nothing about which service uses it.
   * The reply hands back a relative path; putting it into the right
   * service's icon field, exactly as though it had been typed, is the
   * browser's job once this returns.
   */
  case 'icon-drop':
    staxx_need_stack($name);
    $filename = (string)($_POST['filename'] ?? '');
    $dataB64  = (string)($_POST['data'] ?? '');
    $body     = $dataB64 === '' ? false : base64_decode($dataB64, true);
    if ($filename === '' || $body === false) {
      staxx_reply(['ok' => false, 'error' => 'Not a picture']);
    }

    $dropService = (string)($_POST['service'] ?? '');
    $file = staxx_icon_adopt_drop(staxx_stack_dir($name), $dropService, $filename, $body, $error);
    if ($file === '') staxx_fail($error);
    // The tile for the stored file comes back too: the browser has no address
    // for it, and the editor's heading shows it at once.
    staxx_reply(['ok' => true, 'file' => $file,
      'html' => staxx_icon_tile(staxx_icon_resolve($file, staxx_stack_dir($name)),
                                $dropService !== '' ? $dropService : $file)]);

  /* ---- PLAN_183: the Dashboard tile ----
   *
   * Five actions, none of which reuse the store guard above's $name (a
   * dashboard layout is not one stack) — see notes/endpoint.md for why every
   * action still lives in this one switch.
   */

  // ---- the tile's whole state: layout, resolved icon addresses, every
  // stack's live facts, and the picker's own set summary. Polled every few
  // seconds while the Dashboard is open (see Dashboard.php's own docblock
  // for why this stays cheap). ----
  case 'dash_state':
    staxx_reply(staxx_dash_state());

  // ---- save the whole layout; normalised and validated before it ever
  // touches disk (staxx_dash_normalise_layout()) — never trusted as sent. ----
  case 'dash_save':
    $layout = staxx_dash_save_layout((string)($_POST['layout'] ?? ''), $error);
    if ($layout === null) staxx_fail($error);
    staxx_reply(['ok' => true, 'layout' => $layout]);

  // ---- Settings → About (PLAN_183 section 9): installed version, the
  // Docker Compose answering on the box, and the credits table. Read-only.
  // staxx_compose() runs its version probe through staxx_sh() (the no-hang
  // wrapper) and caches the answer; the marker file is the one ensure-compose
  // leaves beside a copy it installed. ----
  case 'about':
    $aboutFacts   = staxx_manifest_facts();
    $aboutCompose = staxx_compose();
    $aboutList    = staxx_about_credits();
    staxx_reply([
      'ok'       => true,
      'version'  => $aboutFacts['version'],
      'compose'  => [
        'version' => $aboutCompose['version'],
        'source'  => !$aboutCompose['available'] ? 'missing'
                     : (is_file('/usr/local/lib/docker/cli-plugins/docker-compose.staxx') ? 'staxx' : 'found'),
      ],
      'credits'  => $aboutList['credits'],
      'services' => $aboutList['services'],
    ]);

  // ---- one icon set's cached listing, optionally narrowed to one of
  // hernandito's own collections. ----
  case 'dash_icons':
    $set        = (string)($_POST['set'] ?? '');
    $collection = (string)($_POST['collection'] ?? '');
    $reply      = staxx_dash_icons_reply($set, $collection);
    if (!($reply['ok'] ?? false)) staxx_fail((string)($reply['error'] ?? 'Unknown icon set.'));
    staxx_reply($reply);

  // ---- download one file the picker offered, and point a folder at the
  // local copy from then on. ----
  case 'dash_icon_pick':
    $picked = staxx_dash_icon_pick((string)($_POST['set'] ?? ''), (string)($_POST['file'] ?? ''), $error);
    if ($picked === null) staxx_fail($error);
    staxx_reply(['ok' => true] + $picked);

  // ---- a picture handed over as base64 text in this same urlencoded post
  // — never multipart, which hangs on this box (see Icons.php's own
  // icon-drop case for the same reasoning). ----
  case 'dash_icon_upload':
    $dashName = (string)($_POST['name'] ?? '');
    $dashB64  = (string)($_POST['data'] ?? '');
    $dashBody = $dashB64 === '' ? false : base64_decode($dashB64, true);
    if ($dashName === '' || $dashBody === false) staxx_fail('Not a picture');
    $uploaded = staxx_dash_icon_upload($dashName, $dashBody, $error);
    if ($uploaded === null) staxx_fail($error);
    staxx_reply(['ok' => true] + $uploaded);

  // ---- a Stacks-page folder's icon: a file already in the dash icon folder
  // (picked or uploaded through the actions above), or '' to remove it. ----
  case 'folder_icon':
    $fiName = (string)($_POST['name'] ?? '');
    $fiIcon = trim((string)($_POST['icon'] ?? ''));
    if ($fiIcon !== '' && (!staxx_valid_filename($fiIcon)
        || !in_array($fiIcon, staxx_dash_icon_files_on_disk(), true))) {
      staxx_fail('That icon is not on the box any more. Pick it again.');
    }
    if (!staxx_folder_set_icon($fiName, $fiIcon, $error)) staxx_fail($error);
    staxx_reply(['ok' => true, 'icon' => $fiIcon,
                 'url' => $fiIcon === '' ? '' : staxx_folder_pic_url($fiIcon)]);

  // ---- self-test: pure PHP, runs no commands, cannot hang ----
  case 'ping':
    staxx_reply([
      'ok'     => true,
      'report' => staxx_selftest(),
      'probes' => array_map(fn($p) => $p['label'], staxx_probes()),
    ]);

  // ---- PLAN_152: the settings tab's Environment section, read fresh on
  // every visit. Kept off 'ping' on purpose — this one runs docker/compose,
  // and a silent 'ping' must keep meaning exactly one thing: PHP itself is
  // not answering. ----
  case 'environment':
    staxx_reply(['ok' => true, 'environment' => staxx_environment()]);

  // ---- live figures for the table ----
  //
  // Reads files a background collector wrote; runs no docker command itself,
  // so it answers in a millisecond however many containers exist. Asking is
  // also what keeps the collector alive — see Stats.php.
  case 'stats':
    staxx_reply(['ok' => true] + staxx_stats_snapshot());

  /* ---- start the event watcher, and say whether push works at all ----
   *
   * The watcher is self-terminating just like the stats collector — it
   * exits on its own once nobody is subscribed — so calling this on every
   * page load is safe; finding one already running is a no-op. Only started
   * when push is actually available, since a watcher with nowhere to
   * publish would do nothing but sit there. The page uses "available" to
   * decide whether to open its EventSource at all, so this has to be a real
   * check, not an assumption — see staxx_events_available().
   */
  case 'events-watch':
    $available = staxx_events_available();
    if ($available) staxx_events_watch_start();
    staxx_reply(['ok' => true, 'available' => $available]);

  /* ---- list the folders inside one directory, for the volume picker ----
   *
   * The only action that takes a free-form path rather than a validated name.
   * It runs no command and writes nothing; staxx_browse_dirs() resolves the
   * path and refuses anything that lands outside /mnt once resolved. A refusal
   * comes back as ok with an error message, because "you cannot look there" is
   * something to show inside the picker, not a failed request.
   */
  /* 'purpose' is 'stacks' only when the picker was opened to choose where the
   * stacks live. It narrows what is offered and stops Create inventing a
   * share; anything else — a container's volume path, the archive folder —
   * browses everything, because an array disk or an unassigned drive is an
   * ordinary thing to mount into a container. Not an allowlist because it is
   * not a boundary: a wrong value here only changes what is highlighted, and
   * every real refusal is made again when the value is saved. */
  case 'browse':
    staxx_reply(['ok' => true] + staxx_browse_dirs((string)($_POST['path'] ?? ''),
                                                   (string)($_POST['purpose'] ?? '')));

  /* ---- make one folder inside the one the picker is showing ----
   *
   * The only path-based write in here. It creates a single directory, never a
   * tree: the name is validated by staxx_valid_name(), which forbids a
   * slash, and the parent is resolved and checked against /mnt by the same
   * rule browsing uses. A refusal comes back as ok with a message, as above.
   */
  case 'browse-mkdir':
    $made = staxx_browse_mkdir((string)($_POST['path'] ?? ''),
                                  (string)($_POST['folderName'] ?? ''), $error,
                                  (string)($_POST['purpose'] ?? ''));
    if ($made === '') staxx_reply(['ok' => true, 'error' => $error]);
    staxx_reply(['ok' => true, 'path' => $made]);

  /* ---- what's really on disk for the paths in a compose file ----
   *
   * Called while someone is typing a volumes: entry, so the Form view can
   * show whether a bind-mount source exists yet. staxx_check_paths() does
   * all the safety work; this only shapes the request into what it expects
   * and refuses anything that isn't a JSON array of strings before it gets
   * there. Never slow: no shell, no directory listing, one stat per path.
   */
  case 'paths':
    $paths = json_decode((string)($_POST['paths'] ?? ''), true);
    if (!is_array($paths) || array_filter($paths, fn($p) => !is_string($p))) {
      staxx_reply([
        'ok'    => false,
        'error' => 'Send the paths to check as a JSON array of strings.',
      ]);
    }
    // The browser says whether this is a stack being created — only then is an
    // existing, non-empty folder worth flagging as "inuse" rather than "ok".
    $checkInUse = (string)($_POST['isNew'] ?? '') === '1';
    staxx_reply(['ok' => true, 'paths' => staxx_check_paths($paths, $name, $checkInUse)]);

  /* ---- make the host folder for one or more volume paths ----
   *
   * The server half of the editor's "Create the folder" prompt. Each path is
   * resolved with the exact same rule staxx_check_paths() uses — see
   * staxx_resolve_host_path() — so what gets created is exactly what the
   * editor underlined, then staxx_make_path() does the actual mkdir. No
   * command is run: this is mkdir, not a job, so there is nothing to
   * allow-list and nothing to poll.
   */
  case 'make-paths':
    $paths = json_decode((string)($_POST['paths'] ?? ''), true);
    if (!is_array($paths) || array_filter($paths, fn($p) => !is_string($p))) {
      staxx_reply([
        'ok'    => false,
        'error' => 'Send the paths to create as a JSON array of strings.',
      ]);
    }

    $unique = [];
    foreach ($paths as $p) $unique[$p] = true; // de-duplicate, first occurrence wins
    $unique = array_slice(array_keys($unique), 0, 20);

    $results = [];
    foreach ($unique as $p) {
      $resolved = staxx_resolve_host_path($p, $name);
      if ($resolved === null) {
        $results[$p] = [
          'status' => 'error',
          'error'  => 'That path could not be resolved to somewhere this plugin can create.',
        ];
        continue;
      }

      // Checked before creating, since staxx_make_path() itself cannot say
      // afterwards whether it did any work or found the folder already there.
      $existed  = is_dir($resolved['path']);
      $pathErr  = '';
      if (!staxx_make_path($resolved['path'], $pathErr)) {
        $results[$p] = ['status' => 'error', 'error' => $pathErr];
      } else {
        $results[$p] = ['status' => $existed ? 'exists' : 'made'];
      }
    }

    staxx_reply(['ok' => true, 'results' => $results]);

  /* ---- every timezone, for the picker on a TZ variable ----
   *
   * Asked for once, the first time the picker opens, and held in the page
   * after that. Runs no command and reads no file — PHP's own copy of the IANA
   * database is the whole source.
   */
  case 'timezones':
    staxx_reply(['ok' => true] + staxx_timezones());

  /* ---- the hardware this server can hand to a container ----
   *
   * Asked for when the editor opens, so existing device rows can be named, and
   * again each time the picker opens, because plugging a stick in is exactly the
   * moment someone reaches for it. Runs no command: /sys and /dev hold every
   * answer, so this is a handful of glob() calls and nothing more.
   *
   * Takes no parameters. Whole disks and the USB bus come back like everything
   * else, marked `risky`, and the picker is what decides to keep those behind a
   * "show everything" link.
   */
  case 'devices':
    staxx_reply(['ok' => true] + staxx_devices());

  /* ---- this server's own docker networks ----
   *
   * Asked for when the editor opens, so the Form view's Network mode
   * dropdown can offer them alongside bridge/host/none. Takes no parameters.
   */
  case 'networks':
    staxx_reply(['ok' => true, 'networks' => staxx_docker_networks_with_subnets()]);

  /* ---- the Network map window (PLAN_251) ----
   *
   * Read-only; takes no parameters and needs no store (it reads Docker and
   * the server, not a stack's folder), so it is on the safe list above.
   */
  case 'netmap':
    staxx_reply(['ok' => true] + staxx_netmap());

  /* ---- which of a stack's fixed addresses are already taken ---- */
  case 'ipclash':
    staxx_need_stack($name);
    staxx_reply(['ok' => true, 'clashes' => staxx_ip_clash($name)]);

  /* ---- swap one service's fixed address, undoably (PLAN_251) ---- */
  case 'setip':
    staxx_need_stack($name);
    $setIpError = staxx_set_service_ip($name, (string)($_POST['service'] ?? ''),
                                       (string)($_POST['from'] ?? ''), (string)($_POST['to'] ?? ''));
    if ($setIpError !== '') staxx_fail($setIpError);
    staxx_reply(['ok' => true]);

  /* ---- images this server's docker has already pulled ----
   *
   * Asked for when the editor opens, so the Form view's `image:` field can
   * suggest a repository:tag someone has used before. Takes no parameters.
   */
  case 'images':
    staxx_reply(['ok' => true, 'images' => staxx_docker_images()]);

  /* ---- tags a registry has published for a repository ----
   *
   * Asked for as the `image:` field's repository half settles, so the tag
   * half can offer real values instead of a guess. Takes `repo` (the
   * repository name typed so far); staxx_registry_tags() handles both a
   * bare Docker Hub name and a host-qualified one (ghcr.io and the like), so
   * only a shape neither can parse returns an empty list, and the field
   * falls back to a plain text box.
   */
  case 'tags':
    staxx_reply(['ok' => true, 'tags' => staxx_registry_tags((string)($_POST['repo'] ?? ''))]);

  /* ---- Docker Hub's own search, the Apps dialog's second source ----
   *
   * Unlike ca-search there is no catalogue behind this one to cache, so it
   * reaches the network on every call — which is also why the browser side
   * asks less often than it does for the catalogue. Docker Hub has no
   * equivalent of CA's "has anything changed" stamp to check first. Takes
   * `q` (the search box text); a failure here returns an empty hit list
   * rather than an error, because a search that still finds Community
   * Applications results is more useful than one that reports a Docker Hub
   * outage.
   */
  case 'hub-search':
    staxx_reply(['ok' => true, 'hits' => staxx_hub_search((string)($_POST['q'] ?? ''))]);

  /* ---- what an image and its own documentation say about themselves ----
   *
   * Asked for when Add is pressed on a Docker Hub or local image, so the
   * editor can open with more than a name and a comment. Takes `image` and
   * `source` ('local' or otherwise); `config` is '1' when the caller also
   * wants the registry fallback for ports/volumes/labels, which the common
   * path skips because it is four chained requests. Every field is missing
   * rather than an error when its source failed or was never asked for.
   */
  case 'image-facts':
    staxx_reply(['ok' => true, 'facts' => staxx_image_facts(
      (string)($_POST['image'] ?? ''),
      (string)($_POST['source'] ?? ''),
      ($_POST['config'] ?? '') === '1')]);

  /* ---- start a catalogue rebuild early, quietly ----
   *
   * This is what the Stacks page calls a couple of seconds after it loads, so
   * the catalogue is normally already current by the time anyone presses
   * Apps, and a server that has just booted starts its first build while the
   * stack list is being read rather than when the dialog opens. It reports
   * NOTHING — no state, no message, no count — because a failure here belongs
   * in the Apps dialog, where somebody actually asked for the catalogue; a
   * warning on the Stacks page for a dialog nobody opened would be noise.
   * staxx_ca_refresh_start()'s own atomic-mkdir lock is what stops several
   * tabs starting several downloads.
   */
  case 'ca-refresh':
    $status = staxx_ca_status();
    if (!$status['usable'] || $status['state'] === 'stale') staxx_ca_refresh_start();
    staxx_reply(['ok' => true]);

  /* ---- search the Community Applications catalogue ----
   *
   * The catalogue is a 4000+ entry index built in the background by
   * scripts/ca-index.php — never here, since a page render or a keystroke is
   * exactly the moment nothing may wait on a 24 MB download. A missing or
   * stale cache kicks off that rebuild and replies with an empty result list
   * straight away rather than blocking; the page polls this same action again
   * in a few seconds, same done:false-style protocol as 'icon-todo'.
   */
  case 'ca-search':
    $status = staxx_ca_status();

    // A cache past its TTL is refreshed behind the user rather than in front
    // of them. It is still 4,000 apps and still right about nearly all of
    // them, so replacing it with a progress message would cost a working
    // search to gain nothing — and the refresh itself is usually 37 bytes and
    // a tenth of a second, since the catalogue publishes a timestamp that says
    // whether anything has actually changed. See scripts/ca-index.php.
    if ($status['state'] === 'stale' && $status['usable']) staxx_ca_refresh_start();

    // Whatever is going on behind it — a refresh running, a refresh that
    // failed, a cache a week old — a catalogue that exists is served. Only a
    // catalogue that has never been built has nothing to show, which is the
    // one case the two replies below are for.
    if ($status['usable']) $status['state'] = 'ready';

    // A failure with no cache to fall back on is reported as a failure, and
    // nothing is restarted. The page stops polling and shows why, which is the
    // only useful thing to do for a server with no route to the internet — and
    // it is what stops a three-second poll turning one failure into a download
    // attempt every three seconds for as long as the dialog stays open.
    if ($status['state'] === 'failed') {
      staxx_reply([
        'ok'         => true,
        'state'      => 'failed',
        'apps'       => [],
        'categories' => [],
        'message'    => $status['message']
                     ?: 'The applications catalogue could not be downloaded. Check this server can reach the internet, then try again.',
      ]);
    }

    if ($status['state'] !== 'ready') {
      if ($status['state'] !== 'building') staxx_ca_refresh_start();
      staxx_reply([
        'ok'         => true,
        'state'      => 'building',
        'apps'       => [],
        'categories' => [],
        // No duration promised. The whole build is a second or two on a decent
        // connection, but it is a 24 MB download and the honest answer on a
        // slow one is "longer than that" rather than a number that will be
        // wrong for somebody.
        'message'    => 'Fetching the applications catalogue. This happens the first time only — results will appear here on their own.',
      ]);
    }

    staxx_reply([
      'ok'         => true,
      'state'      => 'ready',
      'apps'       => staxx_ca_search((string)($_POST['q'] ?? ''), (string)($_POST['cat'] ?? '')),
      'categories' => staxx_ca_categories(),
      'count'      => $status['count'],
      'built'      => $status['built'],
    ]);

  /* ---- the Apps dialog's front page ----
   *
   * Spotlight, Recently Added and Top Trending — three rows built once at
   * index time (see scripts/ca-index.php) and just read back here, so opening
   * the dialog costs no more than a search does. Takes no parameters. Mirrors
   * ca-search's building/failed/ready state machine exactly, because it reads
   * the same cache and can be stale, building or missing for the same reasons.
   */
  case 'ca-home':
    $status = staxx_ca_status();

    if ($status['state'] === 'stale' && $status['usable']) staxx_ca_refresh_start();
    if ($status['usable']) $status['state'] = 'ready';

    if ($status['state'] === 'failed') {
      staxx_reply([
        'ok'         => true,
        'state'      => 'failed',
        'spot'       => [],
        'new'        => [],
        'trend'      => [],
        'categories' => [],
        'message'    => $status['message']
                     ?: 'The applications catalogue could not be downloaded. Check this server can reach the internet, then try again.',
      ]);
    }

    if ($status['state'] !== 'ready') {
      if ($status['state'] !== 'building') staxx_ca_refresh_start();
      staxx_reply([
        'ok'         => true,
        'state'      => 'building',
        'spot'       => [],
        'new'        => [],
        'trend'      => [],
        'categories' => [],
        'message'    => 'Fetching the applications catalogue. This happens the first time only — results will appear here on their own.',
      ]);
    }

    $home = staxx_ca_home();
    staxx_reply([
      'ok'         => true,
      'state'      => 'ready',
      'spot'       => $home['spot'],
      'new'        => $home['new'],
      'trend'      => $home['trend'],
      'categories' => staxx_ca_categories(),
      'count'      => $status['count'],
      'built'      => $status['built'],
    ]);

  /* ---- one app's full catalogue entry ----
   *
   * A single line read out of apps.jsonl by byte offset — see
   * staxx_ca_app() — so opening a result costs nothing more than that,
   * whichever of the 4000+ entries it is. `i` is the ordinal a ca-search
   * reply handed out, never a path or filename, so a tampered value is only
   * ever a missing array key, not a read of an arbitrary file.
   */
  case 'ca-app':
    $app = staxx_ca_app((int)($_POST['i'] ?? -1));
    if ($app === null) {
      staxx_reply(['ok' => false, 'error' => 'That app is no longer in the catalogue. Try searching again.']);
    }
    staxx_reply(['ok' => true, 'app' => $app]);

  // ---- run one external command and report how it went ----
  case 'probe':
    staxx_reply(['ok' => true, 'result' => staxx_run_probe((string)($_POST['probe'] ?? ''))]);

  // ---- try one service's web address, exactly as its row's link would open it ----
  case 'webui-test':
    $url = staxx_webui_for($name, (string)($_POST['service'] ?? ''), $error);
    if ($url === '') staxx_fail($error);

    $answered = staxx_webui_try($url, $code);
    if (!$answered) {
      $message = 'Nothing answered at '.$url.' within four seconds. Check the port in '
               . 'the ports section against the port the application is actually listening on.';
    } elseif ($code < 400) {
      $message = 'Something answered at '.$url.' — the web page opens.';
    } elseif ($code < 500) {
      $message = $url.' replied with status '.$code.'. Something is listening there, but that '
               . 'is not the web page, so the port is probably right and the path in the web '
               . 'address wrong.';
    } else {
      $message = $url.' replied with status '.$code.'. Something answered with an error of its '
               . 'own, so the port is right and the application is unhappy.';
    }

    staxx_reply(['ok' => true, 'url' => $url, 'answered' => $answered, 'code' => $code, 'message' => $message]);

  /* ---------------------------------------------------- PLAN_176: expose -- */

  // ---- settings-page button: sign in to whichever of NPM/Pi-hole has an
  // address set, report what each says, then sign back out. Never reports a
  // service that has no address at all — leaving both blank is not a failure.
  case 'expose-test':
    $cfg   = staxx_cfg();
    $lines = [];

    $npmUrl = trim((string)($cfg['NPM_URL'] ?? ''));
    if ($npmUrl !== '') {
      $npmErr = '';
      $token  = staxx_npm_login($npmErr);
      if ($token === '') {
        $lines[] = ['ok' => false, 'text' => 'Nginx Proxy Manager: '.$npmErr];
      } else {
        $verErr = '';
        $version = staxx_npm_version($npmUrl, $verErr);
        $certErr = '';
        $certs   = $verErr === '' ? staxx_npm_certificates($npmUrl, $token, $certErr) : [];
        if ($verErr !== '' || $certErr !== '') {
          $lines[] = ['ok' => false, 'text' => 'Nginx Proxy Manager: '.($verErr ?: $certErr)];
        } else {
          $n = count($certs);
          $lines[] = [
            'ok'   => true,
            'text' => 'Nginx Proxy Manager '.$version.': signed in, '.$n
                    . ($n === 1 ? ' certificate' : ' certificates').' found.',
          ];
        }
      }
    }

    $piUrl = staxx_pihole_url();
    if ($piUrl !== '') {
      $piErr   = '';
      $headers = staxx_pihole_login($piErr);
      if ($piErr !== '') {
        $lines[] = ['ok' => false, 'text' => 'Pi-hole: '.$piErr];
      } else {
        $verErr = '';
        $version = staxx_pihole_version($piUrl, $headers, $verErr);
        if ($verErr !== '') {
          $lines[] = ['ok' => false, 'text' => 'Pi-hole: '.$verErr];
        } elseif (!staxx_pihole_is_v6($version)) {
          $lines[] = ['ok' => false, 'text' => 'Pi-hole: this is version '.$version
                                              . ', but StaXX needs Pi-hole 6 or newer.'];
        } else {
          $clean = ltrim($version, 'v');
          $text  = 'Pi-hole '.$clean.': reachable.';
          // Phase 0 (2026-09-24): [] means "no admin password set" — see
          // staxx_pihole_login()'s own comment for why that is not a refusal.
          if ($headers === []) {
            $text = 'Pi-hole '.$clean.': reachable. It has no admin password, so StaXX can change '
                  . 'it without one.';
          }
          $lines[] = ['ok' => true, 'text' => $text];
        }
        staxx_pihole_logout($piUrl, $headers);
      }
    }

    if ($lines === []) {
      staxx_reply([
        'ok'    => false,
        'error' => 'Fill in an address for Nginx Proxy Manager or Pi-hole above, then try again.',
      ]);
    }
    staxx_reply(['ok' => true, 'lines' => $lines]);

  // ---- read-only: the editor's certificate dropdown ----
  case 'expose-certs':
    $cfg    = staxx_cfg();
    $npmUrl = trim((string)($cfg['NPM_URL'] ?? ''));
    if ($npmUrl === '') {
      staxx_reply([
        'ok'    => false,
        'error' => 'Nginx Proxy Manager is not set up yet — fill in its address in the '
                 . 'Integrations settings.',
      ]);
    }
    $err   = '';
    $token = staxx_npm_login($err);
    if ($token === '') staxx_reply(['ok' => false, 'error' => $err]);
    $certs = staxx_npm_certificates($npmUrl, $token, $err);
    if ($err !== '') staxx_reply(['ok' => false, 'error' => $err]);
    staxx_reply([
      'ok'           => true,
      'certificates' => array_map(function ($c) {
        return ['nice_name' => $c['nice_name'], 'domain_names' => $c['domain_names']];
      }, $certs),
    ]);

  /* ---- read-only: what StaXX would create or change in NPM/Pi-hole for
   * this stack, service by service. Never writes anything; expose-apply
   * recomputes this same plan itself rather than trusting what is handed
   * back here — see staxx_expose_run()'s own comment. ---- */
  case 'expose-check':
    $err = '';
    $services = staxx_expose_run($name, false, $err);
    if ($err !== '') staxx_reply(['ok' => false, 'error' => $err]);
    staxx_reply(['ok' => true, 'services' => $services]);

  /* ---- read-only: the addresses the editor needs to say where a name will
   * point — the server's, Nginx Proxy Manager's, and each running macvlan or
   * ipvlan container's own. Asked once per editor open and asks neither NPM
   * nor Pi-hole. `name` is optional: a stack not yet saved has none, and then
   * `live` is simply empty. ---- */
  case 'expose-where':
    $where = staxx_expose_where($name);
    $where['live'] = (object)$where['live'];
    staxx_reply(['ok' => true] + $where);

  /* ---- the Status row's Apply: makes NPM and Pi-hole match this stack's file
   * now (the same reconcile a save, a start and the app watch run), as a retry
   * after a failure. Refuses on the same "changed since it was opened" race
   * 'save' guards against — the file could have been saved again, in another
   * tab, since the editor read it. Replies with the per-service result and
   * the last few apply-record entries. ---- */
  case 'expose-apply':
    $fingerprint = (string)($_POST['fingerprint'] ?? '');
    $onDisk = staxx_stack_fingerprint($name);
    if ($fingerprint === '' || ($onDisk !== '' && $onDisk !== $fingerprint)) {
      staxx_reply([
        'ok'       => false,
        'conflict' => true,
        'error'    => 'This file has changed since it was opened — by another tab, an image '
                    . 'update, or a hand edit on the server. Close the editor and open the '
                    . 'stack again to see the current version, then try again.',
      ]);
    }
    if (!staxx_expose_configured()) {
      staxx_reply(['ok' => false, 'error' => 'Nginx Proxy Manager and Pi-hole are not set up yet — fill in their addresses in the Integrations settings.']);
    }
    $services = []; $err = '';
    staxx_expose_reconcile($name, 'Apply pressed', $services, $err);
    if ($err !== '') staxx_reply(['ok' => false, 'error' => $err]);
    staxx_reply(['ok' => true, 'services' => $services, 'log' => staxx_expose_log_read($name, 5)]);

  /* ---- read-only, one stack: the record of what was applied to Nginx Proxy
   * Manager and Pi-hole, why and when — the last ten entries, oldest first. ---- */
  case 'expose-log':
    if (!staxx_valid_path($name)) staxx_fail('That stack name is not valid.');
    staxx_reply(['ok' => true, 'log' => staxx_expose_log_read($name, 10)]);

  /* ---- read-only, every stack: drives the per-service DNS mark (B5) ---- */
  case 'expose-status':
    $err = '';
    $rows = staxx_expose_status($err);
    if ($err !== '') staxx_reply(['ok' => false, 'error' => $err]);
    staxx_reply(['ok' => true, 'rows' => $rows]);

  /* ---- read-only, one stack: what expose.json lists for it, so the
   * archive dialog (B5) knows whether to show its Proxy and DNS part at
   * all, and what to offer per service, without applying anything. ---- */
  case 'expose-records':
    if (!staxx_valid_path($name)) staxx_fail('That stack name is not valid.');
    staxx_reply(['ok' => true, 'records' => staxx_expose_json_read($name)]);

  /* ---- switching one service's tick off, or archiving a stack: acts only
   * on what expose.json says StaXX made, never on anything else. 'service'
   * is optional — omitted, every service the stack's expose.json lists is
   * acted on (the archive dialog). ---- */
  case 'expose-remove':
    $service   = (string)($_POST['service'] ?? '');
    $npmChoice = (string)($_POST['npm'] ?? 'keep');
    $dnsChoice = (string)($_POST['dns'] ?? 'keep');
    if (!in_array($npmChoice, ['disable', 'delete', 'keep'], true)) $npmChoice = 'keep';
    if (!in_array($dnsChoice, ['delete', 'keep'], true)) $dnsChoice = 'keep';

    $err = '';
    $result = staxx_expose_remove($name, $service, $npmChoice, $dnsChoice, $err);
    if ($err !== '') staxx_reply(['ok' => false, 'error' => $err]);
    staxx_reply(['ok' => true, 'result' => $result]);

  /* ------------------------------------------------------------ folders -- */

  case 'folder-list':
    // Same {id, name} shape as the "rows" reply's folder list — a folder's id
    // IS its name now, so both are built off staxx_folder_names()'s plain
    // strings the same way.
    staxx_reply(['ok' => true, 'folders' => array_map(
      fn($f) => ['id' => $f, 'name' => $f], staxx_folder_names()
    )]);

  // A folder's id IS its name now — there is a directory behind it and nothing
  // else it could be called.
  case 'folder-create':
    $id = staxx_folder_create((string)($_POST['folderName'] ?? ''), $error);
    if ($id === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'id' => $id]);

  case 'folder-rename':
    if (!staxx_folder_rename((string)($_POST['folder'] ?? ''),
                                (string)($_POST['folderName'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  case 'folder-delete':
    if (!staxx_folder_delete((string)($_POST['folder'] ?? ''), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  // Moving a stack between folders moves its directory, so its identity
  // changes with it. The new one goes back to the page, which would otherwise
  // still be holding the old path the next time it acted on that row.
  case 'folder-assign':
    staxx_need_stack($name);
    $moved = staxx_folder_assign($name, (string)($_POST['folder'] ?? ''), $error);
    if ($moved === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'name' => $moved]);

  // Renaming a stack moves its directory, so its identity changes with it —
  // same reasoning as folder-assign above, and the new rel goes back the
  // same way. The page sequences down/rename/up itself for a running stack;
  // this action is only ever the instant directory move.
  case 'stack-rename':
    staxx_need_stack($name);
    $renamed = staxx_rename_stack($name, (string)($_POST['stackName'] ?? ''), $error);
    if ($renamed === '') staxx_fail($error);

    if ($renamed !== $name) staxx_folders_follow_rename($name, $renamed);

    staxx_reply(['ok' => true, 'name' => $renamed]);

  // Collapsing is saved on the server rather than in the browser, so the
  // layout is the same on every device you open the page from.
  case 'folder-collapse':
    if (!staxx_folder_collapse((string)($_POST['folder'] ?? ''),
                                  ($_POST['collapsed'] ?? '') === '1', $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  /* -------------------------------------------------- boot order and start --
   *
   * The order is one thing, saved here; what actually starts at boot is
   * another, and lives only in Unraid's own list. See Autostart.php.
   */

  // One sibling group's order after a drag, posted whole rather than as a
  // move: the browser already knows the finished order, and a whole list
  // cannot land half-applied the way "move item 3 to position 5" can.
  case 'start-order':
    $names = array_values(array_filter(
      array_map('trim', explode(';', (string)($_POST['names'] ?? ''))),
      fn($n) => $n !== ''
    ));
    if (!staxx_start_order_set((string)($_POST['scope'] ?? ''),
                               (string)($_POST['parent'] ?? ''), $names, $error)) {
      staxx_fail($error);
    }
    // The stored order is only half the job — Unraid boots from its own file,
    // so that has to follow. A refusal here still leaves the order saved,
    // which is why the reply says what happened rather than failing outright.
    $projected = staxx_autostart_project(staxx_list_stacks(), $error);
    staxx_reply(['ok' => true, 'boot' => $projected, 'error' => $projected ? '' : $error]);

  // Start at boot, for a whole stack ('' service) or one service of it.
  case 'autostart':
    if (!staxx_autostart_set(staxx_list_stacks(), $name,
                             (string)($_POST['service'] ?? ''),
                             ($_POST['on'] ?? '') === '1', $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  // How long to wait after a folder, a stack or one service before the next
  // thing starts.
  case 'autostart-wait':
    if (!staxx_autostart_wait(staxx_list_stacks(), (string)($_POST['scope'] ?? ''),
                              (string)($_POST['key'] ?? ''),
                              (int)($_POST['wait'] ?? 0), $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true]);

  // PLAN_69 — which of this stack's compose profiles are switched on. Get
  // always rebuilds the declared list from the file itself, so a profile the
  // file no longer names is never offered back; set narrows whatever it is
  // given to that same declared list, so a stale name cannot be written.
  case 'profiles':
    staxx_need_stack($name);
    $file     = staxx_find_compose_file(staxx_stack_dir($name));
    $declared = $file !== '' ? staxx_declared_profiles($file) : [];

    if (($_POST['set'] ?? '') === '1') {
      $names = array_values(array_filter(
        array_map('trim', explode(';', (string)($_POST['names'] ?? ''))),
        fn($n) => $n !== ''
      ));
      if (!staxx_profiles_write($name, $names, $declared)) {
        staxx_reply(['ok' => false, 'error' => 'Could not save which profiles are switched on.']);
      }
    }
    staxx_reply(['ok' => true, 'declared' => $declared, 'active' => staxx_profiles_active($name, $declared)]);

  // Run one command across every stack in a folder.
  case 'folder-run':
    $verb  = (string)($_POST['verb'] ?? '');
    $id    = (string)($_POST['folder'] ?? '');
    $jobs  = [];
    foreach (staxx_stack_compose_map() as $rel => $file) {
      // The scan's own folder value: everything before the first slash, or
      // '' for a stack at the top level — so an empty $id still matches only
      // top-level stacks, exactly as staxx_list_stacks()'s 'folder' did.
      $at = strpos($rel, '/');
      if (($at === false ? '' : substr($rel, 0, $at)) !== $id) continue;
      if ($file === '') continue;
      $parseError = null;
      staxx_compose_meta($file, $parseError);
      if ($parseError !== null) continue;
      $job = staxx_start_job($rel, $verb, $error);
      if ($job !== '') $jobs[] = ['name' => $rel, 'job' => $job];
    }
    // 'run' prunes after starting; this case can start just as many jobs
    // (one per stack in the folder) and was missing the same housekeeping.
    staxx_prune_jobs();
    if (!$jobs) {
      staxx_reply(['ok' => false, 'error' => $error ?: 'Nothing in this folder can be run.']);
    }
    staxx_reply(['ok' => true, 'jobs' => $jobs]);

  /* ------------------------------------------------------------ settings -- */

  // ---- the panel's current values ----
  case 'settings':
    // notifyOverrule: whether this Unraid's notify script can leave the email
    // out of one message, which the HTML email depends on (PLAN_214). The page
    // only needs it to say plain text will be sent when it cannot.
    $notifyFile = '/usr/local/emhttp/plugins/staxx/include/Notify.php';
    if (is_file($notifyFile)) require_once $notifyFile;
    staxx_reply(['ok' => true, 'settings' => staxx_settings_read(),
                 'notifyOverrule' => function_exists('staxx_notify_overrule_ok') ? staxx_notify_overrule_ok() : true]);

  // PLAN_214 — the Updates tab's "Send a test message" button. Sends through
  // the normal route with the saved settings; staxx_notify_test() answers
  // ['ok' => bool, 'message' => string].
  case 'notify-test':
    require_once '/usr/local/emhttp/plugins/staxx/include/Notify.php';
    $r = staxx_notify_test();
    staxx_reply(['ok' => !empty($r['ok']), 'message' => (string)($r['message'] ?? '')]);

  // PLAN_112 Phase B — the spend ledger's own readout, drawn as a static
  // block in the settings panel and readable by anything else that wants
  // the same figures the pass itself prints to its log.
  case 'spend':
    staxx_reply(['ok' => true, 'spend' => staxx_spend_report(staxx_update_state(), time())]);

  /* ---- validate and write a settings save ----
   *
   * $settings in the reply comes from staxx_settings_save()'s own $saved
   * out-param, never from a fresh staxx_settings_read() call: staxx_cfg()
   * caches the parsed config in a per-request static, so a second read in this
   * same request would still hand back the values from before this write.
   */
  case 'settings-save':
    $reload = false;
    $saved  = null;
    if (!staxx_settings_save($_POST, $error, $reload, $saved)) {
      staxx_fail($error);
    }
    // A saved CRYPT_MODE must take effect without a rebuild — restart policy
    // and, for always-running, actually starting it. Cheap when the
    // container does not exist yet, which is most saves.
    staxx_crypt_apply_mode();
    staxx_reply(['ok' => true, 'settings' => $saved, 'reload' => $reload]);

  /* ------------------------------------------------- choosing a data store --
   * The first-run dialog, PLAN_97 Phase 2. Creating a store is not the same
   * thing as relocating one — there is nothing to move yet — so none of this
   * goes through staxx_relocate_refuse(), which exists to protect a move and
   * currently refuses every one of those outright regardless.
   */

  /* ---- would this path be accepted as a NEW store, without creating it ----
   *
   * Read-only. Mirrors 'relocate-check' in shape — 'ok' is true whenever the
   * question was answered at all, a refused path included.
   */
  case 'store-check':
    $norm = staxx_settings_validate_path('STORE_ROOT', (string)($_POST['path'] ?? ''), $error);
    staxx_reply([
      'ok'    => true,
      'ready' => $norm !== '',
      'path'  => $norm,
      'error' => $error,
      'warn'  => $norm !== '' ? staxx_placement_risk($norm) : '',
    ]);

  /* ---- what is already sitting in this folder, if anything ----
   *
   * Read-only — never creates, moves or writes anything. See
   * staxx_store_inspect() for the three shapes it tells apart.
   */
  case 'store-inspect':
    staxx_reply(['ok' => true] + staxx_store_inspect((string)($_POST['path'] ?? '')));

  /* ---- create the store and record the choice ----
   *
   * The only action that actually writes STORE_ROOT for the first time. See
   * staxx_store_create() — it is safe to run again against a folder already
   * adopted, which is how "use what is already here" and "start fresh" end
   * up being the same button.
   */
  case 'store-create':
    // PLAN_103 addendum: this action is now reachable from the full page too
    // (the recovery cards' "choose a new place" / "put it somewhere else
    // first" buttons), not only from the true first-run screen — so a
    // reachable store already holding a stack must be refused, or the
    // button would let somebody silently point StaXX at an empty folder and
    // strand what they already had. Checked before anything else: a store
    // that cannot be replaced needs no path validation to say so.
    if (staxx_store_reachable() && staxx_stack_compose_map() !== []) {
      staxx_reply([
        'ok'    => false,
        'error' => 'The current data store already holds a stack, so it cannot be replaced from '
                 . 'here. Move or remove your stacks first, or change the location from Settings.',
      ]);
    }
    // Normalised once here, then handed on: staxx_store_create() re-validates
    // the same value on its own account, but staxx_cfg() caches the config
    // for the life of the request, so staxx_store_root() would still read the
    // pre-save value straight after the write. Using $norm avoids that.
    $norm = staxx_settings_validate_path('STORE_ROOT', (string)($_POST['path'] ?? ''), $error);
    if ($norm === '' || !staxx_store_create($norm, $error)) {
      staxx_fail($error);
    }
    staxx_reply(['ok' => true, 'path' => $norm]);

  /* ---- the boot-drive shelf, PLAN_103 addendum Phase 1 --------------------
   * Both actions read or write /boot/staxx, never the store, except that
   * restore-shelf's whole job is writing INTO the store from the shelf —
   * the one place anything does that; see staxx_boot_restore()'s own note.
   */

  /* ---- what is on the shelf, for the recovery cards and their "show me" list -- */
  case 'shelf-list':
    staxx_reply(['ok' => true] + staxx_boot_shelf_summary());

  /* ---- bring every shelf stack that is not already in the store back ---- */
  case 'restore-shelf':
    $result = staxx_boot_restore();
    staxx_reply(['ok' => true] + $result);

  /* ---------------------------------------------------- moving the stacks --
   * Relocating the data store to a new location. See Relocate.php for the
   * move itself and the storage-options reader; nothing here re-implements
   * either.
   */

  /* ---- what could the data store move to ----
   *
   * Read-only. 'onFlash' is true when the CURRENT store folder is /boot or
   * sits under it — the same test staxx_storage_options() itself makes when
   * deciding whether to offer flash as "where it already is". 'current' is
   * also what a move hands back to the backup dialog as the old path once
   * it finishes (see stacks.js's startStorageMove()), so it names the whole
   * store — not just its stacks/ subfolder — to match what the backup check
   * now asks about.
   */
  case 'storage-options':
    $current = staxx_store_root();
    $options = staxx_storage_options();

    /* Which offered location to pre-fill in the first-run dialog, decided
     * here rather than in the browser so the reasoning lives in one place.
     * PLAN_97's rule: follow where appdata already lives on this box. Of the
     * offered entries, prefer one that IS the pool appdata's own share
     * actually sits on (its share name matches appdata's), else the overlay
     * entry (the share layer's own appdata path), else whatever is first —
     * '' only when nothing at all was offered.
     */
    $appdataShare = basename(rtrim(staxx_appdata_root(), '/'));
    $suggested = '';
    foreach ($options['offered'] as $o) {
      if ($o['kind'] === 'pool' && $o['share'] === $appdataShare) { $suggested = $o['path']; break; }
    }
    if ($suggested === '') {
      foreach ($options['offered'] as $o) {
        if ($o['kind'] === 'overlay') { $suggested = $o['path']; break; }
      }
    }
    if ($suggested === '' && $options['offered'] !== []) $suggested = $options['offered'][0]['path'];

    staxx_reply([
      'ok'           => true,
      'current'      => $current,
      'onFlash'      => $current === '/boot' || strpos($current, '/boot/') === 0,
      'offered'      => $options['offered'],
      'unavailable'  => $options['unavailable'],
      'arrayStarted' => staxx_array_started(),
      'suggested'    => $suggested,
    ]);

  /* ---- would this destination be refused, without moving anything ----
   *
   * Read-only — calls the exact function staxx_relocate_start() calls before
   * it commits to anything, so the browser can tell someone the answer while
   * they are still typing instead of only after they press Move. 'ok' is
   * true whenever the question was answered at all; a path that would be
   * refused is a successful answer, not a failed request.
   */
  case 'relocate-check':
    $notice = '';
    $dest = staxx_relocate_refuse((string)($_POST['dest'] ?? ''), $error, $notice);
    if ($dest === '') staxx_reply(['ok' => true, 'ready' => false, 'error' => $error]);
    /* With the placement rules set to 'open' a risky location is allowed, so
     * the risk is reported here instead of refused. Sent for the guided case
     * too, where it is always empty by definition — anything risky was already
     * refused above — which keeps the browser from having to know which mode
     * it is in. */
    /* 'notice' is the share-layer swap, which is not a warning about the
     * destination but a statement that a different one will be used. Sent
     * separately so the browser can say both, since a swapped path can still
     * carry a risk of its own. */
    staxx_reply(['ok' => true, 'ready' => true, 'path' => $dest,
                 'warn' => staxx_placement_risk($dest), 'notice' => $notice]);

  /* ---- is the store named in the Appdata Backup plugin's extras list ----
   *
   * Read-only, and the one action the browser is allowed to poll: while the
   * "add these paths" dialog is open it asks again every few seconds so a tick
   * can appear the moment somebody saves that other page, without a reload.
   * Cheap enough to poll — one small read of a file on the flash drive, and
   * reads do not wear flash out; writes do, and there are none here.
   *
   * 'coverage' is null when no claim can be made at all (their settings could
   * not be read or understood). The browser must treat that as "say nothing",
   * never as "not listed" — see the rules in Backup.php.
   *
   * 'old' is optional: after a move, the previous store path is asked about
   * separately, because an entry left naming a folder that no longer exists
   * makes their backup keep reporting success while copying nothing.
   */
  case 'backup-status':
    $old = trim((string)($_POST['old'] ?? ''));
    staxx_reply([
      'ok'        => true,
      'installed' => staxx_backup_plugin_installed(),
      'paths'     => staxx_backup_owned_paths(),
      'coverage'  => staxx_backup_coverage(),
      'url'       => STAXX_AB_SETTINGS_URL,
      'oldListed' => $old === '' ? null : staxx_backup_lists_path($old),
    ]);

  /* ---- app folders the Appdata Backup plugin will skip (PLAN_260) ----
   *
   * The saved scan, or a fresh one when refresh=1 or nothing is saved yet. A
   * scan reads live Docker, so only an explicit ask (the dialog opening, the
   * daily pass) pays for one. 'skips' is null when the plugin's settings or
   * Docker cannot be read: the browser says nothing in that case.
   */
  case 'backup-skips':
    if (staxx_backup_sources() === null) staxx_reply(['ok' => true, 'skips' => null, 'at' => null]);
    $saved = staxx_backup_skips_saved();
    if (!empty($_POST['refresh']) || $saved === null) {
      $fresh = staxx_backup_skips();
      $saved = $fresh === null ? null : ['at' => time(), 'skips' => $fresh];
    }
    staxx_reply(['ok' => true, 'skips' => $saved['skips'] ?? null, 'at' => $saved['at'] ?? null]);

  // ---- rewrite a stack's pool-path folders to /mnt/user so the backup keeps them ----
  case 'backup-fix-paths':
    $name = (string)($_POST['name'] ?? '');
    staxx_need_stack($name);
    $fix = staxx_backup_fix_stack($name, $error);
    if ($error !== '') staxx_fail($error);
    staxx_reply(['ok' => true, 'changed' => $fix['changed'] ?? []]);

  /* ---- webhooks (PLAN_261) ----
   *
   * 'name' is a stack path, or STAXX_WEBHOOK_SERVER for the server-wide list;
   * 'service' is '' for the stack-wide block, a service name, or the same
   * server marker. The secret is only ever returned by 'make', once. */
  case 'webhook-secret':
  case 'webhook-test':
  case 'webhook-state':
    $whName = (string)($_POST['name'] ?? '');
    $whSvc  = (string)($_POST['service'] ?? '');
    if ($whName === STAXX_WEBHOOK_SERVER || $whSvc === STAXX_WEBHOOK_SERVER) { $whName = STAXX_WEBHOOK_SERVER; $whSvc = ''; }
    else {
      staxx_need_stack($whName);
      if ($whSvc !== '' && !staxx_valid_name($whSvc)) staxx_fail('That is not a valid service name.');
    }
    if (staxx_config_root() === '') staxx_fail('Choose a data store first; StaXX keeps webhook secrets and call history there.');

    if ($action === 'webhook-state') {
      $st = staxx_webhook_state($whName);
      staxx_reply(['ok' => true, 'secrets' => (object)$st['secrets'], 'log' => $st['log']]);
    }
    if ($action === 'webhook-test') {
      $whUrl = trim((string)($_POST['url'] ?? ''));
      if ($whUrl === '') staxx_fail('Type the webhook address first.');
      $res = staxx_webhook_test($whName, $whSvc, $whUrl);
      staxx_reply(['ok' => $res['ok'], 'status' => $res['status'], 'message' => $res['message']]);
    }
    $whOp = (string)($_POST['op'] ?? '');
    if ($whOp === 'make') {
      $secret = staxx_webhook_secret_make($whName, $whSvc);
      if ($secret === '') staxx_fail('The secret could not be saved. Check the data store is writable.');
      staxx_reply(['ok' => true, 'secret' => $secret]);
    }
    if ($whOp === 'remove') {
      if (!staxx_webhook_secret_remove($whName, $whSvc)) staxx_fail('The secret could not be removed. Check the data store is writable.');
      staxx_reply(['ok' => true]);
    }
    staxx_fail('Say whether to make or remove the secret.');

  /* ---- incoming calls (PLAN_265) ----
   *
   * The token is shown whenever Settings is open: whoever is logged in to
   * Unraid already controls every container. */
  case 'access-state':
  case 'access-token-make':
    if (staxx_config_root() === '') staxx_fail('Choose a data store first; StaXX keeps the token there.');
    if ($action === 'access-token-make') {
      $token = staxx_access_token_make();
      if ($token === '') staxx_fail('The token could not be saved. Check the data store is writable.');
      staxx_access_sync();
      staxx_reply(['ok' => true, 'token' => $token]);
    }
    $acSet = staxx_access_settings() ?? ['on' => false, 'port' => STAXX_ACCESS_PORT_DEFAULT];
    staxx_reply(['ok' => true, 'on' => $acSet['on'], 'port' => $acSet['port']] + staxx_access_listening()
                + ['address' => staxx_access_address($acSet['port']), 'token' => staxx_access_token(),
                   'log' => staxx_access_log_get()]);

  case 'webhook-server-get':
    staxx_reply(['ok' => true, 'webhooks' => staxx_webhook_server_load()]);

  case 'webhook-server-save':
    $whList = json_decode((string)($_POST['webhooks'] ?? ''), true);
    if (!staxx_webhook_server_save($whList, $error)) staxx_fail($error);
    staxx_reply(['ok' => true, 'webhooks' => staxx_webhook_server_load()]);

  // ---- start moving the stacks folder to a new location ----
  case 'relocate':
    $job = staxx_relocate_start((string)($_POST['dest'] ?? ''), $error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  /* ---- everything that could be imported: templates, projects, loose ----
   *
   * Read-only — see Import.php. It writes nothing and changes nothing, but it
   * is not free: it asks docker what containers exist, and asks compose what
   * each Compose Manager project holds, so it costs roughly one compose call
   * per project. Fine for a panel somebody opened on purpose; the reason the
   * self-test counts these from the disk instead.
   *
   * 'root' is the full path stacks land in, so the panel can say so before it
   * writes anything — copying somebody's template settings, API keys among
   * them, into a named place is worth stating out loud rather than leaving
   * implicit. 'existing' is every stack's folder+leaf+rel, in the same shape
   * staxx_scan_stacks() already uses, so the browser can tell whether a name
   * is taken WITHIN THE FOLDER THE USER CHOSE — the per-entry 'taken' flag
   * above only ever checked the top level, which is wrong once a destination
   * folder is offered.
   *
   * Not quite read-only: PLAN_141 point 6's back-fill runs first, stamping
   * imported.id/name onto any stack that can be matched to a template with
   * confidence but was imported before this version recorded that — see
   * staxx_import_backfill(). Every static cache that fact could have gone
   * stale in is forced fresh afterwards, so the reply below always reflects
   * what is on disk NOW rather than what it was at the top of this request.
   */
  case 'import-list':
    staxx_import_log_begin('Import window opened');
    $templates  = staxx_import_templates();
    $backfilled = staxx_import_backfill($templates);
    if ($backfilled) {
      staxx_scan_stacks_reset();
      staxx_compose_meta('', $err, true);
      staxx_import_taken_names(true);
      staxx_import_taken_sources(true);
      staxx_import_templates(true);
    }

    $existing = array_map(
      fn($s) => ['folder' => $s['folder'], 'leaf' => $s['leaf'], 'rel' => $s['rel']],
      staxx_scan_stacks()['stacks']
    );
    $importList = staxx_import_list();
    staxx_import_log_end();
    staxx_reply([
      'ok'         => true,
      'root'       => staxx_stack_root(),
      'existing'   => $existing,
      'backfilled' => $backfilled,
    ] + $importList);

  /* ---- PLAN_219: read a folder the person chose for compose projects ----
   *
   * Read-only. staxx_import_scan_folder() refuses the folders it must not
   * read, in sentences meant to be shown as they are.
   */
  case 'import-scan-folder':
    staxx_import_log_begin('Look in a folder');
    $folderRows = staxx_import_scan_folder((string)($_POST['path'] ?? ''), $error);
    staxx_import_log_end();
    if ($error !== '' && !$folderRows) staxx_fail($error);
    foreach ($folderRows as &$folderRow) {
      if (isset($folderRow['icon'])) $folderRow['icon'] = staxx_import_icon_public($folderRow['icon']);
    }
    unset($folderRow);
    staxx_reply(['ok' => true, 'rows' => $folderRows]);

  /* ---- write one imported stack ----
   *
   * One call per stack — the browser drives the loop over however many rows
   * were ticked, because the converter that turns a template into a compose
   * file runs in the browser and the server has no way to produce it itself.
   * See staxx_import_write() for the refuse-don't-overwrite rule and the
   * lock-before-file ordering; this case only shapes the request into what it
   * expects. 'about' is a JSON object built by the browser — see Import.php's
   * staxx_import_note() for the fields it reads out of it. 'bodyAsIs', when
   * the converter doubled a dollar sign, is the template's own wording
   * before that — see staxx_import_write()'s doc comment for why saving it
   * first is what gets it into the stack's own history.
   */
  case 'import-write':
    $body    = (string)($_POST['body']  ?? '');
    $bodyAsIs = (string)($_POST['bodyAsIs'] ?? '');
    $about   = json_decode((string)($_POST['about'] ?? ''), true);
    if (!is_array($about)) $about = [];

    $needsFix = '';
    staxx_import_log_begin('Import of a template as '.$name);
    $wrote = staxx_import_write($name, $body, $about, $error, $bodyAsIs, $needsFix);
    staxx_import_log('write template '.$name.': '.($wrote ? 'written' : $error));
    staxx_import_log_end();
    if (!$wrote) staxx_fail($error);
    staxx_reply($needsFix === '' ? ['ok' => true, 'name' => $name]
                                 : ['ok' => true, 'name' => $name, 'needsFix' => $needsFix]);

  /* ---- write one Compose Manager project in as a stack ----
   *
   * 'id' is the project's directory entry, never a path — see
   * staxx_import_write_project(), which looks it up fresh in its own list
   * rather than trusting anything the browser sent. 'about' is shaped the
   * same way 'import-write' takes it; staxx_import_write_project() fills in
   * the project-specific fields itself before staxx_import_note() reads them.
   */
  case 'import-project':
    $id    = (string)($_POST['id'] ?? '');
    $about = json_decode((string)($_POST['about'] ?? ''), true);
    if (!is_array($about)) $about = [];

    // 'source' picks the reader (PLAN_219): the Compose Manager folder by
    // default, 'compose' for the container labels, 'folder' for a scanned
    // folder, which the server scans again — only the folder and the row id
    // come from the browser, never a file path.
    $source = (string)($_POST['source'] ?? 'project');
    if (!in_array($source, ['project', 'compose', 'folder'], true)) $source = 'project';

    $needsFix = '';
    staxx_import_log_begin('Import of '.$source.' '.$id.' as '.$name);
    $wrote = staxx_import_write_project($name, $id, $about, $error, $needsFix, $source, (string)($_POST['folder'] ?? ''));
    if (!$wrote) staxx_import_log('write failed: '.$error);
    staxx_import_log_end();
    if (!$wrote) staxx_fail($error);
    staxx_reply($needsFix === '' ? ['ok' => true, 'name' => $name]
                                 : ['ok' => true, 'name' => $name, 'needsFix' => $needsFix]);

  /* ---- read back one Add Container handoff ----
   *
   * See staxx_handoff_read() in Import.php. Only the decoded template record
   * goes to the browser — that is all the converter needs, and the original
   * XML is the server's own business at save time, not the browser's. A
   * malformed or expired id is the normal case of a handoff nobody opened in
   * time, not a fault worth alarming anyone over.
   *
   * xmlTemplate/xmlTemplateAvailable (PLAN_63 section 16) ARE the browser's
   * business, unlike the XML: they are what the caught-install banner's
   * "Let Unraid install this instead" escape hatch is built from, and
   * whether it is shown at all.
   */
  case 'handoff-read':
    $app = staxx_handoff_read((string)($_POST['id'] ?? ''));
    // A file that read back without a template in it is as useless as no file
    // at all, so it is refused the same way rather than handing the converter
    // a null and letting it fail somewhere less obvious.
    if ($app === null || !is_array($app['app'] ?? null)) {
      staxx_reply(['ok' => false, 'error' => 'This install link has expired. Go back to Apps and '
                                            . 'install it again.']);
    }
    $xmlTemplate = (string)($app['xmlTemplate'] ?? '');
    staxx_reply([
      'ok' => true,
      'app' => $app['app'],
      'kind' => (string)($app['kind'] ?? 'default'),
      'xmlTemplate' => $xmlTemplate,
      'xmlTemplateAvailable' => $xmlTemplate !== '' && staxx_handoff_template_available($xmlTemplate),
      // Computed at handoff-write time (staxx_import_name_taken()) — the
      // same fact AddContainer.page.tmpl's own offer page shows, for the
      // CATCH_INSTALLS=true route that skips that page entirely.
      'alreadyRunning' => (bool)($app['alreadyRunning'] ?? false),
    ]);

  /* ---- PLAN_68 Part A piece 3: list one stack's kept history ----
   *
   * Read-only and cheap: staxx_record_list() only ever reads the hidden
   * index, and reading it is never what creates it, so a stack with no
   * history at all is answered with an empty list, not an error. Hashes are
   * the record's own bookkeeping and are left out — the page has no use for
   * them.
   */
  case 'history-list':
    staxx_need_stack($name);
    $versions = array_map(fn($v) => [
      'n'    => $v['n'],
      'at'   => $v['at'],
      'size' => $v['size'],
      'file' => $v['file'],
      'name' => $v['name'],
    ], staxx_record_list($name));
    staxx_reply(['ok' => true, 'versions' => $versions, 'keep' => STAXX_RECORD_KEEP]);

  /* ---- read one kept version's text, for the history panel ----
   *
   * staxx_record_get() returns null for two different reasons that must not
   * read the same to the person: the index no longer names this version at
   * all (pruned away), or it does but the stored bytes no longer match their
   * own recorded fingerprint (tampered with, or corrupted on disk). The
   * index is checked first so the right one of those two is reported.
   */
  case 'history-read':
    staxx_need_stack($name);
    $n = (int)($_POST['n'] ?? 0);
    if ($n < 1) {
      staxx_reply(['ok' => false, 'error' => 'Invalid version number.']);
    }

    $entry = null;
    foreach (staxx_record_list($name) as $v) {
      if ($v['n'] === $n) { $entry = $v; break; }
    }
    if ($entry === null) {
      staxx_reply(['ok' => false, 'error' => 'That version is no longer kept.']);
    }

    $text = staxx_record_get($name, $n);
    if ($text === null) {
      staxx_reply([
        'ok'    => false,
        'error' => 'The stored copy of that version no longer matches what was recorded, '
                 . 'so it cannot be trusted and will not be shown.',
      ]);
    }
    staxx_reply(['ok' => true, 'text' => $text, 'file' => $entry['file'], 'at' => $entry['at']]);

  /* ---- name, or clear the name of, one kept version ----
   *
   * An empty label clears it. Replies with the refreshed list in the same
   * shape 'history-list' uses, so the page never has to ask twice for it and
   * can never end up drawing a stale one after the change.
   */
  case 'history-name':
    staxx_need_stack($name);
    $n     = (int)($_POST['n'] ?? 0);
    $label = (string)($_POST['label'] ?? '');
    if ($n < 1) {
      staxx_reply(['ok' => false, 'error' => 'Invalid version number.']);
    }
    if (!staxx_record_name($name, $n, $label, $error)) {
      staxx_fail($error);
    }
    $versions = array_map(fn($v) => [
      'n'    => $v['n'],
      'at'   => $v['at'],
      'size' => $v['size'],
      'file' => $v['file'],
      'name' => $v['name'],
    ], staxx_record_list($name));
    staxx_reply(['ok' => true, 'versions' => $versions]);

  /* ---------------------------------------------------------------------
   * The StaXXCrypt cryptography container — PLAN_74 Part A pieces 3 and 4.
   * See include/Crypt.php for the mechanism; every action here is a thin
   * pass-through to it, exactly like the handover cases above.
   * ------------------------------------------------------------------- */

  // ---- everything Settings and the editor's hash panel need to draw ----
  case 'crypt-state':
    staxx_reply(['ok' => true, 'state' => staxx_crypt_state()]);

  // ---- the Dockerfile and the create command, verbatim, for "Show the recipe" ----
  case 'crypt-recipe':
    $recipe = staxx_crypt_recipe();
    if (!$recipe['ok']) staxx_reply(['ok' => false, 'error' => $recipe['error']]);
    staxx_reply(['ok' => true, 'dockerfile' => $recipe['dockerfile'],
                 'build' => $recipe['build'], 'create' => $recipe['create']]);

  // ---- build the container for the first time; only ever called by a button press ----
  case 'crypt-build':
    $job = staxx_crypt_build($error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  // ---- rebuild from a newer recipe; same shape, see staxx_crypt_do_rebuild() ----
  case 'crypt-rebuild':
    $job = staxx_crypt_rebuild($error);
    if ($job === '') staxx_fail($error);
    staxx_reply(['ok' => true, 'job' => $job]);

  /* ---- hash a password ----
   *
   * The single most sensitive line in this file: $_POST['password'] must
   * never be logged, never land in $error, and never be handed to anything
   * that could put it on a command line — staxx_crypt_hash() carries it to
   * the container on the command's own input stream and nowhere else. Read
   * directly into a local rather than assigned through any helper that
   * might echo its arguments, and never printed here even for debugging.
   */
  case 'crypt-hash':
    $format   = (string)($_POST['format'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $needsBuild = staxx_crypt_container_status() === 'missing';
    $hash = staxx_crypt_hash($password, $format, $error);
    $password = ''; // gone the moment it is no longer needed; nothing below can reach it
    if ($hash === '') {
      staxx_reply(['ok' => false, 'error' => $error, 'needsBuild' => $needsBuild]);
    }
    staxx_reply(['ok' => true, 'hash' => $hash]);
}

staxx_reply(['ok' => false, 'error' => 'Unknown action "'.$action.'".'], 400);
?>
