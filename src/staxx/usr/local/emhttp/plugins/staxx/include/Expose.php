<?PHP
/* StaXX — talking to Nginx Proxy Manager and Pi-hole (PLAN_176).
 * Copyright 2026, StaXX contributors.
 *
 * One HTTP helper both services' calls go through, plus the login/logout and
 * version checks each one needs. Nothing here ever puts a password or a
 * token on the command line — `ps` on a shared server would show it to
 * anyone — so every credential travels in a curl config file (`-K`), written
 * 0600 inside a private directory and removed again the moment the call
 * returns, whichever way it returns.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 */
?>
<?
require_once '/usr/local/emhttp/plugins/staxx/include/Defines.php';
// For staxx_private_dir() — the same private-directory helper the job runner
// and the shell session use, so this shares its "always 0700, always made
// fresh" guarantee rather than re-implementing it.
require_once '/usr/local/emhttp/plugins/staxx/include/Stacks.php';

if (defined('STAXX_EXPOSE_LOADED')) return;
define('STAXX_EXPOSE_LOADED', true);

// Kept under /tmp rather than inside the data store: this holds nothing
// worth surviving a reboot, and /tmp is guaranteed writable even before a
// store has ever been chosen.
define('STAXX_EXPOSE_TMP', '/tmp/staxx-expose');

/**
 * Quote one value for a curl config file. Unlike a shell, curl's `-K` syntax
 * only needs a backslash and a double quote escaped inside a quoted value —
 * done in that order, since escaping the quote first would double-escape the
 * backslash the first step just added.
 */
function staxx_expose_curl_quote(string $s): string {
  return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $s).'"';
}

/**
 * One HTTP call to NPM or Pi-hole. Every credential and header goes into a
 * curl config file rather than onto the command line (see file header); the
 * file is removed immediately after the call, before this function looks at
 * what came back, so a PHP error later in the function can never leave it
 * behind.
 *
 * Plain http:// is refused unless EXPOSE_ALLOW_INSECURE is "yes" — checked
 * here, not left to curl, so the refusal names the setting rather than
 * surfacing as a connection failure. With that setting on, `-k` is also
 * added, which skips the certificate check on an https:// address too: both
 * kinds of insecure connection share the one switch (Adrian, 2026-09-24).
 *
 * @param string     $method  GET, POST, PUT or DELETE
 * @param string     $url     full address, scheme included
 * @param array|null $body    sent as a JSON object; null for no body at all
 * @param string[]   $headers extra header lines, e.g. ['X-FTL-SID: …']
 * @param string     &$err    a full sentence, set only on failure
 * @return array{0:int,1:?array}  [http status code (0 = never reached it), decoded JSON body or null]
 */
function staxx_expose_http(string $method, string $url, ?array $body, array $headers, string &$err): array {
  $err = '';

  $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
  if ($scheme !== 'http' && $scheme !== 'https') {
    $err = 'That is not a valid web address.';
    return [0, null];
  }
  $cfg      = staxx_cfg();
  $insecure = ($cfg['EXPOSE_ALLOW_INSECURE'] ?? 'no') === 'yes';
  if ($scheme === 'http' && !$insecure) {
    $err = 'That address uses plain http, which StaXX will not use unless "Allow insecure '
         . 'connections" is turned on in the Integrations settings.';
    return [0, null];
  }

  if (!staxx_private_dir(STAXX_EXPOSE_TMP)) {
    $err = 'Could not make a private folder to hold this request.';
    return [0, null];
  }
  $cfgFile = STAXX_EXPOSE_TMP.'/'.bin2hex(random_bytes(8)).'.cfg';

  $lines = [];
  foreach ($headers as $h) $lines[] = 'header = '.staxx_expose_curl_quote($h);
  if ($body !== null) {
    $lines[] = 'header = '.staxx_expose_curl_quote('Content-Type: application/json');
    $lines[] = 'data = '.staxx_expose_curl_quote((string)json_encode($body));
  }
  @file_put_contents($cfgFile, implode("\n", $lines)."\n");
  @chmod($cfgFile, 0600);

  $cmd = 'curl -sS -K '.escapeshellarg($cfgFile)
       . ($insecure ? ' -k' : '')
       . ' -X '.escapeshellarg(strtoupper($method))
       . ' --connect-timeout 5 -w '.escapeshellarg("\n%{http_code}")
       . ' '.escapeshellarg($url);

  // Removed the instant the call is back, before any of the branches below
  // that might return early — "on every exit path" means this line has to
  // run before the first one of them, not be repeated in each.
  $out = staxx_sh($cmd, 15, $code);
  @unlink($cfgFile);

  if ($code === 124) {
    $err = 'Nothing answered at '.$url.' in time. Check the address and that the service is running.';
    return [0, null];
  }
  // curl exit 60: the certificate could not be verified.
  if ($code === 60) {
    $err = 'The certificate at '.$url.' could not be checked. Turn on "Allow insecure connections" '
         . 'in the Integrations settings if you trust this device anyway, or fix its certificate.';
    return [0, null];
  }
  if ($code !== 0) {
    $err = 'Could not reach '.$url.'.';
    return [0, null];
  }

  $parts  = explode("\n", $out);
  $status = (int)trim((string)array_pop($parts));
  $json   = json_decode(implode("\n", $parts), true);
  return [$status, is_array($json) ? $json : null];
}

/**
 * Sign in to Nginx Proxy Manager and return a bearer token. No caching: a
 * token lasts about a day, but one StaXX action is a single short burst of
 * calls, so logging in fresh each time is simpler than tracking expiry.
 */
function staxx_npm_login(string &$err): string {
  $err = '';
  $cfg  = staxx_cfg();
  $url  = rtrim((string)($cfg['NPM_URL']  ?? ''), '/');
  $user = (string)($cfg['NPM_USER'] ?? '');
  $pass = (string)($cfg['NPM_PASS'] ?? '');
  if ($url === '' || $user === '' || $pass === '') {
    $err = 'Nginx Proxy Manager is not set up yet — fill in its address, email and password in '
         . 'the Integrations settings.';
    return '';
  }

  [, $json] = staxx_expose_http(
    'POST', $url.'/api/tokens', ['identity' => $user, 'secret' => $pass], [], $err
  );
  if ($err !== '') return '';

  $token = is_array($json) ? (string)($json['token'] ?? '') : '';
  if ($token === '') {
    $err = 'Nginx Proxy Manager did not accept that email and password. Check them in the '
         . 'Integrations settings.';
    return '';
  }
  return $token;
}

/** The NPM proxy host that already serves $domain, or null. */
function staxx_npm_find_host(array $hosts, string $domain): ?array {
  foreach ($hosts as $h) if (in_array($domain, (array)($h['domain_names'] ?? []), true)) return $h;
  return null;
}

/** One authenticated request to NPM's API; $path is after "/api/". */
function staxx_npm_call(string $method, string $url, string $token, string $path, ?array $body, string &$err): array {
  return staxx_expose_http($method, rtrim($url, '/').'/api/'.$path, $body, ['Authorization: Bearer '.$token], $err);
}

/**
 * Nginx Proxy Manager's own version, from the same unauthenticated endpoint
 * phase 0 measured answering without a token (GET /api/).
 */
function staxx_npm_version(string $url, string &$err): string {
  $err = '';
  [, $json] = staxx_expose_http('GET', rtrim($url, '/').'/api/', null, [], $err);
  if ($err !== '') return '';
  $v = is_array($json) ? (array)($json['version'] ?? []) : [];
  if (!isset($v['major'])) {
    $err = 'Nginx Proxy Manager did not answer with a version number.';
    return '';
  }
  return $v['major'].'.'.($v['minor'] ?? 0).'.'.($v['revision'] ?? 0);
}

/**
 * Every certificate Nginx Proxy Manager holds — id, nice name and the domain
 * names it actually covers. Certificates are matched by nice_name elsewhere
 * (see the plan's *Where it would live in StaXX*: the numeric id means
 * nothing outside this one NPM), so id is carried along only so a caller can
 * resolve a chosen name back to what NPM needs on the wire.
 *
 * @return array<int, array{id:int, nice_name:string, domain_names:string[]}>
 */
function staxx_npm_certificates(string $url, string $token, string &$err): array {
  $err = '';
  [, $json] = staxx_npm_call('GET', $url, $token, 'nginx/certificates', null, $err);
  if ($err !== '') return [];
  if (!is_array($json)) {
    $err = 'Nginx Proxy Manager did not answer with a certificate list.';
    return [];
  }
  $out = [];
  foreach ($json as $c) {
    if (!is_array($c)) continue;
    $out[] = [
      'id'           => (int)($c['id'] ?? 0),
      'nice_name'    => (string)($c['nice_name'] ?? ''),
      'domain_names' => array_map('strval', (array)($c['domain_names'] ?? [])),
    ];
  }
  return $out;
}

