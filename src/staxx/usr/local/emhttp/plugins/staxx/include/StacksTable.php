<?PHP
/* StaXX — the stack table, rendered in exactly one place.
 * Copyright 2026, StaXX contributors.
 *
 * WHY THIS FILE EXISTS
 *
 * Starting or stopping a stack used to reload the whole page. That is the
 * honest thing to do when the table is only ever built server-side, but it is
 * expensive and it throws away everything the page had accumulated: the little
 * graphs start again from nothing, the scroll position jumps to the top, the
 * command output panel closes, and on a server with a lot of stacks the reload
 * itself takes seconds because every compose file is read again.
 *
 * So the markup lives here instead of inside the page, and both the page and
 * the JSON endpoint call the same function. The browser can ask for a fresh
 * table body and swap it in without a reload, and there is still only one copy
 * of the markup — the alternative, rebuilding rows in JavaScript, would mean
 * two renderers that have to be kept saying the same thing.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Folders.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Icons.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Autostart.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Import.php';
require_once '/usr/local/emhttp/plugins/staxx/include/Updates.php';
// For staxx_compose_gpu_vendors() — the page renders rows without going
// through action.php, which is the only other place Devices.php was pulled in.
require_once '/usr/local/emhttp/plugins/staxx/include/Devices.php';
// For staxx_update_policy_from_meta() — the "updates itself" row mark, same
// reason as Devices.php above: the page renders rows without going through
// action.php, which is the only other place UpdateRun.php was pulled in.
require_once '/usr/local/emhttp/plugins/staxx/include/UpdateRun.php';
// For staxx_expose_config() (PLAN_176 B5) — only the pure, no-network reading
// of a service's own expose: block, to know whether to draw the empty DNS
// mark placeholder JS fills in. Never staxx_expose_status()'s NPM/Pi-hole
// calls, which the periodic row refresh must never make (see B5's "when it
// checks").
require_once '/usr/local/emhttp/plugins/staxx/include/Expose.php';

// NO "already loaded?" guard here, deliberately.
//
// The obvious one — `if (function_exists('staxx_render_rows')) return;` —
// does not work, and fails in a way that looks like something else entirely.
// PHP binds plain top-level function declarations when it COMPILES a file, not
// when it runs it, so every function below already exists by the time the first
// line executes. The guard therefore matches on the very first include and
// returns immediately, skipping everything that is not a function declaration.
// The functions still work, which is why it looks fine, but the constant and
// the fallback below are silently never defined.
//
// require_once already prevents a second include, so no guard is needed at all.

// Page templates are handed _() by Unraid's translation include before they
// run. The JSON endpoint is not, and calling an undefined function is fatal.
//
// Checked rather than declared outright because PHP's gettext extension also
// provides an _(). Note that function_exists('_') reports FALSE on this system
// even with gettext loaded — the alias is not registered under that name — so
// the check is what makes both cases work.
if (!function_exists('_')) {
  function _(string $text): string { return $text; }
}

/**
 * Where a row can be reached, as HTML.
 *
 * Each entry reads as one thing followed by its ports. What that leading thing
 * is depends on the kind of network, and the choice is made in
 * staxx_container_net():
 *
 *   bridge or host   the network's name — mybridge, multi-tier_default, host.
 *                    Both of those answer on THIS server's address, so printing
 *                    it would repeat one string down the whole column; the
 *                    network is what actually differs between rows.
 *   anywhere else    the address itself, because that is what you would type.
 *
 * Those entries carry the server's address on hover, since that is where their
 * ports are actually answering.
 *
 * @param array $addresses list of ['label'=>string, 'ip'=>string, 'ports'=>string[]]
 */
function staxx_address_html(array $addresses): string {
  $hostIp = staxx_host_ip();
  $out    = [];

  foreach ($addresses as $a) {
    $ports = $a['ports'] ?? [];
    $ip    = (string)($a['ip'] ?? '');
    $label = (string)($a['label'] ?? $ip);
    if ($label === '') continue;
    // Set only by staxx_merged_addresses(), on the one address that belongs to
    // the stack's WebUI container, for the phone card to show alone.
    $webCls = !empty($a['webui']) ? ' staxx-addr--webui' : '';

    $title = ($ip !== $label && $ip !== '')
      ? ' title="'.htmlspecialchars(sprintf(_('on %s'), $ip)).'"'
      : '';

    $name = '<span class="staxx-addr-label">'.htmlspecialchars($label).'</span>';

    // An address with no ports is still how you reach it — the application may
    // well be on 80 — so it is worth showing on its own.
    if (!$ports) {
      $out[] = '<span class="staxx-addr'.$webCls.'"'.$title.'>'.$name.'</span>';
      continue;
    }

    // The colon is real text, not a CSS ::before. Generated content is not
    // included when a browser copies a selection, so a styled-in colon would
    // put "192.168.202.598083" on the clipboard — an address nobody can use.
    // It sits in its own span right after the label: the wide layout hides it
    // visually (clipped, not display:none, so it is still copied) and the
    // card layout shows it. $name is not reused from above, whose copy has no
    // ports to introduce.
    //
    // PLAN_121 item 4: one <span> per port, not one comma-joined text node —
    // the ports wrap under the name in the wide layout (see staxx.css), so the
    // join that used to be ", " in the text is now the layout itself.
    $out[] = '<span class="staxx-addr'.$webCls.'"'.$title.'>'
           . '<span class="staxx-addr-label">'.htmlspecialchars($label).'</span>'
           . '<span class="staxx-addr-colon">:</span>'
           . '<span class="staxx-addr-ports">'
           . implode('', array_map(
               function ($p) { return '<span>'.htmlspecialchars($p).'</span>'; },
               $ports
             ))
           . '</span></span>';
  }

  return $out ? implode('', $out) : '<span class="staxx-sub">—</span>';
}

/**
 * Every address a whole stack answers on, with the ports of each gathered
 * together.
 *
 * Merged by address rather than listed per container: a three-container stack
 * publishing three ports on the same server is one address with three ports,
 * not three separate entries repeating it.
 *
 * The same "declared port is only a fallback" correction staxx_address_html()
 * gets for a single container (see staxx_address_webui_override()) is applied
 * here too, per container before its addresses are folded together — so the
 * stack row never shows a different port than the container row underneath it.
 *
 * @param array $containers rows from staxx_container_index()
 * @param array<string,string> $webuiById container id => staxx_webui_url() result,
 *                                        e.g. from staxx_stack_children()
 */
function staxx_merged_addresses(array $containers, array $webuiById = []): array {
  $net = staxx_container_net();

  // Grouped by the label, not by the address behind it. Three containers of one
  // stack sharing a compose network collapse to a single "multi-tier_default"
  // entry holding all three ports, which is the whole point — the alternative
  // repeats the same name on three lines.
  $groups = [];
  // The phone card shows only the WebUI container's address: the first
  // container with a web address (the same one the stack's WebUI button
  // opens when exactly one has it). Its first label is flagged below.
  $webuiId = '';
  foreach ($containers as $c) {
    if (($webuiById[$c['id']] ?? '') !== '') { $webuiId = (string)$c['id']; break; }
  }
  $webuiLabels = [];
  foreach ($containers as $c) {
    $rec = $net[$c['id']] ?? [];
    $addresses = staxx_address_webui_override(
      $rec['addresses'] ?? [], $rec['published'] ?? false,
      $webuiById[$c['id']] ?? '', $rec['exposed'] ?? []
    );
    foreach ($addresses as $a) {
      $key = (string)($a['label'] ?? $a['ip'] ?? '');
      if ($key === '') continue;
      if ((string)$c['id'] === $webuiId) $webuiLabels[$key] = true;
      if (!isset($groups[$key])) $groups[$key] = ['ip' => $a['ip'] ?? '', 'ports' => []];
      foreach ((array)($a['ports'] ?? []) as $port) $groups[$key]['ports'][$port] = true;
    }
  }

  $hostIp = staxx_host_ip();
  $out    = [];
  foreach ($groups as $label => $g) {
    $list = array_keys($g['ports']);
    sort($list, SORT_NUMERIC);
    $out[] = ['label' => (string)$label, 'ip' => $g['ip'], 'ports' => array_map('strval', $list)];
  }

  usort($out, function ($a, $b) use ($hostIp) {
    $rank = fn($x) => $x['ip'] === $hostIp ? 0 : 1;
    return $rank($a) <=> $rank($b) ?: strcmp($a['label'], $b['label']);
  });

  foreach ($out as &$o) {
    if (isset($webuiLabels[$o['label']])) { $o['webui'] = true; break; }
  }
  unset($o);

  return $out;
}

/**
 * The state cell's contents for one stack.
 *
 * Kept apart from the row markup because it is the one piece the browser
 * re-renders on its own after a start or a stop, and it must look identical
 * whichever route produced it. Returning HTML from the server rather than
 * rebuilding it in JavaScript also keeps the translated words in one place.
 *
 * PLAN_107: $s['health'] is the roll-up of the stack's own containers'
 * health (staxx_stack_health_summary()), $s['unhealthy'] the service names a title
 * can name. Both are optional — a caller that has not computed them gets
 * today's plain running pill, never an error.
 *
 * PLAN_108 stage 6: $service, when given, turns the "nothing here checks
 * itself" case into a click target for the health-check offer, exactly as
 * staxx_container_pill() already does for a container row. Only worth
 * passing for a one-service stack — that is the only case where a single
 * name is unambiguous — and left '' otherwise, which keeps today's plain,
 * unclickable pill. The caller decides "one service" because it already
 * knows the shape cheaply; this function does no reading of its own.
 */
function staxx_state_pill(array $s, bool $canRun, string $service = ''): string {
  if (!$canRun) {
    return '<span class="staxx-sub">'._('unknown').'</span>';
  }
  // PLAN_161 — the chip's text is now only the count Docker's own status line
  // carries ("running(3)", or "running(2), exited(1)" for a mixed stack: the
  // first number is always the running one), never the status words
  // themselves. The words move to the title, where every hover card already
  // reads from; the mark and colour say "running" on their own.
  if (!empty($s['running'])) {
    $health = $s['health'] ?? 'none';
    $status = htmlspecialchars((string)$s['status']);
    preg_match('/running\((\d+)\)/', (string)$s['status'], $m);
    $chip = '<span class="staxx-chipmark" data-mark="play" aria-hidden="true"></span>'
          . '<span class="staxx-chiptext">'.(($m[1] ?? '') !== '' ? $m[1] : '').'</span>';
    if ($health === 'unhealthy') {
      // _() is Unraid's own translator and it returns HTML, not plain text:
      // it turns an apostrophe into an entity on the way past. Escaping its
      // result again would escape that entity's own ampersand and print
      // "&apos;" on screen, so only the service names — the untrusted half —
      // are escaped here.
      $names = implode(', ', array_map('htmlspecialchars', $s['unhealthy'] ?? []));
      $title = $names !== ''
        ? sprintf(_('The container is running, but the image\'s own check says the app inside is not working: %s.'), $names)
        : _('The container is running, but the image\'s own check says the app inside is not working.');
      $title = $status."\n".$title;
      return '<span class="staxx-pill staxx-pill--bad" title="'.$title.'">'.$chip.'</span>';
    }
    if ($health === 'starting') {
      $title = $status."\n"._('The container is running. Its own check has not finished deciding yet.');
      return '<span class="staxx-pill staxx-pill--warn" title="'.$title.'">'.$chip.'</span>';
    }
    // A stack shows one pill for however many containers it holds, so the
    // green case has to say which of the two claims it is making just as the
    // container rows do — and for a one-service stack, whose container row is
    // never drawn, this is the ONLY place it can be said.
    $ran     = (int)($s['healthRunning'] ?? 0);
    $checked = (int)($s['healthChecked'] ?? 0);
    if ($checked === 0) {
      // Same button staxx_container_pill() draws for its own 'none' case —
      // same class, same data attributes — so stacks.js's one delegated
      // click handler (matched on staxx-pill--offer) already covers this
      // one too, with no handler of its own to keep in step.
      if ($service !== '') {
        $title = $status."\n"._('Docker says this is running. Nothing here checks itself, so nothing has confirmed the apps inside are working. Click to see if StaXX can work out a check for it.');
        return '<button type="button" class="staxx-pill staxx-pill--up staxx-pill--offer" title="'.$title.'"'
             . ' data-stack="'.htmlspecialchars($s['name']).'" data-service="'.htmlspecialchars($service).'">'
             . $chip.'</button>';
      }
      $title = _('Docker says this is running. Nothing here checks itself, so nothing has confirmed the apps inside are working.');
    }
    else if ($checked === $ran) $title = _('Everything here checks itself, and every check says it is working.');
    else                        $title = sprintf(_('%1$d of the %2$d containers here check themselves and say they are working. Nothing has checked the rest.'), $checked, $ran);
    $title = $status."\n".$title;
    return '<span class="staxx-pill staxx-pill--up" title="'.$title.'">'.$chip.'</span>';
  }
  // PLAN_212 — compose refuses this stack's file, so it cannot start: a red
  // wrench in place of the stop mark, and a click opens the file on the
  // problem. Drawn here, the one place both the full render and the cheap
  // state refresh get their pill from, so a refresh cannot wipe it.
  if (!empty($s['name']) && staxx_record_needs_fix(staxx_stack_dir($s['name'])) !== '') {
    $title = _('Docker Compose could not read this file, so it cannot start. Click to open it and fix it.');
    return '<button type="button" class="staxx-pill staxx-pill--bad" title="'.$title.'"'
         . ' data-fix-stack="'.htmlspecialchars($s['name']).'">'
         . '<span class="staxx-chipmark" data-mark="wrench" aria-hidden="true"></span>'
         . '<span class="staxx-chiptext"></span></button>';
  }
  // Stopped, or a Docker status word this file has no chip logic for: same
  // quiet grey chip either way, the word moved from the chip's face into its
  // title (PLAN_161 — colour and a mark carry the meaning, not the text).
  if ((string)$s['status'] !== '') {
    $title = htmlspecialchars((string)$s['status']);
    return '<span class="staxx-pill staxx-pill--down" title="'.$title.'">'
         . '<span class="staxx-chipmark" data-mark="stop" aria-hidden="true"></span>'
         . '<span class="staxx-chiptext"></span></span>';
  }
  $title = _('stopped');
  return '<span class="staxx-pill staxx-pill--down" title="'.$title.'">'
       . '<span class="staxx-chipmark" data-mark="stop" aria-hidden="true"></span>'
       . '<span class="staxx-chiptext"></span></span>';
}

/**
 * PLAN_118 — the state cell's second pill for a stack whose compose project
 * name is also claimed by another stack on disk. Docker can only ever hold
 * one project by that name, the one whose `up` ran last, so the row this is
 * NOT drawn on is the one actually running; see staxx_state_for()'s own
 * clash guard for why. Warns rather than blocks — the row still has to say
 * what is true right now, this just explains why it might look surprising.
 *
 * $project is the guessed project name shared by every stack in $clash;
 * good enough for the tooltip even though it is a guess, since every
 * stack it names is guessed the same way.
 */
function staxx_clash_pill_html(array $clash, string $project): string {
  if ($clash === []) return '';
  $others = implode(', ', array_map('htmlspecialchars', $clash));
  $title  = sprintf(
    _('Shares the name "%1$s" with %2$s. Docker can only run one project under that name — rename one of these stacks, or delete the one that is not in use.'),
    htmlspecialchars($project), $others
  );
  // The wording quotes the project name, and this whole string is spliced
  // into a title="…" attribute below, so a literal double quote ended the
  // attribute at the first one and the tooltip read only `Shares the name`
  // (found 2026-09-17). _() leaves double quotes alone, so they are turned
  // into entities here, and only here — the rest is already HTML.
  $title = str_replace('"', '&quot;', $title);
  // Not escaped again — _() returns HTML; see staxx_state_pill() above.
  return ' <span class="staxx-pill staxx-pill--warn" title="'.$title.'">'._('name clash').'</span>';
}

/** The "3 stacks · 1 running" line under a folder name. */
function staxx_folder_sub(int $count, int $running): string {
  $text = sprintf($count === 1 ? _('%d stack') : _('%d stacks'), $count);
  if ($running > 0) $text .= ' · '.sprintf(_('%d running'), $running);
  return htmlspecialchars($text);
}

/** The "2 of 3 running" line under a stack name. */
function staxx_stack_sub(int $count, int $running): string {
  if ($count === 0) return htmlspecialchars(_('no services'));
  $text = $running === $count
    ? sprintf($count === 1 ? _('%d container') : _('%d containers'), $count)
    : sprintf(_('%d of %d running'), $running, $count);
  return htmlspecialchars($text);
}

/**
 * The state cell for one container.
 *
 * Docker's own status text is used rather than a word of our own — "Up 5
 * minutes", "Exited (0) 3 days ago", "Restarting (1) 4 seconds ago". It says
 * more than "stopped" does, and it is the same wording the command line gives,
 * so the two never disagree.
 *
 * PLAN_107: a running container also carries a title naming which of the two
 * claims — "the container is running" against "the app inside is working" —
 * is actually being made, so a green pill can never be read as more than
 * Docker itself knows. $c['health'] is optional, so a caller that has not
 * computed it (a not-created placeholder, mainly) still gets today's pill.
 *
 * PLAN_108 stage 5: $stack, when given, is what turns the 'none' case — the
 * exact moment a person learns nothing is watching this container — into a
 * click target for the health-check offer. Left '' for the two callers that
 * have no stack to name (staxx_state_snapshot()'s "not created" placeholder),
 * which simply keeps today's plain, unclickable pill.
 */
