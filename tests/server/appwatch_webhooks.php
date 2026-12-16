<?php
/* StaXX — webhook events from the app watch (PLAN_261, include/AppWatch.php):
 * the pure staxx_appwatch_webhook_events() and the passthrough of the watch's
 * own health, restart-loop and Docker events.
 *
 * Copyright 2026, StaXX contributors. GPL-2.0.
 *
 * Runs ON THE SERVER — there is no PHP on the dev machine. Pure functions only,
 * so nothing real is touched; the state file is pointed at /tmp all the same:
 *
 *     pscp tests/server/run-with-store.sh tests/server/appwatch_webhooks.php root@<box>:/tmp/
 *     plink … 'bash /tmp/run-with-store.sh /tmp/staxx-aww-store /tmp/appwatch_webhooks.php'
 *
 * The backup-window rule lives in the pass, not the pure function, so that case
 * checks the pass's quiet decision through a stubbed dispatcher.
 */

putenv('STAXX_APPWATCH_FILE=/tmp/staxx-aww/appwatch.json');
require_once '/usr/local/emhttp/plugins/staxx/include/AppWatch.php';

$fails = 0;
function ok(string $what, bool $pass, string $note = ''): void {
  global $fails;
  if (!$pass) $fails++;
  printf("%-6s %s%s\n", $pass ? 'ok' : 'FAIL', $what, (!$pass && $note !== '') ? '  ('.$note.')' : '');
}
function c(array $o = []): array {
  return $o + ['name' => 'app', 'dir' => '/mnt/s/app', 'service' => 'app', 'status' => 'running', 'exitCode' => 0,
               'oom' => false, 'restarts' => 0, 'health' => '', 'streak' => 0, 'image' => 'img:1', 'started' => 'T1'];
}
function evs(array $old, array $now, array $manual = []): array {
  return staxx_appwatch_webhook_events($old, $now, function ($id) use ($manual) { return in_array($id, $manual, true); }, 500);
}
function names(array $e): string { return implode(',', array_column($e, 'event')); }

$e = evs(['a1' => c()], ['a1' => c(['status' => 'exited', 'exitCode' => 1])]);
ok('stop by itself', names($e) === 'stopped' && $e[0]['by'] === 'itself' && $e[0]['reason'] === 'It stopped with error code 1.', json_encode($e));
$e = evs(['a1' => c()], ['a1' => c(['status' => 'exited', 'exitCode' => 143])], ['a1']);
ok('stop by person', names($e) === 'stopped' && $e[0]['by'] === 'person' && $e[0]['reason'] === '', json_encode($e));
$e = evs(['a1' => c(['status' => 'exited'])], ['a1' => c()]);
ok('start', names($e) === 'started' && $e[0]['container'] === 'app' && $e[0]['image'] === 'img:1' && $e[0]['time'] === 500, json_encode($e));
$e = evs(['a1' => c()], ['a1' => c(['started' => 'T2'])]);
ok('restart: StartedAt changed', names($e) === 'restarted', json_encode($e));
$e = evs(['a1' => c()], ['a1' => c()]);
ok('no change, no event', $e === []);
$e = evs(['a1' => c(['started' => ''])], ['a1' => c()]);
ok('old snapshot without StartedAt is not a restart', $e === []);
$e = evs(['a1' => c()], ['b2' => c(['started' => 'T2'])]);
ok('recreate: id changed, no stop or start', names($e) === 'recreated' && $e[0]['dir'] === '/mnt/s/app', json_encode($e));
$e = evs(['a1' => c()], ['a1' => c(), 'b2' => c(['service' => 'other', 'name' => 'o'])]);
ok('a new service is not a recreate', $e === [], json_encode($e));
ok('first pass (empty old) sends nothing', evs([], ['a1' => c()]) === []);

$p = staxx_appwatch_webhook_passthrough([
  ['kind' => 'unhealthy', 'stack' => 's', 'dir' => '/d', 'service' => 'x', 'name' => 'n', 'count' => 3, 'reason' => ''],
  ['kind' => 'stopped', 'stack' => 's', 'dir' => '/d', 'service' => 'x', 'name' => 'n', 'reason' => 'r', 'id' => 'a1'],
  ['kind' => 'dockerdown', 'stack' => '', 'service' => '', 'name' => '', 'count' => 6],
], 500);
ok('passthrough keeps health and Docker events, drops the watch stop', names($p) === 'unhealthy,dockerdown' && $p[0]['stack'] === 's' && $p[0]['time'] === 500, json_encode($p));

/* Backup window: run a pass with a stub dispatcher and a backup flag in the state file. */
$dir = '/tmp/staxx-aww'; @exec('rm -rf '.escapeshellarg($dir)); mkdir($dir, 0755, true);
$ff = staxx_appwatch_file();
$fake = $dir.'/docker';
file_put_contents($dir.'/ps.txt', "aa11\n");
file_put_contents($dir.'/inspect.txt', "aa11\t/app\t/mnt/s/app\tapp\texited\t1\tfalse\t0\t\t0\timg:1\tT1\n");
file_put_contents($fake, "#!/bin/sh\ncase \"\$1\" in\n  ps) cat ".escapeshellarg($dir.'/ps.txt')." ;;\n  inspect) cat ".escapeshellarg($dir.'/inspect.txt')." ;;\nesac\n");
chmod($fake, 0755);
putenv('STAXX_DOCKER_BIN='.$fake);
putenv('STAXX_NOTIFY_BIN=/bin/true');
$prev = ['snapshot' => ['aa11' => c(['name' => 'app'])], 'state' => [], 'backup' => true];
file_put_contents($ff, json_encode($prev));
$sent = [];
if (!function_exists('staxx_webhook_dispatch')) { function staxx_webhook_dispatch(array $e): void { global $sent; $sent = array_merge($sent, $e); } }
if (!function_exists('staxx_webhook_backup_running')) { function staxx_webhook_backup_running(): bool { return false; } }
if (function_exists('staxx_webhook_dispatch') && (new ReflectionFunction('staxx_webhook_dispatch'))->isUserDefined()
    && (new ReflectionFunction('staxx_webhook_dispatch'))->getFileName() === __FILE__) {
  staxx_appwatch_pass();
  ok('backup was running at the last pass: nothing sent', $sent === [], json_encode($sent));
  $after = json_decode(file_get_contents($ff), true);
  ok('snapshot still updated after the quiet pass', ($after['snapshot']['aa11']['status'] ?? '') === 'exited');
  ok('backup flag cleared once the backup is over', empty($after['backup']));
  $before = count($sent);
  file_put_contents($ff, json_encode(['snapshot' => ['aa11' => c()], 'state' => []]));
  staxx_appwatch_pass();
  ok('no backup: the stop is sent', count($sent) > $before && $sent[count($sent) - 1]['event'] === 'stopped', json_encode($sent));
} else {
  echo "skip   backup-window pass: the real dispatcher is loaded, so it cannot be stubbed here\n";
}

@exec('rm -rf '.escapeshellarg($dir));
echo $fails === 0 ? "\nAll passed.\n" : "\n$fails FAILED.\n";
exit($fails === 0 ? 0 : 1);