/**
 * Sign in to Pi-hole 6's API and return the headers a later call needs — an
 * empty array when none are needed at all.
 *
 * Phase 0 (2026-09-24) found Adrian's own Pi-hole has no admin password set,
 * and that Pi-hole answers such a login `valid:true, sid:null`: "no login
 * needed", not a failure. StaXX proceeds without a session header rather
 * than refusing, because that Pi-hole already accepts unauthenticated
 * changes from anyone on the network — refusing here would protect nothing
 * and only stop StaXX working. staxx_pihole_logout() must never be called
 * for the [] case: no session was opened, and Pi-hole's session pool is
 * small enough that only a real one should ever be closed.
 *
 * @return string[] headers to send on later calls, e.g. ['X-FTL-SID: …']
 */
/**
 * Pi-hole's address as the API wants it. People paste the address of the
 * admin page they use every day, which ends in /admin, and the API lives
 * beside that page rather than under it.
 */
function staxx_pihole_url(): string {
  $cfg = staxx_cfg();
  return preg_replace('#/admin$#i', '', rtrim((string)($cfg['PIHOLE_URL'] ?? ''), '/'));
}

function staxx_pihole_login(string &$err): array {
  $err = '';
  $url = staxx_pihole_url();
  if ($url === '') {
    $err = 'Pi-hole is not set up yet — fill in its address in the Integrations settings.';
    return [];
  }
  // Bug found while building B4: $cfg was never read here, so this always
  // sent a blank password. Harmless on Adrian's own Pi-hole (which accepts
  // one anyway — see the function comment above), but wrong on any Pi-hole
  // that actually has a password set.
  $cfg  = staxx_cfg();
  $pass = (string)($cfg['PIHOLE_PASS'] ?? '');

  [, $json] = staxx_expose_http('POST', $url.'/api/auth', ['password' => $pass], [], $err);
  if ($err !== '') return [];

  $session = is_array($json) ? (array)($json['session'] ?? $json) : [];
  if (empty($session['valid'])) {
    $err = 'Pi-hole did not accept that app password. Make a new one in Pi-hole\'s Settings → '
         . 'Web interface / API → Enable new app password, then paste it into the Integrations '
         . 'settings.';
    return [];
  }

  $sid = (string)($session['sid'] ?? '');
  return $sid === '' ? [] : ['X-FTL-SID: '.$sid];
}

/**
 * Ends a Pi-hole session. A no-op for the no-password case (see
 * staxx_pihole_login()) — calling this with [] would mean asking Pi-hole to
 * close a session that was never opened.
 */
function staxx_pihole_logout(string $url, array $headers): void {
  if ($headers === []) return;
  $err = '';
  staxx_expose_http('DELETE', rtrim($url, '/').'/api/auth', null, $headers, $err);
}

/**
 * Pi-hole's own version string (e.g. "v6.4.3"), from /api/info/version.
 * Callers refuse anything that does not start "v6" or "6" — Pi-hole 5 has no
 * supported API for local DNS (Adrian, 2026-09-24: v6 only).
 */
function staxx_pihole_version(string $url, array $headers, string &$err): string {
  $err = '';
  [, $json] = staxx_expose_http('GET', rtrim($url, '/').'/api/info/version', null, $headers, $err);
  if ($err !== '') return '';
  $v = is_array($json) ? (string)($json['version']['core']['local']['version'] ?? '') : '';
  if ($v === '') {
    $err = 'Pi-hole did not answer with a version number.';
    return '';
  }
  return $v;
}

/** True for any "v6…" or "6…" version string staxx_pihole_version() returns. */
function staxx_pihole_is_v6(string $version): bool {
  return preg_match('/^v?6(\.|$)/', $version) === 1;
}

/* ==================================================================== B4 ==
 * PLAN_176 build plan B4 — check and apply. Everything below reads a
 * service's `x-unraid.expose` block, decides what NPM and Pi-hole should
 * hold for it, and (when asked to apply) makes it so. See the plan's
 * "Entries that already exist" section — that text plus this comment block
 * together are the spec these functions follow.
 *
 * Whatever a stack's file says is applied, by any route: a save in StaXX,
 * a change made outside it (the app watch notices), a start, or the Apply
 * button. staxx_expose_reconcile() is the one place all four meet, and it
 * records every apply in the stack's .staxx/expose-log.json.
 *
 * The two tools are independent (PLAN_238): `enabled` is the Nginx host's
 * switch and `dns` is the Pi-hole record's, in any combination. A record
 * points at Nginx Proxy Manager when Nginx is on, and straight at the app's
 * own address when it is off; nothing here needs NPM unless Nginx is on for
 * some service or an entry StaXX made there has to be switched off.
 * ========================================================================
 */

/** Where a stack's last-applied expose record lives — see Record.php's own
 * header for why nothing here may ever be required to exist. */
function staxx_expose_json_path(string $rel): string {
  return staxx_record_dir($rel).'/expose.json';
}

/** The whole file, reserved `_` keys included; [] when missing or mangled. */
function staxx_expose_json_raw(string $rel): array {
  $raw  = @file_get_contents(staxx_expose_json_path($rel));
  $data = $raw !== false ? json_decode($raw, true) : null;
  return is_array($data) ? $data : [];
}

/**
 * Per service: {domain, npm_id, dns_ip} as last applied. Best-effort like
 * every other file under .staxx — a missing or hand-mangled file reads as
 * "nothing applied yet", never an error. Keys starting with `_` are StaXX's
 * own bookkeeping (`_fingerprint`), not services, so they are left out; no
 * service name can start with one in a way that matters here.
 */
function staxx_expose_json_read(string $rel): array {
  return staxx_expose_services_only(staxx_expose_json_raw($rel));
}

/** $data without its `_` bookkeeping keys. Pure. */
function staxx_expose_services_only(array $data): array {
  return array_filter($data, fn($k) => strncmp((string)$k, '_', 1) !== 0, ARRAY_FILTER_USE_KEY);
}

/** Same rename-into-place pattern as staxx_update_state_save() (Updates.php).
 * The `_` bookkeeping keys already on disk survive a write that does not name them. */
function staxx_expose_json_write(string $rel, array $data): bool {
  $dir = staxx_record_dir($rel);
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
  foreach (staxx_expose_json_raw($rel) as $k => $v) {
    if (strncmp((string)$k, '_', 1) === 0 && !array_key_exists($k, $data)) $data[$k] = $v;
  }
  $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($encoded === false) return false;
  return staxx_atomic_write(staxx_expose_json_path($rel), $encoded);
}

/**
 * A service's x-unraid.expose block, read from staxx_compose_meta()'s own
 * flattened x['expose.*'] keys (Stacks.php's flattener widens one dotted
 * level under x-unraid, which is exactly the shape `expose:` arrives in —
 * `services.<name>.x-unraid.expose.domain` lands as x['expose.domain']).
 * Returns null when the service has no domain at all: a domain is what
 * makes a proxy host exist at all (Proposed behaviour 3), so every other
 * field is meaningless without one.
 */
function staxx_expose_config(array $svcX): ?array {
  $domain = trim((string)($svcX['expose.domain'] ?? ''));
  if ($domain === '') return null;
  // staxx_expose_flag() (Stacks.php) reads the text "false" as off.
  $flag = fn(string $key, bool $absent): bool => staxx_expose_flag($svcX, $key, $absent);
  return [
    'domain'      => $domain,
    'certificate' => isset($svcX['expose.certificate']) ? trim((string)$svcX['expose.certificate']) : '',
    'dns'         => $flag('expose.dns', false),
    'websockets'  => $flag('expose.websockets', true),
    // null = the key is absent: StaXX leaves Proxy Manager's HTTP/2 switch as it is.
    'http2'       => array_key_exists('expose.http2', $svcX) ? $flag('expose.http2', false) : null,
    'enabled'     => $flag('expose.enabled', true),
  ];
}

/**
 * Every service across every stack that currently has expose.domain set —
 * read straight off each compose file, not from any expose.json, because a
 * domain someone is about to save has to be caught as a clash before it is
 * ever applied (Entries that already exist: "Several services sharing one
 * domain within StaXX: refused at check time").
 *
 * @return array<string, array<string, array>> rel => service => its config
 */
function staxx_expose_configs(): array {
  $out = [];
  foreach (staxx_stack_compose_map() as $rel => $file) {
    if ($file === '') continue;
    $meta = staxx_compose_meta($file);
    foreach ($meta['services'] as $svcName => $svc) {
      $config = staxx_expose_config($svc['x']);
      if ($config !== null) $out[$rel][$svcName] = $config;
    }
  }
  return $out;
}

/** @return array<string, array<string, string>> rel => service => domain */
function staxx_expose_all_configs(): array {
  return array_map(fn($svcs) => array_map(fn($c) => $c['domain'], $svcs), staxx_expose_configs());
}

const STAXX_EXPOSE_WAITING = 'Waits for the app to start: Docker gives it its address then, and StaXX sets this up.';

/**
 * The driver of a service's first attached network, for an app that is not
 * running and so has no live answer. The compose file's network name is not
 * Docker's: compose prefixes the project name, so an exact match is tried
 * first and then any network ending `_<name>`. '' when it cannot be told.
 */