function staxx_container_pill(array $c, string $stack = ''): string {
  if (!$c['exists']) {
    $title = _('not created');
    return '<span class="staxx-pill staxx-pill--down" title="'.$title.'">'
         . '<span class="staxx-chipmark" data-mark="stop" aria-hidden="true"></span>'
         . '<span class="staxx-chiptext"></span></span>';
  }

  $status = htmlspecialchars($c['status'] !== '' ? $c['status'] : $c['state']);

  switch ($c['state']) {
    case 'running':
      $health = $c['health'] ?? 'none';
      $service = $c['service'] !== '' ? $c['service'] : ($c['name'] ?? '');
      $titles = [
        'healthy'   => _('This image checks itself, and its own check says it is working.'),
        'unhealthy' => _('The container is running, but the image\'s own check says the app inside is not working.'),
        'starting'  => _('The container is running. Its own check has not finished deciding yet.'),
        'none'      => ($stack !== '' && $service !== '')
          ? _('Docker says this container is running. This image does not check itself, so nothing here has confirmed the app inside is working. Click to see if StaXX can work out a check for it.')
          : _('Docker says this container is running. This image does not check itself, so nothing here has confirmed the app inside is working.'),
      ];
      $class = $health === 'unhealthy' ? ' staxx-pill--bad' : ($health === 'starting' ? ' staxx-pill--warn' : ' staxx-pill--up');
      // Not escaped again — see staxx_state_pill() above on what _() returns.
      // PLAN_161 — the chip itself now says only "running" (the play mark);
      // Docker's own status line moves into the title, ahead of the
      // explanation that used to be the whole tooltip, so nothing said
      // before is lost.
      $title = $status."\n".($titles[$health] ?? $titles['none']);
      $chip = '<span class="staxx-chipmark" data-mark="play" aria-hidden="true"></span>'
            . '<span class="staxx-chiptext"></span>';
      // Only the 'none' case is ever a click target — an image that checks
      // itself, or one already reporting, has nothing to offer. A real
      // <button>, not a styled span, following the same specificity fight
      // .staxx-pill--fail already won against Unraid's own button reset —
      // see that rule in the stylesheet for why it has to be restated there
      // rather than inherited.
      if ($health === 'none' && $stack !== '' && $service !== '') {
        return '<button type="button" class="staxx-pill staxx-pill--up staxx-pill--offer" title="'.$title.'"'
             . ' data-stack="'.htmlspecialchars($stack).'" data-service="'.htmlspecialchars($service).'">'
             . $chip.'</button>';
      }
      return '<span class="staxx-pill'.$class.'" title="'.$title.'">'.$chip.'</span>';
    case 'restarting':
    case 'removing':
    case 'paused':
      // PLAN_161 — a transient state with no mark of its own in the picked
      // palette; the word itself stays the chip's text (wrapped for the
      // shared chiptext styling), just no glyph.
      return '<span class="staxx-pill staxx-pill--warn"><span class="staxx-chiptext staxx-chip-words">'.$status.'</span></span>';
    case 'dead':
      return '<span class="staxx-pill staxx-pill--bad"><span class="staxx-chiptext staxx-chip-words">'.$status.'</span></span>';
    default:                                   // exited, created
      return '<span class="staxx-pill staxx-pill--down" title="'.$status.'">'
           . '<span class="staxx-chipmark" data-mark="stop" aria-hidden="true"></span>'
           . '<span class="staxx-chiptext"></span></span>';
  }
}

/**
 * The update pill for one row, drawn beside the state pill it already sits
 * next to (folder, stack and service) rather than in a column of its own —
 * a column would cost every row the same sliver of width for something most
 * rows have nothing to say about.
 *
 * `current` (checked, and it matches) and `unknown` (never checked at all)
 * both render nothing — a page that has never run a check must not shout
 * "up to date" on every row, and once it has, "up to date" on forty rows is
 * noise that buries the three that matter. The two are told apart by
 * $u['state'] itself, which already distinguishes them; nothing here needs
 * to guess.
 *
 * label/tip/image/source all come out of a registry — a stranger's text —
 * and are escaped exactly like every other value this file prints. source
 * is the "what changed" link, carried as a data attribute rather than a
 * tooltip here so the row menu can read it straight off the pill instead of
 * asking the server again for something this same reply already knew.
 *
 * @param array $u from staxx_updates_for_row() / staxx_updates_for_folder()
 * @param bool  $pressable whether this row has somewhere for a press to go —
 *                         false on a folder row, whose updates are a queue the
 *                         folder's own menu starts, not a single command
 */
function staxx_update_pill_html(array $u, bool $pressable = true): string {
  $state = (string)($u['state'] ?? 'unknown');

  // PLAN_161 — meaning, not raw state, decides the class, the mark and the
  // text now. `built`/`current`/`unknown` have nothing worth flagging and
  // draw no chip at all — `built` joined that quiet set here, since a
  // locally-built image with no news to report is exactly "nothing to say".
  // A state this file has not been taught about (a future addition) falls
  // through to the same "show nothing" default rather than guessing.
  $label = (string)($u['label'] ?? '');
  $due   = (int)($u['due'] ?? 0);
  $why   = (string)($u['why'] ?? '');

  if (in_array($state, ['built', 'current', 'unknown'], true)) return '';

  if ($state === 'update') {
    $meaning = ($why !== '' || $due > 0)
      ? 'waiting'
      : (stripos($label, 'new build') !== false ? 'newbuild' : 'update');
  } elseif ($state === 'rebuild') {
    $meaning = 'newbuild';
  } elseif ($state === 'error') {
    $meaning = 'failing';
  } elseif ($state === 'missing') {
    $meaning = 'notinstalled';
  } elseif (in_array($state, ['tagmissing', 'moved'], true)) {
    $meaning = 'notfound';
  } elseif ($state === 'watch') {
    // PLAN_167 — its own meaning, not folded into 'waiting': the two share a
    // colour (both "worth knowing, nothing to do now") but not a mark, and
    // sharing the meaning made them share the mark too, so a countdown chip
    // and a findings chip drew identically.
    $meaning = 'watch';
  } else {
    return '';
  }

  $cls = [
    'update'   => 'staxx-updatepill--update',
    'newbuild' => 'staxx-updatepill--newbuild',
    'waiting'  => 'staxx-updatepill--waiting',
    'failing'  => 'staxx-updatepill--failing',
    'notfound' => 'staxx-updatepill--notfound',
    'notinstalled' => 'staxx-updatepill--notinstalled',
    // Same blue as 'waiting' on purpose (§3's "worth knowing, nothing to do
    // now") — only the mark tells the two apart.
    'watch'    => 'staxx-updatepill--waiting',
  ][$meaning];
  $mark = [
    'update'   => 'cloud',
    'newbuild' => 'diamond',
    'waiting'  => 'clock',
    'failing'  => 'warn',
    'notfound' => 'question',
    'notinstalled' => 'question',
    'watch'    => 'page',
  ][$meaning];

  $count   = (int)($u['count'] ?? 0);
  $version = (string)($u['version'] ?? '');
  // The chip's own text: a count where there is more than one thing to
  // report, a version where the meaning is an update or a new build and one
  // is known, and otherwise nothing — the mark alone says what kind of chip
  // this is (PLAN_161). A waiting chip with a countdown due leaves its text
  // to the browser, which paints the ticking figure in on top of this.
  // $chipWords marks text that is a phrase (a version, a countdown) rather
  // than a count, so the phone card can show the chip as its icon alone. The
  // countdown is painted in by the browser, hence true for it as well.
  $chipWords = false;
  if ($meaning === 'waiting' && $due > 0) {
    $chipText = '';
    $chipWords = true;
  } elseif ($meaning === 'watch') {
    // Adrian's ruling, 2026-09-18: this chip shows its count as text — it is
    // not a countdown, so there is nothing for the browser to paint over it.
    // Checked ahead of the plain $count>1 branch below so that generic rule
    // never gets a chance to swallow this one.
    $chipText = (string)($u['watch'] ?? 0);
  } elseif ($count > 1) {
    $chipText = (string)$count;
  } elseif (($meaning === 'update' || $meaning === 'newbuild') && $version !== '') {
    $chipText = $version;
    $chipWords = true;
  } else {
    $chipText = '';
  }
  $chipText = htmlspecialchars($chipText);

  // aria-label carries the sentence the chip used to print on its face —
  // the label, plus the same " (N)" suffix stacks.js's own paintUpdatePill()
  // adds when there is a count but the label itself names no number.
  $ariaLabel = (string)($u['label'] ?? '');
  if ($count > 1 && !preg_match('/\d/', $ariaLabel)) $ariaLabel .= ' ('.$count.')';
  $ariaAttr = $ariaLabel !== '' ? ' aria-label="'.htmlspecialchars($ariaLabel).'"' : '';

  $image  = htmlspecialchars((string)($u['image'] ?? ''));
  // Same ^https?:// gate every href in this file uses (see
  // staxx_row_actions_html() below) — stacks.js opens this value with
  // window.open(), so an unrecognised scheme is dropped here rather than
  // trusted through to it.
  $rawSource = (string)($u['source'] ?? '');
  $source = preg_match('~^https?://~i', $rawSource) ? htmlspecialchars($rawSource) : '';
  $title  = (string)($u['tip'] ?? '');
  // PLAN_90 Stage 3b — the full explanation for a flagged image (repeated
  // failure, not found, unsupported). A note describes one image, so a
  // folder row (its updates are a queue, not one image — $pressable false)
  // must never show one, whatever the caller happened to pass in.
  $note = $pressable ? (string)($u['note'] ?? '') : '';
  $noteAttr = $note !== '' ? ' data-update-note="'.htmlspecialchars($note).'"' : '';
  // The note is appended to the existing tip rather than replacing it, so
  // hovering still gives the version tip where there is one, plus why
  // nothing is happening.
  $titleBits = array_filter([$title, $note], function ($s) { return $s !== ''; });
  // A data attribute, not title: stacks.js draws these words in its own hover
  // card, and a title on the same element makes the browser show them twice.
  $titleAttr = $titleBits ? ' data-update-tip="'.htmlspecialchars(implode("\n\n", $titleBits)).'"' : '';

  // Only `update` becomes a real button, and only where a press has somewhere
  // to go. Every other state is text, and a button that can only ever do
  // nothing is worse than a span — `rebuild` is deliberately among them,
  // because rebuilding names one service and a stack row cannot. Classes and
  // data-update-* attributes are identical either way, so stacks.js's
  // paintUpdatePill()/paintPillClock() need no change: both read the pill by
  // its class, never by its tag.
  $tag = ($pressable && $state === 'update') ? 'button' : 'span';
  $typeAttr = $tag === 'button' ? ' type="button"' : '';

  // The clock's own three values, written here as well as by the browser so a
  // countdown is right in the very first render rather than only once the
  // updates poll has been round. paintPillClock() in stacks.js reads exactly
  // these, and `back` is what lets the row menu hide roll back when there is
  // nothing kept to roll back to.
  // A noted pill (a chip's worth of "why" backed by a full sentence) gets
  // its own modifier so it reads as more wrong than a plain quiet error,
  // without inventing a new state — the state is still 'error'.
  $cls .= $note !== '' ? ' staxx-updatepill--noted' : '';

  // PLAN_127 — the hover card's own facts, one data attribute each so the
  // browser can lay them out as a table instead of parsing them back out of
  // the sentence in $title above. `data-update-cadence-why` is named apart
  // from the existing `data-update-why` above (the failed-pull chip) since
  // the two describe different things and both can be present on one pill.
  // Absent facts are omitted rather than written empty, so the card can tell
  // "no such row" from "row present but blank".
  $cardAttrs = '';
  foreach ([
    'running'     => (string)($u['was'] ?? ''),
    'available'   => (string)($u['version'] ?? ''),
    'asked'       => (string)($u['askedWords'] ?? ''),
    'next'        => (string)($u['nextWords'] ?? ''),
    'interval'    => (string)($u['intervalWords'] ?? ''),
    'cadence-why' => (string)($u['cadenceWhy'] ?? ''),
  ] as $attr => $val) {
    if ($val !== '') $cardAttrs .= ' data-update-'.$attr.'="'.htmlspecialchars($val).'"';
  }
  // Card 01a08d12 — which stacks a folder roll-up speaks for, so the hover
  // card can list them by name instead of just a count. Empty on every other
  // pill (staxx_updates_aggregate() only fills it in for a folder), so it is
  // written the same way the other optional facts above are: omitted rather
  // than an empty "[]", so the browser can tell "no children" from "not this
  // kind of pill" if it ever needs to.
  $children = (array)($u['children'] ?? []);
  if ($children) {
    $cardAttrs .= ' data-update-children="'.htmlspecialchars(json_encode($children)).'"';
  }

  // Same "omitted rather than written empty" convention as $noteAttr/$titleAttr
  // above, so the browser can tell "no findings" from "not this kind of chip".
  $watchAttr = isset($u['watch']) ? ' data-update-watch="'.(int)$u['watch'].'"' : '';

  $chip = '<span class="staxx-chipmark" data-mark="'.$mark.'" aria-hidden="true"></span>'
        . '<span class="staxx-chiptext'.($chipWords ? ' staxx-chip-words' : '').'">'.$chipText.'</span>';

  return '<'.$tag.' class="staxx-updatepill '.$cls.'"'.$typeAttr
       . $ariaAttr
       . ' data-update-state="'.htmlspecialchars($state).'"'
       . ' data-update-count="'.$count.'"'
       . ' data-update-image="'.$image.'"'
       . ' data-update-source="'.$source.'"'
       . ' data-update-due="'.(int)($u['due'] ?? 0).'"'
       . ' data-update-hold="'.(!empty($u['hold']) ? '1' : '0').'"'
       . ' data-update-back="'.(!empty($u['back']) ? '1' : '0').'"'
       . ' data-update-why="'.htmlspecialchars((string)($u['why'] ?? '')).'"'
       . ' data-update-suggest="'.htmlspecialchars((string)($u['suggest'] ?? '')).'"'
       . $cardAttrs
       . $noteAttr
       . $watchAttr
       . $titleAttr.'>'.$chip.'</'.$tag.'>';
}

/**
 * PLAN_62 Stage 3 — how many things this stack's author-example comparison
 * found worth a look, straight off the state file Stage 2 already wrote.
 * No network and no compose parsing here — just counting an array that is
 * already there, so this costs nothing extra on every row of every render.
 */
function staxx_watch_count_for_stack(string $stack): int {
  $watch = (array)(staxx_update_state()['stacks'][$stack]['watch'] ?? []);
  $count = 0;
  // PLAN_62 Stage 4 — a dismissed finding must not still swell this count;
  // staxx_watch_active_findings() is the one place that decides "dismissed",
  // shared with the field grafts and the combined report below.
  foreach ($watch as $entry) {
    if (is_array($entry)) $count += count(staxx_watch_active_findings($entry));
  }
  return $count;
}

/**
 * PLAN_144 — lifted out of the folder render so action.php's `updates` reply
 * can sum the same stacks the table did; two call sites computing this
 * separately is how the reply used to contradict the pill the table drew.
 */
function staxx_watch_count_for_folder(string $folder): int {
  $count = 0;
  foreach (staxx_scan_stacks()['stacks'] as $watchStack) {
    if (strpos($watchStack['rel'], $folder.'/') === 0) $count += staxx_watch_count_for_stack($watchStack['rel']);
  }
  return $count;
}

/**
 * Overlays a "N to look at" pill onto one already computed by
 * staxx_updates_for_row()/staxx_updates_for_folder() — the same way PLAN_61's
 * 'moved' is promoted only from 'current' (see
 * staxx_updates_apply_service_state()), so this can never outrank a real
 * problem. Kept here rather than in Updates.php's own rank table on purpose:
 * this is presentation only, and nothing else in the plugin (the notifier,
 * the check pass itself) needs to know a row looks this way.
 */
function staxx_watch_apply_pill(array $u, int $count): array {
  if ($count <= 0) return $u;
  if (!in_array($u['state'] ?? 'unknown', ['unknown', 'current'], true)) return $u;
  $u['state'] = 'watch';
  $u['label'] = $count.' to look at';
  // PLAN_167 — the number the chip's face needs, kept apart from 'count'
  // above: that key already means "how many stacks a folder roll-up speaks
  // for" and feeds a different branch below.
  $u['watch'] = $count;
  $u['tip']   = $count === 1
    ? 'The author\'s published example does one thing differently here that this file does not. '
    . 'Open the stack to see it.'
    : 'The author\'s published example does '.$count.' things differently here that this file '
    . 'does not. Open the stack to see them.';
  return $u;
}

/**
 * PLAN_85 — joins service names into one clause naming all of them: "fldb",
 * "fldb" and "adminer", or "fldb", "adminer" and "cron" for three or more.
 * Plain double quotes, matching how this file already quotes a stack's own
 * name back to the user (e.g. the "already exists" refusal in action.php).
 */
function staxx_watch_join_names(array $names): string {
  $quoted = array_map(static fn($n) => '"'.$n.'"', $names);
  if (count($quoted) === 1) return $quoted[0];
  $last = array_pop($quoted);
  return implode(', ', $quoted).' and '.$last;
}

/**
 * PLAN_62 Stage 3 — this stack's Stage-2 findings, reshaped for the `read`
 * reply: per service, the settings the author's own example adds or drops;
 * plus one sentence for every image that could not be compared at all,
 * worded as a fact ("this author publishes no example"), never a failure.
 * A pure read of the state file and the compose metadata staxx_compose_meta()
 * already caches — no network, so opening the editor costs nothing extra.
 *
 * @return array{findings: array<string, array>, notes: string[]}
 */
