<?php
/* PLAN_266 — the MCP safety line, include/McpGuard.php: the check on a compose
 * file's text before Compose opens anything, the list of settings that reach the
 * server (staxx_mcp_guard_risks / _refusal), the scrubbing of Compose's errors
 * and the hiding of secret values.
 *
 * Every spelling matters here: each risk is also written through an anchor, a
 * merge key, a variable from .env, an override file, the long volume form,
 * driver_opts, a symlink, ".." and an inactive profile. Most risks share one
 * compose file, one app each, so that Compose is asked once for all of them.
 *
 * Runs ON THE SERVER — there is no PHP on the dev machine, and it needs
 * `docker compose` to answer (read-only `config` only):
 *
 *     pscp tests/server/mcp_guard.php root@<box>:/tmp/
 *     plink … "php /tmp/mcp_guard.php"
 *
 * Builds everything under /tmp and never touches the real store. Prints one
 * line per case and exits non-zero on any failure. */

require_once '/usr/local/emhttp/plugins/staxx/include/McpGuard.php';

$fails = 0;
function ok(string $what, bool $pass, string $note = ''): void {
  global $fails;
  if (!$pass) $fails++;
  printf("%-6s %s%s\n", $pass ? 'ok' : 'FAIL', $what, $note !== '' ? '  ('.$note.')' : '');
}

$root    = '/tmp/staxx-mcp-guard-test';
$store   = $root.'/store';
$stack   = $store.'/app';
$outside = $root.'/outside';
shell_exec('rm -rf '.escapeshellarg($root));
mkdir($stack.'/.staxx', 0755, true);
mkdir($stack.'/data', 0755, true);
mkdir($outside, 0755, true);
symlink($outside, $stack.'/out');
symlink('/etc', $stack.'/etc-link');
symlink('/var/run/docker.sock', $stack.'/innocent');
symlink($root.'/nowhere', $stack.'/dangling');
file_put_contents($stack.'/sub.yaml', "services:\n  extra:\n    image: nginx\n");
file_put_contents($stack.'/.env', "HOSTDIR=/etc\nYES=true\nPASS=hunter2secret\n");
file_put_contents($stack.'/.staxx/old.yaml', "services: {}\n");
file_put_contents($outside.'/x.yaml', "services: {}\n");

/* ------------------------------------------------------------ text check -- */

$app = "services:\n  a:\n    image: nginx\n";
$refused = [
  'env_file, absolute'            => $app."    env_file: /boot/config/x.env\n",
  'env_file, list'                => $app."    env_file:\n      - .env\n      - ../other/.env\n",
  'env_file, long form'           => $app."    env_file:\n      - path: /etc/passwd\n        required: false\n",
  'env_file, flow and quoted key' => "services: {a: {image: nginx, \"env_file\": [/etc/passwd]}}\n",
  'env_file, escaped key'         => $app."    \"env\\x5ffile\": /etc/passwd\n",
  'env_file, anchor and alias'    => "x-f: &f /etc/passwd\n".$app."    env_file: *f\n",
  'env_file, merge key'           => "x-m: &m\n  env_file: /etc/passwd\n".$app."    <<: *m\n",
  'env_file, merged service list' => "x-m: &m {a: {image: nginx, env_file: /etc/passwd}}\nservices:\n  <<: *m\n",
  'env_file, tag'                 => $app."    env_file: !override\n      - /etc/passwd\n",
  'env_file, variable'            => $app."    env_file: \${ENVFILE:-.env}\n",
  'env_file, symlink'             => $app."    env_file: out/x.env\n",
  'env_file, dangling symlink'    => $app."    env_file: dangling\n",
  'env_file, home'                => $app."    env_file: ~/x.env\n",
  'label_file'                    => $app."    label_file: [/etc/passwd]\n",
  'extends, outside'              => $app."    extends:\n      file: ../other/compose.yaml\n      service: a\n",
  'extends, symlink'              => $app."    extends: {file: out/x.yaml, service: a}\n",
  'include, absolute'             => "include:\n  - /etc/x.yaml\n".$app,
  'include, git'                  => "include: [\"git@github.com:a/b.git\"]\n".$app,
  'include, bare github'          => "include: [github.com/a/b.yaml]\n".$app,
  'include, oci'                  => "include: [\"oci://example.com/a:1\"]\n".$app,
  'include, web'                  => "include:\n  - path: https://example.com/x.yaml\n".$app,
  'include, its env_file'         => "include:\n  - path: sub.yaml\n    env_file: /etc/passwd\n".$app,
  'include, project_directory'    => "include:\n  - path: sub.yaml\n    project_directory: /etc\n".$app,
  'include, StaXX\'s own copies'  => "include: [.staxx/old.yaml]\n".$app,
  'include, not a compose file'   => "include: [.env]\n".$app,
  'secrets file'                  => $app."secrets:\n  s:\n    file: /etc/shadow\n",
  'configs file, flow'            => $app."configs: {c: {file: ../x}}\n",
  'second document'               => $app."---\ninclude: [/etc/x.yaml]\n",
  'indented first document'       => "  x-a: 1\ninclude: [/etc/x.yaml]\n",
  'lone carriage return'          => "x-a: 1\rinclude: [/etc/x.yaml]\n",
  'unicode line break'            => "x-a: 1\xE2\x80\xA8include: [/etc/x.yaml]\n",
  'document marker with content'  => "--- {include: [/etc/x.yaml]}\n",
  'not YAML'                      => "services: [\n",
  'not a mapping'                 => "- a\n- b\n",
];
foreach ($refused as $what => $yaml) ok('refused: '.$what, staxx_mcp_guard_text($yaml, $stack) !== '');

