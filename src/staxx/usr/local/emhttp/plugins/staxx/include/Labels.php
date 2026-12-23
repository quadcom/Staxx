<?PHP
/* StaXX — Unraid's own labels on every StaXX container (PLAN_236).
 * Copyright 2026, StaXX contributors.
 *
 * Unraid's Docker page and Dashboard read `net.unraid.docker.*` labels off a
 * running container: the icon, the WebUI link and who manages it. StaXX works
 * those out from the compose file each time it starts something and hands
 * them to Compose as one extra file, written to RAM and passed as the LAST
 * `-f`. Nothing is ever written into the author's compose file, so the file
 * still runs unchanged under plain `docker compose up`.
 *
 * A container started without them (typed by hand, or older than this) cannot
 * be given labels without recreating it, so the app watch fills in just its
 * icon in Unraid's own files (PLAN_264).
 *
 * Labels must never stop a stack starting: every failure here returns '' and
 * the caller carries on with the files it already had.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Defines.php';

// Redefinable before this file loads, so a server suite can point them at /tmp.
// Above the guard below: PHP declares this file's functions before running
// any of it, so the guard is already true on the first load and would skip them.
if (!defined('STAXX_LABELS_DIR'))       define('STAXX_LABELS_DIR', '/tmp/staxx-labels');
// Unraid keeps a downloaded icon here (kept) and a copy in RAM (lost at reboot).
if (!defined('STAXX_UNRAID_ICON_DISK')) define('STAXX_UNRAID_ICON_DISK', '/var/lib/docker/unraid/images');
if (!defined('STAXX_UNRAID_ICON_RAM'))  define('STAXX_UNRAID_ICON_RAM', '/usr/local/emhttp/state/plugins/dynamix.docker.manager/images');
// Unraid's own note of each container's icon and link, also in RAM.
if (!defined('STAXX_UNRAID_DOCKER_INFO')) define('STAXX_UNRAID_DOCKER_INFO', '/usr/local/emhttp/state/plugins/dynamix.docker.manager/docker.json');
// Containers no picture was found for, so a failure is not retried every minute.
if (!defined('STAXX_ICON_FILL_MISSES'))  define('STAXX_ICON_FILL_MISSES', '/tmp/staxx/icon-fill.json');

if (function_exists('staxx_labels_file')) return;

/**
 * What each service's labels are, worked out from the compose files.
 *
 * Only values that exist are given. `managed` is always 'composeman', never
 * 'dockerman': that value means Unraid's own templates (Images.php relies on it).
 *
 * @return array<string, array{labels:array<string,string>, src:string, container:string}>
 *   src is the address or file the icon comes from, kept so an SVG can be drawn.
 */
function staxx_labels_build(string $main): array {
  $meta = staxx_compose_meta($main);
  if (!$meta['ok'] || !$meta['services']) return [];

  $dir     = dirname($main);
  $project = staxx_stack_project_guess($main, basename($dir));
  $out     = [];

  foreach ($meta['services'] as $svc => $m) {
    $svc    = (string)$svc;
    $labels = ['net.unraid.docker.managed' => 'composeman'];

    $webui = trim((string)($m['x']['webui'] ?? ''));
    if ($webui !== '') $labels['net.unraid.docker.webui'] = $webui;

    // A picture in the stack's own .staxx folder is named by path, not looked up
    // through the page's serving address, so it works wherever the store is.
    $icon = trim((string)($m['x']['icon'] ?? ''));
    $src  = '';
    if (preg_match('#^(?:\./)?'.preg_quote(STAXX_RECORD_DIR, '#').'/([^/]+)$#', $icon, $f)
        && !staxx_icon_file_missing($icon, $dir)) {
      $path = $dir.'/'.STAXX_RECORD_DIR.'/'.$f[1];
      $ext  = strtolower((string)pathinfo($f[1], PATHINFO_EXTENSION));
      if ($f[1][0] !== '.' && in_array($ext, STAXX_ICON_EXTS, true) && is_file($path) && !is_link($path)) {
        $src = $path;
        $labels['net.unraid.docker.icon'] = 'file://'.$path;
      }
    } else {
      // A ./.staxx picture that is gone is matched like an empty value
      // (staxx_icon_file_missing()). Icons.php alone is needed here, not
      // StacksTable.php's staxx_service_icon(), which not every caller loads.
      $r = $icon !== '' && !staxx_icon_file_missing($icon, $dir)
         ? staxx_icon_resolve($icon, $dir)
         : staxx_icon_resolve('', $dir, trim((string)($m['image'] ?? '')), $svc, basename($dir));
      if (preg_match('#^https?://#i', $r['url'])) {
        $src = $r['url'];
        $labels['net.unraid.docker.icon'] = $src;
      }
    }

    $named = trim((string)($m['container_name'] ?? ''));
    $out[$svc] = ['labels' => $labels, 'src' => $src,
                  'container' => $named !== '' ? $named : $project.'-'.$svc.'-1'];
  }
  return $out;
}

