<?PHP
/* StaXX — the Stacks screen.
 * Copyright 2026, StaXX contributors.
 *
 * Included by both Stacks.page (tab under the Docker menu) and
 * StaXX.page (own button in the top navigation bar). Exactly one of those is
 * enabled at a time, decided by the HEADER_MENU config key, so this file is
 * only ever rendered once per request.
 *
 * Every class used here is our own. Stock Unraid classes are not borrowed for
 * layout: their rules are invisible to us and change between releases.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Folders.php';
require_once '/usr/local/emhttp/plugins/staxx/include/StacksTable.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Autostart.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Updates.php';
// Only for staxx_db_images_table(), to hand PLAN_70 stage 5's well-known
// database images table to the browser below — see db-images.json's own
// header for why there is now one copy read by both sides.
require_once '/usr/local/emhttp/plugins/staxx/include/CrossLinks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Import.php';   // staxx_import_taken_facts(), for the first clash check
require_once '/usr/local/emhttp/plugins/staxx/include/Images.php';   // staxx_storage_alert_state(), for the notice below (PLAN_181 Part D)
require_once '/usr/local/emhttp/plugins/staxx/include/Backup.php';   // staxx_backup_partial_notice(), for the notice below (PLAN_186)
require_once '/usr/local/emhttp/plugins/staxx/include/Notify.php';   // staxx_notify_opt(), for the message timings below (PLAN_227)

// PLAN_97 Phase 1: nothing below this point may run with an unchosen data
// store — staxx_list_stacks(), staxx_autostart_sync() and staxx_folder_layout()
// all read a folder that does not exist yet when STORE_ROOT is blank. Gate
// here, before any of them are called, rather than teaching each one to cope
// with "there isn't one". The dialog that explains the choice is Phase 2;
// this is only the placeholder that stops the table trying to render without
// a floor under it.
if (!staxx_store_ready()) {
  // Both assets are emitted here because this branch returns long before the
  // asset tags further down are reached — without them the panel renders
  // with no styling and no behaviour at all. filemtime() for the same reason
  // it is carried below: an edited file otherwise sits in the browser cache
  // and looks exactly like a change that did not work.
  //
  // stacks.js is never loaded on this branch — see first-run.js's own header
  // for why it cannot run without a stacks table already on the page. This
  // paragraph is what stays visible if first-run.js fails to load at all; the
  // script's job (Phase 2) is to turn it into the full explaining screen and,
  // once dismissed, leave exactly this behind as the one-time reopen offer.
  $vars = @parse_ini_file('/var/local/emhttp/var.ini') ?: [];
  $csrf = (string)($vars['csrf_token'] ?? '');
  ?>
  <link rel="stylesheet" href="<?= staxx_asset('sheets/staxx.css') ?>">
  <link rel="stylesheet" href="<?= staxx_asset('sheets/first-run.css') ?>">
  <div class="staxx-scaffold unapi"
       data-csrf="<?= htmlspecialchars($csrf) ?>"
       data-endpoint="/plugins/<?= STAXX_PLUGIN ?>/include/action.php">
    <div class="staxx-notice" id="staxx-no-store">
      <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
      <div>
        <strong><?= _('No data store has been chosen yet.') ?></strong>
        <?= _('StaXX needs one folder to keep stacks and their archives in before it can show anything here.') ?>
        <div class="staxx-buttons staxx-buttons--inline">
          <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-firstrun-open"><?= _('Choose a data store') ?></button>
          <a class="staxx-btn" href="/Settings/staxx.settings"><?= _('Go to Settings') ?></a>
        </div>
      </div>
    </div>
  </div>
  <script src="<?= staxx_asset('javascript/first-run.js') ?>"></script>
  <?
  return;
}

$compose       = staxx_compose();
$dockerRunning = staxx_docker_running();
$updateState   = staxx_update_state();
$projects      = staxx_containers_by_project();
$stacks        = staxx_list_stacks();
// Reconcile with Unraid's boot list before the layout is worked out, since
// adopting a change made on its own Docker page can reorder what follows.
// $syncError is kept and shown below rather than discarded: a failed write
// here means the boot markers the table is about to draw describe a state
// that was never actually written, which is worse than a banner nobody
// wanted to see.
$syncError = '';
staxx_autostart_sync($stacks, $syncError);
$rows          = staxx_folder_layout($stacks);
$folders       = staxx_folder_names();
$root          = staxx_stack_root();
$canRun        = $compose['available'] && $dockerRunning;

$stackCount     = count(array_filter(array_keys($projects), fn($p) => $p !== ''));
$unmanagedCount = count($projects[''] ?? []);

$vars = @parse_ini_file('/var/local/emhttp/var.ini') ?: [];
$csrf = (string)($vars['csrf_token'] ?? '');

// PLAN_72: the server's own time zone, for the no-TZ notice's "Add TZ=<zone>"
// button — read once here rather than in the browser, which never shells out.
$serverTimeZone = staxx_ident_timezone();

// PLAN_70 stage 5: the well-known database images table, handed to the
// browser rather than duplicated into javascript/db-images.js. Left out of
// the markup entirely when the file failed to load — db-images.js treats a
// missing attribute as a hard error rather than "no image is known", so a
// broken deploy is reported rather than silently matching nothing.
$dbImagesTable = staxx_db_images_table();

// PLAN_150 Phase 4b: the server-wide update defaults every editor's "Follows
// your setting" note needs, handed over the same way as data-taken and
// data-server-timezone above — read once here rather than fetched per
// service, since every container's Updates fieldset needs the same answer.
// Read through staxx_update_settings() rather than off the config keys, so
// this cannot drift from what the update engine itself acts on — that
// function is where an out-of-range delay falls back, and where the retired
// off/notify spelling and the retired three-way notification choice are both
// folded into the shapes everything downstream uses.
$updateSet = staxx_update_settings();
$updateSettingsForJs = [
  'mode'   => $updateSet['mode'],                                     // 'manual' | 'auto'
  'delay'  => $updateSet['delay'],
  'quiet'  => $updateSet['window'],
  'notify' => ['found'     => $updateSet['notifyFound'],
               'installed' => $updateSet['notifyInstalled'],
               'failed'    => $updateSet['notifyFailed'],
               // PLAN_205 item 4/5 — the weekly "still pinned" reminder's own
               // global answer, read the browser needs for the same "Follows
               // your setting" fallback the other three already get.
               'pinned'    => $updateSet['notifyPinned']],
  // PLAN_227 — when each message is sent, so the editor's Default line can say
  // so. Read through staxx_notify_opt(), the same reader that routes the
  // messages, so the line cannot drift from what actually happens.
  'when'   => ['found'     => staxx_notify_opt('UPDATE_NOTIFY_FOUND_WHEN') === 'summary' ? 'summary' : 'now',
               'installed' => staxx_notify_opt('UPDATE_NOTIFY_INSTALLED_WHEN') === 'now' ? 'now' : 'summary',
               'failed'    => staxx_notify_opt('UPDATE_NOTIFY_FAILED_WHEN') === 'summary' ? 'summary' : 'now'],
];

// Every tag below carries its file's modification time in the URL, via
// staxx_asset() — without it an edited stylesheet or script sits in the
// browser cache and the page appears not to have changed at all, which costs
// a great deal of time to diagnose because it looks exactly like a change
// that did not work.
$assets  = '/plugins/'.STAXX_PLUGIN;
$jsTag   = staxx_asset('javascript/stacks.js');
// PLAN_165 §5/§6 — the Unraid-templates settings section and the first-load
// window. Kept out of stacks.js on purpose: it only ever reads the page's
// own data-csrf/data-endpoint scaffold and injects itself into the settings
// dialog once that dialog's own markup appears, so a bad edit here costs
// only this one section, not the whole page's behaviour.
// $…File below is kept, rather than folded into staxx_asset(), because it is
// also used further down to decide whether to emit the <script> tag at all —
// several of these may still be mid-build and genuinely absent.
$unraidTemplatesFile = STAXX_ROOT.'/javascript/unraid-templates.js';
$unraidTemplatesTag = staxx_asset('javascript/unraid-templates.js');
// PLAN_211 — the clear-out section, same standalone shape as the one above.
$leftoversFile = STAXX_ROOT.'/javascript/leftovers.js';
$leftoversTag = staxx_asset('javascript/leftovers.js');
// PLAN_213 — the bug button, same standalone shape.
$feedbackFile = STAXX_ROOT.'/javascript/feedback.js';
$feedbackTag = staxx_asset('javascript/feedback.js');
$modelFile = STAXX_ROOT.'/javascript/compose-model.js';
$modelTag = staxx_asset('javascript/compose-model.js');
// PLAN_148 — the merge wizard's own two halves: the reading pass (phase 2,
// built separately) and the write pass (phase 4, ditto). Both read
// window.StaxxYaml, so they must load after compose-model.js; stacks.js
// reads window.StaxxMergeExamine and window.StaxxMergeWrite, so this must
// load before it. Conditional for the same reason as the scripts below —
// either can genuinely be mid-build when this page renders.
$mergeExamineFile = STAXX_ROOT.'/javascript/merge-examine.js';
$mergeExamineTag = staxx_asset('javascript/merge-examine.js');
$mergeWriteFile   = STAXX_ROOT.'/javascript/merge-write.js';
$mergeWriteTag   = staxx_asset('javascript/merge-write.js');
// PLAN_155 phase E — step 5's own text-writing half (depends_on,
// healthcheck, x-unraid.update), kept separate from merge-write.js because
// it never feeds back into buildMergedText(); see that file's own header.
// PLAN_155 C15 added a second reason this must load after merge-write.js:
// its depends_on writer reads window.StaxxMergeWrite directly, for the
// same "join a shared network" check the address-rewire pass uses.
$mergeSuggestFile = STAXX_ROOT.'/javascript/merge-suggest.js';
$mergeSuggestTag = staxx_asset('javascript/merge-suggest.js');
$caFile  = STAXX_ROOT.'/javascript/ca-convert.js';
$caTag   = staxx_asset('javascript/ca-convert.js');
$imageFile = STAXX_ROOT.'/javascript/image-import.js';
$imageTag = staxx_asset('javascript/image-import.js');
$scaffoldFile = STAXX_ROOT.'/javascript/meta-scaffold.js';
$scaffoldTag = staxx_asset('javascript/meta-scaffold.js');
$dbImagesFile = STAXX_ROOT.'/javascript/db-images.js';
$dbImagesTag = staxx_asset('javascript/db-images.js');
// PLAN_108 stage 5: the health-check chooser. Reads window.StaxxDbImages, so
// it must load after db-images.js — see the script tag order below.
$healthOfferFile = STAXX_ROOT.'/javascript/health-offer.js';
$healthOfferTag = staxx_asset('javascript/health-offer.js');
// The Manage tab's own script and stylesheet (PLAN_44 phase 2) — written by a
// separate agent in parallel with this file, so neither is guaranteed to exist
// yet at any given moment. Guarded the same way the three scripts above are:
// a missing file costs a 404 in the console, not a broken page.
$manageJsFile  = STAXX_ROOT.'/javascript/manage.js';
$manageJsTag  = staxx_asset('javascript/manage.js');
$manageCssTag = staxx_asset('sheets/manage.css');
// PLAN_183 — the Dashboard tile editor's own script and stylesheet, built by
// a separate agent in parallel with this file (same reasoning as the Manage
// tab above): a bad edit there costs the editor window, not the rest of the
// page. It must load before stacks.js, which reads window.staxxDashEditor to
// act on the #dashboard-editor/#row=/#logs= address markers.
$dashEditorFile = STAXX_ROOT.'/javascript/dash-editor.js';
$dashEditorTag = staxx_asset('javascript/dash-editor.js');
$dashEditorCssTag = staxx_asset('sheets/dash-editor.css');
$cssTag  = staxx_asset('sheets/staxx.css');

// Password managers ignore autocomplete="off" — that attribute only speaks to
// the browser's own autofill. They read the words around a box instead, and a
// lone name box on a dialog reads to them like a username. There is no
// standard way to say "not a login field", so each manager's own opt-out is
// set: 1Password, LastPass, Bitwarden, Dashlane, Proton Pass. The form's own
// boxes are built in JavaScript and carry the same list as NOFILL there.
$nofill = 'autocomplete="off" data-1p-ignore data-lpignore="true" '
        . 'data-bwignore data-form-type="other" data-protonpass-ignore="true"';

?>

<link rel="stylesheet" href="<?= $cssTag ?>">
<!-- The Manage tab's own stylesheet, kept separate on purpose so it cannot
     collide with anything below — see the comment on the Manage tab's script,
     further down, for why it may not exist yet. A missing file 404s quietly;
     nothing here depends on it loading. -->
<link rel="stylesheet" href="<?= $manageCssTag ?>">
<!-- The Dashboard tile editor's own stylesheet (PLAN_183) — kept separate for
     the same reason as manage.css above. A missing file 404s quietly. -->
<link rel="stylesheet" href="<?= $dashEditorCssTag ?>">
<!-- PLAN_103 addendum: the first-run dialog's own stylesheet, now needed
     here too — the recovery cards open the very same dialog rather than a
     second picker. See first-run.js's own gate for why it is safe to load
     unconditionally on this page as well as the true first-run screen. -->
<?
// $firstRunJsFile is kept, rather than folded into staxx_asset() here, because
// the script tag further down is conditional on this same file existing.
$firstRunJsFile = STAXX_ROOT.'/javascript/first-run.js';
?>
<link rel="stylesheet" href="<?= staxx_asset('sheets/first-run.css') ?>">

<!-- `unapi` is Unraid's own opt-out marker, not a styling class. Its only
     appearances in webGui/styles are inside :not(.unapi *) guards on 88 rules
     that would otherwise restyle every <button>, <input> and <textarea> on the
     page — uppercasing our menu labels, giving each item a 10px margin, and
     painting the row icons as 86px orange gradient slabs. Specificity alone
     cannot undo those, because the :hover variants outrank a plain class.
     Nothing in Unraid's JavaScript or PHP reads this class.

     data-store-reachable (PLAN_97 Phase 4): read by the settings panel so it
     can say a save will be refused rather than let somebody find out by
     trying. This page is only ever reached with the store reachable OR
     degraded-and-said-so above (staxx_settings_degraded()'s notice), so this
     only turns false mid-visit if the store drops out from under an open
     tab. -->
<div class="staxx-scaffold unapi"
     data-csrf="<?= htmlspecialchars($csrf) ?>"
     data-endpoint="<?= $assets ?>/include/action.php"
     data-canrun="<?= $canRun ? '1' : '0' ?>"
     data-folders="<?= htmlspecialchars(json_encode(array_map(
         fn($f) => ['id' => $f, 'name' => $f], $folders
     )), ENT_QUOTES) ?>"
     data-appdata="<?= htmlspecialchars(staxx_appdata_root()) ?>"
     data-store-reachable="<?= staxx_store_reachable() ? '1' : '0' ?>"
     data-server-timezone="<?= htmlspecialchars($serverTimeZone) ?>"
     <?php /* PLAN_188 part C: the Manage tab's Shell and Files panes need to
        know whether either is switched off, to lay themselves out — the same
        "baked in at page load, not asked of the server per open" channel
        data-store-reachable above uses. Saving either setting forces a reload
        (staxx_settings_save()'s own $reload list), so this can never go
        stale under an open tab the way data-store-reachable's own comment
        above worries about for the store dropping out mid-visit. */ ?>
     data-shell-enabled="<?= staxx_cfg_bool('SHELL_ENABLED') ? '1' : '0' ?>"
     data-files-enabled="<?= staxx_files_enabled() ? '1' : '0' ?>"
     <?php /* PLAN_176: whether the editor's Proxy and DNS group and its DNS row
        appear. Only the yes/no crosses to the browser, never the address. */ ?>
     data-npm-configured="<?= trim((string)(staxx_cfg()['NPM_URL'] ?? '')) !== '' ? '1' : '0' ?>"
     data-pihole-configured="<?= trim((string)(staxx_cfg()['PIHOLE_URL'] ?? '')) !== '' ? '1' : '0' ?>"
     <?php /* PLAN_165 §5/§6 — rendered here rather than waited for on a
        refresh, for exactly the reason the clash facts below are: refreshState()
        only ever runs after something has been started or stopped, so a fresh
        page load never makes one and the pill and the first-load window would
        never appear at all (measured 2026-09-18). Both values cost little: the
        lookup behind them reads the folder scan this render has already done,
        and the template folder is only read when a stack names a container. */ ?>
     data-unraid-templates="<?= staxx_unraid_templates_movable_count() ?>"
     data-unraid-templates-asked="<?= staxx_unraid_templates_asked() ? '1' : '0' ?>"
     <?php /* PLAN_65/73 — the ports, paths and host listeners already in use,
        handed over once at render so the editor's clash check has facts on the
        very first open. Before this the facts arrived only with a 'rows'
        refresh, which a fresh page load never makes on its own, so a port 443
        clash was invisible until something else redrew the table (2026-09-11). */ ?>
     data-taken="<?= htmlspecialchars(json_encode(staxx_import_taken_facts()), ENT_QUOTES) ?>"
     <? if ($dbImagesTable['ok']): ?>data-db-images="<?= htmlspecialchars(json_encode(['images' => $dbImagesTable['entries']]), ENT_QUOTES) ?>"<? endif; ?>
     data-update-settings="<?= htmlspecialchars(json_encode($updateSettingsForJs), ENT_QUOTES) ?>">

  <!-- Only conditions that need acting on get a banner here. The standing
       "this is alpha" notice is gone: a banner shown on every visit stops
       being read, and takes the top of the page with it.

       Deliberately not Unraid's .notice class. Borrowing a stock class means
       inheriting layout rules we do not control and cannot see change. -->
  <!-- PLAN_97 Phase 4's "cannot reach its data store" banner used to sit
       here. PLAN_103 addendum, Phase 1: that condition (staxx_settings_
       degraded()) now draws card one — the accent-lined, centred card with
       the offer to bring the shelf back — in the grid area instead, where
       staxx_render_rows() has room to say more than one line and offer a
       way out. This slot deliberately stays empty for that condition;
       nothing else changed for the notices below. -->

  <? if ($csrf === ''): ?>
    <!-- Unraid's own CSRF check rejects every POST this page makes once
         csrf_token is missing from var.ini, and it does so silently from
         here — the request just comes back refused. Said outright, because
         nothing else on the page would explain why every button seems to do
         nothing. -->
    <div class="staxx-notice staxx-notice--bad" data-notice-kind="bad" data-notice-sticky="1">
      <i class="fa fa-times-circle" aria-hidden="true"></i>
      <div>
        <strong><?= _('The security token this page needs was not found.') ?></strong>
        <?= _('Every action on this page will be refused until you reload it. If reloading does not help, log in to the webGUI again.') ?>
      </div>
    </div>
  <? endif; ?>

  <? if (!$compose['available']): ?>
    <div class="staxx-notice staxx-notice--bad" data-notice-kind="bad" data-notice-sticky="1">
      <i class="fa fa-times-circle" aria-hidden="true"></i>
      <div>
        <strong><?= _('Compose is not installed.') ?></strong>
        <?= _('Stacks can be written and edited, but nothing can be started until compose is available.') ?>
      </div>
    </div>
  <? elseif (!$dockerRunning): ?>
    <div class="staxx-notice staxx-notice--bad" data-notice-kind="bad" data-notice-sticky="1">
      <i class="fa fa-times-circle" aria-hidden="true"></i>
      <div>
        <strong><?= _('The Docker service is not running.') ?></strong>
        <?= _('Start it under Settings → Docker before running anything here.') ?>
      </div>
    </div>
  <? endif; ?>

  <!-- A warning, not a failure: Docker Hub answering "no more for now" is a
       temporary limit with a clear fix, and it clears itself the moment a
       later check succeeds. Deliberately plain .staxx-notice, without --bad
       — the unmodified class already borders and tints its icon with the
       accent colour, which is what --hint--warn below also uses for "worth
       a look, not broken"; --bad exists precisely to override that to red for
       the two "act now" conditions above, which this is not. -->
  <? // PLAN_112 Phase C — staxx_spend_refusers() reads the ledger's own
     // per-host refusal clock, falling back to the old flat flag for a
     // state file the ledger has not filled in yet. After A0 the ordinary
     // update question costs Docker Hub nothing, so a Hub refusal is
     // evidence that something ELSE spent the allowance — a user's own pull,
     // or another machine on the same address — never that checking was
     // greedy, hence the rewritten wording naming Hub specifically.
     $refusers = staxx_spend_refusers($updateState, time());
     if ($refusers !== []):
  ?>
    <div class="staxx-notice" data-notice-kind="warn" data-notice-sticky="1">
      <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
      <div>
        <? if (in_array('docker.io', $refusers, true)): ?>
        <strong><?= _('Docker Hub has stopped answering questions from this address for now.') ?></strong>
        <?= _('Checking for updates costs nothing, so this is usually caused by images being downloaded — by you, or by anything else on your network sharing this address. Anything StaXX did not get to still shows the answer it gave last time, and it will try again within the hour.') ?>
        <?= _('Signing in to a Docker Hub account in the') ?> <button type="button" id="staxx-open-hub-settings" class="staxx-link-btn"><?= _('settings panel') ?></button> <?= _('gives this address a larger download allowance.') ?>
        <? else: ?>
        <strong><?= htmlspecialchars(implode(' and ', $refusers)) ?> <?= _('stopped answering questions from this server for now.') ?></strong>
        <?= _('Anything it was not asked about still shows the answer it gave last time. The next check will ask again.') ?>
        <? endif; ?>
        <button type="button" id="staxx-open-spend-readout" class="staxx-link-btn"><?= _('See what each registry was asked') ?></button>
      </div>
    </div>
  <? endif; ?>

  <?
  // PLAN_181 Part D — replaces the removed weekly image cleanup (Adrian,
  // 2026-09-25: nothing is removed on a schedule any more; a full image
  // store is instead pointed at the Scan stored images window). Refreshed
  // daily by scripts/update-check storage; staxx_storage_alert_state()
  // never touches Docker itself, so this notice costs nothing on the page
  // whether or not the alert is on.
  //
  // Deliberately excluded from the generic sticky-notice lift a few lines
  // above this one (see stacks.js's stickyBlocks loop and its :not()
  // selector) rather than folded into it: that lift marks every notice
  // `sticky: true`, which the ticker never lets a person dismiss — right
  // for "Docker is not running" (it should keep coming back on its own),
  // wrong here, where Adrian's own build note asks for a dismissal that
  // persists "until the clutter set changes". So this block is picked up
  // by its own small script instead, keyed on data-hash, which is exactly
  // what changes when the clutter does.
  $storageAlert = staxx_storage_alert_state();
  if ($storageAlert['alert']):
    $clutterText = _('Docker\'s image storage has').' '.htmlspecialchars(staxx_images_human_bytes((int)$storageAlert['clutterBytes'])).' '._('of clutter.');
    if ((float)$storageAlert['percent'] >= (float)(staxx_cfg()['STORAGE_ALERT_PERCENT'] ?? 85)) {
      $whyText = _('It is').' '.htmlspecialchars((string)round($storageAlert['percent'])).'% '._('full.');
    } else {
      $whyText = _('Some of it has been unused for').' '.htmlspecialchars((string)$storageAlert['oldestDays']).' '._('days.');
    }
  ?>
    <div class="staxx-notice" data-notice-kind="warn" id="staxx-storage-alert-notice"
         data-hash="<?= htmlspecialchars($storageAlert['hash'], ENT_QUOTES) ?>">
      <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
      <div>
        <strong><?= $clutterText ?></strong>
        <?= $whyText ?>
        <button type="button" id="staxx-storage-alert-review" class="staxx-link-btn"><?= _('Review stored images') ?></button>
      </div>
    </div>
  <? endif; ?>

  <?
  // PLAN_186: somebody set the backup plugin up the old way — naming stacks
  // and/or archives separately, which is what the dialog used to ask for,
  // rather than the whole store it asks for now — is told here rather than
  // only if they happen to open the backup dialog. Ordinary .staxx-notice,
  // collected by the same loop that lifts the Docker Hub notice above
  // (data-notice-kind="warn", no id, no sticky hash): unlike the storage
  // alert just above, it needs no special dismissal — it stops rendering,
  // and so stops appearing, the moment the list covers the store.
  if (staxx_backup_partial_notice()):
    $partialStorePath = htmlspecialchars(staxx_store_root());
    $partialBody = _('The Appdata Backup plugin lists some of StaXX\'s folders but not')
                 . ' <code>' . $partialStorePath . '</code> '
                 . _('as a whole. Add that folder to its list of extra files so your StaXX settings are backed up too.');
  ?>
    <div class="staxx-notice" data-notice-kind="warn">
      <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
      <div>
        <strong><?= _('Your backup is missing part of StaXX.') ?></strong>
        <?= $partialBody ?>
        <button type="button" class="staxx-link-btn" id="staxx-backup-partial-review"><?= _('Check your backup') ?></button>
      </div>
    </div>
  <? endif; ?>

  <?
  // PLAN_260: app folders the Appdata Backup plugin silently skips, from the
  // scan the daily pass saved. data-hash is the list itself, so a dismissal
  // lasts until the list changes, same as the storage alert above; the
  // sticky-notice lift in stacks.js leaves it to its own dismiss handling.
  $skipSaved = staxx_backup_plugin_installed() ? staxx_backup_skips_saved() : null;
  $skipCount = $skipSaved === null ? 0 : count($skipSaved['skips']);
  if ($skipCount > 0):
    $skipKeys = array_map(function ($s) { return $s['container'].'|'.$s['source']; }, $skipSaved['skips']);
    sort($skipKeys);
  ?>
    <div class="staxx-notice" data-notice-kind="warn" id="staxx-backup-skips-notice"
         data-hash="<?= htmlspecialchars(substr(sha1(implode(',', $skipKeys)), 0, 12), ENT_QUOTES) ?>">
      <i class="fa fa-exclamation-triangle" aria-hidden="true"></i>
      <div>
        <strong><?= $skipCount ?> <?= $skipCount === 1 ? _('app folder is left out of your backup.') : _('app folders are left out of your backup.') ?></strong>
        <button type="button" class="staxx-link-btn" id="staxx-backup-skips-review"><?= _('Review') ?></button>
      </div>
    </div>
  <? endif; ?>

  <!-- Said by the page itself rather than by a dialog, for cases with no
       dialog to say it in: an install caught on Unraid's Add Container page
       that StaXX then could not convert, or (Phase F) a container that
       appeared belonging to no stack, offering the same importer the "Import"
       button opens. Filled in by showPageNotice() in stacks.js, which also
       switches the icon/colour and shows or hides the button depending on
       whether this is an error or an offer. -->
  <div class="staxx-notice staxx-notice--bad" id="staxx-page-notice" hidden>
    <i class="fa fa-times-circle" aria-hidden="true"></i>
    <div></div>
    <button type="button" class="staxx-link-btn" id="staxx-page-notice-action" hidden></button>
  </div>

  <!-- A real failure, not a warning: the boot markers this table is about to
       draw come from what staxx_autostart_sync() intended to write, and if
       that write failed they describe a state Unraid's own boot list never
       actually reached. -->
  <? if ($syncError !== ''): ?>
    <div class="staxx-notice staxx-notice--bad" data-notice-kind="bad" data-notice-sticky="1">
      <i class="fa fa-times-circle" aria-hidden="true"></i>
      <div>
        <strong><?= _('The boot-start list could not be updated.') ?></strong>
        <?= htmlspecialchars($syncError) ?>
      </div>
    </div>
  <? endif; ?>

  <!-- ---------------------------------------------------------- stacks -- -->

  <!-- No heading: Unraid's own title bar directly above already names the
       page, so a second "Stacks" under it said the same thing twice. PLAN_139
       put the notice ticker in the space a heading would have held, so the
       bar is plain space-between now rather than forced to --end — the
       ticker takes the left side, the buttons stay in the corner they were
       always in. An id rather than a class for stacks.js to find this row
       by: .staxx-bar alone is not unique once the log panel below (which does
       have a heading) is on screen too. -->
  <div class="staxx-bar" id="staxx-toolbar">
    <!-- Built up by stacks.js (see the notices object) the first time it has
         something to show; empty and hidden until then. role="status" says
         a change here is worth announcing without stealing focus, the same
         reason #staxx-page-notice below never got one — that one already
         moves the page under it with scrollIntoView(). -->
    <div id="staxx-notices" class="staxx-ticker" role="status" aria-live="polite" hidden></div>
    <!-- PLAN_78 — find a stack by typing part of its name, service,
         container or image. Matched against the rows already on the page
         (see findEntries() in stacks.js); nothing here is fetched. The
         dropdown is built and positioned entirely in script. -->
    <div class="staxx-search" id="staxx-search">
      <input type="text" class="staxx-input" id="staxx-find-input" autocomplete="off"
             placeholder="<?= _('Find a stack… (press /)') ?>" aria-label="<?= _('Find a stack') ?>">
      <div class="staxx-search-drop" id="staxx-find-drop" hidden></div>
    </div>
    <div class="staxx-buttons staxx-buttons--inline">
      <!-- PLAN_168 — opens the legend (#staxx-legend, built by script). Icon
           only, ordinary toolbar chrome (same border/background/height as its
           neighbours), so it sits with the buttons rather than reading as a
           stray link. -->
      <button type="button" class="staxx-btn staxx-legend-btn" id="staxx-legend-btn"
              title="<?= _('What the marks mean') ?>" aria-label="<?= _('What the marks mean') ?>">
        <i class="fa fa-th-list" aria-hidden="true"></i>
      </button>
      <!-- PLAN_251 — opens the network map (#staxx-netmap, filled by script). -->
      <button type="button" class="staxx-btn staxx-legend-btn" id="staxx-netmap-btn"
              title="<?= _('Network map') ?>" aria-label="<?= _('Network map') ?>">
        <i class="fa fa-sitemap" aria-hidden="true"></i>
      </button>
      <!-- PLAN_78 — toggles selection mode; the marks it puts on every row
           and folder header, and the bar of verbs directly below this row,
           are both painted entirely by stacks.js. -->
      <button type="button" class="staxx-btn" id="staxx-select-btn">
        <i class="fa fa-check-square-o"></i> <?= _('Select') ?>
      </button>
      <button type="button" class="staxx-btn" id="staxx-settings-btn">
        <i class="fa fa-cog"></i> <?= _('Settings') ?>
      </button>
      <!-- PLAN_173 — one door in for everything that ends in a stack: a
           blank one, one from Apps, an import, a new folder to hold one, or
           a merge of several into one. Routed through the page's own
           #staxx-menu (buildAddMenu() in stacks.js) rather than a menu of
           its own, so it inherits that menu's viewport-safe placement and
           its sticky hover behaviour rather than reimplementing either. -->
      <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-add-btn"
              data-menu="add" data-label="<?= _('Add') ?>"
              aria-haspopup="menu" aria-expanded="false">
        <i class="fa fa-plus"></i> <?= _('Add') ?> <i class="fa fa-caret-down" aria-hidden="true"></i>
      </button>
      <button type="button" class="staxx-btn" id="staxx-check-updates">
        <i class="fa fa-refresh"></i> <?= _('Check for updates') ?>
      </button>
      <button type="button" class="staxx-btn" id="staxx-update-all">
        <i class="fa fa-download"></i> <?= _('Update all') ?>
      </button>
      <!-- Icon and label are repainted by paintPauseButton() from the
           `paused` key the updates poll carries — this is state, not a
           setting, so nothing here has to guess which way it starts. -->
      <button type="button" class="staxx-btn" id="staxx-update-pause">
        <i class="fa fa-pause"></i> <?= _('Pause updates') ?>
      </button>
      <!-- PLAN_244 — the update bubble: hidden until an update runs, painted
           entirely by paintUpdateBubble() in stacks.js; a click opens or
           closes the details window below. -->
      <button type="button" class="staxx-ubub staxx-ubub--out" id="staxx-update-bubble" hidden></button>
    </div>
  </div>

  <!-- PLAN_78 — the bar of verbs for whatever is chosen in selection mode.
       It sits directly under the button row because the button that switches
       the mode on is in that row; at the foot of the list it was a screen or
       more away from the control that produced it. Hidden and empty unless
       selection mode is on with at least one stack chosen, and painted
       entirely by paintSelectBar() in stacks.js. -->
  <div class="staxx-selectbar" id="staxx-select-bar" hidden></div>

  <!-- PLAN_244 — the floating details window for the update queue (PLAN_45).
       Not a <dialog>: the page stays usable while it is open. Hidden until
       the bubble opens it; the whole inside is painted by
       paintUpdateWindow() in stacks.js, since the queue is polled from the
       browser rather than being part of the page's render. -->
  <div class="staxx-uwin staxx-uwin--hide" id="staxx-update-window" role="region"
       aria-label="<?= _('Update progress') ?>" hidden></div>

  <!-- The table is always here, even with nothing in it.
       The browser replaces this table's body in place rather than reloading
       the page, so there has to be a body to replace — a page that swapped the
       whole table for a paragraph when the last stack was deleted would leave
       nothing to put the next one into. "No stacks yet" is a row inside it. -->
  <div class="staxx-table-wrap">
    <div class="staxx-stacks" role="treegrid" aria-label="<?= _('Stacks') ?>">
      <!-- No header row here any more (PLAN_120): the single row of column
           titles sat above the folder rows, which have nothing to do with
           most of those titles. staxx_render_rows() now prints one copy
           inside every folder, directly above that folder's own stacks, and
           one more above the loose stacks below the last folder. -->

      <!-- Rendered by the same function the JSON endpoint calls, so a row that
           arrives without a page load is identical to one that arrived with
           it. See include/StacksTable.php. -->
      <div class="staxx-body" id="staxx-rows" role="rowgroup"><?= staxx_render_rows($rows, $canRun, staxx_store_reachable()) ?></div>
    </div>
  </div>

  <!-- One menu, reused by every row, and attached to the page rather than to a
       table cell. A menu nested inside the scrolling table container would be
       clipped by it the moment it opened. -->
  <div class="staxx-menu" id="staxx-menu" role="menu" hidden>
    <div class="staxx-menu-head" id="staxx-menu-head"></div>
    <div id="staxx-menu-items"></div>
  </div>

  <!-- ---------------------------------------------------------- editor -- -->

  <!-- A <dialog>, not a panel, and deliberately a direct child of the scaffold.
       Two things depend on that placement. It has to sit OUTSIDE
       .staxx-table-wrap, which sets container-type: inline-size and would
       otherwise contain a fixed-position descendant — the same reason the menu
       above is a sibling of the table. And it has to sit INSIDE the scaffold,
       because the --sm-* colour tokens are scoped there; showModal() promotes
       the dialog to the top layer, which changes painting and stacking order
       only, so inheritance still follows the DOM and the tokens survive.

       No <form> wrapper. A form would submit implicitly on Enter in the name
       field, and with method="dialog" that closes the dialog and throws the
       edit away. -->
  <dialog class="staxx-modal" id="staxx-modal" data-tab="configure" aria-labelledby="staxx-modal-title">

    <div class="staxx-modal-head">
      <h3 class="staxx-modal-title" id="staxx-modal-title"><?= _('New stack') ?></h3>

      <!-- "Stack name", not "Folder". It is the directory holding the compose
           file, and calling it a folder made it read as the folder in the
           list — which is a different thing sitting one level above it. That
           one is shown beside it, as context, and is changed with "Move to
           folder". The explaining sentence that used to sit under the input
           was dropped 2026-09-13 (Adrian: not needed any more) — the label
           already says "Stack name" and the folder chip beside it gives the
           context, at every width, not just the phone width the sentence was
           originally written for. -->
      <label class="staxx-modal-name" id="staxx-name-field">
        <span><?= _('Stack name') ?></span>
        <span class="staxx-name-folder" id="staxx-name-folder" hidden></span>
        <input type="text" id="staxx-name" spellcheck="false" <?= $nofill ?>
               placeholder="<?= _('jellyfin') ?>">
        <!-- Empty and hidden except while adopting a folder that has no
             compose file yet: then stacks.js writes the one sentence that
             explains why the name box is locked (the folder itself is the
             thing being repaired). The standing sentence that used to live
             here is gone — see the comment above. -->
        <span class="staxx-name-hint" id="staxx-name-hint" hidden></span>
      </label>

      <div class="staxx-modal-tools">
        <label class="staxx-sanitise" title="<?= _('Hide values marked sensitive, for taking a screenshot') ?>">
          <input type="checkbox" id="staxx-sanitise">
          <span><?= _('Sanitise') ?></span>
        </label>
        <!-- PLAN_74 Part A: one password/passphrase generator in the
             toolbar, not a button on every secret box. A button repeated
             down the form is clutter, and one offered on a box that did not
             want it invites a mistake; a tool belonging to no box cannot
             overwrite anything by existing. Fill writes to whichever box was
             last focused before this opened — script's job, not this
             markup's. Same positioning pattern as .staxx-outlinewrap below:
             the wrapper only places the panel, the panel itself is the
             popup. -->
        <div class="staxx-pwgenwrap">
          <button type="button" class="staxx-btn staxx-pwgenbtn" id="staxx-pwgen-btn" aria-expanded="false"
                  title="<?= _('Make a password or passphrase, then put it in the box you last clicked') ?>">
            <i class="fa fa-key" aria-hidden="true"></i> <?= _('Password') ?>
          </button>
          <div class="staxx-pwgen" id="staxx-pwgen" role="dialog" aria-label="<?= _('Password generator') ?>" hidden>
            <div class="staxx-pwgen-row staxx-pwgen-mode">
              <label>
                <input type="radio" name="staxx-pwgen-mode" id="staxx-pwgen-mode-chars" value="chars">
                <span><?= _('Characters') ?></span>
              </label>
              <label>
                <input type="radio" name="staxx-pwgen-mode" id="staxx-pwgen-mode-words" value="words">
                <span><?= _('Words') ?></span>
              </label>
            </div>
            <div id="staxx-pwgen-chars">
              <label class="staxx-pwgen-row">
                <span><?= _('Length') ?></span>
                <input type="number" id="staxx-pwgen-length" min="8" max="128" step="1">
              </label>
              <label class="staxx-pwgen-row">
                <input type="checkbox" id="staxx-pwgen-upper">
                <span><?= _('Capitals') ?></span>
              </label>
              <label class="staxx-pwgen-row">
                <input type="checkbox" id="staxx-pwgen-digits">
                <span><?= _('Digits') ?></span>
              </label>
              <label class="staxx-pwgen-row">
                <input type="checkbox" id="staxx-pwgen-punct">
                <span><?= _('Punctuation') ?></span>
              </label>
              <div class="staxx-pwgen-hint"><?= _('The dollar sign is left out on purpose — in a compose file it is where Compose starts reading the name of a variable.') ?>
                <a href="https://github.com/quadcom/Staxx/blob/main/docs/guide/passwords-and-hashes.md" target="_blank" rel="noopener"><?= _('Why') ?></a></div>
            </div>
            <div id="staxx-pwgen-words" hidden>
              <label class="staxx-pwgen-row">
                <span><?= _('Words') ?></span>
                <input type="number" id="staxx-pwgen-count" min="3" max="12" step="1">
              </label>
              <label class="staxx-pwgen-row">
                <span><?= _('Joined by') ?></span>
                <input type="text" id="staxx-pwgen-sep" maxlength="3" spellcheck="false" <?= $nofill ?>>
              </label>
              <div class="staxx-pwgen-hint"><?= _('A passphrase survives being read aloud or typed by hand where a random string does not.') ?></div>
            </div>
            <div class="staxx-pwgen-strength" id="staxx-pwgen-strength"></div>
            <div class="staxx-pwgen-row staxx-pwgen-valuerow">
              <input type="text" id="staxx-pwgen-value" spellcheck="false" placeholder="<?= _('Generated, or type your own') ?>" <?= $nofill ?>>
              <button type="button" class="staxx-btn" id="staxx-pwgen-regen" title="<?= _('Generate another') ?>">
                <i class="fa fa-refresh" aria-hidden="true"></i> <?= _('Regenerate') ?>
              </button>
            </div>
            <div class="staxx-pwgen-row staxx-pwgen-actions">
              <button type="button" class="staxx-btn" id="staxx-pwgen-copy"><?= _('Copy') ?></button>
              <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-pwgen-fill"><?= _('Fill') ?></button>
            </div>
            <div class="staxx-pwgen-note" id="staxx-pwgen-note"></div>
            <!-- PLAN_74 Part A piece 4: the password and its hash usually go
                 to two different places — the hash into the container's
                 configuration, the password wherever passwords are kept — so
                 each gets its own Copy and Fill rather than the hash being
                 treated as a step on the way to filling the password box. -->
            <div class="staxx-pwgen-hash" id="staxx-pwgen-hashwrap">
              <div class="staxx-pwgen-hashhead">
                <?= _('Hash') ?>
              </div>
              <div class="staxx-pwgen-hint"><?= _('Some applications want a scrambled version of the password rather than the password itself.') ?></div>
              <label class="staxx-pwgen-row">
                <span><?= _('Format') ?></span>
                <select id="staxx-pwgen-format"></select>
              </label>
              <div class="staxx-pwgen-row staxx-pwgen-actions">
                <button type="button" class="staxx-btn" id="staxx-pwgen-hash-btn"><?= _('Hash') ?></button>
              </div>
              <div class="staxx-pwgen-row staxx-pwgen-valuerow">
                <input type="text" id="staxx-pwgen-hash" readonly spellcheck="false" <?= $nofill ?>>
              </div>
              <div class="staxx-pwgen-row staxx-pwgen-actions">
                <button type="button" class="staxx-btn" id="staxx-pwgen-hash-copy"><?= _('Copy') ?></button>
                <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-pwgen-hash-fill"><?= _('Fill') ?></button>
              </div>
              <div class="staxx-pwgen-note" id="staxx-pwgen-hash-note"></div>
            </div>
          </div>
        </div>
        <!-- PLAN_84 phase 5: the manual trigger for "fill in this stack's
             details", in the same bar as the other whole-file actions so it
             is reachable regardless of where the editor is scrolled. The
             editor's own offer bar (#staxx-scaffold-note) surfaces the same
             flow unasked once a stack's image has settled; this is for
             running it again, or for a stack that never triggered it. -->
        <button type="button" class="staxx-btn" id="staxx-detail-btn"
                title="<?= _('Look up this stack’s icon, links, description and more from the image itself, its catalogue entry and its own page') ?>">
          <i class="fa fa-magic" aria-hidden="true"></i> <?= _('Fill in details') ?>
        </button>
        <!-- Positioning wrapper only, same job as .staxx-sections above the
             Sections button: the panel hangs from this box, not from the
             button itself, so it can sit flush against the button's edge
             regardless of where that button ends up in the flex row. Script
             fills #staxx-outline with rows and toggles hidden. -->
        <div class="staxx-outlinewrap">
          <button type="button" class="staxx-btn staxx-outlinebtn" id="staxx-outline-btn" aria-expanded="false"
                  title="<?= _('Jump to a block or service in the compose file') ?>">
            <i class="fa fa-list-ul" aria-hidden="true"></i> <?= _('Outline') ?>
          </button>
          <div class="staxx-outline" id="staxx-outline" role="menu" hidden></div>
        </div>
        <!-- Split is the one anyone wants on a desktop, and meaningless on a
             phone: two panes of twenty characters each are worse than either
             one alone. So its button is hidden below 45rem and the editor
             opens on Form there instead. Hidden rather than removed, because
             which it is depends on the window and can change under you. -->
        <div class="staxx-views" role="group" aria-label="<?= _('View') ?>">
          <button type="button" class="staxx-viewbtn" data-view="form"  aria-pressed="false"><?= _('Form') ?></button>
          <button type="button" class="staxx-viewbtn staxx-viewbtn--split" data-view="split" aria-pressed="true"><?= _('Split') ?></button>
          <button type="button" class="staxx-viewbtn" data-view="yaml"  aria-pressed="false"><?= _('Compose') ?></button>
        </div>
        <!-- PLAN_255 A: phones only (CSS hides it above 990px). The four tool
             buttons hide there and this menu clicks the real ones, so the
             panels they open keep working untouched. -->
        <button type="button" class="staxx-btn staxx-moretools-btn" id="staxx-moretools-btn"
                aria-haspopup="menu" aria-expanded="false"
                aria-label="<?= _('More tools') ?>" title="<?= _('More tools') ?>">
          <i class="fa fa-ellipsis-h" aria-hidden="true"></i>
        </button>
        <div class="staxx-moretools" id="staxx-moretools" role="menu" hidden>
          <button type="button" class="staxx-moretools-item" role="menuitemcheckbox" aria-checked="false" data-target="staxx-sanitise">
            <i class="fa fa-eye-slash" aria-hidden="true"></i> <span><?= _('Sanitise') ?></span>
            <i class="fa fa-check staxx-moretools-tick" aria-hidden="true"></i>
          </button>
          <button type="button" class="staxx-moretools-item" role="menuitem" data-target="staxx-pwgen-btn">
            <i class="fa fa-key" aria-hidden="true"></i> <span><?= _('Password') ?></span>
          </button>
          <button type="button" class="staxx-moretools-item" role="menuitem" data-target="staxx-detail-btn">
            <i class="fa fa-magic" aria-hidden="true"></i> <span><?= _('Fill in details') ?></span>
          </button>
          <button type="button" class="staxx-moretools-item" role="menuitem" data-target="staxx-outline-btn">
            <i class="fa fa-list-ul" aria-hidden="true"></i> <span><?= _('Outline') ?></span>
          </button>
        </div>
        <button type="button" class="staxx-btn" id="staxx-modal-close">
          <i class="fa fa-times"></i> <?= _('Close') ?>
        </button>
      </div>
    </div>

    <!-- PLAN_44 C1. Configure is the form/split/compose editing everything
         above already did; Manage (PLAN_44 Part D) is a live console for a
         running or stopped container — a shell, a log and a file browser —
         built by a separate agent into #staxx-modal-manage below. Which one
         shows is the .staxx-modal's own data-tab attribute, read by the
         stylesheet (see the ~2454 comment there for the one trap it has to
         dodge) and set by stacks.js's setTab(). Copies .staxx-tabstrip/
         .staxx-tab wholesale from the file-tab strip further down rather than
         .staxx-ca-tab, so the dialog is internally consistent with the one
         tab strip it already had.

         History (PLAN_68 Part A piece 3) is a third peer here rather than a
         control tucked inside Configure, because it is a property of the
         file being edited, not of whatever the editor happens to be showing
         right now — burying it behind Configure's own controls would hide it
         exactly when somebody has clicked away from the file that has a
         history. It is disabled (native `disabled`, not a class — see
         .staxx-tab:disabled in the stylesheet) whenever Sanitise is on: an
         old version holds the real, unhidden values, and showing it would
         defeat Sanitise outright.

         Versions (PLAN_82 Part 2 step 2) is a fourth peer, for the same
         reason — which build of an image has actually run. Unlike History it
         is never disabled under Sanitise: an image name and a version are
         not values the author wrote, and are not hidden by it. -->
    <div class="staxx-tabstrip staxx-modal-tabstrip" role="tablist" aria-label="<?= _('Editor section') ?>">
      <button type="button" class="staxx-tab" id="staxx-tab-configure" role="tab"
              aria-selected="true" data-tab="configure"><?= _('Configure') ?></button>
      <button type="button" class="staxx-tab" id="staxx-tab-manage" role="tab"
              aria-selected="false" data-tab="manage"><?= _('Manage') ?></button>
      <button type="button" class="staxx-tab" id="staxx-tab-history" role="tab"
              aria-selected="false" data-tab="history"><?= _('History') ?></button>
      <button type="button" class="staxx-tab" id="staxx-tab-versions" role="tab"
              aria-selected="false" data-tab="versions"><?= _('Versions') ?></button>
    </div>

    <div class="staxx-notice staxx-modal-banner" id="staxx-sanitise-note" hidden>
      <i class="fa fa-eye-slash" aria-hidden="true"></i>
      <div>
        <strong><?= _('Sanitised for screenshots.') ?></strong>
        <?= _('Values marked sensitive are hidden and nothing can be changed. Turn Sanitise off to make edits. The real values are still in the page — this hides them from a picture, not from anyone with access to this browser.') ?>
      </div>
    </div>

    <!-- An install caught on Unraid's own Add Container page opens the editor
         with the app already converted, which is a surprising thing to be
         looking at with no explanation of how it got there. Filled in and
         shown by the handoff hook in stacks.js; plain .staxx-notice, not
         --bad, because nothing is wrong. -->
    <div class="staxx-notice staxx-modal-banner" id="staxx-install-note" hidden>
      <i class="fa fa-download" aria-hidden="true"></i>
      <div></div>
      <!-- PLAN_63 section 16: the way out of a caught install. Filled in and
           shown/hidden by caOpenConverted() in stacks.js — only when the
           handoff behind this had an original Unraid request AND the
           temp file it points at is still there for Unraid to read. -->
      <a href="#" class="staxx-link-btn" id="staxx-install-note-escape" hidden><?= _('Let Unraid install this instead') ?></a>
    </div>

    <div class="staxx-modal-body" data-view="split">

      <div class="staxx-pane staxx-pane--form">
        <!-- PLAN_145 round 2, Part A: below 96rem of dialog width the header's
             Form/Split/Compose group is hidden (three buttons made the tab
             strip jump height against Manage) and this one toggle takes its
             place, styled like the autostart switch. Two copies exist — this
             one and the matching one at the top of .staxx-pane--yaml below —
             so it is at the top of whichever pane is actually showing, rather
             than one node being moved between panes at render time. Neither
             pane is itself the scroller (#staxx-form and the compose textarea
             scroll on their own), so this row stays put at the top rather
             than scrolling away with the content. Shown/hidden and kept in
             sync with the current view by stacks.js's syncViewRow(); see
             .staxx-viewrow in the stylesheet for the width it hides below. -->
        <div class="staxx-viewrow" hidden>
          <label class="staxx-switch"><input type="checkbox" role="switch" class="staxx-viewswitch">
            <span class="staxx-switch-track" aria-hidden="true"></span>
            <span class="staxx-switch-text"><?= _('Show the compose file') ?></span></label>
        </div>
        <!-- Why the form is locked, shown only while a companion file's tab is
             open. It sits above #staxx-form rather than inside it because
             reparse() replaces that element's contents wholesale, and it would
             go with them. Script fills in the filename. -->
        <p class="staxx-refnote" id="staxx-refnote" hidden></p>
        <div class="staxx-form" id="staxx-form">
          <!-- Replaced by the real form as soon as the file is parsed, so it is
               only ever seen for an instant — but this pane is on screen from
               the moment the editor opens, so that instant is visible. -->
          <p class="staxx-form-empty">
            <?= _('Reading the compose file…') ?>
          </p>
        </div>
      </div>

      <!-- PLAN_145 round 3, Part B: the drag handle between the two panes in
           Split view. Only shown there — CSS hides it in Form/Compose and in
           the band below 96rem where Split does not exist at all — and only
           moves the form pane's width; the compose pane always takes what is
           left. stacks.js's initSplitter() drives it and applySplit() sets
           --staxx-split, the custom property the split grid's first track
           reads (see .staxx-modal-body in the stylesheet). -->
      <div class="staxx-splitter" id="staxx-splitter" role="separator" aria-orientation="vertical"
           title="<?= _('Drag to resize. Double-click to reset.') ?>"></div>

      <div class="staxx-pane staxx-pane--yaml">
        <!-- PLAN_145 round 2, Part A: the second copy of the toggle above —
             see the comment on the first one, in .staxx-pane--form, for why
             there are two. -->
        <div class="staxx-viewrow" hidden>
          <label class="staxx-switch"><input type="checkbox" role="switch" class="staxx-viewswitch">
            <span class="staxx-switch-track" aria-hidden="true"></span>
            <span class="staxx-switch-text"><?= _('Show the compose file') ?></span></label>
        </div>
        <!-- Always visible now, not only when there is more than one tab —
             it also carries the New file and Add a file controls, and
             hiding the strip would hide those with it. #staxx-tabs is filled
             by script (renderTabs() in stacks.js) with one entry per file in
             the stack's own folder; the compose file's own tab is pinned
             first and cannot be closed — everything else in the folder
             follows it alphabetically.

             PLAN_172: New file/Add a file sit at the LEFT of the strip,
             before #staxx-tabs, as plain siblings rather than inside it —
             renderTabs() rewrites #staxx-tabs wholesale on every file-list
             change, so anything reparented into it is destroyed on the next
             redraw. Each file tab draws its own chevron now (see
             renderTabs()); the one chevron that used to sit here beside the
             first tab, acting on whichever file was open, is gone. -->
        <div class="staxx-tabstrip">
          <div class="staxx-filebtns">
            <button type="button" class="staxx-filebtn" id="staxx-file-new"
                    title="<?= _('Add a new, empty file to this stack') ?>"
                    aria-label="<?= _('New file') ?>">
              <i class="fa fa-plus" aria-hidden="true"></i>
            </button>
            <button type="button" class="staxx-filebtn" id="staxx-file-add"
                    title="<?= _('Upload a file from this computer') ?>"
                    aria-label="<?= _('Upload a file from this computer') ?>">
              <i class="fa fa-upload" aria-hidden="true"></i>
            </button>
          </div>
          <div class="staxx-tabs" id="staxx-tabs" role="tablist" aria-label="<?= _('Files in this stack') ?>"></div>
          <!-- Never shown itself. Both buttons above click it open, and so
               does Replace… on the binary panel further down — for that one
               it is switched to single-file for the one pick, because a
               replacement keeps the name already on the tab regardless of
               what the chosen file is called (see stacks.js). -->
          <input type="file" id="staxx-file-input" multiple hidden>
        </div>
        <!-- The file menu (Rename / Delete / Download) for whichever tab's
             own chevron last opened it — not necessarily the open tab. Not
             #staxx-menu — that one lives outside this dialog, and a
             <dialog> opened with showModal() paints in the top layer above
             anything outside it. A plain sibling of the strip rather than
             nested inside it, because the strip scrolls sideways and script
             positions this in pixels against whichever chevron opened it —
             see openTabmenu() in stacks.js. -->
        <div class="staxx-tabmenu" id="staxx-tabmenu" role="menu" hidden></div>
        <!-- Hidden until script opens it (Ctrl+F inside the compose pane).
             Unhiding it, running the search itself, and painting the
             .staxx-hit boxes into #staxx-yamlmarks below are all
             script's job — this is markup only. The replace row is a second
             line inside the same bar (see .staxx-find-replace in the
             stylesheet), shown only when replace, not plain find, is open. -->
        <div class="staxx-find" id="staxx-find" hidden>
          <label class="staxx-sr" for="staxx-find-what"><?= _('Find in compose file') ?></label>
          <input type="text" id="staxx-find-what" class="staxx-find-input"
                 spellcheck="false" <?= $nofill ?>
                 placeholder="<?= _('find in this file') ?>">
          <span class="staxx-find-count" id="staxx-find-count"></span>
          <button type="button" class="staxx-chevron" id="staxx-find-prev"
                  title="<?= _('Previous match') ?>" aria-label="<?= _('Previous match') ?>">
            <i class="fa fa-chevron-up"></i>
          </button>
          <button type="button" class="staxx-chevron" id="staxx-find-next"
                  title="<?= _('Next match') ?>" aria-label="<?= _('Next match') ?>">
            <i class="fa fa-chevron-down"></i>
          </button>
          <label class="staxx-sanitise">
            <input type="checkbox" id="staxx-find-case">
            <span><?= _('Match case') ?></span>
          </label>
          <label class="staxx-sanitise">
            <input type="checkbox" id="staxx-find-regex">
            <span><?= _('Regex') ?></span>
          </label>
          <button type="button" class="staxx-chevron" id="staxx-find-close"
                  title="<?= _('Close find') ?>" aria-label="<?= _('Close find') ?>">
            <i class="fa fa-times"></i>
          </button>

          <div class="staxx-find-replace" id="staxx-find-replacerow" hidden>
            <label class="staxx-sr" for="staxx-find-with"><?= _('Replace with') ?></label>
            <input type="text" id="staxx-find-with" class="staxx-find-input"
                   spellcheck="false" <?= $nofill ?>
                   placeholder="<?= _('replace with') ?>">
            <button type="button" class="staxx-btn" id="staxx-find-one"><?= _('Replace') ?></button>
            <button type="button" class="staxx-btn" id="staxx-find-all"><?= _('Replace all') ?></button>
          </div>
        </div>
        <!-- The highlight bands are painted as absolutely positioned divs
             behind a transparent-background textarea, so the wrapper carries
             the colour. It works without mirroring the text because the box
             never wraps (wrap="off", white-space: pre) and the line height is
             fixed, which puts line N at exactly (N-1) x lineHeight. -->
        <!-- PLAN_117 step 3 — what Tidy did, said where it can be seen rather
             than only on the muted status line below the pane (which a
             refusal used to reach with nothing else on screen to explain
             it). Empty and hidden until script has something to say;
             script fills it with an ordinary .staxx-notice. -->
        <div class="staxx-yaml-notice" id="staxx-yaml-notice" hidden></div>
        <div class="staxx-yamlwrap" id="staxx-yamlwrap">
          <!-- The gutter is painted OVER the textarea, not beside it. A
               textarea scrolls its own padding away horizontally, so a long
               line would otherwise slide out from under the numbers; an opaque
               gutter on top is what hides it, which is what every code editor
               does. aria-hidden because line numbers read aloud are noise. -->
          <!-- Second inner div holds one dot per flagged line (script sets its
               own top offset in pixels and a title with the message), kept as
               a sibling after the numbers div because script reaches that one
               as firstElementChild. -->
          <div class="staxx-yamlnums" id="staxx-yamlnums" aria-hidden="true"><div></div><div class="staxx-yamldots"></div></div>
          <div class="staxx-yamlmarks" id="staxx-yamlmarks" aria-hidden="true"></div>
          <!-- Syntax colour, same trick again: a coloured copy of the text
               behind a textarea whose own text is made transparent. Marks,
               then ink, then the textarea last — in that order — so the
               textarea's selection highlight paints over the ink, and the
               gutter (z-index: 2) stays over both. aria-hidden for the same
               reason as the gutter: it is a decorative duplicate, not content. -->
          <div class="staxx-yamlink" id="staxx-yamlink" aria-hidden="true"><div></div></div>
          <textarea class="staxx-yaml" id="staxx-yaml" wrap="off" spellcheck="false"
                    autocomplete="off" autocapitalize="off" autocorrect="off"
                    aria-label="<?= _('Compose file') ?>"
                    placeholder="services:&#10;  example:&#10;    image: alpine:3.20&#10;    command: [&quot;sleep&quot;, &quot;infinity&quot;]"></textarea>
          <!-- Key-suggestion list. Script fills it with rows and positions it
               with inline left/top in pixels, following the caret; hidden
               until there is something to suggest. -->
          <div class="staxx-suggest" id="staxx-suggest" role="listbox" hidden></div>
          <!-- Hover panel explaining the compose key under the pointer.
               pointer-events: none in the stylesheet, so it can never sit
               between the pointer and the text that spawned it. -->
          <div class="staxx-keyhelp" id="staxx-keyhelp" role="tooltip" hidden></div>
          <!-- Shown instead of the textarea for a companion file that is not
               text — a certificate or a key, most often, which is the whole
               reason a binary file is accepted here at all. It covers the
               box rather than replacing it, so nothing about the editor's
               own layout has to change; script shows and hides it in
               openFile() and loadCompanion() (stacks.js). -->
          <div class="staxx-binfile" id="staxx-binfile" hidden>
            <div class="staxx-binfile-name" id="staxx-binfile-name"></div>
            <div class="staxx-binfile-meta" id="staxx-binfile-meta"></div>
            <div class="staxx-buttons staxx-buttons--inline">
              <button type="button" class="staxx-btn" id="staxx-binfile-get"><?= _('Download') ?></button>
              <button type="button" class="staxx-btn" id="staxx-binfile-put"><?= _('Replace…') ?></button>
            </div>
          </div>
        </div>
        <div class="staxx-yamlstatus" id="staxx-yaml-status" role="status" aria-live="polite"></div>
      </div>

    </div>

    <!-- Empty on purpose. The other PLAN_44 agent's manage.js fills this in
         via window.StaxxManage.create({ host: this element, ... }) the first
         time the Manage tab is opened — see ensureManage()/mountManageFor-
         CurrentStack() in stacks.js. Shown only while data-tab="manage" on
         the dialog above; .staxx-modal-body stays in the DOM meanwhile
         rather than being hidden and re-shown, which is what the width-clamp
         comment at staxx.css:~2454 has to work around. -->
    <div class="staxx-modal-manage" id="staxx-modal-manage"></div>

    <!-- Empty on purpose, same reasoning as #staxx-modal-manage above:
         stacks.js fills this the first time the History tab is opened and
         owns everything inside it — the list of previous versions, the
         read-only version view, the Restore button, and (while Sanitise is
         on) the "not available" notice in its place. Built on demand rather
         than with the dialog, because most people never open this tab.
         Shown only while data-tab="history" on the dialog above. -->
    <div class="staxx-modal-history" id="staxx-modal-history"></div>

    <!-- Empty on purpose, same reasoning as #staxx-modal-history above:
         stacks.js fills this the first time the Versions tab is opened — the
         service list, each one's recorded versions, and "Put this back".
         Shown only while data-tab="versions" on the dialog above. Left
         enabled under Sanitise, unlike History's own tab button just above —
         see the tab strip comment further up for why. -->
    <div class="staxx-modal-versions" id="staxx-modal-versions"></div>

    <div class="staxx-modal-foot">
      <div class="staxx-error" id="staxx-error" hidden></div>

      <!-- A button, not a paragraph: naming the file that is not there is
           only half the point — clicking it creates that file, which is why
           this is stacks.js's updateMissing()/createMissingFile(), not a
           second one-shot "paste bar" as PLAN_13 first sketched it. -->
      <button type="button" class="staxx-missing" id="staxx-missing" hidden></button>

      <!-- PLAN_83/PLAN_84: one bar for both "this stack has no StaXX
           presentation fields at all" and "a settled image was just looked
           up quietly in the background" — see stacks.js's
           updateScaffoldNote(). Clicking it opens whichever flow applies
           (placeholders, or the "fill in details" chooser); nothing is
           written until that flow finishes. #staxx-scaffold-dismiss is only
           ever shown alongside it for the background-lookup case — "Not
           now": it hides the bar without discarding what was found, so
           pressing the manual button afterwards does not pay for the lookup
           twice. Never shown for a brand-new stack, which is scaffolded
           automatically before this pane is painted. -->
      <!-- PLAN_145 Part 2: below desktop width, this bar and every author's-
           example field note fold into one line here instead — built and
           torn down by stacks.js's syncNoteStrip(), never written to by
           PHP. Hidden by default; nothing shows in it above desktop width. -->
      <div class="staxx-notestrip" id="staxx-notestrip" hidden></div>

      <!-- The bar and its "Not now" cross share one row: as plain siblings in
           this block-flow footer the cross landed on a line of its own, which
           read as an empty notice band with a close button and nothing in it
           (2026-09-18). The row is empty markup whenever both are hidden, so
           it costs no height then. -->
      <div class="staxx-noterow">
        <button type="button" class="staxx-missing" id="staxx-scaffold-note" hidden></button>
        <button type="button" class="staxx-scaffold-dismiss" id="staxx-scaffold-dismiss"
                title="<?= _('Not now') ?>" hidden>&times;</button>
      </div>

      <!-- Same shape and job as #staxx-missing above, but for a volume's
           HOST side rather than a file inside the stack: clicking it asks the
           server to create the folder(s) checkHostPaths() found nothing at,
           rather than leaving Docker to make them at 99:100-unfriendly
           root:root 755 on first start. See stacks.js's updateMissingPaths(). -->
      <button type="button" class="staxx-missing staxx-missing--paths" id="staxx-makepaths" hidden></button>

      <!-- Same warning colour and weight as #staxx-makepaths above, but a
           paragraph, not a button: a folder found already full of data while
           creating a new stack is something to check by eye, not something
           this plugin can safely act on for you. See stacks.js's
           updateInUsePaths(). -->
      <p class="staxx-missing staxx-missing--inuse" id="staxx-inusepaths" hidden></p>

      <!-- A button, not a paragraph: it says which field is empty AND takes
           you to it, which is the whole reason it is worth showing. -->
      <button type="button" class="staxx-required" id="staxx-required-note" hidden></button>

      <div class="staxx-modal-actions">
        <!-- The standing sentence that used to open this paragraph — "Saved
             exactly as written…" — was dropped 2026-09-13 at Adrian's
             request: it only restated rule 1 from CLAUDE.md, already
             promised in the readme, and did not need a line of footer on
             every single open. The paragraph stays, because the flash-drive
             warning below is a live caution, not a promise, and still needs
             somewhere to render — it is usually empty. -->
        <p class="staxx-hint staxx-modal-note">
          <? if (strpos($root, '/boot/') === 0): ?>
            <span class="staxx-hint--warn">
              <i class="fa fa-exclamation-triangle"></i>
              <?= _('Stacks are currently stored on the USB flash drive. A volume written as a relative path — <code>./data:/config</code> — would put container data on the flash drive, which is small, slow, and wears out. Use a full path such as <code>/mnt/user/appdata/name:/config</code> instead.') ?>
            </span>
          <? endif; ?>
        </p>

        <div class="staxx-buttons staxx-buttons--inline">
          <!-- Covers adding and removing an entry, and nothing else. Typing
               already has the browser's own undo inside each box and inside
               the compose pane; a second stack competing with that one would
               be worse than none. -->
          <button type="button" class="staxx-btn" id="staxx-undo" disabled><?= _('Undo') ?></button>
          <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-save"><?= _('Save') ?></button>
          <button type="button" class="staxx-btn" id="staxx-save-start" <?= $canRun ? '' : 'disabled' ?>><?= _('Save and start') ?></button>
        </div>
      </div>
    </div>

  </dialog>

  <!-- ------------------------------------------------------ merge wizard --

       PLAN_155 — merging stacks: the rebuild. Built to the editor dialog's
       own measurements — .staxx-modal already carries the width/height
       rules and the 990px full-screen step (see staxx.css's own comment on
       why that threshold is written in pixels), so this reuses them rather
       than inventing a second set; only the internal three-band layout
       (head, panes, foot) is its own. Everything inside is built and torn
       down by stacks.js — there is nothing here for PHP to render per
       stack, because the whole point is to compare two or more files
       nobody has picked yet.

       Six steps now share one dialog: a merge no longer folds one stack
       into a host, it writes a brand new third stack from two or more
       sources. Exactly one of the six panes below is ever unhidden — step 6
       is the confirm screen: the stack editor's own form and YAML view of
       the merged file, side by side with what pressing Merge will do. -->
  <dialog class="staxx-modal staxx-merge-modal" id="staxx-merge-modal" aria-labelledby="staxx-merge-title">

    <div class="staxx-modal-head staxx-merge-head">
      <h3 class="staxx-modal-title" id="staxx-merge-title"><?= _('Merge Stacks') ?></h3>
      <div class="staxx-merge-steps" id="staxx-merge-steps" role="list" aria-label="<?= _('Merge steps') ?>"></div>
      <!-- The picked tally used to sit under the last row of tiles, where a long
           stack list hid it below the fold; it lives in the head instead so it is
           in view the whole time you are picking (Adrian, 2026-09-18). -->
      <p class="staxx-merge-picked" id="staxx-merge-picked" aria-live="polite" hidden></p>
    </div>

    <div class="staxx-merge-panes" id="staxx-merge-panes">
      <div class="staxx-merge-step1" id="staxx-merge-step1" hidden>
        <input type="search" class="staxx-merge-search-input" id="staxx-merge-search-input"
               placeholder="<?= _('Search stacks…') ?>">
        <div class="staxx-merge-step1-tiles" id="staxx-merge-step1-tiles"></div>
      </div>
      <div class="staxx-merge-step2" id="staxx-merge-step2" hidden></div>
      <div class="staxx-merge-step3" id="staxx-merge-step3" hidden></div>
      <div class="staxx-merge-step4" id="staxx-merge-step4" hidden></div>
      <div class="staxx-merge-step5" id="staxx-merge-step5" hidden></div>
      <div class="staxx-merge-step6" id="staxx-merge-step6" hidden></div>
    </div>

    <div class="staxx-modal-foot staxx-merge-foot">
      <div class="staxx-error" id="staxx-merge-error" hidden></div>
      <div class="staxx-modal-actions">
        <button type="button" class="staxx-btn" id="staxx-merge-cancel"><?= _('Cancel') ?></button>
        <div class="staxx-merge-foot-right">
          <button type="button" class="staxx-btn" id="staxx-merge-back"><?= _('Back') ?></button>
          <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-merge-next"><?= _('Next') ?></button>
        </div>
      </div>
    </div>

  </dialog>

  <!-- ---------------------------------------------------------- picker -- -->

  <!-- A second <dialog>, opened with showModal() while the editor is already
       open. Dialogs stack in the top layer in the order they were opened, so
       this one paints above the editor and takes the focus trap with it — none
       of which would be true of a panel positioned by hand.

       It sits outside the editor dialog on purpose. Nested inside, closing the
       editor with Escape would take the picker with it while the picker still
       held focus, and the browser's own focus restore would have nowhere to go. -->
  <dialog class="staxx-picker" id="staxx-picker" aria-labelledby="staxx-picker-title">

    <div class="staxx-picker-head">
      <h3 class="staxx-picker-title" id="staxx-picker-title"><?= _('Choose a folder') ?></h3>
      <p class="staxx-picker-hint">
        <?= _('Open a folder to look inside it, then choose "Choose this folder" to put its path in the box you came from — nothing is saved or moved until you confirm there. You can also type a path straight into the box above.') ?>
      </p>
    </div>

    <div class="staxx-picker-where">
      <code id="staxx-picker-here">/mnt</code>
    </div>

    <div class="staxx-picker-list" id="staxx-picker-list"></div>

    <!-- Made here rather than left to Docker. A bind mount whose host folder
         does not exist yet is created at first start as root:root 755, which a
         container running as 99:100 then cannot write to. This one copies the
         owner and permissions of the folder it goes into. -->
    <div class="staxx-picker-new">
      <label class="staxx-sr" for="staxx-picker-newname"><?= _('New folder name') ?></label>
      <input type="text" id="staxx-picker-newname" maxlength="63"
             spellcheck="false" <?= $nofill ?>
             placeholder="<?= _('name a new folder to create here') ?>">
      <button type="button" class="staxx-btn" id="staxx-picker-make"><?= _('Create') ?></button>
    </div>

    <div class="staxx-picker-foot">
      <p class="staxx-picker-msg" id="staxx-picker-msg" role="status" aria-live="polite"></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-picker-cancel"><?= _('Cancel') ?></button>
        <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-picker-use"><?= _('Choose this folder') ?></button>
      </div>
    </div>

  </dialog>

  <!-- ------------------------------------------------------- timezone -- -->

  <!-- The third dialog, opened from the button beside a TZ variable. Dialogs
       stack in the top layer in the order they open, which is what lets this
       sit over the editor the same way the folder picker does.

       EQUIRECTANGULAR, and that is the whole trick. With this viewBox, x IS
       longitude and y is minus latitude — so 15 degrees of x is exactly one
       hour, and a time band is a plain rectangle. There is no projection
       maths anywhere in the JavaScript because the coordinate system already
       is the answer.

       The coastlines are deliberately coarse: at this size one degree is
       about two pixels, so detail would be invisible and only make the file
       bigger. Drawn here rather than borrowed, so there is no third-party
       asset with its own licence riding along into an upstream pull request.
       Cropped at 60 degrees south — Antarctica holds a handful of research
       stations, which the search below still finds by name. -->
  <dialog class="staxx-tz" id="staxx-tz" aria-labelledby="staxx-tz-title">

    <div class="staxx-tz-head">
      <h3 class="staxx-tz-title" id="staxx-tz-title"><?= _('Choose a timezone') ?></h3>
      <p class="staxx-tz-hint">
        <?= _('Click a band to see the places in it, or just type a name. The map shows standard time, so a country stays in the same band all year round.') ?>
      </p>
    </div>

    <div class="staxx-tz-map">
      <svg viewBox="-180 -85 360 145" preserveAspectRatio="xMidYMid meet"
           role="img" aria-label="<?= _('World map divided into hourly time bands') ?>">

        <g class="staxx-tz-land">
          <!-- North America -->
          <path d="M -168,-65 -166,-68 -157,-71 -141,-70 -128,-70 -115,-69 -101,-69 -95,-72
                     -85,-70 -80,-73 -72,-73 -65,-62 -56,-52 -53,-48 -59,-46 -60,-44 -65,-43
                     -67,-45 -70,-42
                     -74,-40 -76,-37 -81,-32 -80,-27 -80,-25 -84,-30 -89,-29 -94,-29 -97,-26
                     -97,-20 -92,-18 -88,-21 -87,-17 -83,-15 -84,-10 -79,-9 -77,-8 -82,-8
                     -87,-13 -92,-15 -96,-16 -105,-20 -110,-24 -114,-28 -117,-32 -120,-34
                     -122,-37 -124,-42 -124,-48 -128,-52 -132,-56 -136,-59 -140,-60 -146,-60
                     -152,-58 -158,-56 -162,-60 -165,-62 Z"/>
          <!-- Greenland -->
          <path d="M -45,-60 -53,-64 -56,-71 -59,-76 -50,-82 -32,-83 -21,-80 -20,-74 -26,-70
                     -38,-66 -43,-60 Z"/>
          <!-- South America -->
          <path d="M -81,0 -80,6 -77.5,14 -71,18 -70,23 -72,30 -73,37 -74,42 -75,48 -72,52
                     -69,55 -66,55 -65,52 -68,48 -64,42 -62,39 -57,35 -53,33 -48,26 -42,23
                     -39,16 -35,8 -38,5 -44,2 -50,0 -52,-4 -60,-8 -64,-10 -72,-12 -77,-8
                     -79,-2 Z"/>
          <!-- Africa -->
          <path d="M -17,-15 -17,-21 -13,-28 -10,-32 -6,-36 3,-37 10,-37 20,-32 25,-32 32,-31
                     34,-28 37,-22 39,-15 43,-12 51,-12 48,-5 41,1 40,10 35,20 32,26 28,33
                     20,35 18,34 15,27 12,18 9,1 2,-4 -5,-5 -8,-4 -13,-8 Z"/>
          <!-- Eurasia -->
          <path d="M -9.5,-37 -9.5,-43 -1,-44 -2,-48 2,-51 5,-53 8,-54 8,-57 11,-58 13,-55 19,-55
                     24,-58 24,-60 21,-63 17,-66 22,-70 28,-71 33,-70 45,-68 60,-71 70,-73
                     80,-74 95,-77 105,-78 113,-74 125,-73 135,-72 145,-70 155,-71 165,-70
                     180,-68 180,-64 170,-61 163,-58 158,-53 155,-49 143,-45 135,-44 131,-43
                     129,-39 126,-37 122,-39 119,-39 122,-31 121,-28 117,-24 114,-22 110,-21
                     108,-15 109,-11 105,-9 100,-6 98,-8 95,-16 94,-20 90,-22 88,-22 81,-16
                     80,-10 77,-8 73,-15 70,-20 68,-24 61,-25 57,-25 59,-22 55,-17 52,-15
                     45,-13 43,-13 39,-20 35,-28 34,-31 36,-36 31,-38.5 26,-40 23,-36.4
                     21,-39 18,-41 12,-44 4,-43 0,-41 -6,-36 Z"/>
          <!-- Italy, drawn on its own. Carving a boot out of the same ring that
               forms the Mediterranean coast puts Rome in the sea; a separate
               shape overlapping the mainland costs one path and gets it right. -->
          <path d="M 7,-45 9,-46.5 13,-46 18,-40 16,-38.5 13,-41 10,-43 Z"/>
          <!-- Australia -->
          <path d="M 113,22 114,26 115,32 118,35 123,34 129,32 134,33 137,35 140,38 146,39
                     150,37 153,31 153,25 148,20 146,19 142,11 137,12 136,15 131,12 129,15
                     125,14 122,17 117,20 Z"/>
          <!-- New Zealand -->
          <path d="M 173,35 175,37 178,38 178,40 176,41 172,43 170,46 167,46 170,43 172,40
                     174,38 172,34 Z"/>
          <!-- Japan -->
          <path d="M 131,-31 130,-33 133,-36 137,-38 139,-40 140,-42 142,-43 145,-44 144,-42
                     142,-40 141,-36 138,-35 136,-34 133,-33 Z"/>
          <!-- Great Britain and Ireland -->
          <path d="M -5,-50 -6,-53 -3,-55 -5,-58 -3,-58 -1,-55 2,-53 1,-51 Z"/>
          <path d="M -10,-52 -10,-55 -6,-55 -6,-52 Z"/>
          <!-- Iceland -->
          <path d="M -24,-64 -22,-66 -15,-66 -14,-64 -19,-63 Z"/>
          <!-- Madagascar -->
          <path d="M 43,12 50,15 50,25 45,25 43,19 Z"/>
          <!-- Sri Lanka -->
          <path d="M 80,-6 82,-7 82,-9 80,-9 Z"/>
          <!-- Sumatra, Java, Borneo, Sulawesi, New Guinea, the Philippines -->
          <path d="M 95,-6 99,-4 104,2 106,6 102,5 97,-2 Z"/>
          <path d="M 104.5,5.8 105,8 114.5,9 115,8 110,6 106,5.8 Z"/>
          <path d="M 109,-2 117,-4 119,1 116,4 110,3 Z"/>
          <path d="M 119,-1 125,-1 125,5 121,5 120,2 Z"/>
          <path d="M 131,1 141,3 147,8 143,9 134,5 131,2 Z"/>
          <path d="M 120,-18 122,-14 126,-10 126,-6 122,-7 120,-13 Z"/>
          <!-- Cuba and Hispaniola -->
          <path d="M -84,-22 -77,-21 -74,-20 -80,-23 Z"/>
          <path d="M -74,-19 -68,-19 -68,-18 -74,-18 Z"/>
        </g>

        <!-- Filled by the JavaScript: 24 rects with a data-offset each. Written
             by a loop rather than by hand, because that is what a loop is for. -->
        <g id="staxx-tz-bands"></g>
      </svg>

      <p class="staxx-tz-caption" id="staxx-tz-caption"></p>
    </div>

    <!-- The five zones that sit WEST of the date line but keep an eastern
         offset. There is no honest place to draw them on a map laid out by
         longitude, so they are named instead. -->
    <div class="staxx-tz-chips" id="staxx-tz-chips"></div>

    <div class="staxx-tz-find">
      <label class="staxx-sr" for="staxx-tz-search"><?= _('Search timezones') ?></label>
      <input type="text" id="staxx-tz-search" spellcheck="false" <?= $nofill ?>
             placeholder="<?= _('or search every zone — try “tokyo” or “st john”') ?>">
    </div>

    <div class="staxx-tz-list" id="staxx-tz-list"></div>

    <div class="staxx-tz-foot">
      <p class="staxx-tz-msg" id="staxx-tz-msg" role="status" aria-live="polite"></p>
      <button type="button" class="staxx-btn" id="staxx-tz-cancel"><?= _('Cancel') ?></button>
    </div>

  </dialog>

  <!-- ------------------------------------------------ Community Applications -- -->

  <!-- The fourth dialog, opened from the Apps button beside "Add stack". It
       sits outside the editor for the same reason the picker and timezone
       dialogs do: nested inside the editor, closing this one with Escape
       would take the editor with it while this dialog still held focus, and
       the browser's own focus restore would have nowhere to go.

       Search runs on the server rather than in this page. The catalogue
       behind it is roughly 4,100 apps — about 24 MB of JSON — which is too
       much to hand to the browser and filter locally, so the page only ever
       holds the one page of results it asked for, never the whole thing. -->
  <dialog class="staxx-ca" id="staxx-ca" aria-labelledby="staxx-ca-title">

    <div class="staxx-ca-head">
      <h3 class="staxx-ca-title" id="staxx-ca-title"><?= _('Add an app') ?></h3>
      <p class="staxx-ca-hint">
        <?= _('A Community Applications app arrives with its ports, paths and settings already filled in. A Docker Hub image, or one already on this server, arrives with whatever its own documentation describes — and with just the image when there is nothing to read. Either way it opens in the editor for you to look over before anything is saved.') ?>
      </p>
    </div>

    <!-- Two views of one panel — a curated homepage, or a search's results —
         so only one is ever on screen; typing or picking a category switches
         to Search on its own, but these two buttons are the only way back. -->
    <div class="staxx-ca-tabs">
      <button type="button" class="staxx-ca-tab is-on" id="staxx-ca-tab-home" aria-pressed="true"><?= _('Home') ?></button>
      <button type="button" class="staxx-ca-tab" id="staxx-ca-tab-search" aria-pressed="false"><?= _('Search') ?></button>
    </div>

    <div class="staxx-ca-find">
      <label class="staxx-sr" for="staxx-ca-search"><?= _('Search apps and images') ?></label>
      <!-- No count in the placeholder. The catalogue's size moves — it lost 303
           entries the day Unraid plugins were filtered out of it — and a number
           baked in here is one nobody will remember to update. -->
      <input type="text" id="staxx-ca-search" spellcheck="false" <?= $nofill ?>
             placeholder="<?= _('search apps and images — try “jellyfin”') ?>">
      <select id="staxx-ca-cat">
        <option value=""><?= _('Every category') ?></option>
      </select>
    </div>

    <div class="staxx-ca-list" id="staxx-ca-list"></div>

    <div class="staxx-ca-foot">
      <p class="staxx-ca-msg" id="staxx-ca-msg" role="status" aria-live="polite"></p>
      <button type="button" class="staxx-btn" id="staxx-ca-cancel"><?= _('Cancel') ?></button>
    </div>

  </dialog>

  <!-- -------------------------------------------------- CA app details -- -->

  <!-- The fifth dialog, opened from a card inside the Apps dialog above. It
       sits outside staxx-ca rather than nested in it, for the same reason
       the picker sits outside the editor: nested inside, closing staxx-ca
       with Escape would take this one with it while it still held focus, and
       the browser's own focus restore would have nowhere to go. -->
  <dialog class="staxx-ca-app" id="staxx-ca-app" aria-labelledby="staxx-ca-app-title">

    <div class="staxx-ca-app-head">
      <span class="staxx-ca-app-icon" id="staxx-ca-app-icon"></span>
      <div class="staxx-ca-app-id">
        <h3 class="staxx-ca-app-title" id="staxx-ca-app-title"></h3>
        <p class="staxx-ca-app-by" id="staxx-ca-app-by"></p>
      </div>
      <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-ca-app-add"><?= _('Add this app') ?></button>
      <button type="button" class="staxx-btn" id="staxx-ca-app-close"><?= _('Close') ?></button>
    </div>

    <div class="staxx-ca-app-body" id="staxx-ca-app-body"></div>

  </dialog>

  <!-- ---------------------------------------------------------- import -- -->

  <!-- The sixth dialog, opened from the Import button beside Apps. Lists
       everything on the server that could be brought into StaXX. Unraid
       template rows and Compose Manager project rows can both be ticked and
       written in, as new stacks that arrive locked (see NEEDS-REVIEW.md,
       written server-side) so nothing runs and no existing container is
       touched until that lock is cleared by hand later. A project brings its
       settings file and its override across, the override renamed so compose
       pairs it with the compose file. Containers belonging to neither
       template nor project stay reference-only. Sits outside the editor for
       the same reason the Apps dialog immediately above does. -->
  <dialog class="staxx-import" id="staxx-import-dlg" aria-labelledby="staxx-import-title">

    <div class="staxx-import-head">
      <h3 class="staxx-import-title" id="staxx-import-title"><?= _('Import') ?></h3>
      <p class="staxx-import-hint">
        <?= _('Unraid templates, Compose Manager projects and compose projects from other tools can be ticked and imported below; each one is written as a new stack that starts out locked, so nothing runs and no existing container is touched until you choose to take it over later.') ?>
        <?= _('A compose project is copied exactly as you wrote it, and the project it came from is left where it is.') ?>
        <?= _('Containers started by hand, belonging to none of these, are shown for reference only.') ?>
      </p>
    </div>

    <div class="staxx-import-list" id="staxx-import-list"></div>

    <div class="staxx-import-foot">

      <div class="staxx-import-dest" id="staxx-import-dest" hidden>
        <label class="staxx-import-destlabel" for="staxx-import-folder"><?= _('Import into') ?></label>
        <select id="staxx-import-folder"></select>
        <p class="staxx-import-destpath" id="staxx-import-destpath"></p>
        <p class="staxx-import-destnote" id="staxx-import-destnote" hidden></p>
      </div>

      <div class="staxx-import-summary" id="staxx-import-summary" hidden></div>

      <div class="staxx-import-footrow">
        <p class="staxx-import-msg" id="staxx-import-msg" role="status" aria-live="polite"></p>
        <div class="staxx-import-footbtns">
          <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-import-go" disabled><?= _('Import') ?></button>
          <button type="button" class="staxx-btn" id="staxx-import-close"><?= _('Close') ?></button>
        </div>
      </div>

    </div>

  </dialog>

  <!-- --------------------------------------------------------- confirm -- -->

  <!-- The seventh dialog, opened from deleteStack() in stacks.js. It sits
       outside the editor for the same reason the picker does: nested inside
       it, closing the editor with Escape would take this one with it while
       it still held focus, and the browser's own focus restore would have
       nowhere to go.

       One dialog serves both stages of the confirmation. The body starts
       with the plain warning; if the folder holds more than the compose
       file, script appends a second paragraph and the file list in place,
       and relabels the button, rather than opening a second dialog on top
       of the first.

       PLAN_137 (card 01a08d0b): showInfo()/askText() in stacks.js reuse this
       same dialog for plain notices and one-field prompts, so a page that
       used to print prose into the log viewer or fall back to the browser's
       own confirm()/prompt() now matches the rest of the UI. The badicon is
       hidden except when showInfo() is told the notice is bad news. -->
  <dialog class="staxx-confirm" id="staxx-confirm" aria-labelledby="staxx-confirm-title">

    <div class="staxx-confirm-head">
      <i class="fa fa-exclamation-circle staxx-confirm-badicon" id="staxx-confirm-badicon" aria-hidden="true" hidden></i>
      <h3 class="staxx-confirm-title" id="staxx-confirm-title"></h3>
    </div>

    <div class="staxx-confirm-body" id="staxx-confirm-body"></div>

    <div class="staxx-confirm-foot">
      <p class="staxx-confirm-msg" id="staxx-confirm-msg" role="status" aria-live="polite"></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-confirm-cancel"><?= _('Cancel') ?></button>
        <!-- The third answer askConfirm() can offer (PLAN_44 C2: "Save and
             start" beside "Start anyway"). Hidden except when a caller passes
             opts.extraLabel — every existing two-answer question leaves this
             alone and never sees it. -->
        <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-confirm-extra" hidden></button>
        <button type="button" class="staxx-btn staxx-btn--danger" id="staxx-confirm-go"><?= _('Delete stack') ?></button>
      </div>
    </div>

  </dialog>

  <!-- ------------------------------------------------------------ notices -- -->

  <!-- PLAN_139. Same recipe as #staxx-confirm above — its own class, its own
       id, borrowing that dialog's frame/head/foot wholesale — but opened
       anchored under the ticker rather than centred (see .staxx-noticepanel
       in the sheet, which turns off the centring and leaves position to
       script). The list is built by notices.render() in stacks.js; nothing
       here is rendered by PHP. -->
  <dialog class="staxx-confirm staxx-noticepanel" id="staxx-noticepanel" aria-labelledby="staxx-noticepanel-title">

    <div class="staxx-confirm-head">
      <h3 class="staxx-confirm-title" id="staxx-noticepanel-title"><?= _('Notifications') ?></h3>
      <button type="button" class="staxx-notice-close" id="staxx-noticepanel-close"
              title="<?= _('Close') ?>" aria-label="<?= _('Close') ?>">
        <i class="fa fa-times" aria-hidden="true"></i>
      </button>
    </div>

    <ul class="staxx-confirm-body staxx-noticepanel-list" id="staxx-noticepanel-list"></ul>

    <div class="staxx-confirm-foot">
      <p class="staxx-confirm-msg"><?= _('A dismissal is remembered in this browser.') ?></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-noticepanel-dismissall"><?= _('Dismiss all') ?></button>
      </div>
    </div>

  </dialog>

  <!-- ---------------------------------------------------- fill in details -- -->

  <!-- PLAN_84. Its own dialog rather than a shape squeezed into
       #staxx-confirm: this one needs a per-row choice (two pictures for the
       icon row), a live "Keep N, replace N" count, a Go button that starts
       disabled and stays that way until every conflict has an answer, and a
       third button beside Cancel/Go for the placeholders-only fallback —
       none of which #staxx-confirm's plain yes/no shape offers, and bending
       it to fit would have left every other caller carrying weight it never
       uses. Same recipe as #staxx-confirm otherwise (fixed head/foot, a
       scrolling body between them), so it reuses that dialog's own classes
       for the parts that are identical and adds staxx-detail-* only for what
       is genuinely new. Script fills the body and wires the buttons; the
       markup below is only the frame. -->
  <dialog class="staxx-confirm staxx-detail" id="staxx-detail-modal" aria-labelledby="staxx-detail-title">

    <div class="staxx-confirm-head">
      <h3 class="staxx-confirm-title" id="staxx-detail-title"><?= _('Fill in this stack’s details') ?></h3>
    </div>

    <div class="staxx-confirm-body staxx-detail-body" id="staxx-detail-body"></div>

    <div class="staxx-confirm-foot">
      <p class="staxx-confirm-msg" id="staxx-detail-msg" role="status" aria-live="polite"></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-detail-cancel"><?= _('Cancel') ?></button>
        <!-- Today's placeholders-only behaviour, offered from the same
             dialog rather than a second one — see PLAN_84 Phase 3. -->
        <button type="button" class="staxx-btn" id="staxx-detail-placeholders"><?= _('Just add placeholders') ?></button>
        <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-detail-go" disabled><?= _('Apply') ?></button>
      </div>
    </div>

  </dialog>

  <!-- ------------------------------------------------------------ settings -- -->

  <!-- The eighth dialog, a sibling of the seven above for the same reason:
       outside .staxx-table-wrap, inside the scaffold. No <form> wrapper,
       for the same reason as the editor above. staxx-settings--wide (PLAN_113)
       sizes this dialog like the stack editor and switches it to the same
       head/tab-strip/body/foot grid — a modifier rather than a change to
       .staxx-settings itself, since the storage and backup dialogs below
       share that class and stay a plain list with no tabs. The body starts
       empty; script fills it, sorted into the panes below, from the
       settings-read action before showModal(). -->
  <dialog class="staxx-settings staxx-settings--wide" id="staxx-settings" aria-labelledby="staxx-settings-title">

    <div class="staxx-settings-head">
      <h3 class="staxx-settings-title" id="staxx-settings-title"><?= _('Settings') ?></h3>
    </div>

    <!-- Same tab pattern as the editor's Configure/Manage/History/Versions
         strip further up this file: plain .staxx-tabstrip/.staxx-tab
         buttons, switched by setSettingsTab() writing data-tab onto the
         dialog itself (stacks.js), with a .staxx-settings-pane[data-pane]
         per tab shown by CSS. #settings and every focus-a-field link still
         work — openSettings() switches to the right tab before focusing. -->
    <div class="staxx-tabstrip staxx-settings-tabstrip" id="staxx-settings-tabstrip" role="tablist" aria-label="<?= _('Settings section') ?>">
      <button type="button" class="staxx-tab" role="tab" aria-selected="true" data-tab="general"><?= _('General') ?></button>
      <button type="button" class="staxx-tab" role="tab" aria-selected="false" data-tab="storage"><?= _('Storage') ?></button>
      <button type="button" class="staxx-tab" role="tab" aria-selected="false" data-tab="icons"><?= _('Icons and images') ?></button>
      <button type="button" class="staxx-tab" role="tab" aria-selected="false" data-tab="updates"><?= _('Updates') ?></button>
      <button type="button" class="staxx-tab" role="tab" aria-selected="false" data-tab="registries"><?= _('Integrations') ?></button>
      <button type="button" class="staxx-tab" role="tab" aria-selected="false" data-tab="selftest"><?= _('Self-test') ?></button>
      <button type="button" class="staxx-tab" role="tab" aria-selected="false" data-tab="about"><?= _('About') ?></button>
    </div>

    <!-- PLAN_74 Part A piece 3: StaXXCrypt is StaXX's own plumbing, not an
         application somebody chose to run, so it does not belong on a page
         about the containers you chose — but hidden from the list is not
         hidden from you. Its whole state (built or not, running, recipe
         version, self-test results, the build/rebuild button, and the
         recipe disclosure) is built by script directly under the CRYPT_MODE
         row inside the body below, not pinned here as a fixed sibling of it. -->

    <div class="staxx-settings-body" id="staxx-settings-body"></div>

    <div class="staxx-settings-foot">
      <p class="staxx-settings-msg" id="staxx-settings-msg" role="status" aria-live="polite"></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-settings-cancel"><?= _('Cancel') ?></button>
        <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-settings-save"><?= _('Save') ?></button>
      </div>
    </div>

  </dialog>

  <!-- ------------------------------------------------------------ storage -- -->

  <!-- The chooser behind the settings panel's own "Move it" line (relocation,
       not first-run choice — PLAN_97 covers that separately). Reuses every
       .staxx-settings
       class rather than a stylesheet of its own — this is the same shape of
       dialog, a list of fields and a Close button, so a second look and a
       second animation would only be two ways of saying the same thing. The
       body starts empty; script fills it from the storage-options action
       before showModal(). -->
  <dialog class="staxx-settings" id="staxx-storage-dlg" aria-labelledby="staxx-storage-title">

    <div class="staxx-settings-head">
      <h3 class="staxx-settings-title" id="staxx-storage-title"><?= _('Where should stacks live?') ?></h3>
    </div>

    <div class="staxx-settings-body" id="staxx-storage-body"></div>

    <div class="staxx-settings-foot">
      <p class="staxx-settings-msg" id="staxx-storage-msg" role="status" aria-live="polite"></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-storage-close"><?= _('Close') ?></button>
      </div>
    </div>

  </dialog>

  <!-- ------------------------------------------- the store and its backup --
       Nothing backs the compose files up by default: the Appdata Backup
       plugin works from each container's volume mappings, and a plugin's own
       store is not one. So the paths have to be named in that plugin's own
       "extra files" list, and only a person can do that — StaXX never writes
       to another plugin's settings. This dialog hands over the paths and a way
       there, then watches for them to appear. -->
  <dialog class="staxx-settings" id="staxx-backup-dlg" aria-labelledby="staxx-backup-title">

    <div class="staxx-settings-head">
      <h3 class="staxx-settings-title" id="staxx-backup-title"><?= _('Is StaXX in your backup?') ?></h3>
    </div>

    <div class="staxx-settings-body" id="staxx-backup-body"></div>

    <div class="staxx-settings-foot">
      <p class="staxx-settings-msg" id="staxx-backup-msg" role="status" aria-live="polite"></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-backup-close"><?= _('Close') ?></button>
      </div>
    </div>

  </dialog>

  <!-- --------------------------------------------------------- images -- -->

  <!-- PLAN_180 Part 1 — "Scan stored images", opened from the Storage tab of
       Settings. Same recipe as .staxx-backup-dlg: a head, a body the script
       fills in (the grouped list, or the job's own log once removal has
       started), and a foot whose buttons change meaning between the two —
       see renderImagesList()/openImagesDialog() in stacks.js. -->
  <dialog class="staxx-settings staxx-settings--fit" id="staxx-images-dlg" aria-labelledby="staxx-images-title">

    <div class="staxx-settings-head">
      <h3 class="staxx-settings-title" id="staxx-images-title"><?= _('Scan stored images') ?></h3>
    </div>

    <div class="staxx-settings-body" id="staxx-images-body"></div>

    <div class="staxx-settings-foot">
      <p class="staxx-settings-msg" id="staxx-images-msg" role="status" aria-live="polite"></p>
      <div class="staxx-buttons staxx-buttons--inline">
        <button type="button" class="staxx-btn" id="staxx-images-cancel"><?= _('Cancel') ?></button>
        <button type="button" class="staxx-btn staxx-btn--primary" id="staxx-images-remove" disabled></button>
      </div>
    </div>

  </dialog>

  <!-- ------------------------------------------------------------- log -- -->

  <!-- The ninth dialog: a job's output on demand — a failed command, Logs,
       the self-test. It never opens on its own; every call site in stacks.js
       chooses to open it. A <dialog> cannot scroll the page behind it, which
       is the whole reason the old page-bottom panel this replaced is gone —
       Adrian's word for that panel was "annoying". Own class, like
       .staxx-settings; its open and close fade is the shared one in
       staxx.css under "Every dialog". -->
  <dialog class="staxx-logdlg" id="staxx-log-dlg" aria-labelledby="staxx-log-title">

    <div class="staxx-logdlg-head">
      <h3 class="staxx-logdlg-title" id="staxx-log-title"><?= _('Output') ?></h3>
    </div>

    <pre class="staxx-logdlg-body" id="staxx-log-body"></pre>

    <div class="staxx-logdlg-foot">
      <button type="button" class="staxx-btn" id="staxx-log-close"><?= _('Close') ?></button>
    </div>

  </dialog>

  <!-- ------------------------------------------------------------ legend -- -->

  <!-- PLAN_168 — what every chip on the page means. Opened from the toolbar
       button above and from the row menu's "What do these marks mean?" item,
       which used to send the reader to docs/guide/marks.md on GitHub; this
       replaces that trip entirely, chips still visible on the page behind it.
       Own class, like .staxx-logdlg; its open and close fade is the shared
       one in staxx.css under "Every dialog". The body is built by renderLegend() in stacks.js,
       from the page's own chip classes and data-mark names — never
       hand-written lookalike markup, which is the exact drift this replaces. -->
  <dialog class="staxx-legend" id="staxx-legend" aria-labelledby="staxx-legend-title">

    <div class="staxx-legend-head">
      <div>
        <h3 class="staxx-legend-title" id="staxx-legend-title"><?= _('What the marks mean') ?></h3>
        <p class="staxx-legend-sub"><?= _('Colour says how much it wants from you · the mark says what it is about · movement says it is live.') ?></p>
      </div>
      <button type="button" class="staxx-legend-close" id="staxx-legend-close"
              title="<?= _('Close') ?>" aria-label="<?= _('Close') ?>">
        <i class="fa fa-times" aria-hidden="true"></i>
      </button>
    </div>

    <div class="staxx-legend-body" id="staxx-legend-body"></div>

  </dialog>

  <!-- PLAN_251 — the network map: free addresses and ports, every address and
       published port in use. Built by openNetmap() in stacks.js from the
       'netmap' reply; same fade and close recipe as the legend above. -->
  <dialog class="staxx-netmap" id="staxx-netmap" aria-labelledby="staxx-netmap-title">
    <div class="staxx-netmap-head">
      <h3 class="staxx-netmap-title" id="staxx-netmap-title"><i class="fa fa-sitemap" aria-hidden="true"></i> <?= _('Network map') ?></h3>
      <button type="button" class="staxx-netmap-close" id="staxx-netmap-close"
              title="<?= _('Close') ?>" aria-label="<?= _('Close') ?>">
        <i class="fa fa-times" aria-hidden="true"></i>
      </button>
    </div>
    <div class="staxx-netmap-body" id="staxx-netmap-body"></div>
  </dialog>

