<?PHP
/* PLAN_261 — include/Webhooks.php: the pure parts. The payload, the
 * signature, which addresses an event goes to, the backup-running check and the
 * reading of webhooks lists out of `compose config` text.
 *
 * Runs ON THE SERVER — there is no PHP on the dev machine:
 *
 *     pscp tests/server/webhooks.php root@<box>:/tmp/
 *     plink … 'php /tmp/webhooks.php'
 *
 * No network, no Docker, no store: every case builds its own values, and the
 * backup check is pointed at a fake marker and a fake /proc under /tmp. */

require_once '/usr/local/emhttp/plugins/staxx/include/Webhooks.php';

$fails = 0;
function ok(string $what, bool $pass, string $note = ''): void {
  global $fails;
  if (!$pass) $fails++;
  printf("%-6s %s%s\n", $pass ? 'ok' : 'FAIL', $what, $note !== '' ? '  ('.$note.')' : '');
}

/* ---- payload ---- */
$p = staxx_webhook_payload(['event' => 'installed', 'stack' => 'Media/tdarr', 'service' => 'tdarr', 'time' => 1765444443, 'staxx' => '00.08.00']);
$keys = ['event','stack','service','container','image','version','previousVersion','digest','previousDigest','by','reason','time','staxx'];
ok('payload has exactly the documented keys, in order', array_keys($p) === $keys);
ok('payload time is ISO 8601 UTC', $p['time'] === '2025-12-11T09:14:03Z', $p['time']);
ok('unknown payload values are empty strings', $p['image'] === '' && $p['by'] === '' && $p['previousDigest'] === '');
ok('payload carries the given values', $p['stack'] === 'Media/tdarr' && $p['service'] === 'tdarr' && $p['staxx'] === '00.08.00');
$q = staxx_webhook_payload(['event' => 'cleanup']);
ok('payload time defaults to now', abs(strtotime($q['time']) - time()) < 5);

/* ---- signature: the same value node's createHmac gives ---- */
ok('signature of {"a":1} with s3cret',
   staxx_webhook_signature('{"a":1}', 's3cret') === 'sha256=5910e62016ef5034272c926c27071992a465c2335cecf41851bda071577f4f6d');

/* ---- matching ---- */
$hooks = [
  ''     => [['event' => 'failed', 'url' => 'http://a/stackwide', 'enabled' => true],
             ['event' => 'installed', 'url' => 'http://a/off', 'enabled' => false],
             ['event' => 'stopped', 'url' => 'http://a/shared', 'enabled' => true]],
  'web'  => [['event' => 'installed', 'url' => 'http://a/web', 'enabled' => true],
             ['event' => 'stopped', 'url' => 'http://a/shared', 'enabled' => true]],
  'db'   => [['event' => 'failed', 'url' => 'http://a/db', 'enabled' => true]],
];
$server = [['event' => 'dockerdown', 'url' => 'http://s/down', 'enabled' => true],
           ['event' => 'cleanup', 'url' => 'http://s/off', 'enabled' => false]];
$urls = fn(array $m) => array_column($m, 'url');

ok('service event reaches its own list only for its own event',
   $urls(staxx_webhook_match(['event' => 'installed', 'service' => 'web'], $hooks, $server)) === ['http://a/web']);
ok('a disabled entry is ignored',
   staxx_webhook_match(['event' => 'installed', 'service' => 'db'], $hooks, $server) === []);
ok('stack-wide list answers every service',
   $urls(staxx_webhook_match(['event' => 'failed', 'service' => 'web'], $hooks, $server)) === ['http://a/stackwide']);
ok('an event with no service reaches every list',
   $urls(staxx_webhook_match(['event' => 'failed', 'service' => ''], $hooks, $server)) === ['http://a/db', 'http://a/stackwide']);
$m = staxx_webhook_match(['event' => 'stopped', 'service' => 'web'], $hooks, $server);
ok('one address named in two lists is called once', $urls($m) === ['http://a/shared'] && $m[0]['service'] === 'web');
ok('server events only reach the server list',
   $urls(staxx_webhook_match(['event' => 'dockerdown', 'service' => ''], $hooks, $server)) === ['http://s/down']
   && staxx_webhook_match(['event' => 'cleanup'], $hooks, $server) === []);
ok('server list never gets a stack event',
   staxx_webhook_match(['event' => 'installed', 'service' => 'web'], [], $server) === []);
ok('an unknown event matches nothing', staxx_webhook_match(['event' => 'nope'], $hooks, $server) === []);
ok('server matches are marked with the server block',
   staxx_webhook_match(['event' => 'dockerdown'], [], $server)[0]['service'] === STAXX_WEBHOOK_SERVER);

/* ---- backup running ---- */
$dir = '/tmp/webhooks-test-'.getmypid();
@mkdir($dir.'/proc/4242', 0700, true);
file_put_contents($dir.'/running', "4242\n");
ok('backup running while its pid is alive', staxx_webhook_backup_running($dir.'/running', $dir.'/proc'));
file_put_contents($dir.'/running', "9999\n");
ok('a stale marker does not count', !staxx_webhook_backup_running($dir.'/running', $dir.'/proc'));
ok('no marker means not running', !staxx_webhook_backup_running($dir.'/none', $dir.'/proc'));
file_put_contents($dir.'/running', '');
ok('an empty marker does not count', !staxx_webhook_backup_running($dir.'/running', $dir.'/proc'));
@unlink($dir.'/running'); @rmdir($dir.'/proc/4242'); @rmdir($dir.'/proc'); @rmdir($dir);

/* ---- reading compose config text ---- */
$yaml = <<<'Y'
name: demo
services:
  web:
    image: nginx
    x-unraid:
      update:
        mode: auto
      webhooks:
        - enabled: false
          event: installed
          url: http://10.0.0.5:9123/hook?reason=installed
        - event: bogus
          url: http://10.0.0.5/x
        - event: restarted
          url: "https://example.org/a b"
  db:
    image: postgres
x-unraid:
  webhooks:
    - event: failed
      url: http://10.0.0.5:9123/failed
Y;
$r = staxx_webhook_parse($yaml);
ok('service list is read, with the disabled flag',
   ($r['web'][0] ?? null) === ['event' => 'installed', 'url' => 'http://10.0.0.5:9123/hook?reason=installed', 'enabled' => false]);
ok('an unknown event is dropped, a quoted address is unquoted', count($r['web']) === 2 && $r['web'][1]['url'] === 'https://example.org/a b');
ok('stack-wide list is read', ($r[''][0]['event'] ?? '') === 'failed' && $r[''][0]['enabled'] === true);
ok('a service with none has no list', !isset($r['db']));

/* ---- server list validation ---- */
$err = '';
ok('server list refuses a stack event', staxx_webhook_server_clean([['event' => 'failed', 'url' => 'http://a/']], $err) === null && $err !== '');
ok('server list refuses a non-http address', staxx_webhook_server_clean([['event' => 'cleanup', 'url' => 'ftp://a/']], $err) === null);
$c = staxx_webhook_server_clean([['event' => 'cleanup', 'url' => 'http://a/', 'enabled' => false]], $err);
ok('server list keeps a valid entry', $c === [['event' => 'cleanup', 'url' => 'http://a/', 'enabled' => false]]);

echo $fails === 0 ? "\nall checks passed\n" : "\n$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
