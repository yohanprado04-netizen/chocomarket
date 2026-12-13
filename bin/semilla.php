<?php
declare(strict_types=1);
/* ChocoMarket · bin/semilla.php — datos de prueba con volumen (para ensayar rendimiento y la interfaz).
 * SOLO por consola y NUNCA en producción (se niega si APP_ENV es 'production' o no está definido).
 *   php bin/semilla.php                                   200 usuarios, 2000 anuncios, 500 chats, 5000 mensajes
 *   php bin/semilla.php --usuarios=1000 --anuncios=10000 --conversaciones=3000 --mensajes=100000
 *   php bin/semilla.php --con-admin                       además crea semilla+admin@choco.test (administrador)
 *   php bin/semilla.php --clave=MiClave123                contraseña de las cuentas (si no, se genera una y se muestra)
 *   php bin/semilla.php --borrar                          elimina todo lo creado por este script
 * Todas las cuentas son semilla+N@choco.test (los anuncios, chats y mensajes se borran con ellas). */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("Solo por consola.\n"); }
require dirname(__DIR__) . '/config.php';
$env = defined('APP_ENV') ? APP_ENV : 'production';
if ($env === 'production') {
  fwrite(STDERR, "Rechazado: este script no corre en producción. En config.php pon APP_ENV = 'development' o 'staging'.\n"); exit(1);
}
$o = getopt('', ['usuarios::', 'anuncios::', 'conversaciones::', 'mensajes::', 'clave::', 'borrar', 'con-admin']);
$num = fn(string $k, int $def, int $max): int => max(0, min($max, isset($o[$k]) ? (int)$o[$k] : $def));
$nU = $num('usuarios', 200, 100000); $nL = $num('anuncios', 2000, 1000000);
$nC = $num('conversaciones', 500, 500000); $nM = $num('mensajes', 5000, 5000000);

$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec("SET time_zone = '+00:00'");
echo "Base: " . DB_NAME . "  ·  entorno: $env\n";
const LIKE_SEED = 'semilla+%@choco.test';

if (isset($o['borrar'])) {
  $n = $pdo->prepare('DELETE FROM users WHERE email LIKE ?'); $n->execute([LIKE_SEED]);
  echo "Cuentas de semilla eliminadas: " . $n->rowCount() . " (con sus anuncios, chats y mensajes).\n"; exit(0);
}