function staxx_watch_for_stack(string $stack): array {
  $empty = ['findings' => [], 'notes' => []];

  $file = staxx_stack_compose_map()[$stack] ?? '';
  $meta = $file !== '' ? staxx_compose_meta($file) : ['ok' => false, 'services' => []];
  if (!$meta['ok']) return $empty;

  $state       = staxx_update_state();
  $stackWatch  = (array)($state['stacks'][$stack]['watch'] ?? []);
  $imagesState = (array)$state['images'];

  $findings = [];
  $notes    = [];

  // Collected before any lookup: an image-level reason is said once even when
  // several services here share it (PLAN_85 — and now names all of them, so
  // "nobody needs to be told twice" no longer costs "told about nobody").
  $imageServices = [];
  foreach ($meta['services'] as $svc => $svcMeta) {
    $image = trim((string)($svcMeta['image'] ?? ''));
    if ($image === '') continue;
    $imageServices[$image][] = $svc;
  }

  foreach ($imageServices as $image => $services) {
    $svc   = $services[0];
    $entry = $stackWatch[$image] ?? null;
    // PLAN_62 Stage 4 — a dismissed finding is left out here too, the same
    // filter the row's count and the combined report both go through.
    $active = is_array($entry) ? staxx_watch_active_findings($entry) : [];
    if ($active !== []) {
      foreach ($active as $f) {
        // 'image' rides along so a dismiss button can name exactly what
        // staxx_watch_skip() needs (PLAN_62 Stage 4) — the field itself
        // never carries it otherwise, since a service's image is not one of
        // its own settings.
        // 'home_from' rides along for the same reason — where the example's
        // address came from is a property of the image's check, not of the
        // setting, and the browser says so beside a finding whose address was
        // a third party's claim rather than the publisher's own (PLAN_62
        // Stage 5). '' for state written before that was recorded.
        $findings[(string)($f['service'] ?? $svc)][] = [
          'setting'   => (string)($f['setting'] ?? ''),
          'side'      => (string)($f['side'] ?? ''),
          'image'     => $image,
          'home_from' => (string)($entry['home_from'] ?? ''),
        ];
      }
      continue;
    }

    // Nothing to graft onto a field — either the comparison genuinely found
    // no differences (silence, correctly), or it could not even be
    // attempted. staxx_watch_compare() records the former reason on the
    // stack's own entry; staxx_watch_check() records the latter on the
    // image's, since discovery is a property of the image, not this stack.
    $reason = '';
    if (is_array($entry) && ($entry['compare_error'] ?? '') !== '') {
      $reason = (string)$entry['compare_error'];
    } elseif (($imagesState[$image]['watch']['reason'] ?? '') !== '') {
      $reason = (string)$imagesState[$image]['watch']['reason'];
    }
    // PLAN_85 — the reason is a sentence fragment worded about "this image"
    // generically ("no known project home for this image"); rather than
    // rewrite that wording per reason, the service name(s) are appended as
    // their own clause, which reads correctly for every reason in the list.
    if ($reason !== '') {
      $named = staxx_watch_join_names($services);
      $notes[] = ucfirst($reason).', used by '.$named.'.';
    }
  }

  return ['findings' => $findings, 'notes' => $notes];
}

/**
 * One icon per service, for the editor's heading row.
 *
 * Every service goes through staxx_service_icon(), the single chain the grid
 * itself uses (see its own comment for the precedence), so the editor and the
 * grid never disagree about the same stack's face.
 *
 * @return array<string, array{html: string, q: string}>
 */
function staxx_service_icons_for_stack(string $stack): array {
  $file = staxx_stack_compose_map()[$stack] ?? '';
  if ($file === '') return [];
  $meta = staxx_compose_meta($file);
  if (!$meta['ok']) return [];

  $dir = dirname($file);
  $out = [];

  foreach ($meta['services'] as $svc => $svcMeta) {
    $icon  = (string)($svcMeta['x']['icon'] ?? '');
    $image = trim((string)($svcMeta['image'] ?? ''));

    $resolved = staxx_service_icon($icon, $dir, $image, $svc, $stack);

    $out[$svc] = [
      'html' => staxx_icon_tile($resolved, $svc),
      'q'    => $image !== '' ? (staxx_icon_candidates($image)[0] ?? '') : '',
    ];
  }
  return $out;
}

/**
 * PLAN_86 — the walk that finds services worth an icon and downloads one
 * straight into that stack's own .staxx folder as it goes: an item is only
 * ever offered once the picture it names is already sitting there.
 *
 * Skips, quietly, each for its own reason: a stack in $skip (the editor is
 * open on it right now); a stack whose compose file did not parse; a service
 * that already records an icon (never overwritten, ever); a service with no
 * image and no address either; a name staxx_icon_match() cannot place; and a
 * fetch that failed for any reason. None of those stop the walk — only the
 * cap does, and nothing here runs at all with icon lookups switched off.
 *
 * Three qualifying cases: a service with no icon at all, matched from its
 * image name (PLAN_86); one whose icon field names a ./.staxx picture that
 * is no longer there, matched the same way and carrying `missing` so the
 * browser replaces the stale path without a "was" comment; and one whose
 * icon field already holds a plain `http(s)://` address (PLAN_146), which is fetched and swapped for the copy
 * now living inside the stack. Such an item carries `was`, the address
 * exactly as the author typed it, so the browser can keep it in a comment
 * rather than dropping it.
 *
 * Same $svc/$image and $s['rel'] the grid's own child rows are matched
 * against (see staxx_stack_tile()), so what gets recorded is exactly what
 * the grid was already showing, never a fresh guess.
 *
 * @return array<int, array{stack:string, service:string, file:string, was?:string, missing?:bool}>
 */
function staxx_icon_adopt_sweep(array $skip, int $cap, bool &$done): array {
  $done = true;
  if (!staxx_icon_fetching()) return [];

  // Refreshed here rather than on a schedule: this walk is the one moment
  // the plugin is already allowed to be slow (it is a background sweep, not
  // a page render), and a stale index only ever means a missing match,
  // never a wrong one.
  if (staxx_icon_index_stale()) staxx_icon_index_refresh();

  $skip   = array_flip($skip);
  $out    = [];
  $cutoff = false;

  foreach (staxx_scan_stacks()['stacks'] as $s) {
    if (isset($skip[$s['rel']])) continue;

    $file = $s['file'];
    if ($file === '') continue;

    $meta = staxx_compose_meta($file);
    if (!$meta['ok']) continue;

    foreach ($meta['services'] as $svc => $svcMeta) {
      $icon = trim((string)($svcMeta['x']['icon'] ?? ''));

      // A hand-picked ./.staxx picture that has gone missing is matched like
      // an empty value; one that is there is never touched.
      $lost = $icon !== '' && staxx_icon_file_missing($icon, $s['dir']);
      if ($icon === '' || $lost) {
        $image = trim((string)($svcMeta['image'] ?? ''));
        if ($image === '') continue;

        // $s['rel'], not the leaf: a stack row's 'name' IS its path under
        // the root, and that is what the grid hands staxx_icon_match() as
        // its last candidate. Passing the leaf here instead would let a
        // stack inside a folder match something the grid never showed, and
        // recording that would change what it looks like — the one thing
        // this must not do.
        $ref = staxx_icon_match($image, $svc, $s['rel']);
        if ($ref === '') continue;
        if (staxx_icon_missed($ref)) continue;

        $error = '';
        $written = staxx_icon_fetch_and_write($s['dir'], $svc, '', $ref, $ref, $error);
        if ($written === '') continue;
        $item = ['stack' => $s['rel'], 'service' => $svc, 'file' => $written];
        if ($lost) $item['missing'] = true;
      } elseif (preg_match('#^https?://#i', $icon)) {
        $remote  = staxx_icon_raw_url($icon);
        $failRef = 'url-'.md5($remote);
        if (staxx_icon_missed($failRef)) continue;

        $error = '';
        $written = staxx_icon_fetch_and_write($s['dir'], $svc, $remote, '', $failRef, $error);
        if ($written === '') continue;
        $item = ['stack' => $s['rel'], 'service' => $svc, 'file' => $written, 'was' => $icon];
      } else {
        continue;
      }

      $out[] = $item;
      if (count($out) >= $cap) { $cutoff = true; break 2; }
    }
  }

  // Only a cap-cut walk is unfinished — one that ran out of stacks and
  // services on its own has genuinely seen everything there is.
  $done = !$cutoff;
  return $out;
}

/**
 * The web page and logs buttons drawn under a row's icon.
 *
 * One renderer for both row types: a stack row and a container row need the
 * same two buttons pointed at different targets, and writing the markup twice
 * would be two copies to keep in sync rather than one. Hidden entirely by the
 * caller for a stack awaiting review, alongside the run verbs.
 *
 * @param string $stack   the stack's name — data-stack on both buttons
 * @param string $service the service name, or '' on the stack row (whose logs
 *                         button means "every service")
 * @param string $url     staxx_webui_url() for the one service this button
 *                         speaks for, or '' when there is none
 * @param bool   $running whether that service's own container is running
 * @param string $offWhy  why the web button is off when $url is ''; ignored
 *                         when $url is set (then it is always "not running")
 * @param string $project the service's (or, on the stack row, the one
 *                         candidate's) resolved project-page URL, or '' —
 *                         every row gets all four chips, Repo and CA
 *                         disabled the same way WebUI is when there is
 *                         nothing to link to
 * @param string $support the service's resolved support/forum-thread URL, or ''
 * @param string $linksOffWhy why Repo/CA are off, used for both chips alike
 *                         since a stack's reason for having neither is one
 *                         reason, not two; '' keeps the default per-chip
 *                         sentence ("no project page" / "no support thread")
 */
function staxx_row_actions_html(string $stack, string $service, string $url, bool $running, string $offWhy, string $project = '', string $support = '', string $linksOffWhy = ''): string {
  $label = _('Open web page');

  // Checked here as well as in staxx_webui_url(), which is the only caller
  // that has any business producing one — because this is the function that
  // writes an href, and the value behind it comes out of a file the user can
  // type anything into. Escaping is not enough on its own: a `javascript:`
  // URL contains nothing that needs escaping and would still run on click.
  // The one place that emits the attribute is the right place to be sure.
  if (!preg_match('~^https?://~i', $url)) $url = '';

  // Named in words rather than by an icon, and the pair sized to match each
  // other by the stylesheet's grid — an external-link glyph and a document
  // glyph are not something anybody reads at 11px beside a container tile.
  // Web button first: the pair is stacked, and the one that opens the app
  // belongs above the one that explains why it will not.
  $webText  = _('WebUI');
  $logsWord = _('Logs');

  if ($url !== '' && $running) {
    $web = '<a class="staxx-webbtn" href="'.htmlspecialchars($url).'"'
         . ' target="_blank" rel="noopener" title="'.htmlspecialchars($label).'">'
         . htmlspecialchars($webText).'</a>';
  } else {
    // $url set but not running says one thing; no $url at all (or, on the
    // stack row, more than one candidate) says another — the caller knows
    // which applies here.
    $why = $url !== '' ? _('Start the container to open its web page.') : $offWhy;
    $web = '<span class="staxx-webbtn staxx-webbtn--off" title="'.htmlspecialchars($why).'">'
         . htmlspecialchars($webText).'</span>';
  }

  $svcAttr  = $service !== '' ? ' data-service="'.htmlspecialchars($service).'"' : '';
  $logsText = _('View logs');
  // Never disabled — logs are worth reading precisely when something is not
  // running, which is the one moment a disabled button would hide them.
  $logs = '<button type="button" class="staxx-logsbtn" data-logs="'.htmlspecialchars($stack).'"'.$svcAttr
        . ' title="'.htmlspecialchars($logsText).'">'
        . htmlspecialchars($logsWord).'</button>';

  // Repo and CA: the same href gate as WebUI above (a `javascript:` URL has
  // nothing to escape and would still run on click). Greyed and inert rather
  // than omitted when there is nothing to link to, same as WebUI's own
  // disabled shape above — so the icon column never reflows depending on
  // whether this image happens to carry a project page or a support thread.
  // Every row builds both chips, stack and service alike: the stack row
  // either has one clear candidate (mirroring $url/$running above) or shares
  // one reason via $linksOffWhy for having neither.
  // Both link values come out of a registry label or a third-party feed, so
  // they are escaped exactly like every other stranger's text this file
  // prints.
  if ($project !== '' && preg_match('~^https?://~i', $project)) {
    $repo = '<a class="staxx-webbtn" href="'.htmlspecialchars($project).'"'
          . ' target="_blank" rel="noopener" title="'.htmlspecialchars(_('Open the project page')).'">'
          . htmlspecialchars(_('Repo')).'</a>';
  } else {
    $repoWhy = $linksOffWhy !== '' ? $linksOffWhy : _('This image has no project page to open.');
    $repo = '<span class="staxx-webbtn staxx-webbtn--off" title="'.htmlspecialchars($repoWhy).'">'
          . htmlspecialchars(_('Repo')).'</span>';
  }

  if ($support !== '' && preg_match('~^https?://~i', $support)) {
    $ca = '<a class="staxx-webbtn" href="'.htmlspecialchars($support).'"'
        . ' target="_blank" rel="noopener" title="'.htmlspecialchars(_('Open the support thread')).'">'
        . htmlspecialchars(_('CA')).'</a>';
  } else {
    $caWhy = $linksOffWhy !== '' ? $linksOffWhy : _('This image has no support thread to open.');
    $ca = '<span class="staxx-webbtn staxx-webbtn--off" title="'.htmlspecialchars($caWhy).'">'
        . htmlspecialchars(_('CA')).'</span>';
  }

  // Every row carries all four chips, enabled or disabled, so the 2x2 block
  // is the same size on a stack row as on a service row. See
  // .staxx-rowactions--wide in sheets/staxx.css.
  return '<span class="staxx-rowactions staxx-rowactions--wide">'.$web.$logs.$repo.$ca.'</span>';
}

/**
 * The containers to list underneath a stack, one row each.
 *
 * Two sources have to be reconciled, and neither alone is enough. The compose
 * file says which services SHOULD exist, and is the only source at all before a
 * stack has ever been started. Docker says which containers DO exist, including
 * ones that are stopped, and is the only source of their real state.
 *
 * Declared services come first so the compose file's own ordering survives, and
 * anything docker knows about is then merged onto it.
 *
 * @return array<int, array{key:string, service:string, name:string, id:string,
 *                          image:string, icon:string, webui:string, project:string,
 *                          support:string, state:string, status:string, exists:bool}>
 */
function staxx_stack_children(array $s): array {
  // Memoised on the stack's name: the folder strip and the stack row both ask
  // for the same stack's children within one request, and nothing here can
  // change under a stack mid-request, so the second call is free rather than
  // re-reading the compose file and re-merging docker's view of it again.
  static $memo = [];
  if (isset($memo[$s['name']])) return $memo[$s['name']];

  $containers = staxx_stack_containers($s);

  // What the compose file declares, which is the only source for a service that
  // has never been started: no container means docker has no image name for it,
  // and no image name means no icon until the first time it runs.
  //
  // $stackX rides along for project/support: those keys are the older,
  // stack-level form of the metadata and have to keep working for a service
  // that never got its own copy. $declared is already in hand for icon and
  // webui, so reading it costs nothing extra — staxx_compose_meta() is the
  // one call every row here already relies on, cached on disk.
  $meta     = $s['file'] !== '' ? staxx_compose_meta($s['file']) : ['services' => [], 'x' => []];
  $declared = $meta['services'];
  $stackX   = $meta['x'];

  $rows = [];
  $hostIp = staxx_host_ip();

  // Falls back to compose document order (already $s['services']'s own order)
  // for any service nobody has ever dragged.
  $order = staxx_start_load()['services'][$s['name']] ?? [];
  foreach (staxx_start_sort($s['services'], $order) as $service) {
    $rows[$service] = [
      'key' => $service, 'service' => $service, 'name' => '', 'id' => '',
      'image' => (string)($declared[$service]['image'] ?? ''),
      // What the file asks for, kept alongside docker's answer below so a
      // reader can be told the two disagree — never re-read here.
      'declared' => (string)($declared[$service]['image'] ?? ''),
      // PLAN_150 phase 6 — whether this service builds its own image, so the
      // "updates itself" row mark can tell a build-only service (it rebuilds
      // when its base image moves) apart from one with neither an image nor
      // a build, which cannot be updated at all.
      'build' => (bool)($declared[$service]['build'] ?? false),
      'icon'  => (string)($declared[$service]['x']['icon'] ?? ''),
      // Read here rather than only where it is drawn, so a service that has
      // never run still has one — declared[$service] is the compose file's
      // own view, nothing docker knows.
      'webui' => staxx_webui_url($declared[$service] ?? [], $hostIp),
      'project' => (string)($declared[$service]['x']['project'] ?? $stackX['project'] ?? ''),
      'support' => (string)($declared[$service]['x']['support'] ?? $stackX['support'] ?? ''),
      'state' => '', 'status' => '', 'exists' => false, 'health' => 'none',
    ];
  }

  // Hoisted rather than called per row: it inspects every container on the
  // server once and is statically cached, so this costs nothing extra — the
  // ports column elsewhere in this render already forces the same call.
  $net = staxx_container_net();

  foreach ($containers as $c) {
    $service = $c['service'] !== '' ? $c['service'] : $c['name'];
    $key     = $service;

    // A service running more than one container — compose replicas — would
    // otherwise overwrite itself and report one container where there are
    // several. Each gets its own row, told apart by container name.
    if (isset($rows[$key]) && $rows[$key]['exists']) $key = $service.'/'.$c['name'];

    // The list is already sorted best first (see staxx_container_net()), so
    // the first entry is the one worth trying; the full record also goes to
    // staxx_webui_url() below, which applies the ticked network on top.
    $addr = $net[$c['id']]['addresses'][0]['ip'] ?? '';

    $rows[$key] = [
      'key'     => $key,
      'service' => $service,
      'name'    => $c['name'],
      'id'      => $c['id'],
      // Docker's image, because that is the one actually running — a compose
      // file edited since the container was created says something else.
      'image'   => $c['image'] !== '' ? $c['image'] : (string)($declared[$service]['image'] ?? ''),
      // What the file asks for right now, so the browser can flag it against
      // the running image above when the two no longer match.
      'declared' => (string)($declared[$service]['image'] ?? ''),
      'icon'    => (string)($declared[$service]['x']['icon'] ?? ''),
      'webui'   => staxx_webui_url(
                     $declared[$service] ?? [], $hostIp,
                     $addr, (string)($net[$c['id']]['mode'] ?? ''), (string)($net[$c['id']]['driver'] ?? ''),
                     $net[$c['id']] ?? []
                   ),
      'project' => (string)($declared[$service]['x']['project'] ?? $stackX['project'] ?? ''),
      'support' => (string)($declared[$service]['x']['support'] ?? $stackX['support'] ?? ''),
      'state'   => $c['state'],
      'status'  => $c['status'],
      'exists'  => true,
      'health'  => $c['health'] ?? 'none',
    ];
  }

  return $memo[$s['name']] = array_values($rows);
}

/**
 * What goes inside one icon tile.
 *
 * Three possibilities, and every one of them draws SOMETHING — a tile that
 * can come out empty is worse than the grey cube this replaces, because an
 * empty square reads as a broken image rather than as an unrecognised
 * container.
 *
 *   a glyph      the compose file asked for a Font Awesome icon by name
 *   a picture    a file already in the stack's own .staxx folder, or loaded
 *                straight from its own address
 *   initials     nothing to show — the compose file names nothing, and
 *                nothing was matched either
 *
 * @param array  $icon from staxx_icon_resolve()
 * @param string $name what the initials and the colour are worked out from
 */