</div>

<!-- The compose model is a separate file on purpose. stacks.js is one large
     IIFE, so a single typo in it silently kills every behaviour on the page;
     keeping the YAML parser out of that blast radius means a bad edit there
     costs the editor and leaves the table, menus and stats working. It is also
     the only way to reach the parser from a Node test, since nothing inside
     that IIFE is reachable from outside it. Load order matters: it defines
     window.StaxxYaml, which stacks.js reads. Conditional because the form
     view is still being built and the file is not there yet; a missing src
     would only put a 404 in the console for no benefit. -->
<? if (is_file($modelFile)): ?>
<script src="<?= $modelTag ?>"></script>
<? endif; ?>
<!-- The Community Applications converter is likewise a separate file so a bad
     conversion never risks the rest of the page — stacks.js guards its own
     use of it with a presence check for exactly this reason. Conditional
     because it may not exist yet on an older install; a missing src would
     only put a 404 in the console for no benefit. -->
<? if (is_file($caFile)): ?>
<script src="<?= $caTag ?>"></script>
<? endif; ?>
<!-- Turns an image-facts reply into a compose file for caAddImage(); reads
     window.StaxxCA and window.StaxxYaml, so it must load after both.
     Conditional for the same reason as the two above. -->
<? if (is_file($imageFile)): ?>
<script src="<?= $imageTag ?>"></script>
<? endif; ?>
<!-- PLAN_83: writes in the commented-out x-unraid fields a stack starts life
     without. Reads window.StaxxYaml, so it must load after the compose model;
     stacks.js reads window.StaxxMeta, so this must load before it. Conditional
     for the same reason as the scripts above. -->