function staxx_expose_net_driver(array $svc): string {
  $drivers = staxx_network_drivers();
  $names   = $svc['networks'] ?? [];
  $mode    = (string)($svc['netMode'] ?? '');
  if ($mode !== '' && isset($drivers[$mode])) return $drivers[$mode];
  if ($names === []) return '';
  $first = (string)$names[0];
  if (isset($drivers[$first])) return $drivers[$first];
  foreach ($drivers as $name => $driver) {
    if (substr((string)$name, -strlen($first) - 1) === '_'.$first) return $driver;
  }
  return '';
}

/**
 * Where a service answers, worked out from the compose file so it works for a
 * stopped app too (staxx_webui_for() refuses one). A running container's own
 * address, mode and driver are used when there is one; otherwise the driver of
 * the service's first network, so a macvlan/ipvlan service is still
 * recognised. The host is the real address, never the Pi-hole domain that
 * staxx_webui_url() swaps in for a Pi-hole-only app. `port` is null when the
 * service has no web page port. `assigned` is true when Docker hands the
 * address out at start and it is not known yet (macvlan/ipvlan, no fixed
 * address, not running); `host` is then ''.
 *
 * @return array{scheme:string,host:string,port:?int,assigned:bool}|null
 */
function staxx_expose_target(string $rel, string $service, string &$err): ?array {
  $err = '';
  if (!staxx_valid_path($rel)) { $err = 'That stack name is not valid.'; return null; }
  $file = staxx_find_compose_file(staxx_stack_dir($rel));
  if ($file === '') { $err = 'No compose file was found for that stack.'; return null; }
  $meta = staxx_compose_meta($file);
  if (!isset($meta['services'][$service])) {
    $err = 'That service is not declared in this stack\'s compose file.';
    return null;
  }
  $svc = $meta['services'][$service];

  $s = ['name' => $rel, 'file' => $file, 'leaf' => staxx_path_leaf($rel), 'project' => ''];
  $liveIp = $mode = $driver = '';
  $liveNet = [];
  $running = false;
  foreach (staxx_stack_containers($s) as $c) {
    if (($c['service'] !== '' ? $c['service'] : $c['name']) !== $service) continue;
    if (($c['state'] ?? '') !== 'running') continue;
    $running = true;
    $n      = staxx_container_net()[$c['id']] ?? [];
    $liveIp = (string)($n['addresses'][0]['ip'] ?? '');
    $mode   = (string)($n['mode'] ?? '');
    $driver = (string)($n['driver'] ?? '');
    $liveNet = $n;
    break;
  }
  if (!$running) $driver = staxx_expose_net_driver($svc);

  $hostIp = staxx_host_ip();
  $fixed  = (string)($svc['fixedIp'] ?? '');
  [$address, $kind] = staxx_webui_address($svc, $hostIp, $liveIp, $mode, $driver, $liveNet);
  $assigned = $kind === 'other' && $fixed === '' && !$running;

  // Same rule as staxx_webui_url(), minus its need for a port.
  $host = $assigned ? '' : $address;
  if ($host === '' && !$assigned) {
    $err = 'Give this app a web page address first; the proxy forwards to it.';
    return null;
  }

  $url    = staxx_webui_url($svc, $hostIp, $liveIp, $mode, $driver, $liveNet);
  $scheme = $url !== '' ? strtolower((string)parse_url($url, PHP_URL_SCHEME)) : '';
  $port   = $url !== '' ? parse_url($url, PHP_URL_PORT) : null;
  return [
    'scheme'   => $scheme !== '' ? $scheme : 'http',
    'host'     => $host,
    'port'     => $port === null ? null : (int)$port,
    'assigned' => $assigned,
  ];
}

/**
 * The address to open a service at when only Pi-hole names it (Nginx off, DNS
 * on): the domain plus the app's own port, since no proxy supplies one. '' in
 * every other case, and when the app has no web page port. Shared by the
 * check/apply reply and the status list so the two cannot disagree.
 */
function staxx_expose_open_address(array $config, array $target): string {
  if ($config['enabled'] || !$config['dns'] || $target['port'] === null) return '';
  return 'http://'.$config['domain'].':'.$target['port'];
}

/** Every proxy host NPM holds, exactly as NPM sent it — StaXX only ever
 * reads the id, domain_names, meta and the fields it owns from these. */
function staxx_npm_proxy_hosts(string $url, string $token, string &$err): array {
  $err = '';
  [, $json] = staxx_npm_call('GET', $url, $token, 'nginx/proxy-hosts', null, $err);
  if ($err !== '') return [];
  if (!is_array($json)) {
    $err = 'Nginx Proxy Manager did not answer with a list of proxy hosts.';
    return [];
  }
  return $json;
}

/**
 * Resolve a certificate name to NPM's numeric id and confirm it actually
 * covers the domain. A `*.x` wildcard covers exactly one label under `x`
 * (the plan's own definition), never a deeper subdomain. Returns 0 (plain
 * http) for a blank name.
 */
function staxx_npm_cert_resolve(array $certs, string $name, string $domain, string &$err): int {
  $err = '';
  if ($name === '') return 0;

  $matches = array_values(array_filter($certs, fn($c) => $c['nice_name'] === $name));
  if (count($matches) === 0) {
    $err = 'No certificate named "'.$name.'" was found in Nginx Proxy Manager.';
    return 0;
  }
  if (count($matches) > 1) {
    $err = 'More than one certificate in Nginx Proxy Manager is named "'.$name.'". '
         . 'Give them different names there first.';
    return 0;
  }

  $cert   = $matches[0];
  $covers = false;
  foreach ($cert['domain_names'] as $d) {
    if (strcasecmp($d, $domain) === 0) { $covers = true; break; }
    if (strpos($d, '*.') === 0) {
      $base = substr($d, 2);
      if (preg_match('/^[^.]+\.'.preg_quote($base, '/').'$/i', $domain)) { $covers = true; break; }
    }
  }
  if (!$covers) {
    $err = 'The certificate "'.$name.'" does not cover '.$domain.'.';
    return 0;
  }
  return $cert['id'];
}

/** A certificate's display name for a diff line, given the id NPM stored. */
function staxx_npm_cert_name(array $certs, int $id): string {
  if ($id <= 0) return 'none (plain http)';
  foreach ($certs as $c) if ($c['id'] === $id) return $c['nice_name'];
  return '#'.$id;
}

/**
 * The fields StaXX owns and sends, always merging the host's own current
 * `meta` rather than replacing it — phase 0 (2026-09-24) measured NPM
 * replacing `meta` wholesale on a PUT, dropping any hand-set key that was
 * not re-sent, so the caller must pass the host's own current meta in.
 * `$forCreate` adds the fields a create needs a value for but an update
 * must never touch (access_list_id, caching, advanced_config, locations,
 * hsts, HTTP/2 — a create starts with HTTP/2 off, an update leaves whatever
 * the host has) — see "Entries that already exist", the Plex test case.
 * HTTP/2 is the one exception: when the file sets expose.http2 and a
 * certificate is chosen, that value is sent on create and update alike. With
 * the key absent an update never sends it; with no certificate (HTTP/2 needs
 * HTTPS) an update never sends it and a create sends false.
 */
function staxx_npm_host_payload(array $target, array $config, int $certId, array $currentMeta, string $staxxMeta, bool $forCreate): array {
  $hasCert = $certId > 0;
  $meta = $currentMeta;
  $meta['staxx'] = $staxxMeta;

  $payload = [
    'domain_names'            => [$config['domain']],
    'forward_scheme'          => $target['scheme'],
    'forward_host'            => $target['host'],
    'forward_port'            => $target['port'],
    'certificate_id'          => $certId,
    'ssl_forced'               => $hasCert,
    'block_exploits'           => true,
    'allow_websocket_upgrade'  => $config['websockets'],
    'meta'                     => $meta,
  ];
  if ($forCreate) {
    $payload += [
      'access_list_id'  => 0,
      'caching_enabled' => false,
      'advanced_config' => '',
      'locations'       => [],
      'hsts_enabled'    => false,
      'hsts_subdomains' => false,
      'http2_support'   => false,
    ];
  }
  $http2 = $config['http2'] ?? null;
  if ($http2 !== null && $hasCert) $payload['http2_support'] = $http2;
  return $payload;
}

function staxx_npm_create_host(string $url, string $token, array $payload, string &$err): ?array {
  $err = '';
  [$code, $json] = staxx_npm_call('POST', $url, $token, 'nginx/proxy-hosts', $payload, $err);
  if ($err !== '') return null;
  if ($code >= 300 || !is_array($json) || !isset($json['id'])) {
    $err = 'Nginx Proxy Manager refused to create the proxy entry'
         . (is_array($json) && isset($json['error']['message']) ? ': '.$json['error']['message'].'.' : '.');
    return null;
  }
  return $json;
}

function staxx_npm_update_host(string $url, string $token, int $id, array $payload, string &$err): ?array {
  $err = '';
  [$code, $json] = staxx_npm_call('PUT', $url, $token, 'nginx/proxy-hosts/'.$id, $payload, $err);
  if ($err !== '') return null;
  if ($code >= 300 || !is_array($json)) {
    $err = 'Nginx Proxy Manager refused to update the proxy entry'
         . (is_array($json) && isset($json['error']['message']) ? ': '.$json['error']['message'].'.' : '.');
    return null;
  }
  return $json;
}