$t0 = microtime(true);
$clave = isset($o['clave']) && $o['clave'] !== false && $o['clave'] !== '' ? (string)$o['clave'] : bin2hex(random_bytes(5));
$hash = password_hash($clave, PASSWORD_DEFAULT);
$muns = $pdo->query('SELECT name FROM municipalities')->fetchAll(PDO::FETCH_COLUMN);
$cats = $pdo->query('SELECT id FROM categories WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN);
if (!$muns || !$cats) { fwrite(STDERR, "Faltan municipios o categorías: importa primero database.sql.\n"); exit(1); }
$pick = fn(array $a) => $a[array_rand($a)];
$ago = fn(int $maxSec) => gmdate('Y-m-d H:i:s', time() - random_int(0, $maxSec));
$bulk = function (string $table, array $cols, array $rows) use ($pdo): void {
  foreach (array_chunk($rows, 400) as $chunk) {
    $ph = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
    $st = $pdo->prepare("INSERT INTO $table (" . implode(',', $cols) . ') VALUES ' . implode(',', array_fill(0, count($chunk), $ph)));
    $st->execute(array_merge(...array_map('array_values', $chunk)));
  }
};

// ---- usuarios
$start = (int)$pdo->query("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(SUBSTRING_INDEX(email,'+',-1),'@',1) AS UNSIGNED)),0) FROM users WHERE email LIKE '" . LIKE_SEED . "'")->fetchColumn();
$rows = [];
for ($i = 1; $i <= $nU; $i++) {
  $k = $start + $i;
  $rows[] = [$mail = "semilla+$k@choco.test", $hash, "Usuario $k", "seed_$k", $pick($muns), random_int(1, 100) <= 15 ? 'ok' : 'none', gmdate('Y-m-d H:i:s'), 1, $ago(120 * 86400)];
}
if ($rows) $bulk('users', ['email', 'pass_hash', 'name', 'uname', 'mun', 'vf', 'terms_at', 'onboarding', 'created_at'], $rows);
if (isset($o['con-admin'])) {
  $pdo->prepare("INSERT IGNORE INTO users (email, pass_hash, name, uname, role, terms_at, onboarding) VALUES ('semilla+admin@choco.test', ?, 'Admin Semilla', 'seed_admin', 'admin', UTC_TIMESTAMP(), 1)")->execute([$hash]);
}
$uids = array_map('intval', $pdo->query("SELECT id FROM users WHERE role = 'user' AND email LIKE '" . LIKE_SEED . "'")->fetchAll(PDO::FETCH_COLUMN));
if (!$uids) { fwrite(STDERR, "No hay usuarios de semilla; usa --usuarios=N.\n"); exit(1); }
echo "Usuarios nuevos: $nU\n";

// ---- anuncios
$productos = ['arr' => ['Casa en arriendo', 'Apartamento amoblado', 'Habitación con baño'], 'prop' => ['Casa en venta', 'Lote con escritura', 'Local comercial'],
  'sol' => ['Solar de 10x20', 'Terreno cerca al río', 'Lote esquinero'], 'veh' => ['Moto 150cc', 'Bicicleta de ruta', 'Camioneta modelo 2015'],
  'ele' => ['Nevera 300 L', 'Televisor 43 pulgadas', 'Lavadora automática'], 'cel' => ['Celular 128 GB', 'Celular reacondicionado', 'Audífonos inalámbricos'],
  'rop' => ['Vestido de fiesta', 'Zapatos deportivos', 'Uniforme escolar'], 'emp' => ['Se necesita mesero', 'Auxiliar de bodega', 'Cocinera con experiencia'],
  'srv' => ['Plomería a domicilio', 'Clases de refuerzo', 'Fletes y mudanzas']];
$barrios = ['Centro', 'Cristo Rey', 'Kennedy', 'La Yesca', 'Niño Jesús', 'El Reposo', 'San Vicente', 'Medrano', 'Pandó', 'Barrio Nuevo'];
$maxL = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM listings')->fetchColumn();
$rows = [];
for ($i = 0; $i < $nL; $i++) {
  $c = $pick($cats); $t = $pick($productos[$c] ?? ['Artículo en venta']); $b = $pick($barrios); $r = random_int(1, 100);
  $rows[] = [$pick($uids), $c, "$t · $b", random_int(0, 5) === 0 ? 0 : random_int(20, 5000) * 1000, $b, $pick($muns),
    "$t en buen estado, en $b. Mensaje de prueba generado automáticamente para ensayar la búsqueda y el rendimiento.", '[]',
    $r <= 80 ? 'ok' : ($r <= 92 ? 'pend' : 'rej'), $ago(90 * 86400)];
}
if ($rows) $bulk('listings', ['user_id', 'category_id', 'title', 'price', 'barrio', 'mun', 'description', 'photos', 'status', 'created_at'], $rows);
echo "Anuncios nuevos: $nL\n";

// ---- conversaciones y mensajes
$maxC = (int)$pdo->query('SELECT COALESCE(MAX(id),0) FROM conversations')->fetchColumn();
$ls = $pdo->query("SELECT id, user_id FROM listings WHERE id > $maxL AND status = 'ok'")->fetchAll();
$convs = [];
if ($ls && count($uids) > 1) {
  $ins = $pdo->prepare('INSERT IGNORE INTO conversations (pair_key, listing_id, user_a, user_b, created_at) VALUES (?,?,?,?,?)');
  for ($i = 0; $i < $nC; $i++) {
    $l = $pick($ls); $seller = (int)$l['user_id'];
    do { $buyer = $pick($uids); } while ($buyer === $seller);
    $when = $ago(60 * 86400);
    $ins->execute([$l['id'] . '-' . min($buyer, $seller) . '-' . max($buyer, $seller), $l['id'], $buyer, $seller, $when]);
    if ($ins->rowCount() === 1) $convs[(int)$pdo->lastInsertId()] = [$buyer, $seller, strtotime($when . ' UTC')];
  }
}
echo "Conversaciones nuevas: " . count($convs) . "\n";
$frases = ['Hola, ¿sigue disponible?', 'Sí, claro. ¿Te interesa?', '¿Cuál es el último precio?', 'Te lo dejo en un poco menos si vienes hoy.', '¿Dónde nos podemos ver?',
  'En el parque principal, en un lugar público.', 'Perfecto, voy en una hora.', '¿Me puedes enviar más fotos?', 'Ahora mismo te las mando.', 'Gracias, quedo atento.', 'Listo, ya lo reservé.'];
$sent = 0;
if ($convs && $nM) {
  $ids = array_keys($convs); $rows = [];
  for ($i = 0; $i < $nM; $i++) {
    $cid = $pick($ids); $convs[$cid][2] += random_int(5, 900); [$a, $b, $ts] = $convs[$cid];
    $rows[] = [$cid, random_int(0, 1) ? $a : $b, $pick($frases), gmdate('Y-m-d H:i:s', min($ts, time())) . '.' . sprintf('%03d', random_int(0, 999))];
    if (count($rows) >= 4000) { $bulk('messages', ['conversation_id', 'sender_id', 'body', 'created_at'], $rows); $sent += count($rows); $rows = []; }
  }
  if ($rows) { $bulk('messages', ['conversation_id', 'sender_id', 'body', 'created_at'], $rows); $sent += count($rows); }
  $pdo->exec("UPDATE conversations c JOIN (SELECT conversation_id, MAX(created_at) m FROM messages GROUP BY conversation_id) x ON x.conversation_id = c.id SET c.last_message_at = x.m WHERE c.id > $maxC");
}
echo "Mensajes nuevos: $sent\n";
printf("Listo en %.1f s.\n\nCuentas de prueba:\n  semilla+%d@choco.test ... semilla+%d@choco.test   (usuarios nuevos, contraseña: %s)\n", microtime(true) - $t0, $start + 1, $start + $nU, $clave);
if (isset($o['con-admin'])) echo "  semilla+admin@choco.test   (administrador, misma contraseña)\n";
echo "Para borrarlo todo:  php bin/semilla.php --borrar\n";
