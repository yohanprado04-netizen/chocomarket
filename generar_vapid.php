<?php
declare(strict_types=1);
/* Crea la llave privada VAPID del servidor (una sola vez) para activar las notificaciones push con la app cerrada.
 *   Por consola:   php generar_vapid.php
 *   Sin terminal:  ábrelo una vez en el navegador (solo mientras ALLOW_TEST_PAGE = true en config.php) y bórralo después.
 * Si ya existe storage/vapid_private.pem NO lo sobrescribe (cambiarla invalida todas las suscripciones). */
require __DIR__ . '/lib.php';
$cli = PHP_SAPI === 'cli';
if (!$cli && !ALLOW_TEST_PAGE) { http_response_code(403); exit('Solo por consola.'); }
if (!$cli) header('Content-Type: text/plain; charset=utf-8');
if (!extension_loaded('openssl')) exit("Falta la extensión openssl de PHP.\n");
if (!is_dir(STORAGE)) @mkdir(STORAGE, 0755, true);
if (is_file(VAPID_KEY_FILE)) exit("Ya existe una llave VAPID; no se cambia.\nLlave pública: " . vapid_public() . "\n");
$k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
if (!$k || !openssl_pkey_export($k, $pem)) exit("No se pudo generar la llave (revisa openssl en tu hosting).\n");
if (@file_put_contents(VAPID_KEY_FILE, $pem) === false) exit("No se pudo escribir " . VAPID_KEY_FILE . " (permisos de la carpeta storage).\n");
@chmod(VAPID_KEY_FILE, 0600);
echo "Listo. Notificaciones push activadas.\nLlave pública: " . vapid_public() . "\n";
echo defined('VAPID_SUBJECT') ? '' : "\nRecomendado: agrega en config.php\n    const VAPID_SUBJECT = 'mailto:tu-correo@tudominio.com';\n";
