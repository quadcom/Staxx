<?PHP
/* PLAN_260 — which app folders Appdata Backup skips, and the text rewrite
 * that fixes them. Only the two pure functions in Backup.php are exercised:
 * the suggestion rule and the prefix replacement. No Docker, no config file,
 * no STORE_ROOT change.
 *
 * Runs ON THE SERVER (there is no PHP on the dev machine):
 *
 *     pscp tests/server/backup_skips.php root@<box>:/tmp/
 *     plink … 'php /tmp/backup_skips.php'
 */

require_once '/usr/local/emhttp/plugins/staxx/include/Backup.php';

$fails = 0;
function ok(string $what, bool $pass, string $note = ''): void {
  global $fails;
  if (!$pass) $fails++;
  printf("%-6s %s%s\n", $pass ? 'ok' : 'FAIL', $what, $note !== '' ? '  ('.$note.')' : '');
}

$allowed = ['/mnt/user/appdata'];
$include = ['/mnt/m2cache/appdata/staxx', '/mnt/user/g-archive'];
$store   = '/mnt/m2cache/appdata/staxx';
function sug(string $src, ?array $a = null, ?array $i = null, ?string $s = null): ?string {
  global $allowed, $include, $store;
  return staxx_backup_skip_suggestion($src, $a ?? $allowed, $i ?? $include, $s ?? $store);
}

/* ------------------------------------------------------------- the rule --- */

ok('a pool path of an allowed share is suggested as /mnt/user',
   sug('/mnt/m2cache/appdata/jellyfin') === '/mnt/user/appdata/jellyfin');
ok('an array disk path is suggested too',
   sug('/mnt/disk3/appdata/x') === '/mnt/user/appdata/x');
ok('a user0 path is suggested too',
   sug('/mnt/user0/appdata/x') === '/mnt/user/appdata/x');
ok('a trailing slash is ignored',
   sug('/mnt/m2cache/appdata/jf/') === '/mnt/user/appdata/jf');
ok('a path already under an allowed source says nothing',
   sug('/mnt/user/appdata/jellyfin') === null);
ok('a remote mount says nothing',
   sug('/mnt/remotes/nas/appdata/x') === null);
ok('a folder under the store root says nothing',
   sug('/mnt/m2cache/appdata/staxx/stacks/a/b/config') === null);
ok('a folder under an includeFiles entry says nothing',
   sug('/mnt/m2cache/appdata/staxx-stacks/x', null, ['/mnt/m2cache/appdata/staxx-stacks']) === null);
ok('a folder of the store written the /mnt/user way says nothing',
   sug('/mnt/disk1/appdata/staxx/stacks/a', null, [], '/mnt/m2cache/appdata/staxx') === null);
ok('a share that is not an allowed source says nothing',
   sug('/mnt/m2cache/media/movies') === null);
ok('a bare mount point says nothing',
   sug('/mnt/m2cache') === null);
ok('a name that only starts like an allowed source is not covered',
   sug('/mnt/m2cache/appdata2/x') === null);

/* --------------------------------------------------------- the rewrite ---- */

$from = '/mnt/m2cache/appdata';
$to   = '/mnt/user/appdata';

[$t, $n] = staxx_backup_replace_root("    volumes:\n      - /mnt/m2cache/appdata/jf:/config\n", $from, $to);
ok('short form is rewritten', $t === "    volumes:\n      - /mnt/user/appdata/jf:/config\n" && $n === 1);

[$t, $n] = staxx_backup_replace_root("      - type: bind\n        source: \"/mnt/m2cache/appdata/jf\"\n", $from, $to);
ok('long form with quotes is rewritten', $t === "      - type: bind\n        source: \"/mnt/user/appdata/jf\"\n" && $n === 1);

[$t, $n] = staxx_backup_replace_root("      - /mnt/m2cache/appdata/jf:/config # keep this\n", $from, $to);
ok('a trailing comment survives', $t === "      - /mnt/user/appdata/jf:/config # keep this\n" && $n === 1);

[$t, $n] = staxx_backup_replace_root("      - /mnt/m2cache/appdata/jf:/config\r\n", $from, $to);
ok('a CRLF line keeps its CRLF', $t === "      - /mnt/user/appdata/jf:/config\r\n" && $n === 1);

[$t, $n] = staxx_backup_replace_root("      - /mnt/m2cache/appdata2/jf:/config\n", $from, $to);
ok('a longer name is not matched', $t === "      - /mnt/m2cache/appdata2/jf:/config\n" && $n === 0);

[$t, $n] = staxx_backup_replace_root("      # was /mnt/m2cache/appdata/jf\n      - /data:/config\n", $from, $to);
ok('a comment-only line is left alone', $t === "      # was /mnt/m2cache/appdata/jf\n      - /data:/config\n" && $n === 0);

[$t, $n] = staxx_backup_replace_root("      - \${APPDATA}/jf:/config\n", $from, $to);
ok('no occurrence: unchanged, count 0', $t === "      - \${APPDATA}/jf:/config\n" && $n === 0);

[$t, $n] = staxx_backup_replace_root("a: /mnt/m2cache/appdata\nb: /mnt/m2cache/appdata/x\n", $from, $to);
ok('a value ending the line and a value with a tail both change', $n === 2 && strpos($t, 'm2cache') === false);

echo "\n";
if ($fails) { echo "$fails case(s) FAILED\n"; exit(1); }
echo "all cases passed\n";
?>