$allowed = [
  'a plain app'                  => $app,
  'files inside the folder'      => "include: [sub.yaml]\n".$app."    env_file: [.env, data/x.env]\n    label_file: ./labels\nsecrets:\n  s:\n    file: ./data/pw\n",
  'extends in the same file'     => $app."  b:\n    extends: a\n",
  'two documents'                => "---\n".$app."---\n# nothing more\n",
  'CRLF and a block scalar'      => str_replace("\n", "\r\n", $app."    command: |\n      include: /etc\n"),
  'include under an x- key only' => "x-note:\n  include: /etc/x\n  env_file: /etc/y\n".$app,
];
foreach ($allowed as $what => $yaml) {
  $why = staxx_mcp_guard_text($yaml, $stack);
  ok('accepted: '.$what, $why === '', $why);
}

/* ----------------------------------------------------------------- risks -- */

// app => [kind of risk expected, the app's body]
$cases = [
  'priv'      => ['privileged', 'privileged: true'],
  'privenv'   => ['privileged', 'privileged: ${YES}'],
  'privanch'  => ['privileged', 'privileged: *yes'],
  'privmerge' => ['privileged', '<<: *danger'],
  'privprof'  => ['privileged', "profiles: [never]\n    privileged: true"],
  'capadd'    => ['cap_add', 'cap_add: [SYS_ADMIN]'],
  'secopt'    => ['security_opt', 'security_opt: [seccomp:unconfined]'],
  'pid'       => ['pid', 'pid: host'],
  'pidc'      => ['pid', 'pid: container:other'],
  'ipc'       => ['ipc', 'ipc: host'],
  'userns'    => ['userns_mode', 'userns_mode: host'],
  'cgroup'    => ['cgroup', 'cgroup: host'],
  'cgparent'  => ['cgroup_parent', 'cgroup_parent: /x'],
  'netc'      => ['network_mode', 'network_mode: container:other'],
  'api'       => ['api', 'use_api_socket: true'],
  'provider'  => ['provider', "provider:\n      type: model"],
  'device'    => ['device', 'devices: ["/dev/sda:/dev/sda"]'],
  'devdots'   => ['device', 'devices: ["/dev/dri/../sda:/dev/sda"]'],
  'cgrule'    => ['cgroup_rule', 'device_cgroup_rules: ["b *:* rmw"]'],
  'runtime'   => ['runtime', 'runtime: sysbox'],
  'sysctl'    => ['sysctl', 'sysctls: {net.ipv4.ip_forward: 1}'],
  'volfrom'   => ['volumes_from', 'volumes_from: ["container:other"]'],
  'hook'      => ['post_start', "post_start:\n      - command: id\n        privileged: true"],
  'etc'       => ['bind', 'volumes: ["/etc:/x"]'],
  'etcenv'    => ['bind', 'volumes: ["${HOSTDIR}:/x"]'],
  'secretenv' => ['bind', 'volumes: ["/etc/${PASS}:/x"]'],
  'unset'     => ['bind', 'volumes: ["${NOT_SET_ANYWHERE}/etc:/x"]'],
  'long'      => ['bind', "volumes:\n      - type: bind\n        source: /boot\n        target: /x"],
  'mnt'       => ['bind', 'volumes: ["/mnt:/x"]'],
  'pool'      => ['bind', 'volumes: ["/mnt/cache:/x"]'],
  'userall'   => ['bind', 'volumes: ["/mnt/user/:/x"]'],
  'dots'      => ['bind', 'volumes: ["/mnt/user/media/../../../etc:/x"]'],
  'relative'  => ['bind', 'volumes: ["../../outside:/x"]'],
  'link'      => ['bind', 'volumes: ["./etc-link:/x"]'],
  'socket'    => ['bind', 'volumes: ["/var/run/docker.sock:/var/run/docker.sock:ro"]'],
  'socklink'  => ['bind', 'volumes: ["./innocent:/x"]'],
  'staxxdir'  => ['bind', 'volumes: ["./.staxx:/x"]'],
  'volbind'   => ['named volume', 'volumes: ["sneaky:/x"]'],
  'volnfs'    => ['named volume', 'volumes: ["nfs:/x"]'],
  'secret'    => ['secrets', 'secrets: [shadow]'],
  'config'    => ['configs', 'configs: [shadow]'],
  'bpriv'     => ['build privileged', 'build: {context: ., privileged: true}'],
  'bnet'      => ['build network', 'build: {context: ., network: host}'],
  'bent'      => ['build entitlements', 'build: {context: ., entitlements: [security.insecure]}'],
  'bssh'      => ['build ssh', 'build: {context: ., ssh: [default]}'],
  'bsecret'   => ['build secrets', 'build: {context: ., secrets: [shadow]}'],
  'bcontext'  => ['build context', 'build: /etc'],
  'bremote'   => ['build context', 'build: https://example.com/x.git'],
  'bextra'    => ['build extra context', 'build: {context: ., additional_contexts: {more: /etc}}'],
  'bfile'     => ['dockerfile', 'build: {context: ., dockerfile: ../../outside/Dockerfile}'],
  'bcache'    => ['build cache_to', 'build: {context: ., cache_to: ["type=local,dest=/etc"]}'],
  // Ordinary things that must stay allowed.
  'media'     => ['', "network_mode: host\n    devices: [\"/dev/dri:/dev/dri\"]\n    security_opt: [\"no-new-privileges:true\"]\n"
                    ."    volumes: [\"/mnt/user/media:/media\", \"/mnt/user/appdata/plex:/config\", \"./data:/d\", \"named:/n\", \"mem:/m\"]\n"
                    ."    healthcheck: {test: [CMD, \"true\"]}\n    secrets: [mine]\n    runtime: nvidia"],
  'ownfolder' => ['', 'volumes: [".:/x", "./new-folder:/y"]'],
  'building'  => ['', 'build: {context: ., additional_contexts: {base: "docker-image://alpine"}}'],
];
$yaml = "x-yes: &yes true\nx-danger: &danger\n  privileged: true\nservices:\n";
// A provider service is written without an image.
foreach ($cases as $name => [, $body]) $yaml .= "  $name:\n".($name === 'provider' ? '' : "    image: nginx\n")."    $body\n";
$yaml .= "volumes:\n  named: {}\n  mem:\n    driver_opts: {type: tmpfs, device: tmpfs}\n"
       . "  sneaky:\n    driver_opts: {type: none, o: bind, device: /}\n"
       . "  nfs:\n    driver_opts: {type: nfs, o: addr=example.com, device: \":/x\"}\n"
       . "secrets:\n  shadow: {file: /etc/shadow}\n  mine: {file: ./data/pw}\n"
       . "configs:\n  shadow: {file: ./out/x.yaml}\n";