/** An SVG, by path or web address, drawn as PNG bytes; '' on any failure. */
function staxx_labels_svg_png(string $file): string {
  // staxx_notify_draw_svg() takes a file's path, so an address is saved to a
  // temporary file first.
  $tmp = '';
  if (preg_match('#^https?://#i', $file)) {
    $body = staxx_icon_get($file);
    $tmp  = is_string($body) && $body !== '' ? (string)@tempnam(sys_get_temp_dir(), 'staxx-lbl') : '';
    $file = ($tmp !== '' && @file_put_contents($tmp, $body) !== false) ? $tmp : '';
  }
  $png = '';
  if ($file !== '') {
    if (!function_exists('staxx_notify_draw_svg')) require_once __DIR__.'/Notify.php';
    $png = staxx_notify_draw_svg($file);
  }
  if ($tmp !== '') @unlink($tmp);
  return $png;
}

/**
 * Unraid stores whatever it fetches as <container>-icon.png and never fetches
 * again while a copy exists. So before a start: an SVG is drawn to a PNG and
 * put straight into the kept copy; any other icon has both exact files removed
 * so Unraid fetches the current one. Always done, not only on a change: the
 * running container's old label is not read here, and a refetch is cheap.
 * Exact paths from a charset-checked name, never a glob.
 *
 * Unraid also notes each container's icon in docker.json and only looks again
 * when the noted file is missing (its weekly update check reloads them all).
 * A container first seen without labels is noted as question.png, which
 * exists, so that one key is dropped too and the next Docker page or
 * Dashboard load fetches the icon. Written the way Unraid writes it.
 */