<? if (is_file($scaffoldFile)): ?>
<script src="<?= $scaffoldTag ?>"></script>
<? endif; ?>
<!-- PLAN_70 stage 5: the well-known database images lookup. Reads its table
     from the `.staxx-scaffold` element's data-db-images attribute (set above)
     rather than carrying its own copy, so it must load after that element
     exists in the DOM — true for every script tag on this page, since they
     all sit after the scaffold div. Conditional for the same reason as the
     scripts above. -->
<? if (is_file($dbImagesFile)): ?>
<script src="<?= $dbImagesTag ?>"></script>
<? endif; ?>
<!-- PLAN_108 stage 5: the health-check chooser — reads window.StaxxDbImages,
     set by the script just above, so this must load after it. Conditional
     for the same reason as the scripts above. -->
<? if (is_file($healthOfferFile)): ?>
<script src="<?= $healthOfferTag ?>"></script>
<? endif; ?>
<!-- PLAN_148 — merge-examine.js (phase 2) works out what a merge must
     decide; merge-write.js (phase 4) turns that into real file text. Both
     read window.StaxxYaml, so they load after compose-model.js and before
     stacks.js, which reads window.StaxxMergeExamine and window.StaxxMergeWrite. -->
<? if (is_file($mergeExamineFile)): ?>
<script src="<?= $mergeExamineTag ?>"></script>
<? endif; ?>
<? if (is_file($mergeWriteFile)): ?>
<script src="<?= $mergeWriteTag ?>"></script>
<? endif; ?>
<? if (is_file($mergeSuggestFile)): ?>
<script src="<?= $mergeSuggestTag ?>"></script>
<? endif; ?>
<!-- The Manage tab (PLAN_44 Part D), a separate file for the same reason as
     the three above: a bad edit there costs the Manage tab, not the rest of
     the page. It sets window.StaxxManage, which stacks.js reads with a null
     check and a plain refusal — the Manage tab disables itself rather than
     the page breaking — so load order only matters in that stacks.js must
     come after it, not the reverse. Conditional because it may not exist yet
     while it is still being written; a missing src would only be a 404. -->