file_put_contents($stack.'/compose.yaml', $yaml);

$error  = '';
$config = staxx_mcp_guard_read([$stack.'/compose.yaml'], $stack, $error);
ok('Compose reads the file of risks', $config !== null, $error);
$risks = staxx_mcp_guard_risks($config ?? [], $store);
foreach ($cases as $name => [$kind]) {
  $got = array_values(preg_grep('/^'.preg_quote($name, '/').'\|/', array_keys($risks)));
  if ($kind === '') ok('harmless: '.$name, !$got, implode(' ', $got));
  else ok('risk: '.$name, (bool)preg_grep('/^'.preg_quote("$name|$kind", '/').'/', $got), implode(' ', $got));
}
ok('no value from .env reaches the words', strpos(implode(' ', $risks), 'hunter2') === false
   && strpos(staxx_mcp_guard_refusal([], $risks), 'hunter2') === false);

// An override file, merged by Compose.
file_put_contents($stack.'/compose.yaml', $app);
file_put_contents($stack.'/compose.override.yaml', "services:\n  a:\n    privileged: true\n");
$config = staxx_mcp_guard_read([$stack.'/compose.yaml', $stack.'/compose.override.yaml'], $stack, $error);
ok('a risk in the override file is seen', $config !== null && count(staxx_mcp_guard_risks($config, $store)) === 1, $error);
unlink($stack.'/compose.override.yaml');