function staxx_icon_tile(array $icon, string $name): string {
  if ($icon['fa'] !== '') {
    $fa = htmlspecialchars($icon['fa']);
    // Class only. Unraid's default-fonts.css carries `[data-icon]:before {
    // font-family: docker-icon !important }`, and that font holds a single glyph
    // — the Docker whale — so a data-icon attribute on a Font Awesome <i> paints
    // an empty box instead of the icon.
    return '<i class="fa '.$fa.'"></i>';
  }

  $tile = staxx_icon_initials($name);

  if ($icon['url'] !== '') {
    // alt is empty on purpose: the row already says the name right beside it,
    // and a screen reader repeating it is noise.
    //
    // The initials travel WITH the picture. A picture hotlinked from an
    // address (the collection's CDN, or one an author pasted) can fail to
    // load — that address moves, or is briefly unreachable — and an image
    // that cannot load is a broken-image box, which looks like a bug.
    // stacks.js listens for that and puts these back.
    return '<img src="'.htmlspecialchars($icon['url']).'" alt=""'
         . ' data-fallback="'.htmlspecialchars($tile['text']).'"'
         . ' data-fallback-colour="'.$tile['colour'].'">';
  }

  return '<span class="staxx-tile staxx-tile--'.$tile['colour'].'">'
       . htmlspecialchars($tile['text']).'</span>';
}

/**
 * Whether a resolved icon is actually a picture, rather than a reference
 * that has already been tried and failed. An address that cannot be
 * downloaded is not an answer: converted Unraid templates carry plenty of
 * these (StirlingPDF's still names a favicon under the project's former
 * "Frooodle" account, which 404s), and a failed download's initials tile was
 * indistinguishable from a stack whose icon had never been set at all. Not
 * a permanent verdict — a reference still waiting on its first fetch keeps
 * it so the page can swap the picture in when it arrives, and a failure
 * marker expires on its own, so a site that was briefly down recovers
 * without anything being edited.
 */
function staxx_icon_usable(array $icon): bool {
  return !($icon['fa'] === '' && $icon['url'] === ''
      && ($icon['ref'] === '' || staxx_icon_missed($icon['ref'])));
}

/**
 * The one place a service's icon gets decided. Every display — the grid
 * row, the folder strip, the editor's heading row — draws whatever this
 * returns rather than guessing anything of its own.
 *
 * A stack has no icon of its own to fall back to (PLAN_105): its picture is
 * a picture of what it contains, so it cannot declare an identity separate
 * from its services. Each step here is tried only when the one before
 * produced nothing usable (staxx_icon_usable()):
 *   1. the service's own stated icon, name only — a guess must never enter
 *      at this step, so no image/service/stack is passed
 *   2. a search from the image name, reached when the service names
 *      nothing at step 1, or names a `./.staxx` picture that is no longer
 *      there (staxx_icon_file_missing()). staxx_icon_resolve() returns
 *      early on any other non-empty stated value, before it would look at
 *      $image/$service/$stack, so the search is not run for those
 *   3. nothing — the caller draws initials, the floor every stack has
 *
 * @return array from staxx_icon_resolve()
 */
function staxx_service_icon(string $svcIcon, string $dir,
                            string $image, string $service, string $stack): array {
  $icon = staxx_icon_resolve($svcIcon, $dir);
  if (staxx_icon_usable($icon)) return $icon;

  $stated = staxx_icon_file_missing($svcIcon, $dir) ? '' : $svcIcon;
  return staxx_icon_resolve($stated, $dir, $image, $service, $stack);
}

/**
 * A stack's tile: the icons of the containers inside it, tiled together.
 *
 * A stack is not one thing, so one logo cannot honestly stand for it. Four is
 * the most that stays legible in a 4.4rem square; beyond that the fourth cell
 * counts what did not fit, the way a photo album cover does.
 *
 * Every child is resolved through staxx_service_icon() — a stack has no icon
 * of its own to feed it (PLAN_105); each service resolves from its own
 * stated icon or its image name alone. Services that resolve to the SAME
 * picture then collapse to one tile: several services all naming the same
 * picture reach that same logo, and four copies of it is a mosaic showing no
 * variety. Collapsing is what lets the row drop that case rather than show it.
 *
 * Keyed on the resolved icon, never on the rendered tile. A tile carries the
 * service's own initials and colour as what a broken picture falls back to,
 * so two services showing one logo render as two different strings and would
 * never match. Services that resolved to NOTHING are exempt: their tiles are
 * their own distinct initials, which is real variety, not a repeat.
 *
 * @param array $kids from staxx_stack_children()
 */
function staxx_stack_tile(array $s, array $kids): string {
  if (!$kids) {
    return '<i class="fa fa-cubes"></i>';
  }

  $tiles = array_column(staxx_stack_icon_tiles($s, $kids), 'html');

  if (count($tiles) === 1) return $tiles[0];

  $extra = count($tiles) - 4;
  if ($extra > 0) {
    $tiles = array_slice($tiles, 0, 3);
    $tiles[] = '<span class="staxx-tile staxx-tile--more">+'.($extra + 1).'</span>';
  }

  return '<span class="staxx-mosaic">'.implode('', $tiles).'</span>';
}

/**
 * Every child of a stack resolved to a tile, collapsing services that reached
 * the SAME picture to one entry. Shared by staxx_stack_tile() (the row
 * mosaic) and staxx_stack_strip_tile() (the folder-strip group) so the
 * collapsing rule — keyed on the resolved icon, never on the rendered tile,
 * with icon-less services exempt because their initials are real variety —
 * lives in one place rather than being copied and risking disagreement. See
 * staxx_stack_tile()'s comment above for the full reasoning.
 *
 * Each entry carries the name it was built from as well as its html: the
 * folder strip labels every icon with its own service, and working that out
 * in a second pass would mean a second copy of the collapsing rule to drift
 * out of step with this one — and every icon resolved twice per render.
 *
 * @param array $kids from staxx_stack_children()
 * @return array<int, array{html: string, name: string}> one per distinct icon, in order
 */
function staxx_stack_icon_tiles(array $s, array $kids): array {
  $out  = [];
  $seen = [];
  foreach ($kids as $kid) {
    $icon = staxx_service_icon($kid['icon'], $s['dir'],
                               $kid['image'], $kid['service'], $s['name']);
    $key  = $icon['fa'].'|'.$icon['url'].'|'.$icon['ref'];
    if ($key !== '||' && isset($seen[$key])) continue;
    $seen[$key] = true;
    $name = $kid['service'] !== '' ? $kid['service'] : $kid['name'];
    $out[] = ['html' => staxx_icon_tile($icon, $name), 'name' => $name];
  }
  return $out;
}

/**
 * A stack's icons at strip size: every distinct service icon in one
 * overlapping cluster that spreads into a small grid on hover ("exploded
 * view") rather than sitting in the row's own tiled mosaic. Shares
 * staxx_stack_tile()'s collapsing rule via staxx_stack_icon_tiles(), so this
 * can never disagree with the row about what counts as "the same picture".
 *
 * Only the collapsed view still caps: three cells, two icons plus a "+N"
 * chip once there are more, since a stack repeats once per row of an
 * already-wrapping folder list and a fourth cell here costs vertical space
 * the row's own mosaic never spends. Exploded has the room a hover affords,
 * so it shows every distinct icon with no cap and no chip — Adrian's call:
 * nobody is expecting one compose file to run twenty services, and if one
 * ever does the grid is allowed to simply grow. Columns still follow
 * ceil(sqrt(n)), just without the old cap of three, so the grid stays roughly
 * square instead of turning into one long row.
 *
 * Every cell either view could ever need is emitted every time — one per
 * distinct icon, plus the collapsed chip should there be more than three —
 * and CSS alone decides which are visible and where they sit. That is what
 * lets hovering animate: nothing already on the page changes what markup
 * exists, only how it is placed.
 *
 * Each cell carries its own position as inline custom properties, since a
 * rule keyed to one fixed icon count could not cover every stack: --fg-i is
 * which slot it stacks into while collapsed, --fg-x/--fg-y are its exploded
 * column and row. The three numbers that size the surrounding boxes —
 * --fg-shown, --fg-cols, --fg-rows — come back alongside the markup rather
 * than baked into it, because the item that needs them for its own fixed
 * width is rendered by the caller, not this function.
 *
 * Each cell also carries its own title — the stack's name followed by that
 * cell's service — rather than relying on the item's title alone, so hovering
 * one icon among several says which service it is. The item keeps its own
 * plain stack-name title too: a title on a descendant wins over an
 * ancestor's, so the cell answers once the pointer is on an icon, and the
 * item still answers while the pointer sits between icons.
 *
 * @param array $kids from staxx_stack_children()
 * @return array{html: string, shown: int, cols: int, rows: int}
 */
function staxx_stack_strip_tile(array $s, array $kids): array {
  $leaf = (string)($s['leaf'] ?? '');

  if (!$kids) {
    return [
      'html' => '<span class="staxx-fgroup" style="--fg-cols:1;--fg-rows:1">'
              . '<span class="staxx-fgroup-cell" style="--fg-i:0;--fg-x:0;--fg-y:0">'
              . '<i class="fa fa-cubes"></i></span></span>',
      'shown' => 1, 'cols' => 1, 'rows' => 1,
    ];
  }

  $icons = staxx_stack_icon_tiles($s, $kids);
  $n     = count($icons);

  // Collapsed: two icons, or every icon when there are three or fewer.
  $capShown = $n > 3 ? 2 : $n;
  $capExtra = $n - $capShown; // icons the collapsed chip stands in for

  // Exploded: no cap — every distinct icon gets its own cell.
  $cols = (int)ceil(sqrt($n));
  $rows = (int)ceil($n / $cols);

  // Cells past the collapsed cap park behind the last one collapsed DOES
  // show, so hovering reads as them sliding out from under the stack rather
  // than appearing from nowhere.
  $parkAt = max($capShown - 1, 0);

  $cells = [];
  for ($i = 0; $i < $n; $i++) {
    $reveal = $i >= $capShown ? ' staxx-fgroup-cell--reveal' : '';
    $svc    = $icons[$i]['name'];
    $title  = ($leaf !== '' && $svc !== '') ? sprintf(_('%s – %s'), $leaf, $svc) : ($leaf !== '' ? $leaf : $svc);
    $cells[] = '<span class="staxx-fgroup-cell'.$reveal.'" style="--fg-i:'
             . min($i, $parkAt).';--fg-x:'.($i % $cols).';--fg-y:'.intdiv($i, $cols).'"'
             . ' title="'.htmlspecialchars($title).'">'
             . $icons[$i]['html'].'</span>';
  }
  if ($capExtra > 0) {
    $capTitle = sprintf(_('%s – %d more'), $leaf, $capExtra);
    $cells[] = '<span class="staxx-fgroup-cell staxx-fgroup-cell--capchip" style="--fg-i:'.$capShown.'"'
             . ' title="'.htmlspecialchars($capTitle).'">'
             . '<span class="staxx-tile staxx-tile--more">+'.$capExtra.'</span></span>';
  }

  return [
    'html'  => '<span class="staxx-fgroup" style="--fg-cols:'.$cols.';--fg-rows:'.$rows.'">'
             . implode('', $cells) . '</span>',
    'shown' => $capShown + ($capExtra > 0 ? 1 : 0),
    'cols'  => $cols,
    'rows'  => $rows,
  ];
}

/**
 * The drag grip drawn on every folder, stack and container row (PLAN_43).
 *
 * Always drawn, disabled with a reason when dragging cannot mean anything
 * here — the same doctrine staxx_row_actions_html() already argues for the
 * webui/logs pair: omitting it on some rows pulls the name column out of
 * alignment.
 *
 * @param string $kind  'folder', 'stack' or 'service' — matches data-row-grip
 * @param string $label what the aria-label says this grip moves
 */
function staxx_grip_html(string $kind, string $label, bool $disabled, string $disabledWhy): string {
  $title = $disabled ? $disabledWhy : _('Drag to reorder, or use the up and down arrow keys');
  $cls   = 'staxx-grip'.($disabled ? ' staxx-grip--off' : '');
  return '<button type="button" class="'.$cls.'" data-row-grip="'.htmlspecialchars($kind).'"'
       . ($disabled ? ' disabled' : '')
       . ' title="'.htmlspecialchars($title).'"'
       . ' aria-label="'.htmlspecialchars(sprintf(_('Reorder %s'), $label)).'">'
       . '<i class="fa fa-bars"></i></button>';
}

/**
 * The sentence a boot marker's title carries — one thing said plainly rather
 * than a code the reader has to look up, since this is the only place that
 * says whether a row starts at boot at all.
 *
 * @param string $mode        'all'/'on', 'some', or 'none'/'off'
 * @param string $groupNoun   what "some of its ___ start at boot" fills in —
 *                             'stacks' for a folder, 'services' for a stack;
 *                             unused (and left '') for a single container.
 */
function staxx_boot_title(string $mode, int $wait, bool $interleaved, string $groupNoun): string {
  if ($mode === 'all' || $mode === 'on') {
    $text = $wait > 0
      ? sprintf(_('Starts at boot, then waits %d seconds before the next one starts.'), $wait)
      : _('Starts at boot.');
  } elseif ($mode === 'some') {
    $text = sprintf(_('Some of its %s start at boot.'), $groupNoun);
  } else {
    $text = _('Does not start at boot.');
  }

  if ($interleaved) {
    // Only ever true for a stack: a flat autostart list can interleave one
    // stack's lines with another's, which the folder/stack/service tree
    // cannot express — see the module comment in Autostart.php.
    $text .= ' '._("Unraid's own Docker page has this stack's containers out of one run — "
                  . 'StaXX will gather them together the next time anything is dragged.');
  }

  return $text;
}

/**
 * The always-rendered boot marker inside .staxx-nameinfo. Hiding it
 * entirely for the "off" case is left to CSS, keyed off the row's own
 * data-boot attribute — see sheets/staxx.css — because the row element is
 * what the browser actually toggles after a drag or a switch.
 */
function staxx_boot_mark_html(int $wait, string $title): string {
  $waitHtml = $wait > 0
    ? '<span class="staxx-boot-wait">'.htmlspecialchars($wait.'s').'</span>'
    : '';
  return '<span class="staxx-boot" data-boot-mark title="'.htmlspecialchars($title).'">'
       . '<i class="fa fa-bolt"></i>'.$waitHtml.'</span>';
}

/**
 * The small marker on a stack row whose Compose Manager source has changed
 * since it was imported — see staxx_import_drift(). Icon-only with a
 * tooltip, the same shape as staxx_boot_mark_html(), because this is rare
 * enough that spelling it out in a badge on every row would be noise.
 */
function staxx_drift_mark_html(string $title): string {
  return '<span class="staxx-driftmark" title="'.htmlspecialchars($title).'">'
       . '<i class="fa fa-exclamation-triangle"></i></span>';
}

/**
 * PLAN_71 Stage 4a — the "restart pending" chip on a stack row: what is
 * running does not match what the file now says. Deliberately its own
 * classes, never staxx-updatepill's or staxx-driftmark's — those answer two
 * unrelated questions (an image update; an Unraid template moved on since
 * import) and must never look like the same thing as this one.
 *
 * A real button, because pressing it opens an explanation panel (built in
 * stacks.js) — it never restarts anything itself. The data attributes carry
 * everything that panel needs so a press costs nothing further.
 *
 * @param array $p from staxx_restart_pending()
 */
function staxx_pending_chip_html(array $p): string {
  if (($p['state'] ?? '') !== 'pending') return '';

  $title = _('The running containers do not yet reflect what is on screen. Restarting rebuilds them from the file as it stands; nothing is wrong until then.');

  return '<button type="button" class="staxx-pendingchip"'
       . ' data-stack="'.htmlspecialchars((string)($p['stack'] ?? '')).'"'
       . ' data-edited="'.(int)($p['edited'] ?? 0).'"'
       . ' data-changed="'.htmlspecialchars(implode(',', $p['changed'] ?? [])).'"'
       . ' data-absent="'.htmlspecialchars(implode(',', $p['absent'] ?? [])).'"'
       . ' data-leftover="'.htmlspecialchars(implode(',', $p['leftover'] ?? [])).'"'
       . ' aria-label="'.htmlspecialchars($title).'"'
       . ' title="'.htmlspecialchars($title).'">'
       . '<span class="staxx-chipmark" data-mark="refresh" aria-hidden="true"></span>'
       . '<span class="staxx-chiptext"></span></button>';
}

/**
 * Amber chip on a stack row: the stack is set to start at boot but a container
 * it needs does not exist, so Unraid's boot start would skip it without a
 * word. Same amber "needs a look" pill as the health-check-pending one.
 */
function staxx_boot_missing_chip_html(): string {
  $title = _('Set to start at boot, but its containers are missing. Start it to create them.');
  return '<span class="staxx-pill staxx-pill--warn staxx-bootmissing" data-boot-missing="1"'
       . ' title="'.$title.'" aria-label="'.$title.'">'
       . '<span class="staxx-chipmark" data-mark="warn" aria-hidden="true"></span>'
       . '<span class="staxx-chiptext"></span></span>';
}

/** Where the full render leaves the stacks that have the chip, for the cheap refresh to read. */
define('STAXX_BOOT_MISSING_FILE', '/tmp/staxx/boot-missing.json');

/**
 * The same chip's icon-only form for one service row — see
 * staxx_pending_chip_html() above for why this shares no class with the
 * update pill or the drift mark. '' for 'match', 'unknown', or anything this
 * has not been taught about: those are exactly the cases with nothing to
 * report.
 */
function staxx_pending_service_chip_html(string $kind): string {
  $title = [
    'changed'  => _('Settings changed since this started'),
    'absent'   => _('Not started yet'),
    'leftover' => _('No longer in the file'),
  ][$kind] ?? '';
  if ($title === '') return '';

  return '<span class="staxx-pendingchip staxx-pendingchip--service" title="'.htmlspecialchars($title).'"'
       . ' aria-label="'.htmlspecialchars($title).'">'
       . '<span class="staxx-chipmark" data-mark="refresh" aria-hidden="true"></span>'
       . '<span class="staxx-chiptext"></span></span>';
}