function staxx_npm_set_enabled(string $url, string $token, int $id, bool $enabled, string &$err): bool {
  $err = '';
  [$code, ] = staxx_npm_call('POST', $url, $token, 'nginx/proxy-hosts/'.$id.'/'.($enabled ? 'enable' : 'disable'), null, $err);
  if ($err !== '') return false;
  if ($code >= 300) {
    $err = 'Nginx Proxy Manager refused to switch that proxy entry '.($enabled ? 'on' : 'off').'.';
    return false;
  }
  return true;
}

function staxx_npm_delete_host(string $url, string $token, int $id, string &$err): bool {
  $err = '';
  [$code, ] = staxx_npm_call('DELETE', $url, $token, 'nginx/proxy-hosts/'.$id, null, $err);
  if ($err !== '') return false;
  if ($code >= 300 && $code !== 404) {
    $err = 'Nginx Proxy Manager refused to delete that proxy entry.';
    return false;
  }
  return true;
}

/** Every Pi-hole local DNS record, parsed from its "ip name" strings. */
function staxx_pihole_hosts(string $url, array $headers, string &$err): array {
  $err = '';
  [, $json] = staxx_expose_http('GET', rtrim($url, '/').'/api/config/dns/hosts', null, $headers, $err);
  if ($err !== '') return [];
  $raw = is_array($json) ? (array)($json['config']['dns']['hosts'] ?? []) : [];
  $out = [];
  foreach ($raw as $line) {
    if (!is_string($line)) continue;
    $sp = strpos($line, ' ');
    if ($sp === false) continue;
    $out[] = ['ip' => substr($line, 0, $sp), 'name' => substr($line, $sp + 1)];
  }
  return $out;
}

function staxx_pihole_find(array $hosts, string $name): ?array {
  foreach ($hosts as $h) if (strcasecmp($h['name'], $name) === 0) return $h;
  return null;
}

function staxx_pihole_add(string $url, array $headers, string $ip, string $name, string &$err): bool {
  $err  = '';
  $path = '/api/config/dns/hosts/'.rawurlencode($ip.' '.$name);
  [$code, ] = staxx_expose_http('PUT', rtrim($url, '/').$path, null, $headers, $err);
  if ($err !== '') return false;
  if ($code >= 300) {
    $err = 'Pi-hole refused to add that DNS name.'.staxx_pihole_sudo_hint($code);
    return false;
  }
  return true;
}

function staxx_pihole_delete(string $url, array $headers, string $ip, string $name, string &$err): bool {
  $err  = '';
  $path = '/api/config/dns/hosts/'.rawurlencode($ip.' '.$name);
  [$code, ] = staxx_expose_http('DELETE', rtrim($url, '/').$path, null, $headers, $err);
  if ($err !== '') return false;
  if ($code >= 300 && $code !== 404) {
    $err = 'Pi-hole refused to remove that DNS name.'.staxx_pihole_sudo_hint($code);
    return false;
  }
  return true;
}

/** Reads Pi-hole's own list straight back and confirms the record just added
 * is really there, at the address it was just given. Phase 0 only measured
 * a successful add reading back correctly; it never measured a call that
 * returns success but silently does nothing, so expose-apply checks this
 * explicitly rather than trusting a 20x/201 status alone. */
function staxx_pihole_confirm(string $url, array $headers, string $domain, string $ip, string &$err): bool {
  $err = '';
  $fresh = staxx_pihole_hosts($url, $headers, $err);
  if ($err !== '') return false;
  $rec = staxx_pihole_find($fresh, $domain);
  if ($rec === null || $rec['ip'] !== $ip) {
    $err = "Pi-hole accepted the DNS name but does not list it. Check Pi-hole's Local DNS page.";
    return false;
  }
  return true;
}

/** Phase 0 left unproven whether a password-protected Pi-hole needs "app
 * sudo" turned on before an app password can change DNS settings — this
 * turns a refusal that looks like it (403, or Pi-hole's own permission
 * codes) into the one sentence the plan asks for, as a possibility rather
 * than a diagnosis. */
function staxx_pihole_sudo_hint(int $code): string {
  if ($code !== 403) return '';
  return ' If Pi-hole has an admin password, turn on "Permit destructive actions via API" '
       . '(app sudo) in Settings → Web interface / API (expert mode), then try again.';
}

/**
 * Where a DNS record should point, as an IPv4 address.
 *
 * With Nginx on (`$appHost` empty) it is Nginx Proxy Manager's own address: a
 * DNS record carries no port, so the name has to reach the proxy, which then
 * forwards to the app. With Nginx off, `$appHost` is the host part of the
 * app's own forward target (staxx_expose_target()) — the server's address for
 * a bridge or host network, the container's own address on macvlan/ipvlan —
 * and the person adds the port when opening the name. A host name is resolved
 * with gethostbyname(); an address already given as an IP is used as-is.
 */
function staxx_expose_dns_ip(string &$err, string $appHost = ''): string {
  $err  = '';
  $cfg  = staxx_cfg();
  $host = $appHost !== '' ? $appHost
        : (string)parse_url(rtrim((string)($cfg['NPM_URL'] ?? ''), '/'), PHP_URL_HOST);
  if ($host === '') {
    $err = 'Nginx Proxy Manager\'s address is not set, so StaXX has no address to point the DNS name at.';
    return '';
  }
  if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return $host;
  $ip = @gethostbyname($host);
  if ($ip === '' || $ip === $host) {
    $err = 'Could not look up an address for '.$host.'.';
    return '';
  }
  return $ip;
}

/**
 * The addresses the editor needs to say where a name will point, without
 * asking NPM or Pi-hole anything.
 *
 * `live` maps service name => the running container's own IPv4 address, for
 * macvlan/ipvlan containers only (the ones whose address is not the server's).
 * A blank, invalid or compose-less stack name gives an empty `live` rather than
 * an error: the editor asks before a brand-new stack has been saved.
 *
 * @return array{hostIp:string, npmIp:string, live:array<string,string>}
 */
function staxx_expose_where(string $rel): array {
  $err   = '';
  $npmIp = staxx_expose_dns_ip($err);
  $out   = ['hostIp' => staxx_host_ip(), 'npmIp' => $err === '' ? $npmIp : '', 'live' => []];

  if (!staxx_valid_path($rel)) return $out;
  $file = staxx_find_compose_file(staxx_stack_dir($rel));
  if ($file === '') return $out;

  $s   = ['name' => $rel, 'file' => $file, 'leaf' => staxx_path_leaf($rel), 'project' => ''];
  $net = staxx_container_net();
  foreach (staxx_stack_containers($s) as $c) {
    if (($c['state'] ?? '') !== 'running') continue;
    $n = $net[$c['id']] ?? [];
    if (!in_array((string)($n['driver'] ?? ''), ['macvlan', 'ipvlan'], true)) continue;
    $ip = (string)($n['addresses'][0]['ip'] ?? '');
    if ($ip === '') continue;
    $out['live'][$c['service'] !== '' ? $c['service'] : $c['name']] = $ip;
  }
  return $out;
}

/** The owned-field differences between an existing NPM host and what StaXX
 * would write, as the plan's own sub-line sentences. */
function staxx_npm_diff(array $host, array $target, int $certId, array $config, array $certs): array {
  $diffs = [];

  $oldHostPort = ($host['forward_host'] ?? '').':'.($host['forward_port'] ?? '');
  $newHostPort = $target['host'].':'.$target['port'];
  if ($oldHostPort !== $newHostPort || (string)($host['forward_scheme'] ?? '') !== $target['scheme']) {
    $diffs[] = 'forwards to '.$oldHostPort.', will become '.$newHostPort;
  }

  $oldCertId = (int)($host['certificate_id'] ?? 0);
  if ($oldCertId !== $certId) {
    $diffs[] = 'certificate '.staxx_npm_cert_name($certs, $oldCertId)
             . ', will become '.staxx_npm_cert_name($certs, $certId);
  }

  $oldWs = !empty($host['allow_websocket_upgrade']);
  if ($oldWs !== $config['websockets']) {
    $diffs[] = 'WebSockets '.($oldWs ? 'on' : 'off').', will become '.($config['websockets'] ? 'on' : 'off');
  }

  // Only when the file sets it and a certificate is in play: that is the only
  // case the payload sends http2_support for an existing entry.
  $http2 = $config['http2'] ?? null;
  if ($http2 !== null && $certId > 0) {
    $oldH2 = !empty($host['http2_support']);
    if ($oldH2 !== $http2) {
      $diffs[] = 'HTTP/2 '.($oldH2 ? 'on' : 'off').', will become '.($http2 ? 'on' : 'off');
    }
  }

  return $diffs;
}

/**
 * The plan of steps for one service — what expose-check shows and what
 * expose-apply carries out, built from data the caller fetched once for the
 * whole stack (or whole list, for expose-status) rather than once per
 * service. Returns the step list, or sets $err to a per-service refusal
 * (a multi-domain NPM host, a taken certificate, a domain already used by
 * another StaXX service) that must not stop any other service being
 * checked.
 */
