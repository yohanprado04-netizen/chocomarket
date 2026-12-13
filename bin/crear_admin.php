<?php
declare(strict_types=1);
/* Crea (o promueve) un administrador. SOLO por consola:
 *     php bin/crear_admin.php correo@dominio.com UnaClaveSegura "Nombre del admin"
 * Si el correo ya existe, esa cuenta pasa a ser administrador (y se cambia su clave). */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo por consola.'); }
require dirname(__DIR__) . '/lib.php';

[$self, $email, $pass] = array_pad($argv, 3, '');
$name = $argv[3] ?? 'Administrador';
$email = norm_email($email);
if (!valid_email($email) || strlen($pass) < 8) { fwrite(STDERR, "Uso: php bin/crear_admin.php correo@dominio.com ClaveDeAlMenos8 \"Nombre\"\n"); exit(1); }
if (in_array(strtolower($pass), ['admin123', '12345678', 'password'], true)) { fwrite(STDERR, "Esa clave es demasiado obvia.\n"); exit(1); }

$hash = password_hash($pass, PASSWORD_DEFAULT);
$u = row('SELECT id FROM users WHERE email = ?', [$email]);
if ($u) {
  q("UPDATE users SET role = 'admin', blocked = 0, vf = 'none', pass_hash = ? WHERE id = ?", [$hash, $u['id']]);
  echo "Cuenta existente promovida a administrador: $email\n";
} else {
  $un = free_uname_cli(explode('@', $email)[0]);
  q("INSERT INTO users (email, pass_hash, name, uname, role, terms_at) VALUES (?,?,?,?, 'admin', ?)", [$email, $hash, mb_substr($name, 0, 40), $un, now()]);
  echo "Administrador creado: $email (usuario @$un)\n";
}
function free_uname_cli(string $base): string {
  $base = substr(preg_replace('/[^a-z0-9_.]/', '', strtolower($base)) ?: 'admin', 0, 16); $u = $base; $i = 0;
  while (val('SELECT 1 FROM users WHERE uname = ?', [$u])) { $i++; $u = $base . $i; }
  return $u;
}