/**
 * The small marker beside the image column when the compose file asks for one
 * image and the running container is another — a save that has not yet been
 * followed by a start or restart. Deliberately its own class rather than
 * staxx_drift_mark_html()'s: that one means the Compose Manager project this
 * stack was copied from has changed since, an unrelated fact, and sharing a
 * class would blur the two together.
 *
 * Rendered here AND repainted by applyState() in stacks.js on every state
 * poll, so the marker is right on the very first paint and stays right
 * afterwards without a page reload — see the comment on applyState() for how
 * the two stay in step.
 */
function staxx_image_mismatch_html(string $declared, string $running): string {
  if ($declared === '' || $running === '' || $declared === $running) return '';
  $title = sprintf(
    _('The compose file asks for %s. This container is running %s. Restart it to apply the change.'),
    $declared, $running
  );
  return '<span class="staxx-imgmismatch" title="'.htmlspecialchars($title).'">'
       . '<i class="fa fa-exclamation-triangle"></i></span>';
}

/**
 * The human half of a pinned image's fingerprint — the tag written before the
 * @, since that is the name a person actually recognises. Only when there is
 * none (an image pinned with no tag at all) does this fall back to the first
 * twelve characters of the digest itself, which is the shortest slice of it
 * anyone could still tell apart from another.
 */
function staxx_pin_version(string $image): string {
  $at = strpos($image, '@');
  if ($at === false) return $image;
  $repoTag = substr($image, 0, $at);
  $digest  = substr($image, $at + 1);   // algo:hex, e.g. sha256:abcdef012345...

  // A colon only names a tag when it comes after the last slash — one before
  // it is a registry host's port number (registry.example.com:5000/app).
  $slash = strrpos($repoTag, '/');
  $colon = strrpos($repoTag, ':');
  if ($colon !== false && ($slash === false || $colon > $slash)) {
    return substr($repoTag, $colon + 1);
  }

  $hexColon = strpos($digest, ':');
  $hex      = $hexColon !== false ? substr($digest, $hexColon + 1) : $digest;
  return substr($hex, 0, 12);
}

/**
 * The small marker on a stack row naming any service pinned to an exact
 * build — an image whose value carries an @, so a pull can never move it off
 * that build. Read straight off $kids' own 'declared' field, which is the
 * compose file's own image string already parsed once by
 * staxx_stack_children() — no second read of the file here.
 *
 * Deliberately its own class rather than staxx_drift_mark_html()'s or
 * staxx_image_mismatch_html()'s: this is neither a warning nor a change since
 * import, just a fact worth a quiet note, and sharing either class would say
 * otherwise.
 *
 * @param array $kids from staxx_stack_children()
 */
function staxx_pin_mark_html(array $kids): string {
  $pins = [];
  foreach ($kids as $kid) {
    $image = (string)($kid['declared'] ?? '');
    if (strpos($image, '@') === false) continue;
    $pins[] = ['service' => $kid['service'] !== '' ? $kid['service'] : $kid['name'], 'image' => $image];
  }
  if (!$pins) return '';

  $text = count($pins) === 1
    ? sprintf(_('%s is pinned to %s.'), $pins[0]['service'], staxx_pin_version($pins[0]['image']))
    : sprintf(_('%d services are pinned to an exact build.'), count($pins));

  // Named for a screen reader with a .staxx-sr span, not title alone — title
  // is not reliably read out by assistive tech, and .staxx-sr is this file's
  // existing pattern for an icon that has to carry real text (see
  // staxx_grip_html() and stacks.js's own uses of the same class).
  return '<span class="staxx-pinmark" title="'.htmlspecialchars($text).'">'
       . '<i class="fa fa-thumb-tack"></i>'
       . '<span class="staxx-sr">'.htmlspecialchars($text).'</span></span>';
}

/**
 * PLAN_150 phase 6 — whether one service will install a newer image for
 * itself, unattended: the resolved mode is 'auto', AND it is not pinned to
 * an exact build (a pin means the image cannot move, so the mark would be a
 * lie regardless of what its own mode setting says), AND it has something
 * that could ever move at all — an image, or a build context that rebuilds
 * when its own base image does. A service with neither can never update, so
 * it never earns the mark either, whatever its resolved mode says.
 *
 * Takes $meta directly rather than calling staxx_update_policy() itself:
 * that function looks the file up by name, which the row table has already
 * done once for every row.
 */
function staxx_service_updates_itself(array $meta, string $service, string $declaredImage, bool $hasBuild, array $global): bool {
  if (strpos($declaredImage, '@') !== false) return false;
  if ($declaredImage === '' && !$hasBuild) return false;
  return staxx_update_policy_from_meta($meta, $service, $global)['mode'] === 'auto';
}

/**
 * The green circular-arrows row mark for a container that updates itself —
 * see staxx_service_updates_itself() for what earns it. #3fb950 is the only
 * green anywhere on the page, chosen deliberately apart from the accent
 * orange and the amber mark colours, which both mean "your attention" —
 * this one means the opposite, that nothing here needs pressing.
 */
function staxx_update_mark_html(): string {
  $title = _('Updates itself.');
  return '<span class="staxx-updatemark" title="'.htmlspecialchars($title).'">'
       . '<i class="fa fa-refresh"></i>'
       . '<span class="staxx-sr">'.htmlspecialchars($title).'</span></span>';
}

/**
 * PLAN_176 B5 — an empty placeholder for the per-service DNS mark, drawn
 * only when this service's own expose.domain is set. Never carries a real
 * green/red/grey state itself: NPM and Pi-hole are never asked from here,
 * because this same markup is what every periodic row refresh re-draws, and
 * B5 says that has to stay free of network calls. Filled in by stacks.js's
 * own paintDnsMarks() at page load, after an expose-apply, when an editor
 * opens, and again after every refresh repaint (see that function's own
 * comment for why). $meta is this stack's own staxx_compose_meta() result,
 * read once by the caller and passed in rather than re-read per service.
 */
function staxx_dnsmark_placeholder_html(string $stack, string $service, array $meta): string {
  $x = $meta['services'][$service]['x'] ?? null;
  if ($x === null || staxx_expose_config($x) === null) return '';
  return '<span class="staxx-dnsmark" data-dnsmark="'.htmlspecialchars($stack.'/'.$service).'" hidden></span>';
}

/**
 * PLAN_104 — the mark for a stack with at least one service on a macvlan or
 * ipvlan network that still carries a live `ports:` key. A container with its
 * own address on the LAN cannot have a port published for it, so those ports
 * do nothing whatever Docker does with them — this build ignores them, a
 * newer one refuses the file, and the second is what makes it worth tidying.
 * Either way it is the one case on the row that is a fault, not a fact, hence
 * sharing .staxx-driftmark/.staxx-imgmismatch's accent colour rather than
 * .staxx-pinmark's plain white.
 *
 * $macvlanNames is gathered once per render, never here: unknown means
 * unknown (PLAN_104) — a network this machine has never heard of gets no
 * mark, and guessing macvlan from a name like br0.2 is exactly what the plan
 * rules out.
 *
 * @param array $meta from staxx_compose_meta()
 * @param array<string,bool> $macvlanNames network name => true
 */
function staxx_portmark_html(array $meta, array $macvlanNames): string {
  if (!$macvlanNames) return '';

  $bad = [];
  foreach ($meta['services'] ?? [] as $svc => $sm) {
    if (empty($sm['firstPort'])) continue;   // no live ports: key, nothing to warn about
    foreach ((array)($sm['networks'] ?? []) as $net) {
      if (isset($macvlanNames[$net])) { $bad[] = $svc; break; }
    }
  }
  if (!$bad) return '';

  // Deliberately not "it will not start": on the Docker shipping with Unraid
  // today these containers do start, because this build ignores the ports
  // rather than refusing them, and a warning that contradicts what somebody
  // can plainly see running is a warning they learn to ignore. What is true
  // either way is that the ports do nothing, and that a newer Docker refuses
  // the file outright — which is the reason to tidy it now.
  $text = count($bad) === 1
    ? sprintf(_('%s is on a network that gives it its own address, so the ports the file '
              . 'publishes for it do nothing. A newer Docker refuses a file like this rather '
              . 'than ignoring it. Open the stack to keep them as a note instead.'), $bad[0])
    : sprintf(_('%d services here are on a network that gives them their own address, so the '
              . 'ports the file publishes for them do nothing. A newer Docker refuses a file '
              . 'like this rather than ignoring it. Open the stack to keep them as notes '
              . 'instead.'), count($bad));

  // Same icon-only shape as .staxx-driftmark — the tooltip and the .staxx-sr
  // span already carry the whole sentence.
  return '<span class="staxx-portmark" title="'.htmlspecialchars($text).'">'
       . '<i class="fa fa-exclamation-triangle"></i>'
       . '<span class="staxx-sr">'.htmlspecialchars($text).'</span></span>';
}

/**
 * The row of column titles — PLAN_120 moved it off the top of the grid and
 * into staxx_render_rows(), which now prints one copy inside every folder and
 * one more above the loose stacks, so it needed a name of its own to call
 * from more than one place. The cells themselves are unchanged from the
 * single copy StacksPage.php used to hold: eight columnheader cells, with
 * data-stat on the four figure columns so the GPU one can still be hidden
 * page-wide by attribute.
 */
function staxx_header_row_html(): string {
  return '<div class="staxx-row staxx-head-row" role="row">'
       // PLAN_157 decision 1 — staxx-head--name/--state/--address each pull
       // the heading to the left edge of what is underneath it, the same way
       // staxx-head--services already did. See the matching CSS in
       // staxx.css for what each one actually adds.
       . '<span class="staxx-cell staxx-head--name" role="columnheader">'._('Stack').'</span>'
       // staxx-head--services (not staxx-cell--services, which the row cells
       // below carry for their two-row span and column width — reusing it
       // here would drag those layout rules onto the heading too) just
       // left-aligns this one heading, to sit over the left-aligned service
       // names beneath it rather than centred above them.
       . '<span class="staxx-cell staxx-head--services" role="columnheader">'._('Services').'</span>'
       . '<span class="staxx-cell staxx-head--state" role="columnheader">'._('State').'</span>'
       . '<span class="staxx-cell staxx-head--address" role="columnheader">'._('Address').'</span>'
       . '<span class="staxx-cell staxx-num" role="columnheader" data-stat="cpu">'._('CPU').'</span>'
       . '<span class="staxx-cell staxx-num" role="columnheader" data-stat="mem">'._('Memory').'</span>'
       . '<span class="staxx-cell staxx-num" role="columnheader" data-stat="net">'._('Network').'</span>'
       // data-stat on the heading too, so the whole column can be hidden
       // with one rule when nothing on the page has a GPU.
       . '<span class="staxx-cell staxx-num" role="columnheader" data-stat="gpu">'._('GPU').'</span>'
       . '</div>';
}

/**
 * The two "bring my stacks back" cards, PLAN_103 addendum Phase 1. Centred
 * in the grid area rather than the top notice slot other banners use — see
 * staxx_render_rows()'s own `if (!$rows)` branch for when each is chosen.
 * Card text is exact: agreed word for word with Adrian on 2026-09-11.
 *
 * @param string $kind  'missing' (card one) or 'empty' (card two)
 * @param array  $shelf staxx_boot_shelf_summary()'s own shape; only needed
 *                       (and only fetched by the caller) for 'empty'.
 */
function staxx_boot_recovery_card(string $kind, array $shelf = []): string {
  $storePath = staxx_store_root();
  $shelfPath = staxx_boot_copy_root();
  $count     = $shelf['count'] ?? 0;

  if ($kind === 'missing') {
    $buttons = '';
    $offer   = '';
    if ($count > 0) {
      $offer = '<p>'
             . sprintf(
                 _('If the drive that held it is gone for good, choose a new place for the data store. Copies of %s on the flash drive at %s, and StaXX will offer to bring them back into the new store as soon as you have chosen it.'),
                 ($count === 1 ? '1 stack are' : $count.' stacks are'),
                 '<code>'.htmlspecialchars($shelfPath).'</code>'
               )
             . '</p>';
      $buttons = '<div class="staxx-buttons staxx-buttons--inline">'
               . '<button type="button" class="staxx-btn staxx-btn--primary" id="staxx-recovery-choose">'._('Choose a new place for the data store').'</button>'
               . '<button type="button" class="staxx-btn" id="staxx-recovery-showme" data-kind="missing">'._('Show me the copies').'</button>'
               . '</div>';
    }
    return '<div class="staxx-row" role="row"><div class="staxx-cell staxx-recovery-cell" role="gridcell">'
         . '<div class="staxx-notice staxx-notice--card" data-notice-kind="warn">'
         . '<i class="fa fa-exclamation-triangle" aria-hidden="true"></i>'
         . '<h3>'._('StaXX cannot reach its data store.').'</h3>'
         . '<p>'.sprintf(_('It was at %s, and that place is not there right now.'), '<code>'.htmlspecialchars($storePath).'</code>').'</p>'
         . '<p>'._('If the array is still starting, this puts itself right in a moment and nothing has been lost.').'</p>'
         . $offer
         . '<p>'._('Its settings lived in the old store, so a new one starts from the shipped defaults, the same as a first install. If the old place ever comes back, StaXX stays with the new one and ignores it.').'</p>'
         . $buttons
         . '</div></div></div>';
  }

  // 'empty' — card two. Only ever drawn when $shelf['count'] > 0, guaranteed
  // by the caller, so no empty-shelf branch is needed here.
  $newest = $shelf['newest'] ?? null;
  $oldest = $shelf['oldest'] ?? null;
  $dateFmt = 'j F Y \a\t H:i';
  $newestTxt = $newest !== null ? date($dateFmt, $newest) : _('an unknown time');
  $oldestTxt = $oldest !== null ? date('j F Y', $oldest) : _('an unknown time');
  $countTxt  = $count === 1 ? _('1 stack is') : $count.' '._('stacks are');

  return '<div class="staxx-row" role="row"><div class="staxx-cell staxx-recovery-cell" role="gridcell">'
       . '<div class="staxx-notice staxx-notice--card" data-notice-kind="info">'
       . '<i class="fa fa-life-ring" aria-hidden="true"></i>'
       . '<h3>'.sprintf(_('Your data store is empty, but copies of %s on the flash drive.'), $countTxt).'</h3>'
       . '<p>'.sprintf(_('StaXX keeps a copy of every stack\'s compose file at %s. The newest is from %s, the oldest from %s.'),
                        '<code>'.htmlspecialchars($shelfPath).'</code>', htmlspecialchars($newestTxt), htmlspecialchars($oldestTxt)).'</p>'
       . '<p>'.sprintf(_('They will be written into the data store at %s, the place chosen in Settings. Nothing is started until you choose to, and any stack already there is left alone.'),
                        '<code>'.htmlspecialchars($storePath).'</code>').'</p>'
       . '<div class="staxx-buttons staxx-buttons--inline">'
       . '<button type="button" class="staxx-btn staxx-btn--primary" id="staxx-recovery-bring-back">'.sprintf(_('Bring back %s'), $count === 1 ? '1 stack' : $count.' stacks').'</button>'
       . '<button type="button" class="staxx-btn" id="staxx-recovery-showme" data-kind="empty">'._('Show me what is there').'</button>'
       . '<button type="button" class="staxx-btn" id="staxx-recovery-elsewhere">'._('Put the data store somewhere else first').'</button>'
       . '</div>'
       . '<p class="staxx-hint">'._('Or leave them where they are: this offer goes away once the store holds a stack.').'</p>'
       . '</div></div></div>';
}

/**
 * Every row of the table body, as HTML.
 *
 * Divs standing in for a table, arranged as CSS grid / subgrid so the columns
 * still line up the way a <table>'s did — see staxx.css for the track
 * definitions this markup depends on. The hierarchy that used to be faked with
 * indentation and colspan is now real DOM nesting:
 *
 *   .staxx-group--folder   a folder heading plus every stack filed under it
 *   .staxx-group--stack    an expandable stack's own row plus its containers
 *
 * A stack with only one service is not expandable and gets neither a group nor
 * any child rows, exactly as before — see $expandable below.
 *
 * @param array $rows            from staxx_folder_layout()
 * @param bool  $canRun          whether docker and compose are both usable
 * @param bool  $storeReachable  PLAN_103 addendum: whether the store is not
 *                                just chosen but actually there right now —
 *                                staxx_store_reachable(). Decides which of
 *                                the two recovery cards, if either, replaces
 *                                an empty grid; see the `if (!$rows)` branch
 *                                below.
 */