function staxx_expose_plan_service(
  string $rel, string $service, array $config, array $target,
  array $npmHosts, array $npmCerts, array $piHosts, string $dnsIp,
  array $allConfigs, string &$err
): array {
  $err = '';
  $staxxMeta = $rel.'/'.$service;

  foreach ($allConfigs as $otherRel => $svcs) {
    foreach ($svcs as $otherSvc => $domain) {
      if ($otherRel === $rel && $otherSvc === $service) continue;
      if (strcasecmp($domain, $config['domain']) === 0) {
        $err = $config['domain'].' is already used by '.$otherRel.'/'.$otherSvc.'.';
        return [];
      }
    }
  }

  $certId = 0;
  if ($config['certificate'] !== '') {
    $certErr = '';
    $certId  = staxx_npm_cert_resolve($npmCerts, $config['certificate'], $config['domain'], $certErr);
    if ($certErr !== '') { $err = $certErr; return []; }
  }

  $host = staxx_npm_find_host($npmHosts, $config['domain']);

  $steps = [];

  if ($host !== null && count((array)($host['domain_names'] ?? [])) > 1) {
    $others = array_diff((array)$host['domain_names'], [$config['domain']]);
    $err = 'The proxy entry for '.$config['domain'].' also serves '.implode(', ', $others)
         . '. Split it in Nginx Proxy Manager first, or leave this app out.';
    return [];
  }

  if ($host === null && !$config['enabled']) {
    // Switched off with no entry yet: there is nothing to switch off, and
    // creating one only to disable it would put an entry in NPM nobody asked for.
    $steps[] = ['service' => $service, 'target' => 'npm', 'op' => 'none',
                'text' => 'Switched off, so there is no proxy entry for '.$config['domain'].'.'];
  } elseif ($host === null) {
    $steps[] = [
      'service' => $service, 'target' => 'npm', 'op' => 'create',
      'text' => 'Create a proxy entry for '.$config['domain'].', forwarding to '
              . $target['scheme'].'://'.$target['host'].':'.$target['port']
              . ($config['certificate'] !== '' ? ', with the '.$config['certificate'].' certificate.' : '.'),
    ];
  } else {
    $mine        = (($host['meta']['staxx'] ?? '') === $staxxMeta);
    $diffs       = staxx_npm_diff($host, $target, $certId, $config, $npmCerts);
    $wantEnabled = $config['enabled'];
    $isEnabled   = !empty($host['enabled']);

    if (!$mine) {
      $text = 'Take over the existing proxy entry for '.$config['domain'].'.';
      $steps[] = [
        'service' => $service, 'target' => 'npm', 'op' => 'adopt',
        'text'    => $diffs === [] ? $text.' Nothing about it changes.' : $text,
        'diffs'   => $diffs,
      ];
    } elseif (!$wantEnabled && $isEnabled) {
      $steps[] = ['service' => $service, 'target' => 'npm', 'op' => 'disable',
                  'text' => 'Switch off the proxy entry for '.$config['domain'].'.'];
    } elseif ($wantEnabled && !$isEnabled) {
      $steps[] = ['service' => $service, 'target' => 'npm', 'op' => 'enable',
                  'text' => 'Switch the proxy entry for '.$config['domain'].' back on.'];
    } elseif ($diffs !== []) {
      $steps[] = ['service' => $service, 'target' => 'npm', 'op' => 'update',
                  'text' => 'Update the proxy entry for '.$config['domain'].'.', 'diffs' => $diffs];
    } else {
      $steps[] = ['service' => $service, 'target' => 'npm', 'op' => 'none',
                  'text' => 'The proxy entry for '.$config['domain'].' matches.'];
    }
  }

  if ($config['dns']) {
    $rec = staxx_pihole_find($piHosts, $config['domain']);
    if ($rec === null) {
      $steps[] = ['service' => $service, 'target' => 'pihole', 'op' => 'create',
                  'text' => 'Add a Pi-hole DNS name for '.$config['domain'].', pointing at '.$dnsIp.'.'];
    } elseif ($rec['ip'] === $dnsIp) {
      // "Adopted with no question" (Entries that already exist) — already
      // exactly what StaXX would write, so 'none' rather than a confirm line.
      $steps[] = ['service' => $service, 'target' => 'pihole', 'op' => 'none',
                  'text' => 'The Pi-hole DNS name '.$config['domain'].' matches.'];
    } else {
      $steps[] = ['service' => $service, 'target' => 'pihole', 'op' => 'replace',
                  'text' => 'Pi-hole sends '.$config['domain'].' to '.$rec['ip']
                          . '; this will change it to '
                          . ($config['enabled'] ? 'Nginx Proxy Manager' : 'the address this app answers at')
                          . ' ('.$dnsIp.').'];
    }
  }

  return $steps;
}

/** Carries out one step from staxx_expose_plan_service(), and updates
 * $record (this service's expose.json entry) in place on success. */
function staxx_expose_apply_step(
  string $rel, string $service, array $step, array $config, array $target,
  array $npmCerts, array $npmHosts, string $npmUrl, string $npmToken,
  string $piUrl, array $piHeaders, string $dnsIp, array &$record, string &$err
): bool {
  $err = '';
  $staxxMeta = $rel.'/'.$service;

  if ($step['target'] === 'npm') {
    if ($step['op'] === 'none') { $record['domain'] = $config['domain']; return true; }

    $certErr = '';
    $certId  = $config['certificate'] !== ''
      ? staxx_npm_cert_resolve($npmCerts, $config['certificate'], $config['domain'], $certErr) : 0;
    if ($certErr !== '') { $err = $certErr; return false; }

    if ($step['op'] === 'create') {
      $payload = staxx_npm_host_payload($target, $config, $certId, [], $staxxMeta, true);
      $created = staxx_npm_create_host($npmUrl, $npmToken, $payload, $err);
      if ($created === null) return false;
      $record['domain']  = $config['domain'];
      $record['npm_id']  = (int)$created['id'];
      return true;
    }

    $host = staxx_npm_find_host($npmHosts, $config['domain']);
    if ($host === null) {
      $err = 'That proxy entry has disappeared from Nginx Proxy Manager since this was checked.';
      return false;
    }

    if ($step['op'] === 'update' || $step['op'] === 'adopt') {
      // meta is ALWAYS the host's current meta, read just before, plus
      // staxx — phase 0 measured a PUT replacing meta wholesale rather than
      // merging it, so sending anything less would drop a hand-set key
      // (the Plex test case's letsencrypt_agree/dns_challenge).
      $payload = staxx_npm_host_payload($target, $config, $certId, (array)($host['meta'] ?? []), $staxxMeta, false);
      $updated = staxx_npm_update_host($npmUrl, $npmToken, (int)$host['id'], $payload, $err);
      if ($updated === null) return false;
      $record['domain'] = $config['domain'];
      $record['npm_id'] = (int)$host['id'];
      return true;
    }

    if ($step['op'] === 'enable' || $step['op'] === 'disable') {
      if (!staxx_npm_set_enabled($npmUrl, $npmToken, (int)$host['id'], $step['op'] === 'enable', $err)) return false;
      $record['domain'] = $config['domain'];
      $record['npm_id'] = (int)$host['id'];
      return true;
    }
  }

  if ($step['target'] === 'pihole') {
    if ($step['op'] === 'none') { $record['dns_ip'] = $dnsIp; return true; }

    if ($step['op'] === 'create') {
      if (!staxx_pihole_add($piUrl, $piHeaders, $dnsIp, $config['domain'], $err)) return false;
      if (!staxx_pihole_confirm($piUrl, $piHeaders, $config['domain'], $dnsIp, $err)) return false;
      $record['dns_ip'] = $dnsIp;
      return true;
    }

    if ($step['op'] === 'replace') {
      $freshErr = '';
      $fresh = staxx_pihole_hosts($piUrl, $piHeaders, $freshErr);
      $old   = $freshErr === '' ? staxx_pihole_find($fresh, $config['domain']) : null;
      if ($old !== null) {
        $delErr = '';
        staxx_pihole_delete($piUrl, $piHeaders, $old['ip'], $config['domain'], $delErr); // best-effort; the add below still tries
      }
      if (!staxx_pihole_add($piUrl, $piHeaders, $dnsIp, $config['domain'], $err)) return false;
      if (!staxx_pihole_confirm($piUrl, $piHeaders, $config['domain'], $dnsIp, $err)) return false;
      $record['dns_ip'] = $dnsIp;
      return true;
    }
  }

  $err = 'Unknown step.';
  return false;
}

/**
 * The one NPM login (only when a service needs NPM) and one Pi-hole session
 * (only when a service has DNS on) shared by expose-check and
 * expose-apply — $apply false only builds the plan, $apply true carries it
 * out step by step, service by service, right after building it, so what
 * was shown and what was written can never drift apart (Refusals: "never
 * reported as done unless a read-back... shows the entry as intended").
 *
 * A service whose address Docker has not handed out yet (staxx_expose_target()
 * 'assigned') gets `waiting` rather than steps or a refusal: it is not wrong,
 * it is early, and the reconcile after the start fills it in.
 *
 * @param string[] $only when not empty, only these services are worked on
 * @return array<string, array{steps?:array, refusal?:string, waiting?:string, http2Now:?bool}>
 */
