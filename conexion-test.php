<?php
declare(strict_types=1);
/* Diagnóstico de instalación. Ábrelo en el navegador: https://tudominio.com/conexion-test.php
 * BÓRRALO (o pon ALLOW_TEST_PAGE = false en config.php) cuando todo esté en verde. */
require_once __DIR__ . '/config.php';
if (!ALLOW_TEST_PAGE) { http_response_code(404); exit; }
header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');

$checks = [];
$add = function (string $t, bool $ok, string $hint = '', bool $warn = false) use (&$checks) { $checks[] = [$ok ? 'ok' : ($warn ? 'warn' : 'no'), $t, $hint]; };

$add('PHP ' . PHP_VERSION, version_compare(PHP_VERSION, '8.1.0', '>='), 'Se necesita PHP 8.1 o superior (cPanel > "Seleccionar versión de PHP").');
foreach (['pdo_mysql' => 'Conexión a MySQL', 'mbstring' => 'Textos con tildes', 'json' => 'JSON', 'fileinfo' => 'Tipos de archivo'] as $e => $d)
  $add("Extensión $e ($d)", extension_loaded($e), 'Actívala en "Seleccionar versión de PHP > Extensiones".');
$add('Extensión gd (reduce y limpia las fotos)', extension_loaded('gd'), 'Muy recomendada: sin ella las fotos se guardan sin re-codificar.', true);
$add('Extensión curl/allow_url_fopen (solo para entrar con Google)', extension_loaded('curl') || ini_get('allow_url_fopen'), 'Solo si activas Google.', true);

$pdo = null;
try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $add('Conexión a la base de datos "' . DB_NAME . '"', true);
} catch (Throwable $e) {
  $add('Conexión a la base de datos', false, 'Revisa DB_HOST, DB_NAME, DB_USER y DB_PASS en config.php. (' . preg_replace('/\s+/', ' ', substr($e->getMessage(), 0, 120)) . ')');
}
if ($pdo) {
  $need = ['users','listings','categories','municipalities','conversations','messages','ratings','reports','notifications','metrics','verification_requests'];
  $have = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
  $miss = array_diff($need, $have);
  $add('Tablas creadas (' . count($have) . ')', !$miss, $miss ? 'Faltan: ' . implode(', ', $miss) . '. Importa database.sql en phpMyAdmin.' : '');
  if (!$miss) {
    $c = (int)$pdo->query('SELECT COUNT(*) FROM categories')->fetchColumn(); $m = (int)$pdo->query('SELECT COUNT(*) FROM municipalities')->fetchColumn();
    $add("Categorías: $c · Municipios: $m", $c >= 8 && $m >= 30, 'Faltan datos iniciales: vuelve a importar database.sql.');
    $a = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
    $add("Administradores: $a", $a >= 1, 'Crea el primero por consola:  php bin/crear_admin.php correo clave "Nombre"', true);
    $adm = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE email LIKE 'admin@%' AND role = 'admin'")->fetchColumn();
  }
}
foreach (['uploads' => 'uploads (fotos públicas)', 'storage' => 'storage (chat y verificación, privado)'] as $d => $label) {
  $p = __DIR__ . '/' . $d; if (!is_dir($p)) @mkdir($p, 0755, true);
  $add("Carpeta $label escribible", is_dir($p) && is_writable($p), "Dale permiso de escritura (755 o 775) a la carpeta $d.");
}
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
$add('Conexión segura (HTTPS)', $https, 'Activa el SSL gratuito en cPanel. Sin HTTPS no se puede instalar la app ni usar notificaciones.', true);
$add('DEBUG_RETURN_CODE desactivado', !DEBUG_RETURN_CODE, 'Ponlo en false en config.php.');
$add('post_max_size ≥ 32M (4 fotos por anuncio)', (int)ini_get('post_max_size') >= 32 || str_ends_with(strtoupper((string)ini_get('post_max_size')), 'G'), 'Sube post_max_size en php.ini / "Seleccionar versión de PHP > Opciones".', true);

// ¿Se puede leer config.php desde la web? (no debería)
$self = ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/'), '/\\') . '/config.php';
$body = @file_get_contents($self, false, stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]));
if ($body !== false) $add('config.php protegido contra lectura web', !str_contains((string)$body, 'DB_PASS'), '¡PELIGRO! Tu clave de MySQL es visible. Revisa que el .htaccess esté subido.');

$bad = count(array_filter($checks, fn($c) => $c[0] === 'no'));
?><!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">
<title>ChocoMarket · Diagnóstico</title>
<style>body{font-family:system-ui,sans-serif;background:#0a0a0a;color:#eee;max-width:680px;margin:28px auto;padding:0 16px}h1{font-size:22px}h1 b{color:#4ade80}
.r{display:flex;gap:10px;padding:10px 12px;border:1px solid #262626;border-radius:10px;margin:7px 0;background:#111}.i{width:22px;flex:none;font-weight:700}
.ok .i{color:#4ade80}.no .i{color:#f87171}.warn .i{color:#fbbf24}small{display:block;color:#9ca3af;margin-top:3px;line-height:1.4}
.s{padding:12px;border-radius:10px;margin:14px 0;font-weight:600}.g{background:#052e16;color:#4ade80}.b{background:#450a0a;color:#fca5a5}</style></head><body>
<h1>Choco<b>Market</b> · Diagnóstico de instalación</h1>
<div class="s <?= $bad ? 'b' : 'g' ?>"><?= $bad ? "Hay $bad problema(s) por resolver." : 'Todo en orden. Ya puedes borrar este archivo.' ?></div>
<?php foreach ($checks as [$st, $t, $h]): ?>
<div class="r <?= $st ?>"><span class="i"><?= ['ok' => '✓', 'no' => '✗', 'warn' => '!'][$st] ?></span><div><?= htmlspecialchars($t) ?><?php if ($st !== 'ok' && $h): ?><small><?= htmlspecialchars($h) ?></small><?php endif; ?></div></div>
<?php endforeach; ?>
<p><small>Por seguridad, borra <code>conexion-test.php</code> del servidor cuando termines.</small></p>
</body></html>