function staxx_render_rows(array $rows, bool $canRun, bool $storeReachable = true): string {
  // Gathered once, up front, rather than per row: staxx_autostart_state()
  // reads Unraid's own boot file and the live container labels, and $rows
  // does not carry the stack list itself — only each stack row does.
  $stackList   = [];
  $groupCounts = [];   // folder (or '' for unfiled) => how many stacks sit in it
  $folderStacks = [];  // folder => its member stack records, in display order
  $folderCount = 0;
  foreach ($rows as $r) {
    if ($r['type'] === 'folder') { $folderCount++; continue; }
    $stackList[] = $r['stack'];
    $groupCounts[$r['folder']] = ($groupCounts[$r['folder']] ?? 0) + 1;
    if ($r['folder'] !== '') $folderStacks[$r['folder']][] = $r['stack'];
  }
  // PLAN_131 C — the top level's own siblings are folders AND loose stacks
  // together now, so a single loose stack beside two folders (or the other
  // way round) still gets a live grip.
  $topLevelCount = $folderCount + ($groupCounts[''] ?? 0);

  // The last stack of each folder, for the phone card's closing orange line:
  // a multi-service stack sits inside an extra wrapper, so no structural
  // selector can find the last card.
  $lastInFolder = [];
  foreach ($folderStacks as $fid => $members) $lastInFolder[$fid] = end($members)['name'];

  $autostart = staxx_autostart_state($stackList);

  // The cheap state refresh builds the same chip without the boot list: it is
  // told which stacks had it at the last full render, and drops it for a stack
  // that has containers by then.
  $bootMissing = [];
  foreach ($autostart['stacks'] as $rel => $st) if (!empty($st['missing'])) $bootMissing[] = $rel;
  $bootMissingJson = json_encode($bootMissing);
  if ($autostart['available'] && @file_get_contents(STAXX_BOOT_MISSING_FILE) !== $bootMissingJson) {
    @mkdir('/tmp/staxx', 0755, true);
    @file_put_contents(STAXX_BOOT_MISSING_FILE, $bootMissingJson);
  }

  // Gathered once for the same reason as $autostart above: this walks at
  // most a handful of Compose Manager projects, not once per stack, so it
  // costs nothing per row even though every row consults it.
  $drift = staxx_import_drift();

  // PLAN_104 — once per render, not once per row: staxx_docker_networks()
  // shells out to docker, and the table can hold dozens of stacks. A Docker
  // that is down (or slow) leaves this empty, which staxx_portmark_html()
  // reads as "show no mark" rather than as a reason to guess.
  $macvlanNames = [];
  foreach (staxx_docker_networks() as $net) {
    if ($net['driver'] === 'macvlan' || $net['driver'] === 'ipvlan') {
      $macvlanNames[$net['name']] = true;
    }
  }

  // PLAN_150 phase 6 — once per render for the same reason as the two
  // above: it only reads the config file (memoised by staxx_cfg()), but
  // every row's "updates itself" mark asks it, so there is no reason to ask
  // twice let alone hundreds of times.
  $updateGlobal = staxx_update_settings();

  ob_start();

  if (!$rows):
    if (!$storeReachable):
      // PLAN_103 addendum, card one — replaces the small top-of-page banner
      // from PLAN_97 Phase 4 (staxx_settings_degraded()'s notice in
      // StacksPage.php, which is now silent for this condition on purpose;
      // its slot stays empty). Shown while STORE_ROOT is set but the folder
      // is not there right now. The shelf is read here too — describing
      // itself to a person is one of the two reasons rule 1 permits.
      echo staxx_boot_recovery_card('missing', staxx_boot_shelf_summary());
    else:
      $shelf = staxx_boot_shelf_summary();
      if ($shelf['count'] > 0):
        // Card two — the store is reachable and empty, and the shelf has
        // something to offer. Never shown while the store is unreachable:
        // the branch above already took that case.
        echo staxx_boot_recovery_card('empty', $shelf);
      else:
?>
        <div class="staxx-row staxx-empty-row" role="row">
          <span class="staxx-cell" role="gridcell">
            <?= _('No stacks yet. Use "Add stack" to paste a compose file in, or drop one into the folder above.') ?>
          </span>
        </div>
<?
      endif;
    endif;
  endif;

  // Whether a <div class="staxx-group staxx-group--folder"> is currently
  // open. staxx_folder_layout() lists every folder's members immediately
  // after it and before the next folder — or before the first unfiled stack,
  // since those always come last — so a group only ever needs closing in
  // those two places.
  $inFolderGroup = false;
  // Whether the loose-stacks header has already been printed — it goes once,
  // above the first unfiled stack, whether or not any folder preceded it.
  $looseHeaderShown = false;

  foreach ($rows as $row):

    if ($row['type'] === 'folder'):
      if ($inFolderGroup):
?>
          </div>
        </div>
      </div>
<?
      endif;
      $inFolderGroup = true;

      // A folder's own boot state is the OR of its stacks': 'on' only when
      // every stack in it starts at boot, 'some' when any does. No
      // interleaving concept at this level — that is a single stack's flat
      // lines getting split apart, not something a folder can suffer.
      $fBoot   = $autostart['available'] ? ($autostart['folders'][$row['id']] ?? ['mode' => 'none', 'wait' => 0]) : ['mode' => 'none', 'wait' => 0];
      $fMode   = $autostart['available'] ? ($fBoot['mode'] === 'all' ? 'on' : ($fBoot['mode'] === 'some' ? 'some' : 'off')) : 'off';
      $fWait   = (int)($fBoot['wait'] ?? 0);
      $fTitle  = $autostart['available']
        ? staxx_boot_title($fBoot['mode'], $fWait, false, _('stacks'))
        : _('The boot list cannot be read while Docker is stopped.');
      // This grip drags the FOLDER itself, to trade places with another
      // folder or a loose stack at the top level — how many stacks sit
      // inside it is irrelevant to that; only whether there is a second
      // top-level unit to trade places with is.
      $fGripOff = $topLevelCount < 2;
      $fGripWhy = _('There is only one folder, so there is nothing to reorder it against.');
      // Sums its stacks' own pills (see PLAN_45 Part H) — a folder has no
      // image of its own to check.
      $fUpdate = staxx_updates_for_folder($row['id']);
      // PLAN_62 Stage 3 — summed the same way, over the same stacks.
      $fUpdate = staxx_watch_apply_pill($fUpdate, staxx_watch_count_for_folder($row['id']));
?>
      <div class="staxx-group staxx-group--folder" role="presentation" data-folder-group="<?= htmlspecialchars($row['id']) ?>">
        <div class="staxx-row staxx-folder-row" role="row" aria-level="1"
             aria-expanded="<?= $row['collapsed'] ? 'false' : 'true' ?>"
             data-folder-row="<?= htmlspecialchars($row['id']) ?>"
             data-boot="<?= $fMode ?>"
             <?= $fWait > 0 ? 'data-boot-wait="'.$fWait.'"' : '' ?>>
          <!-- Spans the name, services, state and address columns: a folder has
               none of those of its own, only the four figures on the right. -->
          <span class="staxx-cell staxx-cell--span4" role="gridcell">
            <!-- Flex lives on a div, never on the cell itself. -->
            <div class="staxx-folder-head">
            <div class="staxx-namebox">
              <?= staxx_grip_html('folder', $row['name'] !== '' ? $row['name'] : _('this folder'), $fGripOff, $fGripWhy) ?>
              <button type="button" class="staxx-chevron"
                      data-toggle-folder="<?= htmlspecialchars($row['id']) ?>"
                      aria-expanded="<?= $row['collapsed'] ? 'false' : 'true' ?>"
                      aria-label="<?= _('Show or hide this folder') ?>">
                <i class="fa fa-chevron-<?= $row['collapsed'] ? 'right' : 'down' ?>"></i>
              </button>

              <!-- Clicking the icon opens the menu — the same gesture Unraid
                   uses on its own Docker page. -->
              <span class="staxx-iconwrap">
                <button type="button" class="staxx-icon"
                        data-menu="folder"
                        data-folder="<?= htmlspecialchars($row['id']) ?>"
                        data-label="<?= htmlspecialchars($row['name']) ?>"
                        data-folder-icon="<?= htmlspecialchars($row['icon'] ?? '') ?>"
                        data-boot="<?= $fMode ?>"
                        data-boot-wait="<?= $fWait ?>"
                        data-boot-available="<?= $autostart['available'] ? '1' : '0' ?>"
                        aria-haspopup="menu" aria-expanded="false"
                        title="<?= _('Folder actions') ?>">
                  <? if (($row['icon'] ?? '') !== ''): ?>
                  <img class="staxx-folder-pic" src="<?= htmlspecialchars(staxx_folder_pic_url($row['icon'])) ?>" alt="">
                  <? else: ?>
                  <i class="fa fa-folder<?= $row['collapsed'] ? '' : '-open' ?>"></i>
                  <? endif ?>
                </button>
                <span class="staxx-spinner"><i class="fa fa-refresh fa-spin"></i></span>
                <span class="staxx-dot<?= $row['running'] ? ' staxx-dot--up' : '' ?>"></span>
              </span>

              <span class="staxx-nameinfo">
                <span class="staxx-folder-name"><?= htmlspecialchars($row['name']) ?></span>
                <?= staxx_boot_mark_html($fWait, $fTitle) ?>
                <?= staxx_update_pill_html($fUpdate, false) ?>
                <span class="staxx-sub" data-cell="folder-sub"><?= staxx_folder_sub($row['count'], $row['running']) ?></span>
              </span>
            </div>
            <?
              // One small icon per stack, so a collapsed folder still shows
              // what is inside it. Deliberately outside data-cell="folder-sub"
              // above — the state poll replaces that element wholesale, and
              // rewriting the strip along with it would fight the dimming the
              // browser does to data-fstrip-stack items on its own. No
              // .staxx-dot in here either: the browser takes the first one in
              // a folder row as the folder's own status light.
              $fMembers = $folderStacks[$row['id']] ?? [];
              if ($fMembers):
            ?>
            <div class="staxx-fstrip" aria-hidden="true">
              <? foreach ($fMembers as $fs):
                   // The three sizing numbers travel on the ITEM, not just the
                   // group inside it: the item's own width has to be fixed
                   // before the group inside it is free to explode on hover.
                   $fStrip = $fs['parses']
                     ? staxx_stack_strip_tile($fs, staxx_stack_children($fs))
                     : [
                         'html' => '<span class="staxx-fgroup" style="--fg-cols:1;--fg-rows:1">'
                                 . '<span class="staxx-fgroup-cell" style="--fg-i:0;--fg-x:0;--fg-y:0">'
                                 . '<i class="fa fa-exclamation-triangle"></i></span></span>',
                         'shown' => 1, 'cols' => 1, 'rows' => 1,
                       ];

                   // Same two wordings the stack's own row uses, so the tooltip
                   // and the row a click lands on never disagree: a missing file
                   // and an unreadable one look identical in the strip.
                   $fWhy = !$fs['hasFile']
                     ? _('No compose file in this folder')
                     : _('Compose cannot read this file');
              ?>
                <span class="staxx-fstrip-item<?= $fs['parses'] ? '' : ' staxx-fstrip-item--broken' ?>"
                      data-fstrip-stack="<?= htmlspecialchars($fs['name']) ?>"
                      data-running="<?= $fs['running'] ? '1' : '0' ?>"
                      <?php /* Only a stack that both fails to parse AND has a file
                               worth editing gets this: a broken folder entry with no
                               compose file at all has nothing an editor could open, so
                               it falls back to the plain open-folder-and-scroll path. */ ?>
                      <?= (!$fs['parses'] && $fs['hasFile']) ? 'data-fstrip-edit="1"' : '' ?>
                      title="<?= $fs['parses']
                               ? htmlspecialchars($fs['leaf'])
                               : htmlspecialchars(sprintf(_('%s – %s'), $fs['leaf'], $fWhy)) ?>"
                      style="--fg-shown:<?= $fStrip['shown'] ?>;--fg-cols:<?= $fStrip['cols'] ?>;--fg-rows:<?= $fStrip['rows'] ?>">
                  <?= $fStrip['html'] ?>
                </span>
              <? endforeach; ?>
            </div>
            <? endif; ?>
            </div>
          </span>

          <!-- Totals for everything filed in this folder, added up in the
               browser from the stack rows below it. staxx-cell--blank on the
               three that start life as a dash (PLAN_121 item 1) gives it the
               graph footprint their heading centres against, instead of the
               number's usual hard-left spot; updateFolderTotals() in
               stacks.js clears it the moment a real total lands. GPU never
               shows a dash at all (see paintFigures()'s own comment), so it
               carries no such class here. -->
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="cpu"><span class="staxx-statv">—</span></span>
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="mem"><span class="staxx-statv">—</span></span>
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="net"><span class="staxx-statv">—</span></span>
          <span class="staxx-cell staxx-num" role="gridcell" data-stat="gpu"><span class="staxx-statv">—</span></span>
        </div>

        <!-- Holds no chevron of its own: the folder heading's chevron, one
             level up and outside this wrapper, is what reopens it, so
             collapsing this whole element can never hide the control that
             would undo the collapse. -->
        <div class="staxx-group staxx-group--folder-children" role="presentation"
             data-folder-children="<?= htmlspecialchars($row['id']) ?>"
             <?= $row['collapsed'] ? 'hidden' : '' ?>>
          <div class="staxx-group staxx-folder-inner" role="presentation">
            <?= staxx_header_row_html() ?>
<?
    else:
      $s = $row['stack'];

      // The compose project name is what containers are labelled with, and it
      // is only known from `compose ls` while the stack is up. For a stopped
      // stack, fall back to compose's own default — the LEAF name, normalised
      // the way compose itself does — so the row can still be matched the
      // moment it starts. The browser corrects this from the server's answer
      // once it is running, which matters for any stack whose compose file
      // sets its own `name:`.
      // …but never for a stack awaiting review. That fallback derives the name
      // from the folder, which for an import is the name it was copied FROM,
      // so the stats reply — which is keyed by project — would paint the live
      // containers' processor, memory and network figures onto this row and
      // make an unreviewed import look like it was already working. Blank is
      // safe: the stats reply has no empty-project bucket (staxx_stats() skips
      // a container that has no project), so the row simply shows dashes.
      $project = $s['review'] ? ''
               : ($s['project'] !== '' ? $s['project'] : staxx_project_name($s['leaf']));

      $kids = $s['parses'] ? staxx_stack_children($s) : [];

      // PLAN_114 — which vendors this file itself asks a GPU from, keyed by
      // service, so the row's badge survives the stack being stopped (the
      // live-stats route below goes blank the moment a container does).
      // A second small read of the file, alongside the one staxx_compose_meta()
      // already does elsewhere on this row — the raw text, not the compose
      // config, is what has the reservations shape this needs.
      $gpuFile = ($s['parses'] && $s['file'] !== '')
        ? staxx_compose_gpu_vendors((string)@file_get_contents($s['file']))
        : [];
      $sGpuVendors = [];
      foreach ($gpuFile as $svcVendors) $sGpuVendors = array_merge($sGpuVendors, $svcVendors);
      $sGpuVendors = array_values(array_unique($sGpuVendors));

      // PLAN_107 — rolled up from $kids, already in hand, rather than a
      // second read of the containers: see staxx_stack_health_summary()'s
      // own docblock for why this must never be computed from a
      // compose-ls-only source.
      $sHealthSummary = staxx_stack_health_summary($kids);
      $sHealth        = $sHealthSummary['health'];
      $sUnhealthy     = $sHealthSummary['unhealthy'];
      $sCounts        = $sHealthSummary;
      // Unhealthy only. A check still deciding is not a fault, and a dot
      // that flickers red every time a container restarts teaches people to
      // ignore it.
      $sSick      = $sHealth === 'unhealthy';

      // The stack row's own web-page button: only meaningful when exactly one
      // container has one to offer. Picking between several would be a guess,
      // so more than one collapses to the same disabled shape as none at all,
      // with a title that says why.
      $webKids    = array_filter($kids, fn($k) => $k['webui'] !== '');
      $webKid     = count($webKids) === 1 ? reset($webKids) : null;
      $webUrl     = $webKid['webui'] ?? '';
      $webRunning = ($webKid['state'] ?? '') === 'running';
      // Only read when $webUrl is '' (see staxx_row_actions_html()), so this
      // is the one message worth getting right for the two ways there can be
      // nothing to open: none at all, or too many to guess between.
      $webOffWhy  = count($webKids) > 1
        ? _('More than one container here has its own web page — open one from the container row below.')
        : _('This stack has no web page to open.');

      // Repo/CA for the stack row: same "one clear candidate or none" rule as
      // WebUI above, but keyed on the service count rather than which ones
      // happen to have a link — picking one project page out of several would
      // be a guess, so a multi-service stack shows the pair greyed and points
      // at the rows below, exactly as the web-page chip already does.
      $linkKid    = count($kids) === 1 ? reset($kids) : null;
      $linkProject = $linkKid['project'] ?? '';
      $linkSupport = $linkKid['support'] ?? '';
      $linksOffWhy = count($kids) > 1
        ? _('More than one container here has its own project page — open one from the container row below.')
        : '';

      // What the compose file asks for, for the row's mismatch marker — only
      // meaningful for a single-service stack, which is the only case the row
      // ever prints an image at all.
      $declaredImg = count($kids) === 1 ? (string)($kids[0]['declared'] ?? '') : '';

      // A stack with one service has nothing to break down: the row already
      // names it and gives its state, and a chevron that reveals a single line
      // repeating what is above it is a click that buys nothing. Only stacks
      // with more than one container are expandable, and the others render no
      // child rows at all rather than hidden ones.
      //
      // $kids is kept either way — the stack's own tile is built from its
      // containers' icons, and a single-service stack should show that one
      // container's logo rather than a generic cube.
      $expandable = count($kids) > 1;

      $sBoot   = $autostart['available'] ? ($autostart['stacks'][$s['name']] ?? ['mode' => 'none', 'wait' => 0, 'interleaved' => false]) : ['mode' => 'none', 'wait' => 0, 'interleaved' => false];
      $sNeedsFix = staxx_record_needs_fix(staxx_stack_dir($s['name'])) !== '';   // PLAN_212
      $sMode   = $autostart['available'] ? ($sBoot['mode'] === 'all' ? 'on' : ($sBoot['mode'] === 'some' ? 'some' : 'off')) : 'off';
      $sWait   = (int)($sBoot['wait'] ?? 0);
      $sInterleaved = $autostart['available'] && !empty($sBoot['interleaved']);
      $sTitle  = $autostart['available']
        ? staxx_boot_title($sBoot['mode'], $sWait, $sInterleaved, _('services'))
        : _('The boot list cannot be read while Docker is stopped.');
      // Nothing to drag when this stack is the only one in its folder — or,
      // for an unfiled stack, when it is the only thing at the top level,
      // folders counted in alongside the other loose stacks now that the two
      // share one order there.
      $sGripOff = ($row['folder'] === '' ? $topLevelCount : ($groupCounts[$row['folder']] ?? 0)) < 2;
      $sGripWhy = _('This stack is alone in its group, so there is nothing to reorder it against.');

      // Whole-stack pill (see PLAN_45 Part H) — one image, or several rolled
      // up, depending what staxx_updates_for_row() decides for a multi-service
      // stack.
      $sUpdate = staxx_updates_for_row($s['name']);
      // PLAN_62 Stage 3 — the row's own "N to look at", never outranking a
      // real problem — see staxx_watch_apply_pill().
      $sUpdate = staxx_watch_apply_pill($sUpdate, staxx_watch_count_for_stack($s['name']));

      // PLAN_71 — "restart pending": what is running versus what the file
      // now says. 'stack' is added here rather than by staxx_restart_pending()
      // itself, which answers only the comparison and does not otherwise
      // need to know its own row's name.
      $sPending = staxx_restart_pending($s);
      $sPending['stack'] = $s['name'];

      $expanded = $expandable && !empty($row['expanded']);
      $kidsUp   = count(array_filter($kids, fn($k) => $k['state'] === 'running'));

      // A container row is only visible when BOTH its stack is expanded and the
      // folder holding that stack is open. Two independent switches, so the
      // answer is computed rather than toggled — toggling one while the other
      // is shut is where a row reappears out of nowhere.
      $hideKids = $row['hidden'] || !$expanded;

      // aria-level counts real nesting: a folder is 1, a stack is one deeper
      // when it is filed in one, and a container is one deeper again.
      $stackLevel     = $row['folder'] !== '' ? 2 : 1;
      $containerLevel = $stackLevel + 1;

      // Unfiled stacks are listed last and never sit in a folder group — close
      // whatever was open the moment the first one comes round.
      if ($row['folder'] === '' && $inFolderGroup):
        $inFolderGroup = false;
?>
          </div>
        </div>
      </div>
<?
      endif;

      if ($row['folder'] === '' && !$looseHeaderShown):
        $looseHeaderShown = true;
?>
      <?= staxx_header_row_html() ?>
<?
      endif;

      if ($expandable):
?>
      <div class="staxx-group staxx-group--stack" role="presentation" data-stack-group="<?= htmlspecialchars($s['name']) ?>">
<?
      endif;
?>
        <div class="staxx-row staxx-stack-row<?= $row['folder'] !== '' ? ' staxx-nested' : '' ?><?= ($row['folder'] !== '' && ($lastInFolder[$row['folder']] ?? null) === $s['name']) ? ' staxx-nested--last' : '' ?><?= $sNeedsFix ? ' staxx-row--fix' : ($s['review'] && !($s['mergedInto'] ?? null) ? ' staxx-row--fresh' : '') ?>"
             role="row" aria-level="<?= $stackLevel ?>"
             <? if ($expandable): ?>aria-expanded="<?= $expanded ? 'true' : 'false' ?>"<? endif; ?>
             data-stack-row="<?= htmlspecialchars($s['name']) ?>"
             data-project="<?= htmlspecialchars($project) ?>"
             data-in-folder="<?= htmlspecialchars($row['folder']) ?>"
             data-expanded="<?= $expanded ? '1' : '0' ?>"
             data-boot="<?= $sMode ?>"
             <?= $sWait > 0 ? 'data-boot-wait="'.$sWait.'"' : '' ?>
             <?= $sInterleaved ? 'data-interleaved="1"' : '' ?>
             data-image-declared="<?= htmlspecialchars($declaredImg) ?>"
             <?php /* The one service this stack declares, or absent. A stack with a
                      single service renders no container row, so its own row is the
                      only place a per-service action (fixing a withdrawn tag) can be
                      offered from — and that action needs the service NAME, which
                      compose takes, not the label a reader sees. */ ?>
             <?= count($s['services']) === 1 ? 'data-sole-service="'.htmlspecialchars($s['services'][0]).'"' : '' ?>
             <?= $row['hidden'] ? 'hidden' : '' ?>>

          <span class="staxx-cell staxx-cell--name staxx-stack-name" role="gridcell">
            <div class="staxx-namebox">
              <?= staxx_grip_html('stack', $s['leaf'], $sGripOff, $sGripWhy) ?>
              <? if ($expandable): ?>
                <button type="button" class="staxx-chevron<?= $expanded ? ' staxx-chevron--open' : '' ?>"
                        data-toggle-stack="<?= htmlspecialchars($s['name']) ?>"
                        aria-expanded="<?= $expanded ? 'true' : 'false' ?>"
                        title="<?= $expanded ? _('Hide this stack\'s services') : _('Show this stack\'s services') ?>">
                  <i class="fa fa-cubes"></i>
                </button>
              <? else: ?>
                <span class="staxx-chevron staxx-chevron--empty"></span>
              <? endif; ?>

              <span class="staxx-iconwrap">
                <button type="button"
                        class="staxx-icon<?= $s['parses'] ? '' : ' staxx-icon--bad' ?>"
                        data-menu="stack"
                        data-stack="<?= htmlspecialchars($s['name']) ?>"
                        data-label="<?= htmlspecialchars($s['leaf']) ?>"
                        data-parses="<?= $s['parses'] ? '1' : '0' ?>"
                        data-hasfile="<?= $s['hasFile'] ? '1' : '0' ?>"
                        data-running="<?= $s['running'] ? '1' : '0' ?>"
                        data-review="<?= $s['review'] ? '1' : '0' ?>"
                        data-handover="<?= ($s['handover'] ?? false) ? '1' : '0' ?>"
                        data-takeover="<?= ($s['takeover'] ?? false) ? '1' : '0' ?>"
                        <?php /* PLAN_148 phase 1 — the merge picker's own "has a second
                                 settings file" refusal. Read straight off staxx_compose_files(),
                                 the same helper the merge check on the server uses, rather than a
                                 second copy of that count — this is only ever a display filter,
                                 the write side (staxx_merge_check_stack()) is what actually
                                 refuses. */ ?>
                        data-override="<?= ($s['file'] !== '' && count(staxx_compose_files($s['file'])) > 1) ? '1' : '0' ?>"
                        data-folder="<?= htmlspecialchars($row['folder']) ?>"
                        data-boot="<?= $sMode ?>"
                        data-boot-wait="<?= $sWait ?>"
                        data-interleaved="<?= $sInterleaved ? '1' : '0' ?>"
                        data-boot-available="<?= $autostart['available'] ? '1' : '0' ?>"
                        <?php /* PLAN_69 — semicolon-joined, same shape as every other
                                 multi-value data attribute on this button. Absent
                                 rather than empty when the file declares none, so the
                                 menu's own check for "any profiles at all" is a plain
                                 truthiness test on the attribute. */ ?>
                        <?= $s['profiles'] ? 'data-profiles="'.htmlspecialchars(implode(';', $s['profiles'])).'"' : '' ?>
                        <?= $s['profilesActive'] ? 'data-profiles-active="'.htmlspecialchars(implode(';', $s['profilesActive'])).'"' : '' ?>
                        aria-haspopup="menu" aria-expanded="false"
                        title="<?= _('Stack actions') ?>">
                  <?= $s['parses']
                        ? staxx_stack_tile($s, $kids)
                        : '<i class="fa fa-exclamation-triangle"></i>' ?>
                </button>
                <!-- The spinner sits OVER the tile rather than replacing it,
                     which is what Unraid's own Docker page does. It is in the
                     markup from the start and only revealed by a class on the
                     row: a real icon is a picture, not a glyph whose class can
                     be swapped, so there is nothing to swap it back to. -->
                <span class="staxx-spinner"><i class="fa fa-refresh fa-spin"></i></span>
                <? if ($canRun && $s['parses']): ?>
                  <span class="staxx-dot<?= $s['running'] ? ' staxx-dot--up' : '' ?><?= $s['running'] && $sSick ? ' staxx-dot--sick' : '' ?>"></span>
                <? endif; ?>
                <?
                  // On every stack row without exception, disabled where it
                  // cannot act rather than left out. The pair sits beside the
                  // tile, so omitting it would pull this row's name ~44px left
                  // of its neighbours' and leave the name column ragged.
                  //
                  // Both reasons it used to be dropped are already answered by
                  // the disabled shape. A stack that breaks out into container
                  // rows cannot say which child's page to open, and $webOffWhy
                  // above carries exactly that sentence. A stack awaiting
                  // review is not running, which is the other thing the off
                  // state already says. Logs stays live in both cases: it
                  // reads, it never starts anything, and on this row it means
                  // the whole stack rather than any one service.
                ?>
                <?= staxx_row_actions_html($s['name'], '', $webUrl, $webRunning, $webOffWhy, $linkProject, $linkSupport, $linksOffWhy) ?>
              </span>

              <span class="staxx-nameinfo">
                <!-- The stack's name IS its directory, full stop — there is no
                     separate display-name override any more. The folder name
                     (if it sits in one) is a different thing, carried by the
                     data attributes above rather than printed here. -->
                <span class="staxx-name-text"><?= htmlspecialchars($s['leaf']) ?></span>
                <?= staxx_boot_mark_html($sWait, $sTitle) ?>
                <?php
                  // A stack stands for several containers, so it earns the
                  // mark the same way it earns the pin mark just below —
                  // ANY service qualifying is enough to say so here, even
                  // when its siblings do not. $meta is read once more from
                  // the same cached call the portmark below already makes.
                  $sMeta = $s['parses'] ? staxx_compose_meta($s['file']) : ['services' => [], 'x' => []];
                  $sAutoUpdates = false;
                  foreach ($kids as $kid) {
                    if (staxx_service_updates_itself($sMeta, $kid['service'],
                          (string)($kid['declared'] ?? ''), (bool)($kid['build'] ?? false), $updateGlobal)) {
                      $sAutoUpdates = true;
                      break;
                    }
                  }
                ?>
                <? if ($sAutoUpdates): ?><?= staxx_update_mark_html() ?><? endif; ?>
                <? if ($s['handover'] ?? false): ?>
                  <!-- A handover has switched the old container off and set it
                       aside, and this stack is running in its place — see the
                       "handover" section of Stacks.php. Distinct from the
                       review badge below: unlike a locked import, this row
                       genuinely owns its containers and shows their real
                       state, so nothing about it is blanked. It is a real
                       button, not a static label: pressing it opens the same
                       "does it work?" question the stack menu's own two
                       items ask, so checking the webui does not mean leaving
                       the row and reopening the menu to answer it. -->
                  <button type="button" class="staxx-handoverbadge"
                        title="<?= htmlspecialchars(_('This app has been switched over and is running now. Check that it works, then press this to keep it or put the old one back.')) ?>">
                    <?= _('waiting to confirm') ?>
                  </button>
                <? elseif ($s['mergedInto'] ?? null): ?>
                  <!-- PLAN_155 — this stack was retired into a brand new stack a merge
                       wrote, and is stopped and locked (NEEDS-REVIEW.md plus a "retired"
                       compose profile on every service) rather than left running; see
                       staxx_record_merged_into()'s own comment in Record.php. Tested
                       ahead of the review badge below: a retired stack also carries
                       NEEDS-REVIEW.md (that is how the lock works), so without this order
                       it would misread as an ordinary import waiting to be reviewed. Remove
                       sits beside it rather than replacing anything else on the row; it
                       asks once and then deletes the stack the ordinary way (the same
                       "Remove stack" flow the row menu already offers) — see the delegated
                       [data-merge-remove] click handler at the end of stacks.js. -->
                  <span class="staxx-mergedbadge"
                        title="<?= htmlspecialchars(_('This stack was joined into another one and cannot be started. It is kept whole. Remove it once you have checked the new stack works.')) ?>">
                    <?= _('retired into') ?> <?= htmlspecialchars(basename((string)$s['mergedInto']['host'])) ?>
                  </span>
                  <button type="button" class="staxx-mergedremove"
                          data-merge-remove="<?= htmlspecialchars($s['name']) ?>"
                          data-merge-remove-label="<?= htmlspecialchars($s['leaf']) ?>"
                          title="<?= htmlspecialchars(_('Remove this stack')) ?>">
                    <?= _('Remove') ?>
                  </button>
                <? elseif ($s['review']): ?>
                  <!-- Imported and not yet reviewed — see the "review lock"
                       section of Stacks.php. Read-only marker; the menu item
                       that clears it lives in the stack actions button above. -->
                  <span class="staxx-reviewbadge"
                        title="<?= htmlspecialchars(_('Imported and not yet reviewed. Check it over, then choose "Take over and start" from the stack menu, or "Clear the lock only" if nothing else holds its container name.')) ?>">
                    <?= _('needs review') ?>
                  </span>
                <? endif; ?>
                <? if (isset($drift[$s['name']])): ?>
                  <?= staxx_drift_mark_html($drift[$s['name']]) ?>
                <? endif; ?>
                <?= staxx_pin_mark_html($kids) ?>
                <?php /* PLAN_104 — read straight off the same compose meta
                         $kids was already built from, cached on disk, so this
                         costs nothing extra per row. */ ?>
                <?= staxx_portmark_html($s['parses'] ? staxx_compose_meta($s['file']) : ['services' => []], $macvlanNames) ?>
                <!-- The count is only worth printing for a stack that has more
                     than one container; for a single one the State column
                     already says everything this would. -->
                <span class="staxx-sub">
                  <span data-cell="stack-sub"><?= $expandable ? staxx_stack_sub(count($kids), $kidsUp) : '' ?></span>
                </span>
              </span>
            </div>
          </span>

          <span class="staxx-cell staxx-cell--services" role="gridcell">
            <? if (!$s['hasFile']): ?>
              <!-- PLAN_102 phase 2b — the message and the fix in one place: a
                   real button so the row's own click delegate can route it to
                   "start a compose file here", not a styled link and not a
                   span with a click handler bolted on. staxx-adopt-fix is not
                   yet in the stylesheet (see stacks.js's own note by the
                   handler) — red-text alone already gives it the same look
                   this line has always had, button-reset included. -->
              <button type="button" class="red-text staxx-adopt-fix"
                      data-adopt-fix="<?= htmlspecialchars($s['name']) ?>"
                      title="<?= htmlspecialchars(_('Start a compose file in this folder.')) ?>">
                <?= _('No compose file in this folder') ?>
              </button>
            <? elseif (!$s['parses']): ?>
              <span class="red-text"><?= _('Compose cannot read this file') ?></span>
              <span class="staxx-parse-error"><?= htmlspecialchars((string)$s['error']) ?></span>
            <? elseif (!$s['services']): ?>
              <span class="staxx-sub"><?= _('none declared') ?></span>
            <? else: ?>
              <!-- The service keys, always — the row's name no longer stands in
                   for one of them, so there is nothing left to save a line by
                   omitting. Each name is its own text node (not one joined
                   string) so the PLAN_176 B5 DNS mark placeholder can follow
                   the one service it belongs to, comma-separated the same as
                   before. -->
              <?
                $svcMeta = $s['parses'] ? staxx_compose_meta($s['file']) : ['services' => []];
                $svcNames = $s['services'];
              ?>
              <? foreach ($svcNames as $svcI => $svcName): ?><?= htmlspecialchars($svcName) ?><?=
                staxx_dnsmark_placeholder_html($s['name'], $svcName, $svcMeta) ?><?= $svcI < count($svcNames) - 1 ? ', ' : '' ?><? endforeach; ?>
              <? if (count($s['services']) === 1): ?>
                <!-- The image goes on a sub-line, but only for a single-service
                     stack: printing every image under a five-service stack
                     would swamp the column, and they are all visible on the
                     expanded child rows anyway. -->
                <? $image = (string)($kids[0]['image'] ?? ''); ?>
                <? if ($image !== ''): ?>
                  <!-- The inner span carries the running image's own text and
                       title; the outer one is the repaint target so a mismatch
                       marker (see javascript/stacks.js applyState()) can sit
                       beside it as a sibling rather than inside the tooltip. -->
                  <span class="staxx-image staxx-image--sub" data-cell="image">
                    <span class="staxx-image-text" title="<?= htmlspecialchars($image) ?>"><?= htmlspecialchars($image) ?></span>
                    <?= staxx_image_mismatch_html($declaredImg, $image) ?>
                  </span>
                <? endif; ?>
              <? endif; ?>
            <? endif; ?>
          </span>

          <!-- data-cell names these for the browser: after a start or a stop it
               replaces just these cells rather than the whole row. -->
          <span class="staxx-cell staxx-cell--state" role="gridcell" data-cell="state"><?= staxx_state_pill($s + ['health' => $sHealth, 'unhealthy' => $sUnhealthy,
            'healthRunning' => $sCounts['running'], 'healthChecked' => $sCounts['checked']], $canRun,
            /* PLAN_108 stage 6 — !$expandable is exactly "one child, no
               container row drawn" (see $expandable's own definition above),
               the same shape data-sole-service already tests for. */
            !$expandable ? (string)($kids[0]['service'] ?? '') : ''
          ).staxx_update_pill_html($sUpdate).staxx_pending_chip_html($sPending)
          .(!empty($sBoot['missing']) ? staxx_boot_missing_chip_html() : '')
          .staxx_clash_pill_html($s['clash'] ?? [], staxx_project_name($s['leaf'])) ?></span>
          <span class="staxx-cell staxx-cell--address staxx-addrcell" role="gridcell" data-cell="address"><?=
            staxx_address_html(staxx_merged_addresses(staxx_stack_containers($s), array_column($kids, 'webui', 'id')))
          ?></span>

          <!-- Filled in by the browser from the stats endpoint, and left as an
               em dash if nothing is running. Each cell holds a figure and a
               small graph of the last couple of minutes. staxx-cell--blank
               (PLAN_121 item 1) gives that starting dash the graph's own
               footprint to centre in, matching the heading above it, until
               paintFigures() clears the class the moment a real figure
               lands. -->
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="cpu">
            <span class="staxx-statv">—</span>
            <span class="staxx-spark" data-spark="cpu"></span>
          </span>
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="mem">
            <span class="staxx-statv">—</span>
            <span class="staxx-spark" data-spark="mem"></span>
          </span>
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="net">
            <span class="staxx-statv staxx-net">—</span>
            <span class="staxx-spark" data-spark="net"></span>
          </span>
          <!-- data-gpu-file carries what the compose file itself asks for, so
               blankFigures() in stacks.js can still paint the vendor badge
               once the live stats have nothing to say (PLAN_114). No
               staxx-cell--blank here: GPU never starts life as a dash — see
               paintFigures()'s own comment on why. -->
          <span class="staxx-cell staxx-num" role="gridcell" data-stat="gpu" data-gpu-file="<?= htmlspecialchars(implode(' ', $sGpuVendors)) ?>">
            <span class="staxx-statv">—</span>
            <span class="staxx-spark" data-spark="gpu"></span>
          </span>
        </div>
<?
      // The children wrapper holds ONLY the container rows — no chevron lives
      // inside it — which is exactly why it is safe to hide as a whole. Hiding
      // .staxx-group--stack instead (tried earlier) hides the stack row's
      // own chevron along with it, taking away the only control that can undo
      // the collapse. $hideKids carries both switches already (this stack's
      // own expand state AND whether its folder is open), so the wrapper's
      // `hidden` is the single source of truth for whether anything under it
      // is on screen.
      if ($expandable):
?>
      <div class="staxx-group staxx-group--children" role="presentation"
           data-stack-children="<?= htmlspecialchars($s['name']) ?>"
           <?= $hideKids ? 'hidden' : '' ?>>
        <div class="staxx-group staxx-children-inner" role="presentation">
<?
      endif;

      /* ---- one row per container inside this stack ---- */
      foreach ($expandable ? $kids : [] as $kid):
        $cBoot  = $autostart['available'] ? ($autostart['services'][$s['name']][$kid['service']] ?? ['on' => false, 'wait' => 0]) : ['on' => false, 'wait' => 0];
        $cMode  = $autostart['available'] ? ($cBoot['on'] ? 'on' : 'off') : 'off';
        $cWait  = (int)($cBoot['wait'] ?? 0);
        $cTitle = $autostart['available']
          ? staxx_boot_title($cBoot['on'] ? 'all' : 'none', $cWait, false, '')
          : _('The boot list cannot be read while Docker is stopped.');
        // count($kids) is always > 1 here — a single-service stack is not
        // $expandable, so its one container row is never even drawn — but the
        // check stays honest rather than assuming the caller never changes.
        $cGripOff = count($kids) < 2;
        $cGripWhy = _('This is the only service here, so there is nothing to reorder it against.');
        // One image, this row's own — see PLAN_45 Part H.
        $kUpdate  = staxx_updates_for_row($s['name'], $kid['service']);
        // PLAN_71 — this service's own verdict off the stack's already-computed
        // comparison; a service with no verdict at all (never ran, say) gets
        // '', which is exactly what staxx_pending_service_chip_html() shows nothing for.
        $kPending = (string)($sPending['services'][$kid['service']] ?? '');
        // PLAN_114 — this one service's own vendors out of $gpuFile, computed
        // once for the whole stack above.
        $kGpuVendors = $gpuFile[$kid['service']] ?? [];
?>
        <!-- data-state below is read by the container menu (buildContainerMenu()
             in stacks.js) straight off the row, so it has to be right on the
             very first paint, not only once the first state poll lands.
             applyState() maintains this same attribute afterwards
             (kid.dataset.state = c.state, or '' for a container that does not
             exist) — $kid['state'] is already '' for a service that has never
             been started, which is exactly what applyState writes for the
             same case, so the two never disagree.

             data-order-key: the row's own data-service above is $kid['key'],
             which for a replica is "service/container-name" — not a compose
             service name, so the drag order (which must post a real service
             name) needs its own attribute rather than reusing that one. Same
             trap the comment on the menu button below already describes for
             a different attribute pair. -->
        <div class="staxx-row staxx-container-row"
             role="row" aria-level="<?= $containerLevel ?>"
             data-in-stack="<?= htmlspecialchars($s['name']) ?>"
             data-in-folder="<?= htmlspecialchars($row['folder']) ?>"
             data-service="<?= htmlspecialchars($kid['key']) ?>"
             data-order-key="<?= htmlspecialchars($kid['service']) ?>"
             data-container="<?= htmlspecialchars($kid['name']) ?>"
             data-project="<?= htmlspecialchars($project) ?>"
             data-state="<?= htmlspecialchars($kid['state']) ?>"
             data-boot="<?= $cMode ?>"
             <?= $cWait > 0 ? 'data-boot-wait="'.$cWait.'"' : '' ?>
             data-image-declared="<?= htmlspecialchars((string)($kid['declared'] ?? '')) ?>">

          <span class="staxx-cell staxx-cell--name staxx-stack-name" role="gridcell">
            <div class="staxx-namebox staxx-namebox--child">
              <?= staxx_grip_html('service', $kid['service'] !== '' ? $kid['service'] : $kid['name'], $cGripOff, $cGripWhy) ?>
              <span class="staxx-iconwrap">
                <!-- A real button now, not a dead <span> — this is the menu
                     trigger for a single container, mirroring the stack row's
                     icon button above. Two attributes here are easy to get
                     wrong:

                     data-service is $kid['service'], the compose SERVICE
                     name — what a compose command actually takes. That is
                     deliberately not the same as the ROW's own data-service
                     above, which is $kid['key'] (service, or
                     "service/container-name" for a replica) — a row-matching
                     key for applyState(), not something compose understands.
                     Two different attributes on two different elements, each
                     built for the one job it does. One consequence worth
                     stating: a command aimed at a replicated service hits
                     every replica, because that is what compose itself does
                     with a bare service name.

                     data-label is the menu's heading. Plain $kid['service']
                     unless $kid['name'] is set and differs from it, in which
                     case "service · containername" — otherwise a replicated
                     service would open two menus with an identical, useless
                     heading. -->
                <button type="button" class="staxx-icon staxx-icon--child"
                        data-menu="container"
                        data-stack="<?= htmlspecialchars($s['name']) ?>"
                        data-service="<?= htmlspecialchars($kid['service']) ?>"
                        data-label="<?= htmlspecialchars(
                          $kid['name'] !== '' && $kid['name'] !== $kid['service']
                            ? $kid['service'].' · '.$kid['name']
                            : $kid['service']
                        ) ?>"
                        data-boot="<?= $cMode ?>"
                        data-boot-wait="<?= $cWait ?>"
                        data-boot-available="<?= $autostart['available'] ? '1' : '0' ?>"
                        aria-haspopup="menu" aria-expanded="false"
                        title="<?= _('Container actions') ?>">
                  <?= staxx_icon_tile(
                        staxx_service_icon($kid['icon'], $s['dir'], $kid['image'],
                                           $kid['service'], $s['name']),
                        $kid['service'] !== '' ? $kid['service'] : $kid['name']) ?>
                </button>
                <span class="staxx-spinner"><i class="fa fa-refresh fa-spin"></i></span>
                <!-- Always present when anything can run, even for a container
                     that does not exist yet: the browser only ever toggles this
                     between grey and green, and a dot that has to be created
                     later is a dot that does not appear. -->
                <? if ($canRun): ?>
                  <?
                    $kidSick = $kid['state'] === 'running'
                      && ($kid['health'] ?? 'none') === 'unhealthy';
                  ?>
                  <span class="staxx-dot<?= $kid['state'] === 'running' ? ' staxx-dot--up' : '' ?><?= $kidSick ? ' staxx-dot--sick' : '' ?>"></span>
                <? endif; ?>
                <?
                  // Unconditional for the same reason as the stack row above:
                  // a container row that dropped the pair would sit its name
                  // out of line with its siblings'. Not running already reads
                  // as the disabled web button.
                ?>
                <?= staxx_row_actions_html($s['name'], $kid['service'], $kid['webui'],
                      $kid['state'] === 'running', _('This container has no web page to open.'),
                      $kid['project'], $kid['support']) ?>
              </span>

              <span class="staxx-nameinfo">
                <span class="staxx-name-text"><?= htmlspecialchars($kid['service']) ?></span>
                <?= staxx_boot_mark_html($cWait, $cTitle) ?>
                <?php
                  // This one container's own answer, not the stack's "any" —
                  // see staxx_service_updates_itself()'s own comment.
                  $kidMeta = $s['parses'] ? staxx_compose_meta($s['file']) : ['services' => [], 'x' => []];
                ?>
                <? if (staxx_service_updates_itself($kidMeta, $kid['service'],
                        (string)($kid['declared'] ?? ''), (bool)($kid['build'] ?? false), $updateGlobal)): ?>
                  <?= staxx_update_mark_html() ?>
                <? endif; ?>
                <?php
                  // PLAN_262 — the container that carries the proxy and DNS
                  // shows the same mark as the stack row, so the target is
                  // visible without opening the editor (Adrian, 2026-12-18).
                ?>
                <?= staxx_dnsmark_placeholder_html($s['name'], $kid['service'], $kidMeta) ?>
                <? if ($kid['name'] !== '' && $kid['name'] !== $kid['service']): ?>
                  <span class="staxx-sub"><?= htmlspecialchars($kid['name']) ?></span>
                <? endif; ?>
              </span>
            </div>
          </span>

          <!-- The parent row lists the service names, so this one has room for
               the thing you actually cannot see from up there. data-cell is on
               the wrapper rather than either inner span, because the browser
               has to be able to swap between "not created yet" and a real
               image (and back) — see applyState() in stacks.js, which owns
               this cell's whole innerHTML rather than just its text. -->
          <span class="staxx-cell staxx-cell--services staxx-image" role="gridcell" data-cell="image">
            <? if ($kid['image'] !== ''): ?>
              <span class="staxx-image-text" title="<?= htmlspecialchars($kid['image']) ?>"><?= htmlspecialchars($kid['image']) ?></span>
              <?= staxx_image_mismatch_html((string)($kid['declared'] ?? ''), $kid['image']) ?>
            <? else: ?>
              <span class="staxx-sub"><?= _('not created yet') ?></span>
            <? endif; ?>
          </span>

          <span class="staxx-cell staxx-cell--state" role="gridcell" data-cell="state"><?= staxx_container_pill($kid, $s['name']).staxx_update_pill_html($kUpdate).staxx_pending_service_chip_html($kPending) ?></span>
          <span class="staxx-cell staxx-cell--address staxx-addrcell" role="gridcell" data-cell="address"><?=
            staxx_address_html($kid['id'] !== ''
              ? staxx_address_webui_override(
                  staxx_container_net()[$kid['id']]['addresses'] ?? [],
                  staxx_container_net()[$kid['id']]['published'] ?? false,
                  $kid['webui'], staxx_container_net()[$kid['id']]['exposed'] ?? []
                )
              : [])
          ?></span>

          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="cpu">
            <span class="staxx-statv">—</span>
            <span class="staxx-spark" data-spark="cpu"></span>
          </span>
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="mem">
            <span class="staxx-statv">—</span>
            <span class="staxx-spark" data-spark="mem"></span>
          </span>
          <span class="staxx-cell staxx-num staxx-cell--blank" role="gridcell" data-stat="net">
            <span class="staxx-statv staxx-net">—</span>
            <span class="staxx-spark" data-spark="net"></span>
          </span>
          <span class="staxx-cell staxx-num" role="gridcell" data-stat="gpu" data-gpu-file="<?= htmlspecialchars(implode(' ', $kGpuVendors)) ?>">
            <span class="staxx-statv">—</span>
            <span class="staxx-spark" data-spark="gpu"></span>
          </span>
        </div>
<?
      endforeach;

      // Children first, then the stack — one guard for both closes rather
      // than two separately-guarded blocks that must stay in the right order.
      if ($expandable):
?>
      </div></div></div>
<?
      endif;

    endif;

  endforeach;

  // Whatever group was left open — a folder with no unfiled stack after it —
  // closes here rather than inside the loop, which only closes one before the
  // NEXT thing that needs it.
  if ($inFolderGroup):
?>
          </div>
        </div>
      </div>
<?
  endif;

  return (string)ob_get_clean();
}