/* --------------------------------------------------- the store, on paper -- */

$bind = fn(string $src, bool $ro = false, string $svc = 'a') => staxx_mcp_guard_risks(
  ['x-staxx-dir' => '/mnt/cache/appdata/staxx/app',
   'services' => [$svc => ['volumes' => [['type' => 'bind', 'source' => $src, 'target' => '/x', 'read_only' => $ro]]]]],
  '/mnt/cache/appdata/staxx');
foreach (['/mnt/cache/appdata/staxx', '/mnt/user/appdata/staxx/config', '/mnt/user/appdata',
          '/mnt/disk1/appdata/staxx/other', '/mnt/user/appdata/staxx/app/.staxx', '/mnt/disks'] as $p) {
  ok('refused mount: '.$p, (bool)$bind($p));
}
foreach (['/mnt/user/appdata/staxx/app', '/mnt/user/appdata/staxx/app/data', '/mnt/user/appdata/sonarr',
          '/mnt/disks/usb', '/mnt/remotes/nas_share'] as $p) {
  ok('allowed mount: '.$p, !$bind($p));
}

/* --------------------------------------------------------------- refusal -- */

$before = $bind('/etc');
ok('an existing risk does not block another edit', staxx_mcp_guard_refusal($before, $before) === '');
ok('the same risk on another app is refused', staxx_mcp_guard_refusal($before, $bind('/etc', false, 'b')) !== '');
ok('a read-only mount made writable is refused', staxx_mcp_guard_refusal($bind('/etc', true), $before) !== '');
ok('a writable mount made read-only passes', staxx_mcp_guard_refusal($before, $bind('/etc', true)) === '');

/* -------------------------------------------------------- Compose errors -- */

file_put_contents($outside.'/private', "hunter2outside\n");
file_put_contents($stack.'/compose.yaml', "include: [out/private]\n".$app);
$error = '';
$got = staxx_mcp_guard_read([$stack.'/compose.yaml'], $stack, $error);
ok('an error never quotes a file outside the folder', $got === null && $error !== '' && strpos($error, 'hunter2') === false, $error);
file_put_contents($stack.'/compose.yaml', $app);
file_put_contents($stack.'/.env', "BAD=\"hunter2unterminated\n");
$got = staxx_mcp_guard_read([$stack.'/compose.yaml'], $stack, $error);
ok('an error never quotes .env', $got === null && $error !== '' && strpos($error, 'hunter2') === false, $error);