<? if (is_file($manageJsFile)): ?>
<script src="<?= $manageJsTag ?>"></script>
<? endif; ?>
<!-- PLAN_103 addendum: the first-run dialog, now also loaded on the full
     page so the recovery cards can open it (window.StaxxFirstRun.open()) —
     see first-run.js's own gate for why it does nothing else on load here.
     Must come before stacks.js, which reads that global. -->
<? if (is_file($firstRunJsFile)): ?>
<script src="<?= staxx_asset('javascript/first-run.js') ?>"></script>
<? endif; ?>
<!-- PLAN_183 — the Dashboard tile editor, a separate file for the same
     reason as the Manage tab above. Must come before stacks.js: it defines
     window.staxxDashEditor, which stacks.js calls when the address carries
     #dashboard-editor. Conditional because it may not exist yet while it is
     still being written; a missing src would only be a 404. -->
<? if (is_file($dashEditorFile)): ?>
<script src="<?= $dashEditorTag ?>"></script>
<? endif; ?>
<!-- PLAN_212 — the problem window stacks.js opens for a file Compose refuses
     and for the form's help marks; it only draws, so it loads ahead of it. -->
<script src="<?= staxx_asset('javascript/problem-window.js') ?>"></script>
<script src="<?= $jsTag ?>"></script>
<!-- PLAN_165 §5/§6 — see the comment on $unraidTemplatesFile above. Loaded
     after stacks.js only by convention (nothing here reads a stacks.js
     global); conditional for the same reason the Manage tab's own script
     is, above. -->
<? if (is_file($unraidTemplatesFile)): ?>
<script src="<?= $unraidTemplatesTag ?>"></script>
<? endif; ?>
<? if (is_file($leftoversFile)): ?>
<script src="<?= $leftoversTag ?>"></script>
<? endif; ?>
<? if (is_file($feedbackFile)): ?>
<script src="<?= $feedbackTag ?>"></script>
<? endif; ?>
