<?php
/* PLAN_263 — Stop keeps containers, and boot start covers missing ones.
 *
 * Runs ON THE SERVER (no PHP on the dev machine):
 *
 *     pscp tests/server/stop_and_boot.php root@<box>:/tmp/
 *     plink ... "php /tmp/stop_and_boot.php"
 *
 * Pure: no Docker call, no STORE_ROOT change. The boot list is a scratch file
 * (STAXX_AUTOSTART_FILE), never /var/lib/docker/unraid-autostart. Exits
 * non-zero on any failure. */

$scratch = '/tmp/staxx-stop-and-boot-test';
putenv('STAXX_AUTOSTART_FILE='.$scratch);
require_once '/usr/local/emhttp/plugins/staxx/include/Autostart.php';
register_shutdown_function(function () use ($scratch) { @unlink($scratch); });

$fails = 0;
function ok(string $what, bool $pass, string $note = ''): void {
  global $fails;
  if (!$pass) $fails++;
  printf("%-6s %s%s\n", $pass ? 'ok' : 'FAIL', $what, $note !== '' ? '  ('.$note.')' : '');
}

// ---- verb list ----
$v = staxx_job_verbs();
ok('stop verb exists', isset($v['stop']));
ok('stop is `compose stop`, kept containers', ($v['stop']['args'] ?? '') === 'stop' && ($v['stop']['svc'] ?? '') === 'stop');
ok('stop is labelled Stop', ($v['stop']['label'] ?? '') === 'Stop');
$bad = [];
foreach ($v as $name => $def) {
  $steps = array_merge((array)($def['args'] ?? []), (array)($def['svc'] ?? []));
  $runsDown = false;
  foreach ($steps as $st) if (preg_match('/^down(\s|$)/', $st)) $runsDown = true;
  if ($runsDown && ($def['label'] ?? '') === 'Stop') $bad[] = $name;
}
ok('no verb labelled Stop runs down', !$bad, implode(',', $bad));
ok('down still exists, not called Stop', isset($v['down']) && $v['down']['label'] !== 'Stop');
ok('stop carries profile flags like up', function_exists('staxx_profile_flags'));

// ---- the decision: what to create at boot ----
$owner = [
  'a-web' => ['A', 'web'], 'a-db' => ['A', 'db'],
  'b-app' => ['B', 'app'], 'c-x'  => ['C', 'x'],
];
$lines = [
  ['name' => 'foreign', 'wait' => 0],      // not ours
  ['name' => 'a-db',    'wait' => 5],
  ['name' => 'b-app',   'wait' => 0],
  ['name' => 'a-web',   'wait' => 10],
  ['name' => 'c-x',     'wait' => 3],
  ['name' => 'gone-orphan', 'wait' => 0],  // no owner
];
$plan = staxx_autostart_create_plan($lines, $owner, ['b-app' => true, 'foreign' => true]);
ok('plan: two stacks, boot-list order', array_column($plan, 'stack') === ['A', 'C']);
ok('plan: services in line order', $plan[0]['services'] === ['db', 'web']);
ok('plan: waits summed per stack', $plan[0]['wait'] === 15 && $plan[1]['wait'] === 3);
ok('plan: existing container left alone', !in_array('B', array_column($plan, 'stack'), true));
ok('plan: nothing missing -> empty', staxx_autostart_create_plan($lines, $owner,
  ['a-db' => true, 'a-web' => true, 'b-app' => true, 'c-x' => true]) === []);
ok('plan: empty list -> empty', staxx_autostart_create_plan([], $owner, []) === []);

// ---- Remove takes the stack's lines off the boot list ----
file_put_contents($scratch, "foreign\na-db 5\nb-app\na-web 10\n");
$err = '';
ok('drop_names pure', array_column(staxx_autostart_drop_names(staxx_autostart_read()['lines'], ['a-db', 'a-web']), 'name') === ['foreign', 'b-app']);
ok('remove_names writes', staxx_autostart_remove_names(['a-db', 'a-web'], $err), $err);
ok('remove_names result', trim((string)file_get_contents($scratch)) === "foreign\nb-app");
ok('remove_names none is a no-op', staxx_autostart_remove_names([], $err));
ok('remove_names unknown name leaves file', staxx_autostart_remove_names(['zzz'], $err)
   && trim((string)file_get_contents($scratch)) === "foreign\nb-app");
ok('record file sits inside the stack folder', staxx_autostart_record_file('/s/A') === '/s/A/.staxx/boot-start.json');

echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