function staxx_expose_run(string $rel, bool $apply, string &$err, array $only = []): array {
  $err = '';
  if (!staxx_valid_path($rel)) { $err = 'That stack name is not valid.'; return []; }
  $file = staxx_find_compose_file(staxx_stack_dir($rel));
  if ($file === '') { $err = 'No compose file was found for that stack.'; return []; }
  $meta = staxx_compose_meta($file);

  $configs = [];
  foreach ($meta['services'] as $svcName => $svc) {
    if ($only !== [] && !in_array($svcName, $only, true)) continue;
    $c = staxx_expose_config($svc['x']);
    if ($c !== null) $configs[$svcName] = $c;
  }
  if ($configs === []) return [];

  $needsDns = false;
  foreach ($configs as $c) if ($c['dns']) $needsDns = true;

  $records = staxx_expose_json_read($rel);

  // Nginx Proxy Manager is only needed when a service has Nginx on, or has it
  // off but may still own an entry there (expose.json remembers its id) that
  // has to be switched off. A Pi-hole-only stack never touches it.
  $needsNpmUrl = false; $needsNpm = false;
  foreach ($configs as $svcName => $c) {
    if ($c['enabled']) $needsNpmUrl = true;
    if ($c['enabled'] || (int)($records[$svcName]['npm_id'] ?? 0) > 0) $needsNpm = true;
  }

  $cfg    = staxx_cfg();
  $npmUrl = trim((string)($cfg['NPM_URL'] ?? ''));
  if ($npmUrl === '' && $needsNpmUrl) {
    $err = 'Nginx Proxy Manager is not set up yet — fill in its address in the Integrations settings, or turn Nginx off for this service.';
    return [];
  }
  $token = ''; $certs = []; $hosts = [];
  if ($npmUrl !== '' && $needsNpm) {
    $npmErr = '';
    $token  = staxx_npm_login($npmErr);
    if ($token === '') { $err = $npmErr; return []; }
    $certs = staxx_npm_certificates($npmUrl, $token, $npmErr);
    if ($npmErr !== '') { $err = $npmErr; return []; }
    $hosts = staxx_npm_proxy_hosts($npmUrl, $token, $npmErr);
    if ($npmErr !== '') { $err = $npmErr; return []; }
  }

  $piUrl = ''; $piHeaders = []; $piHosts = [];
  if ($needsDns) {
    $piUrl = staxx_pihole_url();
    if ($piUrl === '') {
      $err = 'Pi-hole is not set up yet — fill in its address in the Integrations settings, or turn DNS off for this service.';
      return [];
    }
    $piErr = '';
    $piHeaders = staxx_pihole_login($piErr);
    if ($piErr !== '') { $err = $piErr; return []; }
    $piHosts = staxx_pihole_hosts($piUrl, $piHeaders, $piErr);
    // A session was opened above, and Pi-hole's pool of them is small.
    if ($piErr !== '') { staxx_pihole_logout($piUrl, $piHeaders); $err = $piErr; return []; }
  }

  $allConfigs = staxx_expose_all_configs();
  $out = [];

  foreach ($configs as $svcName => $config) {
    $tErr = '';
    $target = staxx_expose_target($rel, $svcName, $tErr);
    if ($target === null) { $out[$svcName] = ['refusal' => $tErr]; continue; }
    if ($target['assigned']) { $out[$svcName] = ['waiting' => STAXX_EXPOSE_WAITING]; continue; }
    if ($config['enabled'] && $target['port'] === null) {
      $out[$svcName] = ['refusal' => 'Give this app a web page address first; the proxy forwards to it.'];
      continue;
    }
    $open = staxx_expose_open_address($config, $target);

    // Per service: Nginx on points the name at the proxy, off at the app.
    $dnsIp = '';
    if ($config['dns']) {
      $dErr = '';
      $dnsIp = staxx_expose_dns_ip($dErr, $config['enabled'] ? '' : $target['host']);
      if ($dErr !== '') { $out[$svcName] = ['refusal' => $dErr]; continue; }
    }

    $sErr = '';
    $steps = staxx_expose_plan_service(
      $rel, $svcName, $config, $target, $hosts, $certs, $piHosts, $dnsIp, $allConfigs, $sErr
    );
    if ($sErr !== '') { $out[$svcName] = ['refusal' => $sErr]; continue; }

    if (!$apply) { $out[$svcName] = ['steps' => $steps, 'open' => $open]; continue; }

    $applied = [];
    $record  = $records[$svcName] ?? [];
    foreach ($steps as $step) {
      $stepErr = '';
      $ok = staxx_expose_apply_step(
        $rel, $svcName, $step, $config, $target, $certs, $hosts,
        $npmUrl, $token, $piUrl, $piHeaders, $dnsIp, $record, $stepErr
      );
      $applied[] = $step + ['done' => $ok, 'error' => $stepErr];
      // Stop THIS service's own remaining steps on a failure (an NPM step
      // failing makes a following Pi-hole 'replace' meaningless), but other
      // services already queued still get their turn.
      if (!$ok) break;
    }
    // $records is already up to date from the read at the top of this loop,
    // so it is kept current in memory and written back here rather than
    // re-read from disk before every service's write. Still written after
    // each service, so a failure part way through keeps the services
    // already done.
    $records[$svcName] = $record;
    staxx_expose_json_write($rel, $records);
    $out[$svcName] = ['steps' => $applied, 'open' => $open];
  }

  // Every entry (steps, refusal or waiting) also says what Proxy Manager's
  // HTTP/2 switch is for the service's existing entry, so the editor can draw
  // the switch when the file has no expose.http2. null: no entry yet, or
  // Proxy Manager was not consulted.
  foreach ($out as $svcName => &$entry) {
    $h = $hosts !== [] ? staxx_npm_find_host($hosts, $configs[$svcName]['domain']) : null;
    $entry['http2Now'] = $h !== null ? !empty($h['http2_support']) : null;
  }
  unset($entry);

  if ($needsDns) staxx_pihole_logout($piUrl, $piHeaders);
  return $out;
}

/**
 * expose-status: every exposed service across every stack, with one NPM
 * login and one Pi-hole session for the whole list — drives the per-service
 * drift mark (B5), never the periodic refresh.
 */
function staxx_expose_status(string &$err): array {
  $err = '';
  $allConfigs = staxx_expose_configs();
  if ($allConfigs === []) return [];

  $cfg    = staxx_cfg();
  $npmUrl = trim((string)($cfg['NPM_URL'] ?? ''));
  $npmErr = '';
  $token  = $npmUrl !== '' ? staxx_npm_login($npmErr) : '';
  $certs  = $token !== '' ? staxx_npm_certificates($npmUrl, $token, $npmErr) : [];
  $hosts  = $token !== '' ? staxx_npm_proxy_hosts($npmUrl, $token, $npmErr) : [];

  $piUrl = staxx_pihole_url();
  $piErr = '';
  $piHeaders = $piUrl !== '' ? staxx_pihole_login($piErr) : [];
  $piHosts   = ($piUrl !== '' && $piErr === '') ? staxx_pihole_hosts($piUrl, $piHeaders, $piErr) : [];
  // The proxy's own address, for services with Nginx on; a service with Nginx
  // off points at its own forward target instead (below).
  $dnsErr = '';
  $npmIp  = $piUrl !== '' ? staxx_expose_dns_ip($dnsErr) : '';

  $out = [];
  foreach ($allConfigs as $rel => $svcs) {
    foreach ($svcs as $svcName => $config) {
      $tErr = '';
      $target = staxx_expose_target($rel, $svcName, $tErr);   // read once per service
      // Waiting for Docker's address is early, not wrong: no mark either way
      // (null is the "nothing to be right or wrong about" state both marks
      // already have), so the stack's DNS mark does not go red for it.
      $waiting = $target !== null && $target['assigned'];
      $npmState = null;
      if ($token !== '' && !$waiting) {
        $host = staxx_npm_find_host($hosts, $config['domain']);
        if ($host !== null && (($host['meta']['staxx'] ?? '') === $rel.'/'.$svcName)) {
          $ce = '';
          $certId = $config['certificate'] !== '' ? staxx_npm_cert_resolve($certs, $config['certificate'], $config['domain'], $ce) : 0;
          $diffs  = ($target !== null && $ce === '') ? staxx_npm_diff($host, $target, $certId, $config, $certs) : ['-'];
          $npmState = ($diffs === []) && (!empty($host['enabled']) === $config['enabled']);
        } elseif ($config['enabled']) {
          $npmState = false;
        }
        // Nginx off and no entry of ours: nothing to be right or wrong about.
      }

      $dnsState = null; $open = '';
      if (!$config['enabled'] && $config['dns'] && $target !== null) {
        $open = staxx_expose_open_address($config, $target);
      }
      if ($config['dns'] && $piUrl !== '' && $piErr === '' && !$waiting) {
        $want = $npmIp;
        if (!$config['enabled']) {
          $want = '';
          if ($target !== null) { $aErr = ''; $want = staxx_expose_dns_ip($aErr, $target['host']); }
        }
        $dnsState = $want !== '' ? (($rec = staxx_pihole_find($piHosts, $config['domain'])) !== null && $rec['ip'] === $want) : null;
      }

      $out[] = [
        'stack' => $rel, 'service' => $svcName, 'domain' => $config['domain'],
        'npm' => $npmState, 'dns' => $dnsState, 'enabled' => $config['enabled'], 'open' => $open,
        'waiting' => $waiting,
      ];
    }
  }

  if ($piUrl !== '' && $piErr === '') staxx_pihole_logout($piUrl, $piHeaders);
  return $out;
}