function staxx_labels_refresh_icons(array $built): void {
  $info    = is_file(STAXX_UNRAID_DOCKER_INFO) ? json_decode((string)@file_get_contents(STAXX_UNRAID_DOCKER_INFO), true) : null;
  $changed = false;
  foreach ($built as $d) {
    $name = $d['container'];
    if (!isset($d['labels']['net.unraid.docker.icon']) || !preg_match('/^[A-Za-z0-9_.-]+$/', $name)) continue;

    $disk  = STAXX_UNRAID_ICON_DISK.'/'.$name.'-icon.png';
    $ram   = STAXX_UNRAID_ICON_RAM.'/'.$name.'-icon.png';
    $wrote = false;

    if (strtolower((string)pathinfo((string)parse_url($d['src'], PHP_URL_PATH), PATHINFO_EXTENSION)) === 'svg') {
      $png = staxx_labels_svg_png($d['src']);
      if ($png !== '' && (is_dir(STAXX_UNRAID_ICON_DISK) || @mkdir(STAXX_UNRAID_ICON_DISK, 0755, true))) {
        $wrote = @file_put_contents($disk, $png) !== false;
      }
    }
    if (!$wrote) @unlink($disk);
    @unlink($ram);
    if (is_array($info) && isset($info[$name]['icon'])) { unset($info[$name]['icon']); $changed = true; }
  }
  if ($changed) staxx_atomic_write(STAXX_UNRAID_DOCKER_INFO, (string)json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/**
 * The picture bytes for a path or web address; '' when there are none. A
 * download is checked by its first bytes, since a server's error page also
 * answers and must never be kept as an icon.
 */
function staxx_labels_icon_bytes(string $src): string {
  if ($src === '') return '';
  $web = preg_match('#^https?://#i', $src) === 1;
  $ext = strtolower((string)pathinfo($web ? (string)parse_url($src, PHP_URL_PATH) : $src, PATHINFO_EXTENSION));
  if (!$web && !is_file($src)) return '';
  if ($ext === 'svg') return staxx_labels_svg_png($src);
  if (!$web) return (string)@file_get_contents($src);
  $body = (string)staxx_icon_get($src);
  foreach (['png', 'jpg', 'gif', 'webp', 'ico'] as $type) {
    if (staxx_icon_is_picture($type, $body)) return $body;
  }
  return '';
}

/** The picture file named by a container's own icon label, or ''. */
function staxx_labels_container_icon(string $id): string {
  $bin = getenv('STAXX_DOCKER_BIN');
  $bin = ($bin !== false && $bin !== '') ? $bin : staxx_docker_bin();
  $code = 1;
  $out = trim(staxx_sh(escapeshellarg($bin).' inspect --format '
       .escapeshellarg('{{index .Config.Labels "net.unraid.docker.icon"}}').' '.escapeshellarg($id), 8, $code));
  if ($code !== 0) return '';
  $path = (string)preg_replace('#^file://#', '', $out);   // "<no value>" fails the test below
  $ext  = strtolower((string)pathinfo($path, PATHINFO_EXTENSION));
  return ($path !== '' && $path[0] === '/' && in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'], true)
          && is_file($path)) ? $path : '';
}

/** Changes when any of a stack's compose files is edited. */
function staxx_labels_fill_print(string $main): string {
  return implode(',', array_map(fn($f) => (int)@filemtime($f), staxx_compose_files($main)));
}

/** Whether Unraid's docker.json entry has no real picture. */
function staxx_labels_no_icon($entry): bool {
  return is_array($entry)
      && in_array((string)($entry['icon'] ?? ''), ['', '/plugins/dynamix.docker.manager/images/question.png'], true);
}

/**
 * Give Unraid an icon for each container it shows a question mark for, without
 * touching the container. Only fills: an icon already noted is left alone, and
 * no entry is ever created (Unraid adds it at its next look).
 *
 * @param array<string,array>       $snapshot staxx_appwatch_snapshot()
 * @param array<string,string>|null $map      staxx_stack_compose_map()
 * @return int how many icons were filled
 */
function staxx_unraid_icons_fill(array $snapshot, ?array $map = null): int {
  $read = function () {
    return json_decode((string)@file_get_contents(STAXX_UNRAID_DOCKER_INFO), true);
  };
  $info = $read();
  if (!is_array($info)) return 0;

  $todo = [];
  foreach ($snapshot as $id => $c) {
    $name = (string)($c['name'] ?? '');
    if (preg_match('/^[A-Za-z0-9_.-]+$/', $name) && staxx_labels_no_icon($info[$name] ?? null)) $todo[$id] = $c;
  }
  if (!$todo) return 0;

  $misses = json_decode((string)@file_get_contents(STAXX_ICON_FILL_MISSES), true);
  $misses = is_array($misses) ? $misses : [];
  $before = $misses;
  $misses = array_intersect_key($misses, $snapshot);
  $built  = [];
  $filled = [];

  foreach ($todo as $id => $c) {
    // The miss keeps its compose file's path, so skipping one costs two stat
    // calls and not a walk of the store every minute.
    $miss = $misses[$id] ?? null;
    if ($miss && time() - (int)$miss['time'] < 6 * 3600
        && $miss['print'] === staxx_labels_fill_print((string)$miss['file'])) continue;

    $name = (string)$c['name'];
    $dir  = rtrim((string)($c['dir'] ?? ''), '/');
    $main = '';
    if ($dir !== '') {
      if ($map === null) $map = staxx_stack_compose_map();
      foreach ($map as $file) {
        if ($file !== '' && rtrim(dirname($file), '/') === $dir) { $main = $file; break; }
      }
      if ($main === '' && is_dir($dir)) $main = staxx_find_compose_file($dir);
    }

    if ($name === STAXX_CRYPT_CONTAINER) {
      $src = dirname(__DIR__).'/images/staxx.png';
    } else {
      if ($main !== '' && !isset($built[$main])) $built[$main] = staxx_labels_build($main);
      $src = (string)($built[$main][(string)($c['service'] ?? '')]['src'] ?? '');
      if ($src === '') $src = staxx_labels_container_icon((string)$id);
    }

    $disk  = STAXX_UNRAID_ICON_DISK.'/'.$name.'-icon.png';
    $bytes = staxx_labels_icon_bytes($src);
    if ($bytes === '' && is_file($disk)) $bytes = (string)@file_get_contents($disk);

    $ok = false;
    if ($bytes !== '') {
      foreach ([STAXX_UNRAID_ICON_DISK, STAXX_UNRAID_ICON_RAM] as $folder) {
        if (!is_dir($folder)) @mkdir($folder, 0755, true);
      }
      if ((string)@file_get_contents($disk) !== $bytes) staxx_atomic_write($disk, $bytes);
      // docker.json points at the RAM copy, so that one must be there.
      $ok = staxx_atomic_write(STAXX_UNRAID_ICON_RAM.'/'.$name.'-icon.png', $bytes);
    }
    if ($ok) {
      $filled[] = $name;
      unset($misses[$id]);
    } else {
      $misses[$id] = ['file' => $main, 'print' => staxx_labels_fill_print($main), 'time' => time()];
    }
  }

  if ($misses !== $before) {
    if (!is_dir(dirname(STAXX_ICON_FILL_MISSES))) @mkdir(dirname(STAXX_ICON_FILL_MISSES), 0755, true);
    staxx_atomic_write(STAXX_ICON_FILL_MISSES, (string)json_encode($misses));
  }
  if (!$filled) return 0;

  // Read again: Unraid rewrites the whole file with no lock, and fetching the
  // pictures may have taken a while.
  $info = $read();
  if (!is_array($info)) return 0;
  $done = 0;
  foreach ($filled as $name) {
    if (!staxx_labels_no_icon($info[$name] ?? null)) continue;
    $info[$name]['icon'] = '/state/plugins/dynamix.docker.manager/images/'.$name.'-icon.png';
    $done++;
  }
  if ($done && !staxx_atomic_write(STAXX_UNRAID_DOCKER_INFO, (string)json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))) return 0;
  return $done;
}

/**
 * Write the labels file for a stack and return its path, or '' when there is
 * nothing to write or it cannot be written. $prepare is set only by callers
 * that are about to create containers: it also refreshes Unraid's icon copies.
 * Read-only callers (the restart check) leave it off so a page render never
 * touches Unraid's files or the network.
 */
function staxx_labels_file(string $main, bool $prepare = false): string {
  if ($main === '') return '';
  $built = staxx_labels_build($main);
  if ($built === []) return '';

  // A JSON string is a valid YAML double-quoted string. Values are the
  // compose file's own raw text, '$$' escapes included, so Compose reads them
  // here exactly as it reads them in the stack's own file.
  $q = function (string $s): string {
    return (string)json_encode($s, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  };
  $yaml = "services:\n";
  foreach ($built as $svc => $d) {
    $yaml .= '  '.json_encode((string)$svc).":\n    labels:\n";
    foreach ($d['labels'] as $k => $v) {
      $val = $q($v);
      if ($val !== '') $yaml .= '      '.json_encode($k).': '.$val."\n";   // '' = would not encode (bad UTF-8): left out
    }
  }

  $path = STAXX_LABELS_DIR.'/'.md5($main).'.yaml';
  if ((string)@file_get_contents($path) !== $yaml) {
    if (!is_dir(STAXX_LABELS_DIR) && !@mkdir(STAXX_LABELS_DIR, 0755, true) && !is_dir(STAXX_LABELS_DIR)) return '';
    if (!staxx_atomic_write($path, $yaml)) return '';
  }
  if ($prepare) staxx_labels_refresh_icons($built);
  return $path;
}

/**
 * The compose files to run a command that CREATES containers with: the stack's
 * own files, then the labels file last. Just the stack's files when there is
 * no labels file, which is exactly what ran before.
 *
 * @return string[]
 */
function staxx_run_files(string $main): array {
  $files = staxx_compose_files($main);
  $l = staxx_labels_file($main, true);
  if ($l !== '') $files[] = $l;
  return $files;
}
