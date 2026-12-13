<?php
declare(strict_types=1);
/* ChocoMarket · lib.php — base de datos, sesión, seguridad, archivos y notificaciones. */
require_once __DIR__ . '/config.php';
date_default_timezone_set(TIMEZONE);
mb_internal_encoding('UTF-8');

/* ------------------------------------------------------------ entorno y registro de errores */
if (!defined('APP_ENV')) define('APP_ENV', 'production');          // development | staging | production
if (!defined('LOG_DIR')) define('LOG_DIR', __DIR__ . '/storage/logs');
error_reporting(E_ALL);
// Nunca se muestran errores en pantalla en la web (romperían el JSON y filtrarían rutas); solo en consola y en desarrollo.
ini_set('display_errors', (APP_ENV === 'development' && PHP_SAPI === 'cli') ? '1' : '0');
ini_set('log_errors', '1');
if (!is_dir(LOG_DIR)) @mkdir(LOG_DIR, 0750, true);
if (is_dir(LOG_DIR) && is_writable(LOG_DIR)) ini_set('error_log', LOG_DIR . '/php-errors.log');
// Con esto en true cualquiera podría leer el código de recuperación de otra cuenta: en producción no se arranca.
if (APP_ENV === 'production' && defined('DEBUG_RETURN_CODE') && DEBUG_RETURN_CODE) {
  error_log('[choco] CONFIGURACIÓN INSEGURA: DEBUG_RETURN_CODE=true en producción. Cámbialo a false en config.php.');
  http_response_code(500); header('Content-Type: application/json; charset=utf-8');
  exit(json_encode(['ok' => false, 'error' => 'Configuración del servidor incompleta'], JSON_UNESCAPED_UNICODE));
}

const ROOT = __DIR__;
const UPLOADS = ROOT . '/uploads';   // público (solo imágenes ya re-codificadas)
const STORAGE = ROOT . '/storage';   // PRIVADO (chat y verificación)
require_once __DIR__ . '/push.php';    // Web Push (se activa con generar_vapid.php)

