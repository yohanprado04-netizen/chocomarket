<?php
declare(strict_types=1);
/* ChocoMarket · api.php — punto de entrada único de la API.
 * POST api.php?a=grupo.accion   (cuerpo JSON, cabecera X-CM: 1)  ->  { ok:true, data } | { ok:false, error }
 * GET  api.php?a=file&b=chat|vf&p=ruta   (archivos privados, con permiso)
 * GET  api.php?a=ping */
define('CM_API', 1);
require __DIR__ . '/lib.php';
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

$a = (string)($_GET['a'] ?? '');

/* ---- archivos privados / públicos servidos con control de permisos ---- */
function serve_file(): never {
  $b = (string)($_GET['b'] ?? ''); $p = (string)($_GET['p'] ?? '');
  if (!in_array($b, ['chat', 'vf', 'avatar', 'listing', 'ad'], true) || !safe_rel($p)) { http_response_code(404); exit; }
  [$base, $public] = bucket($b);
  if (!$public) {
    $u = me(); if (!$u) { http_response_code(401); exit; }
    $first = explode('/', $p)[0];
    if ($b === 'vf') { if ($u['role'] !== 'admin' && (string)$u['id'] !== $first) { http_response_code(403); exit; } }
    else {   // chat: carpeta = id de la conversación; solo sus dos participantes (los admin NO leen chats ajenos)
      $ok = ctype_digit($first) && val('SELECT 1 FROM conversations WHERE id = ? AND (user_a = ? OR user_b = ?)', [(int)$first, $u['id'], $u['id']]);
      if (!$ok) { http_response_code(403); exit; }
    }
  }
  $f = $base . '/' . $p;
  if (!is_file($f)) { http_response_code(404); exit; }
  $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
  header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext]);
  header('Cache-Control: ' . ($public ? 'public, max-age=31536000, immutable' : 'private, max-age=3600'));
  header('Content-Length: ' . filesize($f));
  readfile($f); exit;
}
if ($a === 'file') serve_file();

/* ---- validación de la petición ---- */
if ($a !== 'ping') {
  if (!preg_match('/^[a-zA-Z]+\.[a-zA-Z]+$/', $a)) jerr('Acción inválida', 404);
  if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') jerr('Método no permitido', 405);
  // Anti-CSRF: un sitio ajeno no puede enviar esta cabecera personalizada sin permiso CORS (que no damos).
  if (($_SERVER['HTTP_X_CM'] ?? '') !== '1') jerr('Solicitud no autorizada', 403);
}
$raw = (string)file_get_contents('php://input');
if (strlen($raw) > 40 * 1024 * 1024) jerr('La solicitud es demasiado grande', 413);
$in = $raw !== '' ? json_decode($raw, true) : [];
if (!is_array($in)) $in = [];

require __DIR__ . '/handlers_1.php';
require __DIR__ . '/handlers_2.php';
require __DIR__ . '/handlers_3.php';

$fn = 'h_' . str_replace('.', '_', $a);
if (!function_exists($fn)) jerr('Acción no encontrada', 404);

try {
  jok($fn($in));
} catch (PDOException $e) {
  error_log('[choco] ' . $a . ' SQL: ' . $e->getMessage());
  jerr(($e->getCode() === '23000') ? 'Ese dato ya existe o está en uso' : 'Error del servidor', ($e->getCode() === '23000') ? 409 : 500);
} catch (Throwable $e) {
  error_log('[choco] ' . $a . ': ' . $e->getMessage());
  jerr('Error del servidor', 500);
}