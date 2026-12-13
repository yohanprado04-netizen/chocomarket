<?php
declare(strict_types=1);
/* ChocoMarket · bin/migrar.php — aplica en orden los cambios de base de datos de /migrations.
 * SOLO por consola (desde la carpeta del proyecto):
 *   php bin/migrar.php                  aplica las migraciones pendientes
 *   php bin/migrar.php --estado         muestra cuáles están aplicadas y cuáles pendientes
 *   php bin/migrar.php --baseline       marca las existentes como aplicadas SIN ejecutarlas
 *                                       (úsalo una vez en una base que ya tenías creada)
 *   php bin/migrar.php --nueva nombre   crea migrations/NNN_nombre.sql listo para editar */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Solo por consola.\n"); }
require dirname(__DIR__) . '/config.php';

$dir = dirname(__DIR__) . '/migrations';
$arg = $argv[1] ?? '';
$files = glob($dir . '/[0-9][0-9][0-9]_*.sql') ?: [];
sort($files);

if ($arg === '--nueva') {
  $slug = strtolower(trim((string)preg_replace('/[^a-z0-9]+/i', '_', implode(' ', array_slice($argv, 2))), '_'));
  if ($slug === '') { fwrite(STDERR, "Uso: php bin/migrar.php --nueva descripcion_corta\n"); exit(1); }
  $last = $files ? (int)substr(basename((string)end($files)), 0, 3) : 0;
  $name = sprintf('%03d_%s.sql', $last + 1, $slug);
  file_put_contents("$dir/$name", "-- $name\n-- Escribe aquí los cambios (CREATE TABLE, ALTER TABLE, índices...).\n-- Una migración ya aplicada NO se edita: crea otra nueva.\n\n");
  echo "Creada migrations/$name\n"; exit(0);
}

try {
  $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => true,
    PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
  ]);
} catch (Throwable $e) { fwrite(STDERR, 'No se pudo conectar a la base: ' . $e->getMessage() . "\n"); exit(1); }

$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(120) NOT NULL PRIMARY KEY,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$done = $pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
$env = defined('APP_ENV') ? APP_ENV : 'production';
echo "Base: " . DB_NAME . "  ·  entorno: $env\n";

$pending = [];
foreach ($files as $f) { $v = basename($f); if (!in_array($v, $done, true)) $pending[] = $f; }

if ($arg === '--estado') {
  foreach ($files as $f) echo (in_array(basename($f), $done, true) ? '  [aplicada]  ' : '  [pendiente] ') . basename($f) . "\n";
  if (!$files) echo "  (no hay migraciones todavía)\n";
  exit(0);
}
if ($arg === '--baseline') {
  $ins = $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)');
  foreach ($pending as $f) { $ins->execute([basename($f)]); echo "  marcada como aplicada: " . basename($f) . "\n"; }
  echo $pending ? "Listo.\n" : "Nada que marcar.\n"; exit(0);
}
if ($arg !== '') { fwrite(STDERR, "Opción desconocida: $arg\n"); exit(1); }

if (!$pending) { echo "Todo al día: no hay migraciones pendientes.\n"; exit(0); }
foreach ($pending as $f) {
  $v = basename($f);
  echo "Aplicando $v ... ";
  try {
    $st = $pdo->query((string)file_get_contents($f));
    if ($st) { do { /* recorre cada sentencia para que un error en cualquiera se detecte */ } while ($st->nextRowset()); }
  } catch (Throwable $e) {
    echo "ERROR\n" . $e->getMessage() . "\nSe detiene aquí. Corrige el archivo (o la base) y vuelve a ejecutar. Esta migración NO quedó registrada.\n";
    exit(1);
  }
  $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$v]);
  echo "ok\n";
}
echo "Listo: " . count($pending) . " migración(es) aplicada(s).\n";