/* ------------------------------------------------------------- reconcile --
 * PLAN_262. Whatever a stack's compose file says about proxy and DNS is
 * applied, however the file changed, and every apply is written down.
 * Four things start it, each with its own label in the record:
 *   'saved in StaXX'              staxx_save_stack(), detached
 *   'file changed outside StaXX'  the app watch's once-a-minute look
 *   'stack started'               the after-start step of a start job
 *   'Apply pressed'               the Status row's Apply button
 */

const STAXX_EXPOSE_LOG_KEEP = 30;

/** Is there anything to apply to: Nginx Proxy Manager or Pi-hole set up? */
function staxx_expose_configured(): bool {
  $cfg = staxx_cfg();
  return trim((string)($cfg['NPM_URL'] ?? '')) !== '' || staxx_pihole_url() !== '';
}

/**
 * Name, size and modification time of each compose file (main, then override),
 * the cheap "did the file change" mark. Stat calls only; '' for no files.
 *
 * @param string[] $files staxx_compose_files()
 */
function staxx_expose_files_fingerprint(array $files): string {
  if ($files === []) return '';
  clearstatcache();
  $parts = [];
  foreach ($files as $f) {
    $st = @stat($f);
    $parts[] = basename($f).':'.($st ? $st['size'].':'.$st['mtime'] : 'missing');
  }
  return implode('|', $parts);
}

/** Does a compose file (or its override) look like it carries an expose block? A text test, so no compose call. */
function staxx_expose_files_mention(array $files): bool {
  foreach ($files as $f) {
    $body = @file_get_contents($f);
    if ($body !== false && preg_match('/\bdomain\s*:/', $body)) return true;
  }
  return false;
}

/** Is there proxy or DNS work for this stack: an exposed service in its file, or entries StaXX made for it? */
function staxx_expose_has_work(string $rel): bool {
  if (!staxx_valid_path($rel) || !staxx_expose_configured()) return false;
  if (staxx_expose_json_read($rel) !== []) return true;
  $file = staxx_find_compose_file(staxx_stack_dir($rel));
  if ($file === '') return false;
  foreach (staxx_compose_meta($file)['services'] as $svc) {
    if (staxx_expose_config($svc['x']) !== null) return true;
  }
  return false;
}

function staxx_expose_log_path(string $rel): string {
  return staxx_record_dir($rel).'/expose-log.json';
}

/** The stack's apply record, oldest first; only the newest $last when given. Never an error. */
function staxx_expose_log_read(string $rel, int $last = 0): array {
  $raw  = @file_get_contents(staxx_expose_log_path($rel));
  $data = $raw !== false ? json_decode($raw, true) : null;
  $log  = is_array($data) ? array_values($data) : [];
  return $last > 0 ? array_slice($log, -$last) : $log;
}

/** One entry added to a log, the oldest dropped past STAXX_EXPOSE_LOG_KEEP. Pure. */
function staxx_expose_log_add(array $log, array $entry): array {
  $log[] = $entry;
  return array_slice(array_values($log), -STAXX_EXPOSE_LOG_KEEP);
}

function staxx_expose_log_append(string $rel, string $trigger, array $lines, bool $ok): void {
  $dir = staxx_record_dir($rel);
  if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return;
  $log = staxx_expose_log_add(staxx_expose_log_read($rel), [
    'time' => time(), 'trigger' => $trigger, 'lines' => array_values($lines), 'ok' => $ok,
  ]);
  $json = json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  if ($json !== false) staxx_atomic_write(staxx_expose_log_path($rel), $json);
}

/** What a finished step did, in the past tense; '' for a step that changed nothing. */
function staxx_expose_step_done_line(array $step, string $domain): string {
  $words = [
    'npm create'     => 'Created the proxy entry for %s.',
    'npm adopt'      => 'Took over the existing proxy entry for %s.',
    'npm update'     => 'Updated the proxy entry for %s.',
    'npm enable'     => 'Switched the proxy entry for %s back on.',
    'npm disable'    => 'Switched off the proxy entry for %s.',
    'pihole create'  => 'Added the Pi-hole DNS name %s.',
    'pihole replace' => 'Changed the Pi-hole DNS name %s.',
  ];
  $key = ($step['target'] ?? '').' '.($step['op'] ?? '');
  return isset($words[$key]) ? sprintf($words[$key], $domain) : '';
}

/**
 * Make Nginx Proxy Manager and Pi-hole match one stack's file, and write down
 * what was done: every service with an expose block is created or updated
 * (staxx_expose_run), and the entries expose.json holds for a service whose
 * block is gone are removed. Two triggers never run at once for a stack (a
 * lock per stack). Does nothing when neither tool is set up.
 *
 * Returns plain sentences: what changed, what failed, and what waits for the
 * app to start. The record gets an entry only when something changed or
 * failed; a failure also raises one Unraid notification. The file's
 * fingerprint is stored afterwards so the app watch can tell a later change.
 *
 * @param array  $services set to staxx_expose_run()'s per-service result
 * @param string $runErr   set to that run's whole-stack error, '' when none
 * @return string[]
 */
function staxx_expose_reconcile(string $rel, string $trigger, array &$services = [], string &$runErr = ''): array {
  $services = []; $runErr = '';
  if (!staxx_valid_path($rel) || !staxx_expose_configured()) return [];
  $file = staxx_find_compose_file(staxx_stack_dir($rel));
  if ($file === '') return [];

  staxx_private_dir(STAXX_EXPOSE_TMP);
  $lock = @fopen(STAXX_EXPOSE_TMP.'/reconcile-'.md5($rel).'.lock', 'c');
  if ($lock) flock($lock, LOCK_EX);
  try {
    return staxx_expose_reconcile_locked($rel, $trigger, $file, $services, $runErr);
  } finally {
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
  }
}

/**
 * What the last-applied records hold that the current configs no longer want,
 * for services that still have an expose block: a different domain removes the
 * old proxy host and Pi-hole name; DNS now off removes only the Pi-hole name.
 * (A block that is gone altogether is handled separately.) Pure.
 *
 * @param array $records service => {domain, npm_id, dns_ip}
 * @param array $configs service => staxx_expose_config() result
 * @return array[] [service, npmChoice, dnsChoice, 'domain'|'dns-off']
 */
function staxx_expose_stale_entries(array $records, array $configs): array {
  $out = [];
  foreach ($records as $svc => $rec) {
    if (!isset($configs[$svc])) continue;
    $old = (string)($rec['domain'] ?? '');
    if ($old !== '' && $old !== (string)$configs[$svc]['domain']) $out[] = [$svc, 'delete', 'delete', 'domain'];
    elseif (empty($configs[$svc]['dns']) && (string)($rec['dns_ip'] ?? '') !== '') $out[] = [$svc, 'keep', 'delete', 'dns-off'];
  }
  return $out;
}

