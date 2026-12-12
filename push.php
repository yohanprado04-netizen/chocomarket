<?php
declare(strict_types=1);
/* ChocoMarket · push.php — Web Push en PHP puro, sin Composer.
 *   RFC 8030 (envío) · RFC 8292 (VAPID) · RFC 8291 (cifrado aes128gcm). Requiere la extensión openssl.
 * Se carga desde lib.php. Si falta storage/vapid_private.pem, el push queda apagado y todo lo demás sigue igual
 * (la app consulta las notificaciones cada pocos segundos). Para activarlo: php generar_vapid.php */
if (!defined('ROOT')) { http_response_code(403); exit; }

const VAPID_KEY_FILE = STORAGE . '/vapid_private.pem';
const PUSH_MAX_SUBS_PER_USER = 10;

function b64u(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), false); }

/* ------------------------------------------------------------ llaves VAPID */
function vapid_pem(): ?string {
  static $pem = false;
  if ($pem === false) $pem = is_file(VAPID_KEY_FILE) ? (string)@file_get_contents(VAPID_KEY_FILE) : '';
  return $pem !== '' ? $pem : null;
}
/** Llave pública (base64url, 65 bytes) que la app necesita para suscribirse. '' si el push está apagado. */
function vapid_public(): string {
  static $pub = null;
  if ($pub !== null) return $pub;
  $pub = '';
  $pem = vapid_pem();
  if ($pem && function_exists('openssl_pkey_get_private') && ($k = @openssl_pkey_get_private($pem))) {
    $d = openssl_pkey_get_details($k);
    if (!empty($d['ec']['x']) && !empty($d['ec']['y']))
      $pub = b64u("\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT));
  }
  return $pub;
}
function push_enabled(): bool { return vapid_public() !== ''; }
function vapid_subject(): string { return defined('VAPID_SUBJECT') ? (string)VAPID_SUBJECT : 'mailto:' . MAIL_FROM; }

/* ------------------------------------------------------------ validación (evita que el servidor llame a direcciones internas) */
function push_endpoint_ok(string $ep): bool {
  if (strlen($ep) > 600) return false;
  $u = parse_url($ep);
  if (!$u || ($u['scheme'] ?? '') !== 'https' || empty($u['host']) || isset($u['user']) || isset($u['pass'])) return false;
  if (isset($u['port']) && (int)$u['port'] !== 443) return false;
  $h = strtolower($u['host']);
  if (filter_var($h, FILTER_VALIDATE_IP)) return false;
  foreach (['fcm.googleapis.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'] as $d)
    if ($h === $d || str_ends_with($h, '.' . $d)) return true;
  return false;
}
function push_keys_ok(array $sub): bool {
  $k = $sub['keys'] ?? null;
  if (!is_array($k) || !is_string($k['p256dh'] ?? null) || !is_string($k['auth'] ?? null)) return false;
  $p = b64ud($k['p256dh']);
  return strlen($p) === 65 && $p[0] === "\x04" && strlen(b64ud($k['auth'])) === 16;
}

/* ------------------------------------------------------------ cifrado y firma */
function push_der_to_raw(string $der): string {
  $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
  $rl = ord($der[$o + 1]); $r = substr($der, $o + 2, $rl); $o += 2 + $rl;
  $sl = ord($der[$o + 1]); $s = substr($der, $o + 2, $sl);
  $f = fn(string $x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
  return $f($r) . $f($s);
}
function push_jwt(string $aud): ?string {
  $pem = vapid_pem(); if (!$pem) return null;
  $in = b64u('{"typ":"JWT","alg":"ES256"}') . '.' . b64u(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => vapid_subject()], JSON_UNESCAPED_SLASHES));
  if (!openssl_sign($in, $der, $pem, OPENSSL_ALGO_SHA256)) return null;
  return $in . '.' . b64u(push_der_to_raw($der));
}
/** Cifra el mensaje para un navegador (RFC 8291, aes128gcm, un solo registro). $t = [key, salt] solo para pruebas. */
function push_encrypt(string $payload, string $p256dh, string $auth, ?array $t = null): ?string {
  $uaPub = b64ud($p256dh); $authS = b64ud($auth);
  if (strlen($uaPub) !== 65 || $uaPub[0] !== "\x04" || strlen($authS) !== 16 || strlen($payload) > 3900) return null;
  $eph = $t['key'] ?? openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
  if (!$eph) return null;
  $d = openssl_pkey_get_details($eph)['ec'];
  $asPub = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
  $spki = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $uaPub;
  $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n");
  if (!$peer) return null;
  $ecdh = openssl_pkey_derive($peer, $eph, 32);
  if ($ecdh === false || strlen($ecdh) !== 32) return null;
  $salt = $t['salt'] ?? random_bytes(16);
  $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPub . $asPub, $authS);
  $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
  $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
  $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
  if ($ct === false) return null;
  return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}

