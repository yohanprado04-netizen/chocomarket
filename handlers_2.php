<?php
declare(strict_types=1);
defined('CM_API') or exit;
/* handlers_2.php — chat, calificaciones, reportes, avisos/publicidad, reseñas, notificaciones, verificación, administración */

/* =============================================================== CHAT */
function conv_of(int $id, array $u): array {
  $c = row('SELECT * FROM conversations WHERE id = ? AND (user_a = ? OR user_b = ?)', [$id, $u['id'], $u['id']]);
  if (!$c) jerr('Conversación no encontrada', 404);
  return $c;
}
function conv_other(array $c, array $u): int { return (int)$c['user_a'] === (int)$u['id'] ? (int)$c['user_b'] : (int)$c['user_a']; }
function map_msg(array $m): array {
  return ['id' => (int)$m['id'], 'u' => (int)$m['sender_id'], 't' => $m['body'] ?? '', 'img' => $m['image'] ? img_url('chat', $m['image']) : '', 'ts' => ms($m['created_at'])];
}
function h_chat_open(array $in) {
  $u = need_user(); $me = (int)$u['id']; $o = (int)($in['other'] ?? 0); $l = !empty($in['listing']) ? (int)$in['listing'] : null;
  if ($o === $me) jerr('Este es tu anuncio');
  if (!val('SELECT 1 FROM users WHERE id = ?', [$o])) jerr('Esa persona no existe');
  if (blocked_pair($me, $o)) jerr('No puedes escribir a esta persona');
  if ($l && !val('SELECT 1 FROM listings WHERE id = ?', [$l])) $l = null;
  $key = ($l ?? 0) . '-' . min($me, $o) . '-' . max($me, $o);
  $c = row('SELECT id FROM conversations WHERE pair_key = ?', [$key]);
  if (!$c) {
    $n = q('INSERT IGNORE INTO conversations (pair_key, listing_id, user_a, user_b) VALUES (?,?,?,?)', [$key, $l, $me, $o])->rowCount();
    if ($n && $l) q('UPDATE listings SET chat_count = chat_count + 1 WHERE id = ?', [$l]);
    $c = row('SELECT id FROM conversations WHERE pair_key = ?', [$key]);
  }
  return (int)$c['id'];
}
function h_chat_list(array $in) {
  $u = need_user(); $me = (int)$u['id'];
  $cs = rows('SELECT * FROM conversations WHERE user_a = ? OR user_b = ? ORDER BY COALESCE(last_message_at, created_at) DESC', [$me, $me]);
  if (!$cs) return [];
  $ids = array_map(fn($c) => (int)$c['id'], $cs); $inC = in_list($ids);
  $others = array_values(array_unique(array_map(fn($c) => conv_other($c, $u), $cs)));
  $pm = []; foreach (rows('SELECT * FROM users WHERE id IN (' . in_list($others) . ')', $others) as $p) $pm[(int)$p['id']] = m_user($p);
  $lids = array_values(array_unique(array_filter(array_map(fn($c) => $c['listing_id'] ? (int)$c['listing_id'] : null, $cs))));
  $lt = []; if ($lids) foreach (rows('SELECT id, title FROM listings WHERE id IN (' . in_list($lids) . ')', $lids) as $l) $lt[(int)$l['id']] = $l['title'];
  $last = []; foreach (rows("SELECT m.* FROM messages m JOIN (SELECT conversation_id, MAX(id) mid FROM messages WHERE conversation_id IN ($inC) GROUP BY conversation_id) x ON x.mid = m.id", $ids) as $m) $last[(int)$m['conversation_id']] = $m;
  $unread = []; foreach (rows("SELECT m.conversation_id, COUNT(*) n FROM messages m JOIN conversations c ON c.id = m.conversation_id
      WHERE m.conversation_id IN ($inC) AND m.sender_id <> ? AND m.created_at > IF(c.user_a = ?, c.a_read_at, c.b_read_at) GROUP BY m.conversation_id", array_merge($ids, [$me, $me])) as $x) $unread[(int)$x['conversation_id']] = (int)$x['n'];
  return array_map(function ($c) use ($u, $pm, $lt, $last, $unread) {
    $o = conv_other($c, $u); $id = (int)$c['id']; $m = $last[$id] ?? null;
    return ['id' => $id, 'lid' => $c['listing_id'] ? (int)$c['listing_id'] : null, 'listingTitle' => $c['listing_id'] ? ($lt[(int)$c['listing_id']] ?? '') : '',
            'other' => $pm[$o] ?? ['id' => $o, 'name' => 'Usuario'],
            'last' => $m ? ['u' => (int)$m['sender_id'], 't' => $m['body'] ?? '', 'img' => (bool)$m['image'], 'ts' => ms($m['created_at'])] : null,
            'unread' => $unread[$id] ?? 0];
  }, $cs);
}
function h_chat_messages(array $in) {
  $u = need_user(); $c = conv_of((int)($in['id'] ?? 0), $u);
  $lim = max(1, min(200, (int)($in['limit'] ?? 100))); $before = (int)($in['beforeId'] ?? 0);
  $rs = $before ? rows("SELECT * FROM messages WHERE conversation_id = ? AND id < ? ORDER BY id DESC LIMIT $lim", [$c['id'], $before])
                : rows("SELECT * FROM messages WHERE conversation_id = ? ORDER BY id DESC LIMIT $lim", [$c['id']]);
  return array_map('map_msg', array_reverse($rs));
}
function can_post(array $c, array $u): void {
  if (blocked_pair((int)$u['id'], conv_other($c, $u))) jerr('No puedes escribir a esta persona', 403);
}
function after_message(array $c, array $u, int $mid, string $preview): void {
  $col = (int)$c['user_a'] === (int)$u['id'] ? 'a_read_at' : 'b_read_at';
  q("UPDATE conversations SET last_message_at = CURRENT_TIMESTAMP(3), $col = CURRENT_TIMESTAMP(3) WHERE id = ?", [$c['id']]);
  notify(conv_other($c, $u), $u['name'], $preview, ['tab' => 'chat', 'th' => (int)$c['id']]);
}
function h_chat_send(array $in) {
  $u = need_user(); $c = conv_of((int)($in['id'] ?? 0), $u); can_post($c, $u);
  $t = s($in, 'text', 2000); if ($t === '') jerr('Escribe un mensaje');
  q('INSERT INTO messages (conversation_id, sender_id, body) VALUES (?,?,?)', [$c['id'], $u['id'], $t]);
  $id = (int)db()->lastInsertId(); after_message($c, $u, $id, $t);
  return $id;
}
function h_chat_sendImage(array $in) {
  $u = need_user(); $c = conv_of((int)($in['id'] ?? 0), $u); can_post($c, $u);
  $path = save_image((string)($in['file'] ?? ''), 'chat', (string)$c['id']);
  try { q('INSERT INTO messages (conversation_id, sender_id, image) VALUES (?,?,?)', [$c['id'], $u['id'], $path]); }
  catch (Throwable $e) { rm_file('chat', $path); throw $e; }
  $id = (int)db()->lastInsertId(); after_message($c, $u, $id, '📷 Te envió una imagen');
  return $id;
}
function h_chat_markRead(array $in) {
  $u = need_user(); $c = conv_of((int)($in['id'] ?? 0), $u);
  $col = (int)$c['user_a'] === (int)$u['id'] ? 'a_read_at' : 'b_read_at';
  q("UPDATE conversations SET $col = CURRENT_TIMESTAMP(3) WHERE id = ?", [$c['id']]); return true;
}
/** Reemplaza al "tiempo real": el navegador pregunta cada pocos segundos por mensajes con id mayor a "since".
 *  Sin "since" (primera vez) solo devuelve el último id como punto de partida. */
function h_chat_poll(array $in) {
  $u = need_user(); $me = (int)$u['id']; $since = (int)($in['since'] ?? 0);
  if (!array_key_exists('since', $in) || $in['since'] === null) return ['last' => (int)val('SELECT COALESCE(MAX(m.id),0) FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE c.user_a = ? OR c.user_b = ?', [$me, $me]), 'items' => []];
  $rs = rows('SELECT m.* FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE (c.user_a = ? OR c.user_b = ?) AND m.id > ? ORDER BY m.id LIMIT 100', [$me, $me, $since]);
  $last = $since; $items = [];
  foreach ($rs as $m) { $last = max($last, (int)$m['id']); $items[] = map_msg($m) + ['conversation_id' => (int)$m['conversation_id']]; }
  return ['last' => $last, 'items' => $items];
}

/* =============================================================== CALIFICACIONES (anónimas) */
function can_rate_user(array $u, int $to): bool {
  $me = (int)$u['id'];
  if ($to === $me || !val('SELECT 1 FROM users WHERE id = ?', [$to]) || is_admin_id($to)) return false;
  return (bool)val('SELECT 1 FROM conversations c JOIN messages m ON m.conversation_id = c.id
                    WHERE ((c.user_a = ? AND c.user_b = ?) OR (c.user_b = ? AND c.user_a = ?)) AND m.sender_id = ? LIMIT 1', [$me, $to, $me, $to, $me]);
}
function h_ratings_forUser(array $in) {
  $u = me(); $me = $u ? (int)$u['id'] : 0;
  return array_map(fn($r) => ['id' => (int)$r['id'], 'n' => (int)$r['stars'], 't' => $r['comment'] ?? '', 'ts' => ms($r['created_at']), 'mine' => (int)$r['from_user'] === $me],
    rows('SELECT id, stars, comment, created_at, from_user FROM ratings WHERE to_user = ? ORDER BY id DESC', [(int)($in['id'] ?? 0)]));   // from_user solo se usa para "mine"; NO sale al cliente
}
function h_ratings_stats(array $in) { $r = row('SELECT COUNT(*) n, AVG(stars) a FROM ratings WHERE to_user = ?', [(int)($in['id'] ?? 0)]); return ['n' => (int)$r['n'], 'a' => round((float)$r['a'], 2)]; }
function h_ratings_canRate(array $in) { return can_rate_user(need_user(), (int)($in['id'] ?? 0)); }
function h_ratings_rate(array $in) {
  $u = need_user(); $to = (int)($in['to'] ?? 0); $st = (int)($in['stars'] ?? 0);
  if ($st < 1 || $st > 5) jerr('Elige de 1 a 5 estrellas');
  if (!can_rate_user($u, $to)) jerr('Solo puedes calificar a quien hayas contactado por el chat', 403);
  q('INSERT INTO ratings (to_user, from_user, stars, comment) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE stars = VALUES(stars), comment = VALUES(comment)', [$to, $u['id'], $st, s($in, 'comment', 280) ?: null]);
  return true;
}
function h_ratings_remove(array $in) {
  $u = need_user(); q('DELETE FROM ratings WHERE id = ? AND (from_user = ? OR ?)', [(int)($in['id'] ?? 0), $u['id'], $u['role'] === 'admin' ? 1 : 0]); return true;
}

/* =============================================================== REPORTES */
function h_reports_create(array $in) {
  $u = need_user(); $t = s($in, 'type', 4); $target = (int)($in['target'] ?? 0);
  $reason = s($in, 'reason', 120); $detail = s($in, 'detail', 400);
  if (!in_array($t, ['ad', 'user', 'app'], true)) jerr('Tipo de reporte no válido');
  if ($reason === '') jerr('Elige un motivo');
  if (mb_strlen($detail) < 10) jerr('Cuéntanos un poco más (mínimo 10 letras)');
  $lid = null; $tu = null; $owner = null;
  if ($t === 'ad') { $l = row('SELECT user_id FROM listings WHERE id = ?', [$target]); if (!$l) jerr('Anuncio no encontrado', 404); $lid = $target; $owner = (int)$l['user_id']; }
  if ($t === 'user') { if (!val('SELECT 1 FROM users WHERE id = ?', [$target])) jerr('Usuario no encontrado', 404); $tu = $target; $owner = $target; }
  q('INSERT INTO reports (type, target_listing_id, target_user_id, owner_id, reporter_id, reason, detail) VALUES (?,?,?,?,?,?,?)', [$t, $lid, $tu, $owner, $u['id'], $reason, $detail]);
  notify_admins('Nuevo reporte', $reason, ['tab' => 'admin']);
  return true;
}
function h_reports_list(array $in) {
  need_admin(); $rs = rows('SELECT * FROM reports ORDER BY created_at DESC');
  $ids = array_values(array_unique(array_filter(array_merge(array_column($rs, 'reporter_id'), array_column($rs, 'owner_id')))));
  $nm = []; if ($ids) foreach (rows('SELECT id, name FROM users WHERE id IN (' . in_list($ids) . ')', $ids) as $x) $nm[(int)$x['id']] = $x['name'];
  return array_map(fn($r) => $r + ['reporterName' => $nm[(int)$r['reporter_id']] ?? 'Usuario', 'ownerName' => $nm[(int)$r['owner_id']] ?? '', 'ts' => ms($r['created_at'])], $rs);
}
function h_reports_setDone(array $in) {
  need_admin(); $id = (int)($in['id'] ?? 0); $done = !empty($in['done']); $r = row('SELECT * FROM reports WHERE id = ?', [$id]);
  if (!$r) jerr('Reporte no encontrado', 404);
  if (($r['status'] === 'done') === $done) return true;
  q('UPDATE reports SET status = ?, resolved_by = ?, resolved_at = ? WHERE id = ?', [$done ? 'done' : 'open', $done ? me()['id'] : null, $done ? now() : null, $id]);
  if ($done) notify($r['reporter_id'] ? (int)$r['reporter_id'] : null, 'Reporte revisado', 'Un administrador revisó tu reporte. Gracias por ayudar a mantener ChocoMarket seguro.', ['tab' => 'profile']);
  log_act('rep', ($done ? 'Resolvió' : 'Reabrió') . ' un reporte');
  return true;
}
function h_reports_openCount(array $in) { need_admin(); return (int)val("SELECT COUNT(*) FROM reports WHERE status = 'open'"); }

/* =============================================================== AVISOS Y PUBLICIDAD */
function m_notice(array $a): array { return ['id' => (int)$a['id'], 't' => $a['title'], 'm' => $a['message'], 'ts' => ms($a['created_at']), 'exp' => ms($a['expires_at'])]; }
function m_ad(array $a): array {
  $ph = json_arr($a['photos']);
  return ['id' => (int)$a['id'], 't' => $a['title'], 'm' => $a['short_text'] ?? '', 'd' => $a['description'] ?? '', 'addr' => $a['address'] ?? '', 'c' => $a['whatsapp'] ?? '',
          'f' => $a['fallback_idx'], 'on' => (bool)$a['active'], 'v' => (int)$a['view_count'], 'exp' => ms($a['expires_at']), 'ph' => array_map(fn($p) => img_url('ad', $p), $ph), 'phPaths' => $ph];
}
function h_content_announcements(array $in) { return array_map('m_notice', rows('SELECT * FROM announcements WHERE expires_at IS NULL OR expires_at > ? ORDER BY created_at DESC', [now()])); }
function h_content_announcementsAll(array $in) { need_admin(); return array_map('m_notice', rows('SELECT * FROM announcements ORDER BY created_at DESC')); }
function h_content_addAnnouncement(array $in) {
  $a = need_admin(); $t = s($in, 't', 120); $m = s($in, 'm', 600);
  if ($t === '' || $m === '') jerr('Escribe el título y el mensaje');
  q('INSERT INTO announcements (title, message, expires_at, created_by) VALUES (?,?,?,?)', [$t, $m, in_days((int)($in['days'] ?? 0)), $a['id']]);
  notify_all_users($t, $m, ['tab' => 'home']);
  return true;
}
function h_content_removeAnnouncement(array $in) { need_admin(); q('DELETE FROM announcements WHERE id = ?', [(int)($in['id'] ?? 0)]); return true; }
function h_content_renew(array $in) {
  need_admin(); $tb = s($in, 'table', 4) === 'ad' ? 'ads' : 'announcements'; $id = (int)($in['id'] ?? 0); $days = max(1, min(365, (int)($in['days'] ?? 7)));
  $cur = val("SELECT expires_at FROM $tb WHERE id = ?", [$id]); $base = max(time(), $cur ? (int)strtotime($cur . ' UTC') : 0);
  q("UPDATE $tb SET expires_at = ? WHERE id = ?", [gmdate('Y-m-d H:i:s', $base + $days * 86400), $id]); return true;
}
function h_content_ads(array $in) {
  $u = me(); $all = !empty($in['all']) && $u && $u['role'] === 'admin';
  return array_map('m_ad', $all ? rows('SELECT * FROM ads ORDER BY created_at DESC') : rows('SELECT * FROM ads WHERE active = 1 AND (expires_at IS NULL OR expires_at > ?) ORDER BY created_at DESC', [now()]));
}
function h_content_bumpAd(array $in) { q('UPDATE ads SET view_count = view_count + 1 WHERE id = ?', [(int)($in['id'] ?? 0)]); return true; }
function h_content_addAd(array $in) {
  $a = need_admin(); $t = s($in, 't', 40); if ($t === '') jerr('Escribe el nombre del negocio');
  $paths = []; foreach (array_slice(array_values(is_array($in['ph'] ?? null) ? $in['ph'] : []), 0, 4) as $d) $paths[] = save_image((string)$d, 'ad');
  q('INSERT INTO ads (title, short_text, description, address, whatsapp, photos, expires_at, created_by) VALUES (?,?,?,?,?,?,?,?)',
    [$t, s($in, 'm', 80) ?: null, s($in, 'd', 500) ?: null, s($in, 'addr', 80) ?: null, s($in, 'c', 30) ?: null, json_encode($paths), in_days((int)($in['days'] ?? 0)), $a['id']]);
  return (int)db()->lastInsertId();
}
function h_content_setAdActive(array $in) { need_admin(); q('UPDATE ads SET active = ? WHERE id = ?', [empty($in['on']) ? 0 : 1, (int)($in['id'] ?? 0)]); return true; }
function h_content_removeAd(array $in) {
  need_admin(); $r = row('SELECT photos FROM ads WHERE id = ?', [(int)($in['id'] ?? 0)]);
  if ($r) { q('DELETE FROM ads WHERE id = ?', [(int)$in['id']]); rm_files('ad', json_arr($r['photos'])); } return true;
}

/* =============================================================== RESEÑAS DE LA APP */
function h_reviews_nextPending(array $in) {
  $u = need_user();
  $r = rows('SELECT c.* FROM review_campaigns c WHERE c.active = 1 AND NOT EXISTS (SELECT 1 FROM review_responses r WHERE r.campaign_id = c.id AND r.user_id = ?) ORDER BY c.created_at DESC', [$u['id']]);
  return $r ? ['id' => (int)$r[0]['id'], 't' => $r[0]['question'], 'sec' => (int)$r[0]['seconds'], 'others' => array_map(fn($x) => (int)$x['id'], array_slice($r, 1))] : null;
}
function h_reviews_markShown(array $in) {
  $u = need_user(); $cid = (int)($in['id'] ?? 0); if (!val('SELECT 1 FROM review_campaigns WHERE id = ?', [$cid])) return false;
  q('INSERT IGNORE INTO review_responses (campaign_id, user_id, status) VALUES (?,?,?)', [$cid, $u['id'], in_array($in['status'] ?? '', ['skip', 'miss'], true) ? $in['status'] : 'skip']); return true;
}
function h_reviews_answer(array $in) {
  $u = need_user(); $cid = (int)($in['id'] ?? 0); $st = (int)($in['stars'] ?? 0);
  if ($st < 1 || $st > 5) jerr('Elige de 1 a 5 estrellas');
  if (!val('SELECT 1 FROM review_campaigns WHERE id = ?', [$cid])) jerr('Reseña no encontrada', 404);
  q("INSERT INTO review_responses (campaign_id, user_id, status, stars, comment) VALUES (?,?, 'done', ?, ?) ON DUPLICATE KEY UPDATE status = 'done', stars = VALUES(stars), comment = VALUES(comment)", [$cid, $u['id'], $st, s($in, 'comment', 300) ?: null]);
  return true;
}
function h_reviews_add(array $in) {
  $a = need_admin(); $qn = s($in, 'question', 90); if ($qn === '') jerr('Escribe la pregunta');
  $sec = in_array((int)($in['seconds'] ?? 5), [5, 8, 10, 15, 30, 60], true) ? (int)$in['seconds'] : 5;
  q('INSERT INTO review_campaigns (question, seconds, created_by) VALUES (?,?,?)', [$qn, $sec, $a['id']]);
  notify_all_users('Tu opinión nos importa', $qn, ['tab' => 'home']); return true;
}
function h_reviews_setActive(array $in) { need_admin(); q('UPDATE review_campaigns SET active = ? WHERE id = ?', [empty($in['on']) ? 0 : 1, (int)($in['id'] ?? 0)]); return true; }
function h_reviews_remove(array $in) { need_admin(); q('DELETE FROM review_campaigns WHERE id = ?', [(int)($in['id'] ?? 0)]); return true; }
/** Respuestas ANÓNIMAS: la consulta nunca trae user_id. */
function h_reviews_results(array $in) {
  need_admin(); $cs = rows('SELECT * FROM review_campaigns ORDER BY created_at DESC');
  $rs = rows('SELECT campaign_id, status, stars, comment, created_at FROM review_responses ORDER BY created_at DESC');
  return array_map(function ($c) use ($rs) {
    $mine = array_filter($rs, fn($r) => (int)$r['campaign_id'] === (int)$c['id']);
    $done = array_values(array_filter($mine, fn($r) => $r['status'] === 'done'));
    return ['id' => (int)$c['id'], 't' => $c['question'], 'sec' => (int)$c['seconds'], 'on' => (bool)$c['active'], 'dts' => ms($c['created_at']),
            'shown' => count(array_filter($mine, fn($r) => in_array($r['status'], ['done', 'skip'], true))),
            'answers' => array_map(fn($r) => ['n' => (int)$r['stars'], 't' => $r['comment'] ?? '', 'dts' => ms($r['created_at'])], $done),
            'avg' => $done ? array_sum(array_map(fn($r) => (int)$r['stars'], $done)) / count($done) : 0];
  }, $cs);
}

/* =============================================================== NOTIFICACIONES */
function h_notifications_pending(array $in) {
  return array_map(fn($n) => ['id' => (int)$n['id'], 'to' => (int)$n['user_id'], 't' => $n['title'], 'm' => $n['body'] ?? '', 'ts' => ms($n['created_at']), 'data' => json_decode((string)$n['data'], true) ?: new stdClass()],
    rows('SELECT * FROM notifications WHERE user_id = ? AND delivered = 0 ORDER BY id LIMIT 100', [need_user()['id']]));
}
function h_notifications_markDelivered(array $in) {
  $ids = array_values(array_filter(array_map('intval', is_array($in['ids'] ?? null) ? $in['ids'] : []))); if (!$ids) return true;
  q('UPDATE notifications SET delivered = 1 WHERE user_id = ? AND id IN (' . in_list($ids) . ')', array_merge([need_user()['id']], $ids)); return true;
}
function h_notifications_savePush(array $in) {
  $u = need_user(); $sub = $in['sub'] ?? null;
  if (!is_array($sub) || !is_string($sub['endpoint'] ?? null) || !push_endpoint_ok($sub['endpoint']) || !push_keys_ok($sub)) jerr('Suscripción no válida');
  $clean = ['endpoint' => $sub['endpoint'], 'keys' => ['p256dh' => $sub['keys']['p256dh'], 'auth' => $sub['keys']['auth']]];
  q('INSERT INTO push_subscriptions (user_id, endpoint_hash, subscription) VALUES (?,?,?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), subscription = VALUES(subscription)',
    [$u['id'], hash('sha256', $sub['endpoint']), json_encode($clean)]);
  // un máximo de dispositivos por persona: se conservan los más recientes
  q('DELETE FROM push_subscriptions WHERE user_id = ? AND id NOT IN (SELECT id FROM (SELECT id FROM push_subscriptions WHERE user_id = ? ORDER BY id DESC LIMIT ' . PUSH_MAX_SUBS_PER_USER . ') t)', [$u['id'], $u['id']]);
  return true;
}
/** notifications.removePush — al cerrar sesión: ese dispositivo deja de recibir avisos de esta cuenta. */
function h_notifications_removePush(array $in) {
  $u = need_user(); $ep = $in['endpoint'] ?? '';
  if (is_string($ep) && $ep !== '') q('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?', [$u['id'], hash('sha256', $ep)]);
  return true;
}

/* =============================================================== VERIFICACIÓN DE VENDEDORES */
function h_verification_request(array $in) {
  $u = need_user(); $id = (int)$u['id'];
  if ($u['role'] === 'admin') jerr('Los administradores no necesitan verificación');
  if (in_array($u['vf'], ['pend', 'ok'], true)) jerr('Ya tienes una verificación en curso o aprobada');
  $doc = save_image((string)($in['doc'] ?? ''), 'vf', (string)$id);
  try { $self = save_image((string)($in['selfie'] ?? ''), 'vf', (string)$id); } catch (Throwable $e) { rm_file('vf', $doc); throw $e; }
  q("INSERT INTO verification_requests (user_id, doc_path, selfie_path) VALUES (?,?,?)", [$id, $doc, $self]);
  q("UPDATE users SET vf = 'pend', vf_why = NULL WHERE id = ?", [$id]);
  notify_admins('Solicitud de verificación', $u['name'] . ' envió sus fotos para verificar su cuenta', ['tab' => 'admin']);
  return true;
}
function h_verification_pending(array $in) {
  need_admin(); $out = [];
  foreach (rows("SELECT r.*, u.* , r.id AS rid, r.created_at AS rts FROM verification_requests r JOIN users u ON u.id = r.user_id WHERE r.status = 'pend' ORDER BY r.created_at") as $r) {
    $out[] = ['id' => (int)$r['rid'], 'user' => m_user($r, true), 'vfDoc' => img_url('vf', $r['doc_path']), 'vfSelfie' => img_url('vf', $r['selfie_path']), 'vfTs' => ms($r['rts'])];   // las URLs exigen sesión de admin
  }
  return $out;
}
function h_verification_review(array $in) {
  $a = need_admin(); $r = row("SELECT * FROM verification_requests WHERE id = ? AND status = 'pend'", [(int)($in['id'] ?? 0)]);
  if (!$r) jerr('La solicitud ya no está pendiente');
  $ok = !empty($in['ok']); $why = s($in, 'reason', 255);
  if (!$ok && $why === '') jerr('Elige un motivo de rechazo');
  q('UPDATE verification_requests SET status = ?, reason = ?, reviewed_by = ?, reviewed_at = ?, doc_path = NULL, selfie_path = NULL WHERE id = ?', [$ok ? 'ok' : 'rej', $ok ? null : $why, $a['id'], now(), $r['id']]);
  q('UPDATE users SET vf = ?, vf_why = ? WHERE id = ?', [$ok ? 'ok' : 'rej', $ok ? null : $why, $r['user_id']]);
  rm_file('vf', $r['doc_path']); rm_file('vf', $r['selfie_path']);          // las fotos de la cédula se borran al terminar
  $name = (string)val('SELECT name FROM users WHERE id = ?', [$r['user_id']]);
  notify((int)$r['user_id'], $ok ? '¡Cuenta verificada!' : 'Verificación no aprobada', $ok ? 'Tus anuncios ahora muestran la insignia de vendedor verificado.' : ($why ?: 'Puedes volver a intentarlo desde tu perfil.'), ['tab' => 'profile']);
  log_act($ok ? 'vf' : 'vfr', ($ok ? 'Verificó a ' : 'Rechazó la verificación de ') . $name);
  return true;
}
function h_verification_setVerified(array $in) {
  need_admin(); $id = (int)($in['id'] ?? 0); $ok = !empty($in['ok']);
  $u = row("SELECT * FROM users WHERE id = ? AND role = 'user'", [$id]); if (!$u) jerr('Usuario no encontrado', 404);
  q('UPDATE users SET vf = ?, vf_why = NULL WHERE id = ?', [$ok ? 'ok' : 'none', $id]);
  log_act($ok ? 'vf' : 'vfx', ($ok ? 'Verificó a ' : 'Quitó la verificación a ') . $u['name']);
  if ($ok) notify($id, '¡Cuenta verificada!', 'Tus anuncios ahora muestran la insignia de vendedor verificado.', ['tab' => 'profile']);
  return true;
}
function h_verification_pendingCount(array $in) { need_admin(); return (int)val("SELECT COUNT(*) FROM verification_requests WHERE status = 'pend'"); }

/* =============================================================== ADMINISTRACIÓN */
function h_admin_users(array $in) {
  need_admin(); $cnt = []; foreach (rows('SELECT user_id, COUNT(*) n FROM listings GROUP BY user_id') as $x) $cnt[(int)$x['user_id']] = (int)$x['n'];
  return array_map(fn($u) => m_user($u, true) + ['listings' => $cnt[(int)$u['id']] ?? 0], rows('SELECT * FROM users ORDER BY created_at'));
}
function h_admin_setBlocked(array $in) {
  $a = need_admin(); $id = (int)($in['id'] ?? 0); $b = !empty($in['blocked']);
  if ($id === (int)$a['id']) jerr('No puedes bloquearte a ti mismo');
  $u = row("SELECT * FROM users WHERE id = ? AND role = 'user'", [$id]); if (!$u) jerr('Usuario no encontrado (los administradores no se bloquean)', 404);
  q('UPDATE users SET blocked = ? WHERE id = ?', [$b ? 1 : 0, $id]);
  log_act('blk', ($b ? 'Bloqueó' : 'Desbloqueó') . ' la cuenta de ' . $u['name']); return true;
}
/** Un administrador nuevo primero se registra como usuario normal; luego se promueve. */
function h_admin_promote(array $in) {
  need_admin(); $id = (int)($in['id'] ?? 0); $u = row('SELECT * FROM users WHERE id = ?', [$id]); if (!$u) jerr('Usuario no encontrado', 404);
  q("UPDATE users SET role = 'admin', vf = 'none', vf_why = NULL WHERE id = ?", [$id]); log_act('adm', 'Creó un administrador: ' . $u['name']); return true;
}
function h_admin_activity(array $in) {
  need_admin(); $lim = max(1, min(200, (int)($in['limit'] ?? 50)));
  return array_map(fn($a) => ['id' => (int)$a['id'], 'by' => $a['actor_id'] ? (int)$a['actor_id'] : null, 'bn' => $a['actor_name'], 'k' => $a['kind'], 't' => $a['text'], 'ts' => ms($a['created_at'])],
    rows("SELECT * FROM activity_log ORDER BY id DESC LIMIT $lim"));
}
function h_admin_metrics(array $in) { need_admin(); $o = []; foreach (rows('SELECT k, v FROM metrics') as $m) $o[$m['k']] = (int)$m['v']; return $o; }

/** Cuenta una métrica global (v g a c f w p r ao co). Solo claves permitidas. */
function h_track_hit(array $in) {
  $k = s($in, 'k', 4); if (!in_array($k, ['v', 'g', 'a', 'c', 'f', 'w', 'p', 'r', 'ao', 'co'], true)) return false;
  q('INSERT INTO metrics (k, v) VALUES (?, 1) ON DUPLICATE KEY UPDATE v = v + 1', [$k]); return true;
}