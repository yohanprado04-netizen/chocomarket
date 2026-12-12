<?php
declare(strict_types=1);
/* ChocoMarket · google.php — entrar con Google redirigiendo a la página de Google (OAuth 2.0 + OpenID Connect).
 *
 *   google.php                     -> lleva a la persona a accounts.google.com (selector de cuenta)
 *   google.php?code=…&state=…      -> vuelta de Google: valida, crea la cuenta o entra, y regresa a la app
 *
 * Seguridad:
 *  - "state" y "nonce" quedan en la sesión del servidor (anti-CSRF y anti-repetición) y se usan una sola vez.
 *  - PKCE (S256).
 *  - El código se canjea DESDE EL SERVIDOR con GOOGLE_CLIENT_SECRET (nunca llega al navegador).
 *  - El id_token se recibe directo de Google por HTTPS; igual se comprueban emisor, audiencia, vencimiento, nonce y correo verificado.
 *
 * config.php necesita:   const GOOGLE_CLIENT_ID = '…';   const GOOGLE_CLIENT_SECRET = '…';
 *   (opcional)           const GOOGLE_REDIRECT_URI = 'https://TU-DOMINIO/google.php';   // si no, se calcula sola
 * En Google Cloud > Credenciales > ID de cliente OAuth (Web) > "URI de redireccionamiento autorizados" agrega esa misma dirección. */
define('CM_API', 1);
require __DIR__ . '/lib.php';
require __DIR__ . '/handlers_1.php';   // solo para reutilizar free_uname()

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function g_https(): bool {
  return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}
/** Dirección a la que Google devuelve a la persona. Debe ser IDÉNTICA a la registrada en Google Cloud. */
function g_redirect_uri(): string {
  if (defined('GOOGLE_REDIRECT_URI') && GOOGLE_REDIRECT_URI !== '') return (string)GOOGLE_REDIRECT_URI;
  $host = (string)($_SERVER['HTTP_HOST'] ?? '');
  if (!preg_match('/^[A-Za-z0-9.\-]+(:\d{1,5})?$/', $host)) $host = 'localhost';
  return (g_https() ? 'https' : 'http') . '://' . $host . (string)($_SERVER['SCRIPT_NAME'] ?? '/google.php');
}
/** Vuelve a la app (carpeta de este archivo). Con $err, la app muestra el aviso correspondiente. */
function g_back(string $err = ''): never {
  $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
  header('Location: ' . $dir . ($err !== '' ? '?gerr=' . rawurlencode($err) : ''));
  exit;
}
function g_get(string $k): string { $v = $_GET[$k] ?? ''; return is_string($v) ? $v : ''; }
function g_b64url(string $bin): string { return rtrim(strtr(base64_encode($bin), '+/', '-_'), '='); }

/** POST de formulario a Google; devuelve el JSON o null si no hubo respuesta. */
function g_post(string $url, array $data): ?array {
  $body = http_build_query($data, '', '&');
  $res = false;
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
      CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
      CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
    ]);
    $res = curl_exec($ch);
    if ($res === false) error_log('[choco] google curl: ' . curl_error($ch));
  } else {
    $ctx = stream_context_create(['http' => [
      'method' => 'POST', 'content' => $body, 'timeout' => 10, 'ignore_errors' => true,
      'header' => "Content-Type: application/x-www-form-urlencoded\r\nAccept: application/json\r\n",
    ]]);
    $res = @file_get_contents($url, false, $ctx);
    if ($res === false) error_log('[choco] google: no se pudo conectar con ' . $url);
  }
  $j = is_string($res) ? json_decode($res, true) : null;
  return is_array($j) ? $j : null;
}
/** Contenido (claims) de un id_token. La firma no se revisa porque el token llegó directo de Google por HTTPS. */
function g_jwt_claims(string $jwt): ?array {
  $p = explode('.', $jwt);
  if (count($p) !== 3) return null;
  $j = base64_decode(strtr($p[1], '-_', '+/') . str_repeat('=', (4 - strlen($p[1]) % 4) % 4), true);
  $a = $j !== false ? json_decode($j, true) : null;
  return is_array($a) ? $a : null;
}