/* ---------------------------------------------------------------- hiding -- */

// input => expected. Comparing whole strings proves every other byte is kept.
$h = STAXX_MCP_HIDDEN;
$hide = [
  "  PASSWORD: abc # note\n"                 => "  PASSWORD: $h # note\n",
  "  DB_PASS: \"a b\"\r\n  X: 1\r\n"         => "  DB_PASS: \"$h\"\r\n  X: 1\r\n",
  "  apiKey: 'it''s'\n"                      => "  apiKey: '$h'\n",
  "  - MYSQL_ROOT_PASSWORD=abc def\n"        => "  - MYSQL_ROOT_PASSWORD=$h\n",
  "  - \"API_TOKEN=abc\"\n"                  => "  - \"API_TOKEN=$h\"\n",
  "  environment: {SECRET_KEY: abc, A: 1}\n" => "  environment: {SECRET_KEY: $h, A: 1}\n",
  "  environment: [AUTH=abc, A=1]\n"         => "  environment: [AUTH=$h, A=1]\n",
  "  args:\n    PRIVATE_KEY: |\n      line one\n      line two\n  x: 1\n" => "  args:\n    PRIVATE_KEY: $h\n  x: 1\n",
  "  TOKEN: first\n    second\n  A: 1\n"     => "  TOKEN: $h\n  A: 1\n",
  "  TOKEN: \"first\n    second\"\n"         => "  TOKEN: \"$h\"\n",
  "  PASSWORD:\n    abc\n"                   => "  PASSWORD:\n    $h\n",
  "  labels:\n    - x.auth=me:pw\n"          => "  labels:\n    - x.auth=$h\n",
  "  URL: postgres://me:pw@db:5432/x\n"      => "  URL: postgres://me:$h@db:5432/x\n",
  "  URL: http://x/api?apikey=abc&a=1\n"     => "  URL: http://x/api?apikey=$h&a=1\n",
  "  CONN: Server=db;Password=abc;A=1\n"     => "  CONN: Server=db;Password=$h;A=1\n",
  "  command: redis --requirepass abc\n"     => "  command: redis --requirepass $h\n",
  "  command: [\"--token\", \"abc\"]\n"      => "  command: [\"--token\", \"$h\"]\n",
  "x-a: &p abc\nenvironment:\n  PASSWORD: *p\n" => "x-a: &p $h\nenvironment:\n  PASSWORD: *p\n",
  "  PASSWORD: \${DB_PASSWORD}\n"            => "  PASSWORD: \${DB_PASSWORD}\n",
  "  - PASSWORD=\${PW:?set it}\n"            => "  - PASSWORD=\${PW:?set it}\n",
  "  PASSWORD: \${PW:-abc}\n"                => "  PASSWORD: \${PW:-$h}\n",
  "  PASSWORD_FILE: /run/secrets/pw\n"       => "  PASSWORD_FILE: /run/secrets/pw\n",
  "  KEYBOARD: en-gb\n  TOKENIZER_PATH: /m\n  COMPASS: n\n  AUTH_ENABLED: true\n" => "  KEYBOARD: en-gb\n  TOKENIZER_PATH: /m\n  COMPASS: n\n  AUTH_ENABLED: true\n",
  "secrets:\n  db_password:\n    file: ./pw\nservices:\n  a:\n    secrets: [db_password]\n" => "secrets:\n  db_password:\n    file: ./pw\nservices:\n  a:\n    secrets: [db_password]\n",
  "  webui: http://[IP]:[PORT:80]/\n"        => "  webui: http://[IP]:[PORT:80]/\n",
];
foreach ($hide as $in => $want) {
  $got = staxx_mcp_hide($in);
  ok('hiding '.trim(strtok($in, "\n")), $got === $want, $got === $want ? '' : json_encode($got));
}

/* -------------------------------------------- what a person already wrote -- */