/* ------------------------------------------------------------ envío */
/** Envía varias peticiones HTTPS y devuelve el código de cada una (0 = sin respuesta). Gancho de pruebas: $GLOBALS['CM_PUSH_HTTP']. */
function push_post_all(array $reqs): array {
  if (isset($GLOBALS['CM_PUSH_HTTP'])) return ($GLOBALS['CM_PUSH_HTTP'])($reqs);
  $out = [];
  if (function_exists('curl_multi_init')) {
    foreach (array_chunk($reqs, 20, true) as $chunk) {
      $mh = curl_multi_init(); $hs = [];
      foreach ($chunk as $i => $r) {
        $ch = curl_init($r['url']);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $r['body'], CURLOPT_HTTPHEADER => $r['headers'], CURLOPT_RETURNTRANSFER => true,
          CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS]);
        curl_multi_add_handle($mh, $ch); $hs[$i] = $ch;
      }
      do { $st = curl_multi_exec($mh, $run); if ($run) curl_multi_select($mh, 1.0); } while ($run && $st === CURLM_OK);
      foreach ($hs as $i => $ch) { $out[$i] = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_multi_remove_handle($mh, $ch); curl_close($ch); }
      curl_multi_close($mh);
    }
    return $out;
  }
  foreach ($reqs as $i => $r) {   // sin curl: uno por uno
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $r['headers']), 'content' => $r['body'], 'timeout' => 8, 'ignore_errors' => true, 'follow_location' => 0]]);
    @file_get_contents($r['url'], false, $ctx);
    $out[$i] = isset($http_response_header[0]) && preg_match('~ (\d{3})~', $http_response_header[0], $m) ? (int)$m[1] : 0;
  }
  return $out;
}

/* ------------------------------------------------------------ cola: se envía DESPUÉS de responder a la app */
$GLOBALS['CM_PUSH'] = [];
/** Marca notificaciones para enviarlas por push al terminar la petición (ids sueltos, o todas las posteriores a 'after'). */
function push_queue(?int $id = null, ?int $after = null): void {
  if (!push_enabled()) return;
  if (!$GLOBALS['CM_PUSH']) register_shutdown_function('push_flush');
  $GLOBALS['CM_PUSH'][] = ['id' => $id, 'after' => $after];
}
function push_flush(): void {
  $jobs = $GLOBALS['CM_PUSH']; $GLOBALS['CM_PUSH'] = [];
  if (!$jobs) return;
  if (session_status() === PHP_SESSION_ACTIVE) session_write_close();   // no bloquear las peticiones siguientes de la misma persona
  ignore_user_abort(true); @set_time_limit(120);
  if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
  elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
  try { push_deliver($jobs); } catch (Throwable $e) { error_log('[choco] push: ' . $e->getMessage()); }
}
/** Reclama cada notificación (delivered=1) antes de enviarla, para que nadie la envíe dos veces; si no llegó a ningún dispositivo la devuelve a pendiente. */
function push_deliver(array $jobs): void {
  $ids = []; $where = []; $p = [];
  foreach ($jobs as $j) { if ($j['id']) $ids[] = (int)$j['id']; if ($j['after'] !== null) { $where[] = 'n.id > ?'; $p[] = (int)$j['after']; } }
  if ($ids) { $where[] = 'n.id IN (' . in_list($ids) . ')'; $p = array_merge($p, $ids); }
  if (!$where) return;
  $rs = rows('SELECT n.id, n.user_id, n.title, n.body, n.data, n.created_at, s.id AS sid, s.subscription
              FROM notifications n JOIN push_subscriptions s ON s.user_id = n.user_id
              WHERE n.delivered = 0 AND (' . implode(' OR ', $where) . ') ORDER BY n.id LIMIT 5000', $p);
  if (!$rs) return;
  $claim = db()->prepare('UPDATE notifications SET delivered = 1 WHERE id = ? AND delivered = 0');
  $claimed = []; $pub = vapid_public(); $reqs = []; $meta = [];
  foreach ($rs as $r) {
    $nid = (int)$r['id'];
    if (!isset($claimed[$nid])) { $claim->execute([$nid]); $claimed[$nid] = $claim->rowCount() > 0; }
    if (!$claimed[$nid]) continue;
    $sub = json_decode((string)$r['subscription'], true);
    if (!is_array($sub) || !push_endpoint_ok((string)($sub['endpoint'] ?? '')) || !push_keys_ok($sub)) { q('DELETE FROM push_subscriptions WHERE id = ?', [$r['sid']]); continue; }
    $data = json_decode((string)($r['data'] ?? ''), true); if (!is_array($data)) $data = [];
    $data['to'] = (string)$r['user_id'];
    $body = push_encrypt((string)json_encode(['id' => $nid, 'title' => $r['title'], 'body' => (string)$r['body'], 'ts' => ms($r['created_at']), 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                         $sub['keys']['p256dh'], $sub['keys']['auth']);
    if ($body === null) continue;
    $u = parse_url($sub['endpoint']); $aud = $u['scheme'] . '://' . $u['host'];
    $jwt = push_jwt($aud); if ($jwt === null) continue;
    $i = count($reqs);
    $reqs[$i] = ['url' => $sub['endpoint'], 'body' => $body, 'headers' => ['Authorization: vapid t=' . $jwt . ', k=' . $pub, 'Content-Encoding: aes128gcm',
                 'Content-Type: application/octet-stream', 'TTL: 86400', 'Urgency: normal']];
    $meta[$i] = [$nid, (int)$r['sid']];
  }
  $ok = [];   // nid => llegó a algún dispositivo
  if ($reqs) {
    foreach (push_post_all($reqs) as $i => $code) {
      [$nid, $sid] = $meta[$i];
      if ($code >= 200 && $code < 300) $ok[$nid] = true;
      elseif ($code === 404 || $code === 410) q('DELETE FROM push_subscriptions WHERE id = ?', [$sid]);   // el navegador ya no existe
    }
  }
  $back = array_keys(array_filter($claimed, fn($c, $nid) => $c && empty($ok[$nid]), ARRAY_FILTER_USE_BOTH));
  if ($back) q('UPDATE notifications SET delivered = 0 WHERE id IN (' . in_list($back) . ')', $back);   // sin push: la app la recoge al consultar
}