$cid = (string)GOOGLE_CLIENT_ID;
$secret = defined('GOOGLE_CLIENT_SECRET') ? (string)GOOGLE_CLIENT_SECRET : '';
if ($cid === '' || $secret === '') g_back('off');
start_session();

/* ======================================================== VUELTA DE GOOGLE */
if (g_get('code') !== '' || g_get('error') !== '') {
  $g = $_SESSION['g'] ?? null;
  unset($_SESSION['g']);                                           // de un solo uso
  if (g_get('error') !== '') g_back(g_get('error') === 'access_denied' ? 'cancel' : 'verify');
  if (!is_array($g) || (time() - (int)($g['t'] ?? 0)) > 600 || !hash_equals((string)($g['state'] ?? ''), g_get('state'))) g_back('state');

  $t = g_post('https://oauth2.googleapis.com/token', [
    'code' => g_get('code'), 'client_id' => $cid, 'client_secret' => $secret, 'redirect_uri' => g_redirect_uri(),
    'grant_type' => 'authorization_code', 'code_verifier' => (string)$g['verifier'],
  ]);
  if ($t === null) g_back('net');
  if (empty($t['id_token'])) { error_log('[choco] google token: ' . ($t['error'] ?? '?') . ' ' . ($t['error_description'] ?? '')); g_back('verify'); }

  $c = g_jwt_claims((string)$t['id_token']);
  if (!$c
      || ($c['aud'] ?? '') !== $cid
      || !in_array($c['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
      || (int)($c['exp'] ?? 0) < time()
      || !hash_equals((string)$g['nonce'], (string)($c['nonce'] ?? ''))
      || !in_array($c['email_verified'] ?? false, [true, 'true'], true)
      || empty($c['sub']) || empty($c['email'])) g_back('verify');

  $sub = (string)$c['sub']; $email = norm_email((string)$c['email']);
  $u = row('SELECT * FROM users WHERE google_sub = ?', [$sub]) ?: row('SELECT * FROM users WHERE email = ?', [$email]);
  if ($u) {
    if ($u['google_sub'] && $u['google_sub'] !== $sub) g_back('verify');   // ese correo ya está unido a OTRA cuenta de Google
    if ($u['blocked'] && $u['role'] !== 'admin') g_back('blocked');
    if (!$u['google_sub']) q('UPDATE users SET google_sub = ? WHERE id = ?', [$sub, $u['id']]);
  } else {
    q("INSERT INTO users (email, google_sub, name, uname, provider, onboarding, terms_at) VALUES (?,?,?,?, 'google', 1, ?)",
      [$email, $sub, mb_substr((string)($c['name'] ?? explode('@', $email)[0]), 0, 40), free_uname(explode('@', $email)[0]), now()]);
    $u = row('SELECT * FROM users WHERE id = ?', [(int)db()->lastInsertId()]);
  }
  login_as((int)$u['id']);
  g_back();                                                        // la app arranca ya con la sesión abierta
}

/* ======================================================== IDA A GOOGLE */
$verifier = g_b64url(random_bytes(48));
$_SESSION['g'] = ['state' => bin2hex(random_bytes(16)), 'nonce' => bin2hex(random_bytes(16)), 'verifier' => $verifier, 't' => time()];
header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
  'client_id' => $cid, 'redirect_uri' => g_redirect_uri(), 'response_type' => 'code', 'scope' => 'openid email profile',
  'state' => $_SESSION['g']['state'], 'nonce' => $_SESSION['g']['nonce'],
  'code_challenge' => g_b64url(hash('sha256', $verifier, true)), 'code_challenge_method' => 'S256',
  'prompt' => 'select_account', 'hl' => 'es',
], '', '&', PHP_QUERY_RFC3986));
exit;
