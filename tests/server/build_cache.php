<?php
/* PLAN_259 — include/Images.php: staxx_build_cache_parse(), the pure parser
 * behind the Images window's build-cache line and the storage alert's
 * clutter figure.
 *
 * Runs ON THE SERVER (no PHP on the dev machine):
 *
 *     pscp tests/server/build_cache.php root@<box>:/tmp/
 *     plink … "php /tmp/build_cache.php"
 *
 * Feeds the parser a fixture only: it never asks Docker anything and never
 * touches STORE_ROOT or any stack.
 */
require '/usr/local/emhttp/plugins/staxx/include/Images.php';

$fails = 0;
function ok(string $name, bool $cond, string $detail = ''): void {
  global $fails;
  echo ($cond ? 'PASS  ' : 'FAIL  ').$name.($cond || $detail === '' ? '' : '  ('.$detail.')')."\n";
  if (!$cond) $fails++;
}

$now = strtotime('2026-11-28T12:00:00Z');
$fixture = json_encode(['BuildCache' => [
  ['ID' => 'a', 'Size' => 1000, 'InUse' => true,  'Shared' => false, 'LastUsedAt' => '2026-01-01T00:00:00.123456789Z'],
  ['ID' => 'b', 'Size' => 2000, 'InUse' => false, 'Shared' => true,  'LastUsedAt' => '2026-01-01T00:00:00Z'],
  ['ID' => 'c', 'Size' => 4000, 'InUse' => false, 'Shared' => false, 'LastUsedAt' => '2026-11-01T08:30:00.987654321Z'],
  ['ID' => 'd', 'Size' => 8000, 'InUse' => false, 'Shared' => false, 'LastUsedAt' => '2026-11-27T08:30:00.5Z'],
]]);
$r = staxx_build_cache_parse($fixture, $now);
ok('answer understood', $r['ok'] === true);
ok('every entry counted', $r['entries'] === 4, (string)$r['entries']);
ok('bytes sums every entry', $r['bytes'] === 15000, (string)$r['bytes']);
ok('freeable skips in-use and shared', $r['freeable'] === 12000, (string)$r['freeable']);
ok('oldFreeable is only the freeable entry over 7 days old', $r['oldFreeable'] === 4000, (string)$r['oldFreeable']);

$e = staxx_build_cache_parse('{"BuildCache":[]}', $now);
ok('an empty cache is ok with zeros', $e['ok'] === true && $e['entries'] === 0 && $e['bytes'] === 0);
$n = staxx_build_cache_parse('{"BuildCache":null}', $now);
ok('a null cache is ok with zeros', $n['ok'] === true && $n['entries'] === 0);
$l = staxx_build_cache_parse('[]', $now);
ok('a bare list is not the answer shape', $l['ok'] === false);

$g = staxx_build_cache_parse('this is not json', $now);
ok('garbage gives ok=false and zeros', $g['ok'] === false && $g['entries'] === 0 && $g['bytes'] === 0
   && $g['freeable'] === 0 && $g['oldFreeable'] === 0);

// Peeling: an old chain clears child first; a recent descendant protects its ancestors.
$old = '2026-10-01T00:00:00.5Z';
$new = '2026-11-27T00:00:00Z';
$chain = [
  ['ID' => 'p', 'Size' => 100, 'LastUsedAt' => $old],
  ['ID' => 'k', 'Size' => 200, 'LastUsedAt' => $old, ' Parents' => ['p']],
  ['ID' => 'q', 'Size' => 400, 'LastUsedAt' => $old],
  ['ID' => 'r', 'Size' => 800, 'LastUsedAt' => $new, 'Parents' => ['q']],
];
$ids = staxx_build_cache_old_ids($chain, $now);
ok('old chain: both listed, child before parent',
   in_array('p', $ids, true) && in_array('k', $ids, true) && array_search('k', $ids, true) < array_search('p', $ids, true), implode(',', $ids));
ok('old parent with a recent child is excluded', !in_array('q', $ids, true) && !in_array('r', $ids, true), implode(',', $ids));
$rc = staxx_build_cache_parse(json_encode(['BuildCache' => $chain]), $now);
ok('oldFreeable counts only the peelable ids', $rc['oldFreeable'] === 300 && $rc['freeable'] === 1500, (string)$rc['oldFreeable']);
foreach ([[' Parents', ['p']], ['Parents', ['p']], ['Parent', 'p']] as [$key, $val]) {
  $x = staxx_build_cache_old_ids([
    ['ID' => 'p', 'LastUsedAt' => $old],
    ['ID' => 'k', 'LastUsedAt' => $old, $key => $val],
  ], $now);
  ok('parents key "'.$key.'" understood', $x === ['k', 'p'], implode(',', $x));
}
$deep = staxx_build_cache_old_ids([
  ['ID' => 'a', 'LastUsedAt' => $old],
  ['ID' => 'b', 'LastUsedAt' => $old, 'Parents' => ['a']],
  ['ID' => 'c', 'LastUsedAt' => $old, 'Parents' => ['b']],
], $now);
ok('three deep clears leaf first', $deep === ['c', 'b', 'a'], implode(',', $deep));

echo "\n$fails fault(s)\n";
exit($fails ? 1 : 0);