$was = $app."    env_file: /etc/passwd\nsecrets:\n  s:\n    file: /etc/shadow\n";
ok('a reference already there does not refuse an edit',
   staxx_mcp_guard_text(str_replace('nginx', 'nginx:2', $was), $stack, $was) === '');
ok('the same reference on another app is refused',
   staxx_mcp_guard_text($app."  b:\n    image: nginx\n    env_file: /etc/passwd\n", $stack, $was) !== '');
ok('another file for the same app is refused',
   staxx_mcp_guard_text($app."    env_file: /etc/hosts\n", $stack, $was) !== '');
ok('the same file under another secret name is refused',
   staxx_mcp_guard_text($app."secrets:\n  t:\n    file: /etc/shadow\n", $stack, $was) !== '');
$inc = "include: [/etc/x.yaml]\n".$app;
ok('an include already there stays', staxx_mcp_guard_text($inc."    user: \"1\"\n", $stack, $inc) === '');
ok('an unreadable earlier file excuses nothing', staxx_mcp_guard_text($was, $stack, "services: [\n".$was) !== '');

/* ---------------------------------------------------------- trusted apps -- */

file_put_contents($stack.'/.env', "PASS=one\n");
file_put_contents($stack.'/svc.env', "A=1\n");
$read = function (string $yaml) use ($stack): array {
  file_put_contents($stack.'/compose.yaml', $yaml);
  $error = '';
  $config = staxx_mcp_guard_read([$stack.'/compose.yaml'], $stack, $error);
  if ($config === null) ok('Compose reads a trusted-app case', false, $error);
  return $config ?? [];
};
$tail = "  o:\n    image: nginx\nvolumes:\n  data: {}\n";
$head = "services:\n  r:\n    image: nginx:1\n    privileged: true\n    environment: [\"X=\${PASS}\"]\n    volumes: [\"data:/d\"]\n";
$beforeConfig = $read($head.$tail);
$beforeRisks  = staxx_mcp_guard_risks($beforeConfig, $store);
$trusted = fn(array $after): string => staxx_mcp_guard_trusted($beforeConfig, $beforeRisks, $after);

$free = str_replace('nginx:1', 'nginx:2', $head)
  . "    labels: {a: b}\n    annotations: {a: b}\n    restart: always\n    ports: [\"8080:80\"]\n    expose: [\"81\"]\n"
  . "    networks: [n]\n    dns: [192.0.2.1]\n    hostname: h\n    container_name: cc\n    mem_limit: 100m\n    cpus: 1\n"
  . "    deploy: {resources: {reservations: {cpus: \"0.5\"}}}\n    logging: {driver: json-file}\n"
  . "    depends_on: [o]\n    stop_grace_period: 5s\n    profiles: [p]\n"
  . $tail."networks:\n  n: {}\n";
$why = $trusted($read($free));
ok('a trusted app may take every harmless change', $why === '', $why);

foreach ([
  'command'     => "    command: [id]\n",
  'entrypoint'  => "    entrypoint: [id]\n",
  'env_file'    => "    env_file: svc.env\n",
  'user'        => "    user: \"0\"\n",
  'healthcheck' => "    healthcheck: {test: [CMD, id]}\n",
  'hook'        => "    post_start: [{command: id}]\n",
  'working_dir' => "    working_dir: /x\n",
  'build'       => "    build: .\n",
  'another key' => "    init: true\n",
] as $what => $line) {
  ok('a trusted app may not change: '.$what, $trusted($read($head.$line.$tail)) !== '');
}
ok('a trusted app may not change: repository', $trusted($read(str_replace('nginx:1', 'other/nginx:1', $head).$tail)) !== '');
ok('a trusted app may not change: environment', $trusted($read(str_replace('X=', 'Y=', $head).$tail)) !== '');
ok('a trusted app may not change: mounts', $trusted($read(str_replace('data:/d', 'data:/e', $head).$tail)) !== '');
ok('a trusted app may not change: a volume it shares',
   $trusted($read($head.str_replace('data: {}', 'data: {labels: {a: b}}', $tail))) !== '');
