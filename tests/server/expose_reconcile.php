<?php
/* PLAN_262 — the pure parts of the always-apply proxy and DNS reconcile
 * (include/Expose.php): the compose-file fingerprint, the apply record's
 * 30-entry cap, the past-tense step lines and the `_` bookkeeping keys in
 * expose.json.
 *
 * Copyright 2026, StaXX contributors. GPL-2.0.
 *
 * Runs ON THE SERVER — there is no PHP on the dev machine. No network, no
 * Docker, no store: files are made in a /tmp folder this script removes.
 *
 *     scp tests/server/expose_reconcile.php unraid:/tmp/ && ssh unraid php /tmp/expose_reconcile.php
 */
require_once '/usr/local/emhttp/plugins/staxx/include/Expose.php';

$fail = 0;
function ok(bool $cond, string $what): void {
  global $fail;
  echo ($cond ? 'PASS ' : 'FAIL ').$what."\n";
  if (!$cond) $fail++;
}

$dir = '/tmp/staxx-expose-reconcile-test';
@exec('rm -rf '.escapeshellarg($dir));
mkdir($dir, 0755, true);
file_put_contents($dir.'/docker-compose.yml', "services:\n  a:\n    image: x\n");
file_put_contents($dir.'/docker-compose.override.yml', "services:\n  a:\n    ports: ['1:1']\n");

// --- fingerprint
$files = staxx_compose_files($dir.'/docker-compose.yml');
$fp1 = staxx_expose_files_fingerprint($files);
ok(count($files) === 2 && substr_count($fp1, '|') === 1, 'fingerprint covers the compose file and its override');
ok($fp1 === staxx_expose_files_fingerprint($files), 'fingerprint is stable when nothing changed');
file_put_contents($dir.'/docker-compose.override.yml', "services:\n  a:\n    ports: ['1:1', '2:2']\n");
ok(staxx_expose_files_fingerprint($files) !== $fp1, 'fingerprint changes when the override changes');
$fp2 = staxx_expose_files_fingerprint($files);
touch($dir.'/docker-compose.yml', time() + 100);
ok(staxx_expose_files_fingerprint($files) !== $fp2, 'fingerprint changes when only the modification time changes');
ok(staxx_expose_files_fingerprint([]) === '', 'no files gives an empty fingerprint');

// --- text test for an expose block
ok(!staxx_expose_files_mention($files), 'no expose block: not mentioned');
file_put_contents($dir.'/docker-compose.yml', "services:\n  a:\n    x-unraid:\n      expose:\n        domain: a.example\n");
ok(staxx_expose_files_mention($files), 'an expose block is mentioned');

// --- the record keeps the newest 30
$log = [];
for ($i = 1; $i <= 35; $i++) $log = staxx_expose_log_add($log, ['time' => $i, 'trigger' => 'saved in StaXX', 'lines' => ['n'.$i], 'ok' => true]);
ok(count($log) === 30, 'the record keeps 30 entries');
ok($log[0]['time'] === 6 && $log[29]['time'] === 35, 'the oldest entries are the ones dropped');

// --- readers ignore `_` keys
$data = ['web' => ['domain' => 'a.example'], '_fingerprint' => 'x:1:2'];
ok(array_keys(staxx_expose_services_only($data)) === ['web'], 'expose.json readers leave out _ keys');

// --- past-tense lines
ok(staxx_expose_step_done_line(['target' => 'npm', 'op' => 'create'], 'a.example') === 'Created the proxy entry for a.example.', 'npm create line');
ok(staxx_expose_step_done_line(['target' => 'pihole', 'op' => 'create'], 'a.example') === 'Added the Pi-hole DNS name a.example.', 'pihole create line');
ok(staxx_expose_step_done_line(['target' => 'npm', 'op' => 'none'], 'a.example') === '', 'a step that changed nothing says nothing');

// --- entries left behind by a changed domain or DNS switched off
$recs = ['w' => ['domain' => 'old.example', 'npm_id' => 3, 'dns_ip' => '10.0.0.2']];
ok(staxx_expose_stale_entries($recs, ['w' => ['domain' => 'new.example', 'dns' => true]]) === [['w', 'delete', 'delete', 'domain']], 'a changed domain removes the proxy host and DNS name');
ok(staxx_expose_stale_entries($recs, ['w' => ['domain' => 'old.example', 'dns' => false]]) === [['w', 'keep', 'delete', 'dns-off']], 'DNS switched off removes only the DNS name');
ok(staxx_expose_stale_entries(['w' => ['domain' => 'old.example', 'npm_id' => 3]], ['w' => ['domain' => 'old.example', 'dns' => false]]) === [], 'DNS off with no DNS entry recorded does nothing');
ok(staxx_expose_stale_entries($recs, ['w' => ['domain' => 'old.example', 'dns' => true]]) === [], 'an unchanged service does nothing');
ok(staxx_expose_stale_entries($recs, []) === [], 'a service without a block is left to the gone-block path');

@exec('rm -rf '.escapeshellarg($dir));
echo $fail === 0 ? "\nAll passed\n" : "\n$fail failed\n";
exit($fail === 0 ? 0 : 1);