/** The body of staxx_expose_reconcile(), run holding the stack's lock. */
function staxx_expose_reconcile_locked(string $rel, string $trigger, string $file, array &$services, string &$runErr): array {
  $fp = staxx_expose_files_fingerprint(staxx_compose_files($file));
  // Another trigger got here first and already dealt with this very file.
  if ($trigger === 'file changed outside StaXX'
      && (string)(staxx_expose_json_raw($rel)['_fingerprint'] ?? '') === $fp) return [];

  $changed = []; $failed = []; $notes = [];
  $metaErr = null;
  $meta = staxx_compose_meta($file, $metaErr);
  if (empty($meta['ok'])) {
    // Nothing is removed from a file that cannot be read: it may be half-edited.
    $first = explode("\n", trim((string)($meta['error'] ?? $metaErr ?? '')))[0];
    $failed[] = 'The compose file could not be read, so the proxy and DNS entries were left as they were'.($first !== '' ? ': '.$first : '.');
  } else {
    $configs = [];
    foreach ($meta['services'] as $svcName => $svc) {
      $c = staxx_expose_config($svc['x']);
      if ($c !== null) $configs[$svcName] = $c;
    }

    foreach (staxx_expose_json_read($rel) as $svcName => $rec) {
      if (isset($configs[$svcName])) continue;
      $domain = (string)($rec['domain'] ?? $svcName);
      $rErr = '';
      $res = staxx_expose_remove($rel, (string)$svcName, 'delete', 'delete', $rErr);
      if ($rErr !== '') { $failed[] = 'Could not remove the entries for '.$domain.': '.$rErr; continue; }
      $r = $res[$svcName] ?? [];
      $did = false; $bad = '';
      foreach (['npm' => 'proxy entry', 'dns' => 'DNS name'] as $k => $what) {
        if (!isset($r[$k])) continue;
        if (!empty($r[$k]['ok'])) $did = true;
        else $bad = 'Could not remove the '.$what.' for '.$domain.': '.(($r[$k]['error'] ?? '') !== '' ? $r[$k]['error'] : 'unknown error');
      }
      if ($bad !== '') $failed[] = $bad;
      elseif ($did) $changed[] = 'Removed the proxy entry and DNS name for '.$domain.', which the file no longer asks for.';
    }

    // A changed domain or DNS switched off leaves entries behind that the run
    // below never plans a step for, so they are taken out first.
    foreach (staxx_expose_stale_entries(staxx_expose_json_read($rel), $configs) as [$svcName, $npmChoice, $dnsChoice, $why]) {
      $rec = staxx_expose_json_read($rel)[$svcName] ?? [];
      $old = (string)($rec['domain'] ?? $svcName);
      $rErr = '';
      $res = staxx_expose_remove($rel, (string)$svcName, $npmChoice, $dnsChoice, $rErr);
      if ($rErr !== '') { $failed[] = 'Could not remove the old entries for '.$old.': '.$rErr; continue; }
      $r = $res[$svcName] ?? [];
      $bad = '';
      foreach (['npm' => 'proxy entry', 'dns' => 'DNS name'] as $k => $what) {
        if (isset($r[$k]) && empty($r[$k]['ok'])) $bad = 'Could not remove the old '.$what.' for '.$old.': '.(($r[$k]['error'] ?? '') !== '' ? $r[$k]['error'] : 'unknown error');
      }
      if ($bad !== '') { $failed[] = $bad; continue; }
      if ($r === []) continue;
      $changed[] = $why === 'domain'
        ? 'Removed the proxy entry and DNS name for '.$old.' because the domain changed to '.$configs[$svcName]['domain'].'.'
        : 'Removed the old Pi-hole DNS name '.$old.' because DNS is now off.';
    }

    if ($configs !== []) {
      $services = staxx_expose_run($rel, true, $runErr);
      if ($runErr !== '') $failed[] = $runErr;
      foreach ($services as $svcName => $r) {
        $domain = $configs[$svcName]['domain'] ?? (string)$svcName;
        if (isset($r['refusal'])) { $failed[] = $domain.': '.$r['refusal']; continue; }
        if (isset($r['waiting'])) { $notes[] = $domain.' is not running yet, so its address was not set.'; continue; }
        foreach ($r['steps'] ?? [] as $step) {
          if (empty($step['done'])) {
            $failed[] = 'Could not set up '.$domain.': '.(($step['error'] ?? '') !== '' ? $step['error'] : $step['text']);
            break;
          }
          $line = staxx_expose_step_done_line($step, $domain);
          if ($line !== '') $changed[] = $line;
        }
      }
    }
  }

  // Stored last, from what was read first: a file edited while this ran
  // differs from it, so the watch looks again.
  staxx_expose_json_write($rel, staxx_expose_json_read($rel) + ['_fingerprint' => $fp]);

  if ($changed || $failed) staxx_expose_log_append($rel, $trigger, array_merge($changed, $failed), $failed === []);
  if ($failed) {
    // Same low-level call the webhook failure message uses.
    if (!function_exists('staxx_update_notify')) require_once __DIR__.'/UpdateRun.php';
    staxx_update_notify('StaXX could not apply proxy and DNS', $rel.' ('.$trigger.'): '.$failed[0], '', '', 'warning');
  }
  return array_merge($changed, $failed, $notes);
}

/** Start a reconcile that outlives this request (a save must not wait on Nginx or Pi-hole). */
function staxx_expose_reconcile_start(string $rel, string $trigger): void {
  if (!staxx_expose_configured()) return;
  staxx_detach(staxx_php_bin().' '.escapeshellarg(STAXX_ROOT.'/scripts/expose-sync').' '
    .escapeshellarg($rel).' '.escapeshellarg($trigger), '/dev/null');
}

/**
 * The app watch's look, once a minute: start a reconcile for each stack whose
 * compose file or override differs from the fingerprint stored at its last
 * one. A stack with a record is compared by stat alone; one without is read as
 * text for an expose block, so the compose command is never run here. Returns
 * how many were started.
 */
function staxx_expose_watch(): int {
  if (!staxx_expose_configured()) return 0;
  $started = 0;
  foreach (staxx_stack_compose_map() as $rel => $file) {
    if ($file === '') continue;
    $files = staxx_compose_files($file);
    if (is_file(staxx_expose_json_path($rel))) {
      if ((string)(staxx_expose_json_raw($rel)['_fingerprint'] ?? '') === staxx_expose_files_fingerprint($files)) continue;
    } elseif (!staxx_expose_files_mention($files)) {
      continue;
    }
    staxx_expose_reconcile_start((string)$rel, 'file changed outside StaXX');
    $started++;
  }
  return $started;
}

/**
 * expose-remove: switches off, deletes or leaves alone only what
 * expose.json says StaXX made for this stack (or, with $onlyService, one
 * service of it), and only once an NPM host is re-checked to still carry
 * this service's own meta.staxx — a hand-deleted-and-recreated host with
 * the same id is no longer StaXX's to touch.
 *
 * @param string $npmChoice 'disable' | 'delete' | 'keep'
 * @param string $dnsChoice 'delete' | 'keep'
 */
function staxx_expose_remove(string $rel, string $onlyService, string $npmChoice, string $dnsChoice, string &$err): array {
  $err = '';
  if (!staxx_valid_path($rel)) { $err = 'That stack name is not valid.'; return []; }

  $records = staxx_expose_json_read($rel);
  if ($records === []) return [];
  $targets = $onlyService !== ''
    ? (isset($records[$onlyService]) ? [$onlyService => $records[$onlyService]] : [])
    : $records;
  if ($targets === []) return [];

  $needNpm = false; $needDns = false;
  foreach ($targets as $rec) {
    if (($rec['npm_id'] ?? 0) > 0 && $npmChoice !== 'keep') $needNpm = true;
    if (($rec['dns_ip'] ?? '') !== '' && $dnsChoice !== 'keep') $needDns = true;
  }

  $cfg = staxx_cfg();
  $npmUrl = trim((string)($cfg['NPM_URL'] ?? ''));
  $token  = '';
  if ($needNpm) {
    $npmErr = '';
    $token  = staxx_npm_login($npmErr);
    if ($token === '') { $err = $npmErr; return []; }
  }
  $piUrl = ''; $piHeaders = [];
  if ($needDns) {
    $piUrl = staxx_pihole_url();
    $piErr = '';
    $piHeaders = staxx_pihole_login($piErr);
    if ($piErr !== '') { $err = $piErr; return []; }
  }

  $out = [];
  // $records was already read above (before the NPM/Pi-hole logins), and
  // nothing here changes the file in between, so it stands in for a
  // second read.
  $remaining = $records;

  foreach ($targets as $svcName => $rec) {
    $entry = ['service' => $svcName];
    $keptNpm = true; $keptDns = true;

    $npmId = (int)($rec['npm_id'] ?? 0);
    if ($npmId > 0 && $npmChoice !== 'keep') {
      $keptNpm = false;
      $getErr = '';
      [, $host] = staxx_npm_call('GET', $npmUrl, $token, 'nginx/proxy-hosts/'.$npmId, null, $getErr);
      if (is_array($host) && (($host['meta']['staxx'] ?? '') === $rel.'/'.$svcName)) {
        $stepErr = '';
        $ok = $npmChoice === 'delete'
          ? staxx_npm_delete_host($npmUrl, $token, $npmId, $stepErr)
          : staxx_npm_set_enabled($npmUrl, $token, $npmId, false, $stepErr);
        $entry['npm'] = ['ok' => $ok, 'error' => $stepErr];
      } else {
        // No longer StaXX's (or already gone) — nothing to act on, but the
        // record is still dropped below since there is nothing left to track.
        $entry['npm'] = ['ok' => true, 'error' => ''];
      }
    } elseif ($npmId > 0) {
      $keptNpm = true; // 'keep' — settings stay in NPM, StaXX keeps tracking it
    }

    $dnsIp = (string)($rec['dns_ip'] ?? '');
    if ($dnsIp !== '' && $dnsChoice === 'delete') {
      $keptDns = false;
      $stepErr = '';
      $ok = staxx_pihole_delete($piUrl, $piHeaders, $dnsIp, $rec['domain'] ?? '', $stepErr);
      $entry['dns'] = ['ok' => $ok, 'error' => $stepErr];
    } elseif ($dnsIp !== '') {
      $keptDns = true; // 'keep'
    }

    if (!$keptNpm && !$keptDns) unset($remaining[$svcName]);
    else {
      if (!$keptNpm) unset($remaining[$svcName]['npm_id']);
      if (!$keptDns) unset($remaining[$svcName]['dns_ip']);
    }

    $out[$svcName] = $entry;
  }

  staxx_expose_json_write($rel, $remaining);
  if ($needDns) staxx_pihole_logout($piUrl, $piHeaders);
  return $out;
}
