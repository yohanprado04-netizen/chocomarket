<?php
declare(strict_types=1);
/* Limpieza diaria. SOLO por consola. En cPanel > "Tareas Cron" (una vez al día):
 *     /usr/local/bin/php /home/TU_USUARIO/public_html/bin/cron_limpieza.php
 *
 *  - Verificaciones pendientes por más de 7 días: se rechazan y SE BORRAN las fotos de la cédula.
 *  - Códigos de recuperación vencidos, intentos de acceso viejos y notificaciones entregadas de +60 días.
 *  - Rota el log de errores (storage/logs/php-errors.log o LOG_DIR) cuando pasa de 5 MB. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Solo por consola.'); }
require dirname(__DIR__) . '/lib.php';

$why = 'La solicitud venció sin revisión y tus fotos se eliminaron. Puedes enviarla de nuevo';
$n = 0;
foreach (rows("SELECT * FROM verification_requests WHERE status = 'pend' AND created_at < ?", [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]) as $r) {
  q("UPDATE verification_requests SET status = 'rej', reason = ?, doc_path = NULL, selfie_path = NULL, reviewed_at = ? WHERE id = ?", [$why, now(), $r['id']]);
  q("UPDATE users SET vf = 'rej', vf_why = ? WHERE id = ?", [$why, $r['user_id']]);
  rm_file('vf', $r['doc_path']); rm_file('vf', $r['selfie_path']);
  notify((int)$r['user_id'], 'Verificación vencida', $why, ['tab' => 'profile']);
  $n++;
}
q('DELETE FROM password_resets WHERE expires_at < ?', [now()]);
q('DELETE FROM login_attempts WHERE created_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
q('DELETE FROM notifications WHERE delivered = 1 AND created_at < ?', [gmdate('Y-m-d H:i:s', time() - 60 * 86400)]);
// Rotación del log de errores: si pasa de 5 MB se archiva y se conservan las 3 últimas copias.
$log = LOG_DIR . '/php-errors.log';
if (is_file($log) && filesize($log) > 5 * 1024 * 1024) {
  @unlink($log . '.3');
  foreach ([2, 1] as $i) if (is_file($log . '.' . $i)) @rename($log . '.' . $i, $log . '.' . ($i + 1));
  @rename($log, $log . '.1');
}
echo date('Y-m-d H:i') . " · verificaciones vencidas: $n\n";