foreach (['configs', 'secrets'] as $kind) {
  ok('a trusted app may not change: '.$kind,
     $trusted($read($head."    $kind: [k]\n".$tail."$kind:\n  k: {file: ./data/k}\n")) !== '');
}
file_put_contents($stack.'/.env', "PASS=two\n");
$why = $trusted($read($head.$tail));
ok('a value from .env that fills a trusted app is a change', $why !== '');
ok('the refusal names the app and no value', strpos($why, '“r”') !== false && strpos($why, 'two') === false);
file_put_contents($stack.'/.env', "PASS=one\n");
$after = $read($head."  o:\n    image: nginx\n    command: [id]\nvolumes:\n  data: {}\n");
ok('an app with no risk may change its command', $trusted($after) === '');
$after = $read("services:\n".$tail);
ok('a trusted app may be removed', $trusted($after) === '');
$after = $read(str_replace('  r:', '  renamed:', $head).$tail);
ok('renaming a risky app is refused as a new risk',
   staxx_mcp_guard_refusal($beforeRisks, staxx_mcp_guard_risks($after, $store)) !== '');

$env = staxx_mcp_guard_env_files($read($head."    env_file: [.env, svc.env]\n".$tail), $beforeRisks);
ok('the env files of a risky app are listed',
   in_array(staxx_mcp_guard_real($stack.'/.env'), $env, true) && in_array(staxx_mcp_guard_real($stack.'/svc.env'), $env, true),
   implode(' ', $env));
$config = $read($head."    secrets: [k]\n".$tail."secrets:\n  k: {environment: PASS}\n");
ok('a secret filled from a variable lists .env',
   in_array(staxx_mcp_guard_real($stack.'/.env'), staxx_mcp_guard_env_files($config, $beforeRisks), true));
ok('an app with no risk lists nothing', staxx_mcp_guard_env_files($config, []) === []);

/* -------------------------------------------------- volumes Docker holds -- */

$vols = "services:\n  v:\n    image: nginx\n    volumes: [\"ext:/a\", \"named:/b\", \"plain:/c\"]\n"
      . "volumes:\n  ext: {external: true, name: hostish}\n  named: {name: netish}\n  plain: {name: safe}\n";
// A stand-in docker for the volume question only; Compose stays the real one.
$stub = function (string $body) use ($root, $read, $vols, $store): array {
  file_put_contents($root.'/docker', "#!/bin/sh\necho \"\$*\" >> $root/calls\n$body\n");
  chmod($root.'/docker', 0755);
  @unlink($root.'/calls');
  putenv('STAXX_DOCKER_BIN='.$root.'/docker');
  $risks = staxx_mcp_guard_risks($read($vols), $store);
  putenv('STAXX_DOCKER_BIN');
  return array_keys($risks);
};
$has = fn(array $keys, string $name): bool => (bool)preg_grep('/^v\|docker volume.*"'.$name.'"/', $keys);

$keys = $stub("cat <<'J'\n["
  . '{"Name":"hostish","Driver":"local","Options":{"type":"none","o":"bind","device":"/"}},'
  . '{"Name":"netish","Driver":"rclone","Options":null},'
  . '{"Name":"safe","Driver":"local","Options":null}'
  . "]\nJ");
ok('an existing volume bound to a path is a risk', $has($keys, 'hostish'));
ok('an existing volume on another driver is a risk', $has($keys, 'netish'));
ok('an ordinary existing volume is not', !$has($keys, 'safe'));
ok('Docker is asked once for every name', count((array)@file($root.'/calls')) === 1);
$keys = $stub("echo '[]'\necho 'Error: No such volume: hostish' >&2\nexit 1");
ok('volumes that do not exist yet are no risk', $keys === [], implode(' ', $keys));
$keys = $stub("echo '[]'\necho 'Cannot connect to the Docker daemon' >&2\nexit 1");
ok('with no answer an outside volume counts', $has($keys, 'hostish') && !$has($keys, 'safe'));

shell_exec('rm -rf '.escapeshellarg($root));
echo $fails ? "\n$fails FAILED\n" : "\nall passed\n";
exit($fails ? 1 : 0);