/* ------------------------------------------------------------ respuesta JSON */
$GLOBALS['CM_NEW'] = [];   // imágenes guardadas durante esta petición; si la petición falla, se borran solas
function discard_new_files(): void {
  foreach ($GLOBALS['CM_NEW'] as [$b, $rel]) rm_file($b, $rel);
  $GLOBALS['CM_NEW'] = [];
}
function jok($data = null): never {
  $GLOBALS['CM_NEW'] = [];
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode(['ok' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
  exit;
}
function jerr(string $msg, int $code = 400): never {
  discard_new_files();
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  header('Cache-Control: no-store');
  echo json_encode(['ok' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
  exit;
}

/* ------------------------------------------------------------ base de datos */
function db(): PDO {
  static $pdo = null;
  if ($pdo) return $pdo;
  try {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");   // la base guarda UTC; PHP convierte al mostrar
  } catch (Throwable $e) {
    error_log('[choco] DB: ' . $e->getMessage());
    jerr('No se pudo conectar con la base de datos', 500);
  }
  return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function row(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function val(string $sql, array $p = []) { $r = q($sql, $p)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; }
function in_list(array $ids): string { return $ids ? implode(',', array_fill(0, count($ids), '?')) : 'NULL'; }
function now(): string { return gmdate('Y-m-d H:i:s'); }
function ms(?string $dt): int {   // fecha UTC de la base -> milisegundos (como Date.now() en JS)
  if (!$dt) return 0;
  try { $d = new DateTimeImmutable($dt, new DateTimeZone('UTC')); return $d->getTimestamp() * 1000 + (int)$d->format('v'); }
  catch (Throwable) { return 0; }
}
function in_days(int $d): ?string { return $d > 0 ? gmdate('Y-m-d H:i:s', time() + $d * 86400) : null; }

/* ------------------------------------------------------------ sesión */
function start_session(): void {
  if (session_status() === PHP_SESSION_ACTIVE) return;
  $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
  session_name('cm_sid');
  session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
  ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * 30));
  session_start();
}
/** Usuario de la sesión (fila completa) o null. Si lo bloquearon, la sesión se cierra. */
function me(): ?array {
  static $cache = false;
  if ($cache !== false) return $cache;
  start_session();
  $u = null;
  if (!empty($_SESSION['uid'])) {
    $u = row('SELECT * FROM users WHERE id = ?', [$_SESSION['uid']]);
    if ($u && $u['blocked'] && $u['role'] !== 'admin') { $_SESSION = []; $u = null; }
    if (!$u) { $_SESSION = []; }
  }
  return $cache = $u;
}
function need_user(): array { $u = me(); if (!$u) jerr('Debes iniciar sesión', 401); return $u; }
function need_admin(): array { $u = need_user(); if ($u['role'] !== 'admin') jerr('Solo administradores', 403); return $u; }
function is_admin_id(int $id): bool { return (bool)val("SELECT 1 FROM users WHERE id = ? AND role = 'admin' AND blocked = 0", [$id]); }
function login_as(int $id): void { start_session(); session_regenerate_id(true); $_SESSION['uid'] = $id; }

function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45); }

/** Limita intentos (por ejemplo, inicios de sesión). Lanza 429 si se pasa. */
function rate_check(string $key, int $max, int $minutes): void {
  q('DELETE FROM login_attempts WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
  $n = (int)val('SELECT COUNT(*) FROM login_attempts WHERE k = ? AND created_at > ?', [$key, gmdate('Y-m-d H:i:s', time() - $minutes * 60)]);
  if ($n >= $max) jerr('Demasiados intentos. Espera unos minutos e inténtalo de nuevo.', 429);
}
function rate_hit(string $key): void { q('INSERT INTO login_attempts (k) VALUES (?)', [$key]); }
function rate_clear(string $key): void { q('DELETE FROM login_attempts WHERE k = ?', [$key]); }

/* ------------------------------------------------------------ validación */
function s(array $in, string $k, int $max = 255): string { $v = $in[$k] ?? ''; return is_string($v) ? mb_substr(trim($v), 0, $max) : ''; }
function norm_email(string $e): string { return mb_strtolower(trim($e)); }
function valid_email(string $e): bool { return strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }
function valid_uname(string $u): bool { return (bool)preg_match('/^[A-Za-z0-9_.]{3,20}$/', $u); }
function digits(string $t): string { return preg_replace('/\D/', '', $t) ?? ''; }

/* ------------------------------------------------------------ archivos */
function ensure_dirs(): void {
  foreach ([UPLOADS, STORAGE] as $d) if (!is_dir($d)) @mkdir($d, 0755, true);
  if (!is_file(UPLOADS . '/.htaccess')) @file_put_contents(UPLOADS . '/.htaccess',
    "# Solo imágenes: nunca ejecutar código aquí\nOptions -Indexes -ExecCGI\nRemoveHandler .php .phtml .php3 .php5 .phar\nRemoveType .php .phtml\n<FilesMatch \"\\.(php|phtml|phar|pl|py|cgi|sh)$\">\n  Require all denied\n</FilesMatch>\n");
  if (!is_file(STORAGE . '/.htaccess')) @file_put_contents(STORAGE . '/.htaccess', "Require all denied\nDeny from all\n");
  if (!is_file(UPLOADS . '/index.html')) @file_put_contents(UPLOADS . '/index.html', '');
  if (!is_file(STORAGE . '/index.html')) @file_put_contents(STORAGE . '/index.html', '');
}
/** bucket => [carpeta base, es público] */
function bucket(string $b): array {
  return match ($b) {
    'avatar'  => [UPLOADS . '/avatar',  true],
    'listing' => [UPLOADS . '/listing', true],
    'ad'      => [UPLOADS . '/ad',      true],
    'chat'    => [STORAGE . '/chat',    false],
    'vf'      => [STORAGE . '/vf',      false],
    default   => jerr('Bucket inválido', 500),
  };
}
/** Guarda una imagen (dataURL base64). Valida que SEA una imagen, la reduce y la re-codifica (elimina cualquier carga oculta). Devuelve la ruta relativa. */
function save_image(string $dataUrl, string $bucket, string $folder = ''): string {
  ensure_dirs();
  if (!preg_match('#^data:image/(jpeg|png|webp);base64,(.+)$#s', $dataUrl, $m)) jerr('La imagen no es válida (usa JPG, PNG o WEBP)');
  $bin = base64_decode($m[2], true);
  if ($bin === false || $bin === '') jerr('La imagen está dañada');
  if (strlen($bin) > MAX_IMAGE_BYTES) jerr('La imagen es muy pesada (máx. ' . (int)(MAX_IMAGE_BYTES / 1048576) . ' MB)');
  $info = @getimagesizefromstring($bin);
  if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) jerr('El archivo no es una imagen');
  [$w, $h] = $info;
  if ($w < 1 || $h < 1 || $w * $h > 40_000_000) jerr('Dimensiones de imagen no permitidas');

  $ext = $info[2] === IMAGETYPE_PNG ? 'png' : ($info[2] === IMAGETYPE_WEBP ? 'webp' : 'jpg');
  $out = $bin;
  if (function_exists('imagecreatefromstring')) {
    $im = @imagecreatefromstring($bin);
    if (!$im) jerr('No se pudo procesar la imagen');
    $scale = min(1, MAX_IMAGE_SIDE / max($w, $h));
    if ($scale < 1) { $r = imagescale($im, (int)round($w * $scale), (int)round($h * $scale)); if ($r) { imagedestroy($im); $im = $r; } }
    $bg = imagecreatetruecolor(imagesx($im), imagesy($im));       // fondo blanco por si trae transparencia
    imagefill($bg, 0, 0, imagecolorallocate($bg, 255, 255, 255));
    imagecopy($bg, $im, 0, 0, 0, 0, imagesx($im), imagesy($im));
    ob_start(); imagejpeg($bg, null, 82); $out = (string)ob_get_clean();
    imagedestroy($im); imagedestroy($bg); $ext = 'jpg';
  }
  [$base] = bucket($bucket);
  $folder = preg_replace('/[^A-Za-z0-9_-]/', '', $folder) ?? '';
  $dir = $base . ($folder !== '' ? '/' . $folder : '');
  if (!is_dir($dir) && !@mkdir($dir, 0755, true)) jerr('No se pudo guardar el archivo', 500);
  $name = bin2hex(random_bytes(10)) . '.' . $ext;
  if (file_put_contents($dir . '/' . $name, $out) === false) jerr('No se pudo guardar el archivo', 500);
  $rel = ($folder !== '' ? $folder . '/' : '') . $name;
  $GLOBALS['CM_NEW'][] = [$bucket, $rel];
  return $rel;
}
function safe_rel(string $p): bool { return $p !== '' && strlen($p) < 200 && !str_contains($p, '..') && (bool)preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)?\.(jpg|png|webp)$#', $p); }
function rm_file(string $bucket, ?string $rel): void {
  if (!$rel || !safe_rel($rel)) return;
  [$base] = bucket($bucket);
  $f = $base . '/' . $rel;
  if (is_file($f)) @unlink($f);
}
function rm_files(string $bucket, array $rels): void { foreach ($rels as $r) rm_file($bucket, is_string($r) ? $r : null); }
function img_url(string $bucket, ?string $rel): string {
  if (!$rel) return '';
  if (preg_match('#^(https?:|data:)#', $rel)) return $rel;
  [, $public] = bucket($bucket);
  return $public ? 'uploads/' . $bucket . '/' . $rel : 'api.php?a=file&b=' . $bucket . '&p=' . rawurlencode($rel);
}
/** Si el cliente devuelve una URL (de img_url), recupera la ruta relativa. */
function rel_of(string $bucket, string $v): string {
  $pre = 'uploads/' . $bucket . '/';
  return str_starts_with($v, $pre) ? substr($v, strlen($pre)) : $v;
}
function json_arr(?string $j): array { $a = json_decode((string)$j, true); return is_array($a) ? array_values($a) : []; }

/* ------------------------------------------------------------ notificaciones y bitácora */
function notify(?int $uid, string $title, string $body = '', array $data = []): void {
  if (!$uid) return;
  q('INSERT INTO notifications (user_id, title, body, data) VALUES (?,?,?,?)', [$uid, mb_substr($title, 0, 160), mb_substr($body, 0, 140), json_encode($data, JSON_UNESCAPED_UNICODE)]);
  push_queue((int)db()->lastInsertId());   // push al terminar la petición (si está activado)
}
function notify_admins(string $title, string $body = '', array $data = []): void {
  foreach (rows("SELECT id FROM users WHERE role = 'admin' AND blocked = 0") as $a) notify((int)$a['id'], $title, $body, $data);
}
function notify_all_users(string $title, string $body, array $data = []): void {
  $from = push_enabled() ? (int)val('SELECT COALESCE(MAX(id), 0) FROM notifications') : null;
  q("INSERT INTO notifications (user_id, title, body, data) SELECT id, ?, ?, ? FROM users WHERE role <> 'admin' AND blocked = 0",
    [mb_substr($title, 0, 160), mb_substr($body, 0, 140), json_encode($data, JSON_UNESCAPED_UNICODE)]);
  if ($from !== null) push_queue(null, $from);
}
function log_act(string $kind, string $text): void {
  $u = me();
  q('INSERT INTO activity_log (actor_id, actor_name, kind, text) VALUES (?,?,?,?)', [$u ? $u['id'] : null, $u ? $u['name'] : null, $kind, mb_substr($text, 0, 300)]);
}

/* ------------------------------------------------------------ bloqueos entre usuarios */
function blocked_pair(int $a, int $b): bool {
  if (is_admin_id($a) || is_admin_id($b)) return false;     // los admins nunca quedan bloqueados
  return (bool)val('SELECT 1 FROM user_blocks WHERE (blocker_id = ? AND blocked_id = ?) OR (blocker_id = ? AND blocked_id = ?)', [$a, $b, $b, $a]);
}

/* ------------------------------------------------------------ mapeo a la forma que usa app.js */
function m_user(array $u, bool $private = false): array {
  return [
    'id' => (int)$u['id'], 'name' => $u['name'], 'uname' => $u['uname'] ?? '', 'bio' => $u['bio'] ?? '',
    'av' => $u['avatar'] ? img_url('avatar', $u['avatar']) : '', 'avPath' => $u['avatar'] ?? '',
    'mun' => $u['mun'], 'barrio' => $u['barrio'] ?? '', 'role' => $u['role'], 'blocked' => (bool)$u['blocked'],
    'vf' => $u['vf'] === 'none' ? null : $u['vf'], 'vfWhy' => $u['vf_why'] ?? '',
    'showTel' => (bool)$u['show_tel'],
    'tel' => ($private || $u['show_tel']) ? ($u['tel'] ?? '') : '',      // el teléfono solo es público si la persona lo permite
    'mail' => $private ? $u['email'] : '',
    'ob' => $private ? (bool)$u['onboarding'] : false,
    'g' => $private && empty($u['pass_hash']),   // cuenta de Google que aún no tiene contraseña propia
    'ts' => ms($u['created_at']),
  ];
}
function m_listing(array $r, array $sellers = [], array $stats = []): array {
  $photos = json_arr($r['photos']);
  $s = $sellers[$r['user_id']] ?? null;
  $st = $stats[$r['user_id']] ?? null;
  return [
    'id' => (int)$r['id'], 't' => $r['title'], 'c' => $r['category_id'], 'p' => (int)$r['price'], 'loc' => $r['barrio'], 'mun' => $r['mun'],
    'd' => $r['description'], 'o' => $s['name'] ?? '', 'uid' => (int)$r['user_id'],
    'ph' => array_map(fn($p) => img_url('listing', $p), $photos), 'phPaths' => $photos,
    's' => $r['status'], 'paused' => (bool)$r['paused'], 'sold' => (bool)$r['sold'],
    'vw' => (int)$r['view_count'], 'ch' => (int)$r['chat_count'], 'fv' => (int)$r['fav_count'], 'ts' => ms($r['created_at']),
    'seller' => $s ? ['id' => $s['id'], 'name' => $s['name'], 'uname' => $s['uname'], 'av' => $s['av'], 'vf' => $s['vf']] : null,
    'rating' => $st ? ['n' => (int)$st['n'], 'a' => (float)$st['a']] : ['n' => 0, 'a' => 0],
  ];
}
/** Agrega vendedor y promedio a una lista de anuncios con 2 consultas (no una por anuncio). */
function m_listings(array $rs): array {
  $ids = array_values(array_unique(array_map(fn($r) => (int)$r['user_id'], $rs)));
  if (!$ids) return [];
  $in = in_list($ids);
  $sellers = []; foreach (rows("SELECT * FROM users WHERE id IN ($in)", $ids) as $u) $sellers[(int)$u['id']] = m_user($u);
  $stats = [];   foreach (rows("SELECT to_user, COUNT(*) n, AVG(stars) a FROM ratings WHERE to_user IN ($in) GROUP BY to_user", $ids) as $x) $stats[(int)$x['to_user']] = $x;
  return array_map(fn($r) => m_listing($r, $sellers, $stats), $rs);
}

/* ------------------------------------------------------------ correo */
function send_mail(string $to, string $subject, string $body): bool {
  $h = "From: " . APP_NAME . " <" . MAIL_FROM . ">\r\nContent-Type: text/plain; charset=UTF-8\r\nX-Mailer: ChocoMarket";
  return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $h);
}