/**
 * Just what changes when a stack starts or stops.
 *
 * This is the cheap refresh, and cheap is the whole point: it costs a single
 * `compose ls` for the entire machine, where re-rendering the table costs one
 * compose invocation per stack to re-read files that cannot have changed.
 * Starting a stack does not alter its service list, its filename, or whether
 * its compose file parses — only whether it is up, and what compose decided to
 * call the project.
 *
 * `exposed` rides along per service so the compose form's port-row suggestion
 * has a second source to fall back on while the editor is open — see
 * staxx_container_net() for where that list comes from. If this snapshot is
 * ever trimmed for speed, that suggestion quietly loses its second source.
 *
 * @return array{stacks:array, folders:array}
 */
function staxx_state_snapshot(): array {
  $canRun = staxx_can_run();
  $states = staxx_stack_states();

  $hostIp = staxx_host_ip();

  // Stacks the last full render found set to start at boot with containers
  // missing (staxx_boot_missing_chip_html()).
  $bootMissingNow = (array)json_decode((string)@file_get_contents(STAXX_BOOT_MISSING_FILE), true);

  $stacks = [];
  foreach ($states as $name => $s) {
    // The compose file's own declared services, needed to resolve each
    // container's web address so this cheap refresh and the full render never
    // disagree about which port the Address column shows.
    //
    // Read ONLY when some container here publishes nothing, because that is
    // the only case staxx_address_webui_override() can change anything in —
    // and reading it for every stack is not cheap at all. staxx_compose_meta()
    // keys its stored answer on a hash of the file's own contents, so asking
    // costs a read of that file off the flash drive: measured at 316ms across
    // 64 stacks, against 90ms for this whole refresh before it. Gating it here
    // takes that to a handful of files. See PLAN_48 on why this particular
    // function has to stay fast.
    // Called once and kept — this and the 'declared' check just below both
    // used to call staxx_stack_containers($s) separately.
    $mine = staxx_stack_containers($s);

    $needWebui = false;
    foreach ($mine as $c) {
      if (!(staxx_container_net()[$c['id']]['published'] ?? false)) { $needWebui = true; break; }
    }
    $declared = ($needWebui && $s['file'] !== '') ? staxx_compose_meta($s['file'])['services'] : [];

    // PLAN_107 — rolled up from $mine, already in hand above; never a second
    // read, and never from staxx_stack_states() itself (see its docblock).
    $mineHealthSummary = staxx_stack_health_summary($mine);
    $mineHealth        = $mineHealthSummary['health'];
    $mineUnhealthy     = $mineHealthSummary['unhealthy'];
    $mineCounts        = $mineHealthSummary;

    // Keyed by service, which is what the container rows carry, so the browser
    // can find each row without knowing the container names in advance. That
    // matters the first time a stack is started: those rows were rendered from
    // the compose file and have no container name on them yet.
    $containers = [];
    $webuiById  = [];
    $seen       = [];
    foreach ($mine as $c) {
      $service = $c['service'] !== '' ? $c['service'] : $c['name'];
      $key     = isset($seen[$service]) ? $service.'/'.$c['name'] : $service;
      $seen[$service] = true;

      $rec   = staxx_container_net()[$c['id']] ?? [];
      $webui = staxx_webui_url(
        $declared[$service] ?? [], $hostIp,
        (string)($rec['addresses'][0]['ip'] ?? ''), (string)($rec['mode'] ?? ''), (string)($rec['driver'] ?? ''), $rec
      );
      $webuiById[$c['id']] = $webui;

      $containers[$key] = [
        'container' => $c['name'],
        'state'     => $c['state'],
        // No update pill here, deliberately — staxx_updates_for_row() needs
        // this stack's compose metadata, and reading that for every stack on
        // every poll is the same 316ms-across-64-stacks cost the comment on
        // this function already measured and ruled out. The browser keeps
        // its own copy of the last `updates` reply and re-applies it after
        // painting this html, so the pill still survives a poll.
        'html'      => staxx_container_pill(['exists' => true] + $c, $name),
        // Ports move when a container is recreated with a changed compose
        // file, so this travels with the state rather than being fixed at
        // render time.
        'address'   => staxx_address_html(staxx_address_webui_override(
          $rec['addresses'] ?? [], $rec['published'] ?? false, $webui, $rec['exposed'] ?? []
        )),
        'exposed'   => $rec['exposed'] ?? [],
        // Docker's own image, already in hand on every row $mine carries — this
        // is what keeps the image column live after a recreate without a second
        // compose-file read.
        'image'     => $c['image'],
        // PLAN_107 — true only for a running container whose own health check
        // says it is not working; what the browser toggles staxx-dot--sick
        // from on this row.
        'sick'      => strtolower((string)$c['state']) === 'running'
                        && ($c['health'] ?? 'none') === 'unhealthy',
      ];
    }

    // No count of declared services here, deliberately. That number comes from
    // the compose file, which this function does not read — and it only changes
    // when the file is edited, which refreshes the whole table anyway. The
    // browser counts the rows it already has instead.
    $stacks[$name] = [
      'running'    => $s['running'],
      // Same fallback the table uses, so the row's project is corrected the
      // moment compose reveals the real one.
      'project'    => $s['project'] !== '' ? $s['project'] : staxx_project_name($s['leaf']),
      // No update pill here either — same reasoning as the container html
      // just above.
      //
      // PLAN_108 stage 6 — this cheap path has no declared service count to
      // hand (see the comment above on why it never reads the compose file),
      // so a real container being the only one docker knows about stands in
      // for "one service". The two can disagree only for a stack that
      // declares more than one service but has never started all of them —
      // a genuinely rare shape, and the worst it costs is an extra click
      // target until the next full render, never a wrong action.
      'html'       => staxx_state_pill($s + ['health' => $mineHealth, 'unhealthy' => $mineUnhealthy,
                        'healthRunning' => $mineCounts['running'], 'healthChecked' => $mineCounts['checked']], $canRun,
                        count($mine) === 1 ? (string)($mine[0]['service'] !== '' ? $mine[0]['service'] : $mine[0]['name']) : '')
                     . ($mine === [] && in_array($name, $bootMissingNow, true) ? staxx_boot_missing_chip_html() : '')
                     . staxx_clash_pill_html($s['clash'] ?? [], staxx_project_name($s['leaf'])),
      'address'    => staxx_address_html(staxx_merged_addresses($mine, $webuiById)),
      // PLAN_107 — what the browser toggles staxx-dot--sick from on the
      // stack row itself.
      'sick'       => $mineHealth === 'unhealthy',
      // PLAN_212 — the row's red tint follows this on every refresh.
      'needsFix'   => staxx_record_needs_fix(staxx_stack_dir($name)) !== '',
      'containers' => $containers,
      // The row's own sub-line only ever prints an image for a stack with
      // exactly one container — anything else and the containers array above
      // is what the browser reads instead.
      'image'      => count($mine) === 1 ? $mine[0]['image'] : '',
    ];
  }

  // Folder headings show how many of their stacks are up, so they move too.
  $folders = [];
  foreach (staxx_folder_names() as $folder) {
    $count = 0;
    $up    = 0;
    foreach ($states as $s) {
      if ($s['folder'] !== $folder) continue;
      $count++;
      if ($s['running']) $up++;
    }
    $folders[$folder] = [
      'running' => $up,
      'html'    => staxx_folder_sub($count, $up),
    ];
  }

  return [
    'stacks'  => $stacks,
    'folders' => $folders,
    // Sent once rather than per row. Stopping a stack removes its containers,
    // so every container row of a stopped stack needs this same pill, and the
    // browser has no business inventing the wording itself.
    'notCreated' => staxx_container_pill(['exists' => false]),
    // Likewise for the address cell of a container that no longer exists.
    'noAddress'  => staxx_address_html([]),
    // Plain text, not a pill — the image cell builds its own small markup
    // around this rather than swallowing server HTML whole, so it can still
    // attach the mismatch marker beside it.
    'notCreatedImage' => _('not created yet'),
  ];
}
?>
