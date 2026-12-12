<?php
declare(strict_types=1);
defined('CM_API') or exit;
/* handlers_1.php — ping, autenticación, catálogos, perfiles, anuncios, favoritos */

function h_ping(array $in) {
  $t = microtime(true);
  $c = (int)val('SELECT COUNT(*) FROM categories'); $m = (int)val('SELECT COUNT(*) FROM municipalities');
  return ['ok' => true, 'ms' => (int)round((microtime(true) - $t) * 1000), 'categories' => $c, 'municipalities' => $m, 'user' => (bool)me()];
}

/* =============================================================== AUTENTICACIÓN */
function free_uname(string $base): string {
  $base = preg_replace('/[^a-z0-9_.]/', '', mb_strtolower($base)) ?? '';
  if (strlen($base) < 3) $base = 'usuario';
  $base = substr($base, 0, 16); $u = $base; $i = 0;
  while (val('SELECT 1 FROM users WHERE uname = ?', [$u])) { $i++; $u = substr($base, 0, 20 - strlen((string)$i)) . $i; }
  return $u;
}
function h_auth_usernameAvailable(array $in) { $u = s($in, 'uname', 20); return valid_uname($u) && !val('SELECT 1 FROM users WHERE uname = ?', [$u]); }

function h_auth_signUp(array $in) {
  rate_check('reg|' . client_ip(), 10, 60); rate_hit('reg|' . client_ip());
  $email = norm_email(s($in, 'email')); $pass = (string)($in['password'] ?? '');
  $name = s($in, 'name', 40); $uname = s($in, 'uname', 20); $tel = s($in, 'tel', 30); $mun = s($in, 'mun', 60) ?: 'Quibdó';
  if (!valid_email($email)) jerr('Correo no válido');
  if (strlen($pass) < 6 || strlen($pass) > 200) jerr('La contraseña debe tener al menos 6 caracteres');
  if ($name === '') jerr('Escribe tu nombre');
  if ($uname !== '' && !valid_uname($uname)) jerr('Usuario: 3 a 20 letras, números, punto o guion bajo');
  if ($tel !== '' && strlen(digits($tel)) < 7) jerr('Teléfono no válido');
  if (empty($in['terms'])) jerr('Debes aceptar los términos y condiciones');
  if (!val('SELECT 1 FROM municipalities WHERE name = ?', [$mun])) $mun = 'Quibdó';
  if (val('SELECT 1 FROM users WHERE email = ?', [$email])) jerr('Ese correo ya existe');
  if ($uname === '') $uname = free_uname(explode('@', $email)[0]);
  elseif (val('SELECT 1 FROM users WHERE uname = ?', [$uname])) jerr('Ese nombre de usuario ya está en uso');
  q('INSERT INTO users (email, pass_hash, name, uname, tel, mun, terms_at) VALUES (?,?,?,?,?,?,?)',
    [$email, password_hash($pass, PASSWORD_DEFAULT), $name, $uname, $tel ?: null, $mun, now()]);
  $id = (int)db()->lastInsertId();
  login_as($id);
  return m_user(row('SELECT * FROM users WHERE id = ?', [$id]), true);
}

function h_auth_signIn(array $in) {
  $email = norm_email(s($in, 'email')); $pass = (string)($in['password'] ?? '');
  $key = 'in|' . client_ip() . '|' . $email;
  rate_check($key, 8, 15);
  $u = $email !== '' ? row('SELECT * FROM users WHERE email = ?', [$email]) : null;
  $hash = $u['pass_hash'] ?? password_hash('x', PASSWORD_DEFAULT);          // mismo costo exista o no la cuenta
  $ok = password_verify($pass, (string)$hash) && $u && $u['pass_hash'];
  if (!$ok) { rate_hit($key); jerr('Correo o contraseña incorrectos', 401); }
  if ($u['blocked'] && $u['role'] !== 'admin') jerr('Tu cuenta está bloqueada. Contacta a un administrador.', 403);
  if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
  rate_clear($key);
  login_as((int)$u['id']);
  return m_user($u, true);
}

function h_auth_signOut(array $in) { start_session(); $_SESSION = []; @session_destroy(); return true; }
function h_auth_me(array $in) { $u = me(); return $u ? m_user($u, true) : null; }

/** Entrar con Google: el navegador manda el "credential" (id_token) de Google Identity Services. */
function h_auth_google(array $in) {
  if (GOOGLE_CLIENT_ID === '') jerr('El acceso con Google no está activado', 501);
  $tok = s($in, 'credential', 4000);
  if ($tok === '') jerr('Falta la credencial de Google');
  $ctx = stream_context_create(['http' => ['timeout' => 8, 'ignore_errors' => true]]);
  $res = @file_get_contents('https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($tok), false, $ctx);
  $g = $res ? json_decode($res, true) : null;
  if (!is_array($g) || ($g['aud'] ?? '') !== GOOGLE_CLIENT_ID || !in_array($g['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)
      || ($g['email_verified'] ?? '') !== 'true' || (int)($g['exp'] ?? 0) < time()) jerr('No se pudo verificar tu cuenta de Google', 401);
  $sub = (string)$g['sub']; $email = norm_email((string)$g['email']);
  $u = row('SELECT * FROM users WHERE google_sub = ?', [$sub]) ?: row('SELECT * FROM users WHERE email = ?', [$email]);
  if ($u) {
    if ($u['blocked'] && $u['role'] !== 'admin') jerr('Tu cuenta está bloqueada. Contacta a un administrador.', 403);
    if (!$u['google_sub']) q('UPDATE users SET google_sub = ? WHERE id = ?', [$sub, $u['id']]);
  } else {
    q("INSERT INTO users (email, google_sub, name, uname, provider, onboarding, terms_at) VALUES (?,?,?,?, 'google', 1, ?)",
      [$email, $sub, mb_substr((string)($g['name'] ?? explode('@', $email)[0]), 0, 40), free_uname(explode('@', $email)[0]), now()]);
    $u = row('SELECT * FROM users WHERE id = ?', [(int)db()->lastInsertId()]);
  }
  login_as((int)$u['id']);
  return m_user($u, true);
}

function find_account(string $q): ?array {
  $q = trim($q); if ($q === '') return null;
  return str_contains($q, '@') ? row('SELECT * FROM users WHERE email = ?', [norm_email($q)]) : row('SELECT * FROM users WHERE uname = ?', [$q]);
}
/** Envía un código de 6 dígitos al correo. Siempre responde igual (no revela si la cuenta existe). */
function h_auth_sendRecoveryCode(array $in) {
  rate_check('rec|' . client_ip(), 5, 15); rate_hit('rec|' . client_ip());
  $u = find_account(s($in, 'q', 190));
  $out = ['sent' => true];
  if ($u && !$u['blocked']) {
    q('DELETE FROM password_resets WHERE user_id = ?', [$u['id']]);
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    q('INSERT INTO password_resets (user_id, code_hash, expires_at) VALUES (?,?,?)', [$u['id'], password_hash($code, PASSWORD_DEFAULT), gmdate('Y-m-d H:i:s', time() + 900)]);
    send_mail($u['email'], 'Tu código de ' . APP_NAME, "Tu código para cambiar la contraseña es: $code\nVence en 15 minutos.\nSi no fuiste tú, ignora este mensaje.");
    if (DEBUG_RETURN_CODE) $out['code'] = $code;
  }
  return $out;
}
function h_auth_resetPassword(array $in) {
  $pass = (string)($in['password'] ?? '');
  if (strlen($pass) < 6) jerr('La contraseña debe tener al menos 6 caracteres');
  $u = find_account(s($in, 'q', 190));
  $r = $u ? row('SELECT * FROM password_resets WHERE user_id = ? AND expires_at > ? ORDER BY id DESC LIMIT 1', [$u['id'], now()]) : null;
  if (!$r || $r['attempts'] >= 5) jerr('El código es incorrecto o venció');
  if (!password_verify(trim((string)($in['code'] ?? '')), $r['code_hash'])) {
    q('UPDATE password_resets SET attempts = attempts + 1 WHERE id = ?', [$r['id']]);
    jerr('El código es incorrecto o venció');
  }
  q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
  q('DELETE FROM password_resets WHERE user_id = ?', [$u['id']]);
  return true;
}
function h_auth_changePassword(array $in) {
  $u = need_user(); $new = (string)($in['next'] ?? '');
  if (strlen($new) < 6) jerr('La nueva contraseña debe tener al menos 6 caracteres');
  if ($u['pass_hash'] && !password_verify((string)($in['current'] ?? ''), $u['pass_hash'])) jerr('La contraseña actual no es correcta');
  q('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
  return true;
}
function h_auth_changeEmail(array $in) {
  $u = need_user(); $email = norm_email(s($in, 'email'));
  if (!valid_email($email)) jerr('Correo no válido');
  if ($u['pass_hash'] && !password_verify((string)($in['password'] ?? ''), $u['pass_hash'])) jerr('La contraseña no es correcta');
  if (val('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $u['id']])) jerr('Ese correo ya existe');
  q('UPDATE users SET email = ? WHERE id = ?', [$email, $u['id']]);
  return true;
}
function h_auth_deleteAccount(array $in) {
  $u = need_user(); $id = (int)$u['id'];
  if ($u['pass_hash'] && !password_verify((string)($in['password'] ?? ''), $u['pass_hash'])) jerr('La contraseña no es correcta');
  if ($u['role'] === 'admin' && (int)val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND blocked = 0") <= 1) jerr('No puedes eliminar al único administrador');
  $photos = []; foreach (rows('SELECT photos FROM listings WHERE user_id = ?', [$id]) as $l) $photos = array_merge($photos, json_arr($l['photos']));
  $vf = rows('SELECT doc_path, selfie_path FROM verification_requests WHERE user_id = ?', [$id]);
  $imgs = array_column(rows('SELECT image FROM messages WHERE sender_id = ? AND image IS NOT NULL', [$id]), 'image');
  q('DELETE FROM users WHERE id = ?', [$id]);             // cascada: anuncios, chats, favoritos, calificaciones...
  rm_files('listing', $photos); rm_file('avatar', $u['avatar']); rm_files('chat', $imgs);
  foreach ($vf as $v) { rm_file('vf', $v['doc_path']); rm_file('vf', $v['selfie_path']); }
  start_session(); $_SESSION = []; @session_destroy();
  return true;
}

/* =============================================================== CATÁLOGOS */
function h_catalog_categories(array $in) {
  $u = me(); $all = !empty($in['all']) && $u && $u['role'] === 'admin';
  $rs = rows('SELECT * FROM categories' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY sort, created_at');
  return array_map(fn($c) => [$c['id'], $c['name'], $c['icon'], ['active' => (bool)$c['active'], 'base' => (bool)$c['is_base']]], $rs);
}
function h_catalog_addCategory(array $in) {
  need_admin(); $name = s($in, 'name', 22);
  if (mb_strlen($name) < 2) jerr('Escribe un nombre (mín. 2 letras)');
  if (val('SELECT 1 FROM categories WHERE name = ?', [$name])) jerr('Esa categoría ya existe');
  $id = 'k' . time();
  q('INSERT INTO categories (id, name, icon) VALUES (?,?,?)', [$id, $name, preg_replace('/[^a-z0-9_-]/i', '', s($in, 'icon', 20)) ?: 'tag']);
  return [$id, $name];
}
function h_catalog_setCategoryActive(array $in) { need_admin(); q('UPDATE categories SET active = ? WHERE id = ?', [empty($in['active']) ? 0 : 1, s($in, 'id', 20)]); return true; }
function h_catalog_removeCategory(array $in) {
  need_admin(); $id = s($in, 'id', 20);
  if (val('SELECT is_base FROM categories WHERE id = ?', [$id])) jerr('Las categorías base no se pueden eliminar');
  if (val('SELECT 1 FROM listings WHERE category_id = ? LIMIT 1', [$id])) jerr('Tiene anuncios; mejor ocúltala');
  q('DELETE FROM categories WHERE id = ?', [$id]); return true;
}
function h_catalog_municipalities(array $in) { return array_map(fn($m) => [$m['name'], (float)$m['lat'], (float)$m['lng']], rows('SELECT * FROM municipalities ORDER BY name')); }
function h_catalog_barrios(array $in) { return array_column(rows('SELECT name FROM barrios ORDER BY name'), 'name'); }

/* =============================================================== PERFILES */
function h_profiles_get(array $in) { $u = row('SELECT * FROM users WHERE id = ?', [(int)($in['id'] ?? 0)]); return $u ? m_user($u) : null; }
function h_profiles_me(array $in) { $u = me(); return $u ? m_user($u, true) : null; }
function h_profiles_update(array $in) {
  $u = need_user(); $id = (int)$u['id']; $set = []; $p = [];
  if (array_key_exists('name', $in)) { $v = s($in, 'name', 40); if ($v === '') jerr('Escribe tu nombre'); $set[] = 'name = ?'; $p[] = $v; }
  if (array_key_exists('uname', $in)) {
    $v = s($in, 'uname', 20);
    if ($v !== '') { if (!valid_uname($v)) jerr('Usuario: 3 a 20 letras, números, punto o guion bajo'); if (val('SELECT 1 FROM users WHERE uname = ? AND id <> ?', [$v, $id])) jerr('Ese nombre de usuario ya está en uso'); }
    $set[] = 'uname = ?'; $p[] = $v ?: null;
  }
  if (array_key_exists('bio', $in)) { $set[] = 'bio = ?'; $p[] = s($in, 'bio', 240) ?: null; }
  if (array_key_exists('mun', $in)) { $v = s($in, 'mun', 60); if (!val('SELECT 1 FROM municipalities WHERE name = ?', [$v])) jerr('Municipio no válido'); $set[] = 'mun = ?'; $p[] = $v; }
  if (array_key_exists('barrio', $in)) { $set[] = 'barrio = ?'; $p[] = s($in, 'barrio', 80) ?: null; }
  if (array_key_exists('showTel', $in)) { $set[] = 'show_tel = ?'; $p[] = empty($in['showTel']) ? 0 : 1; }
  if (array_key_exists('tel', $in)) { $v = s($in, 'tel', 30); if ($v !== '' && strlen(digits($v)) < 7) jerr('Teléfono no válido'); $set[] = 'tel = ?'; $p[] = $v ?: null; }
  if ($set) { $p[] = $id; q('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?', $p); }   // solo columnas permitidas: nunca role/blocked/vf
  return m_user(row('SELECT * FROM users WHERE id = ?', [$id]), true);
}
function h_profiles_setAvatar(array $in) {
  $u = need_user(); $path = save_image((string)($in['file'] ?? ''), 'avatar', (string)$u['id']);
  q('UPDATE users SET avatar = ? WHERE id = ?', [$path, $u['id']]); rm_file('avatar', $u['avatar']);
  return img_url('avatar', $path);
}
function h_profiles_removeAvatar(array $in) { $u = need_user(); q('UPDATE users SET avatar = NULL WHERE id = ?', [$u['id']]); rm_file('avatar', $u['avatar']); return true; }
function h_profiles_completeOnboarding(array $in) {
  $u = need_user();
  if (!empty($in['avatar'])) h_profiles_setAvatar(['file' => $in['avatar']]);
  h_profiles_update(['name' => $in['name'] ?? $u['name'], 'uname' => $in['uname'] ?? ($u['uname'] ?? '')]);
  q('UPDATE users SET onboarding = 0 WHERE id = ?', [$u['id']]);
  return true;
}
function h_profiles_blockedIds(array $in) {
  $id = (int)need_user()['id']; $r = rows('SELECT blocker_id, blocked_id FROM user_blocks WHERE blocker_id = ? OR blocked_id = ?', [$id, $id]);
  return ['iBlocked' => array_values(array_map(fn($x) => (int)$x['blocked_id'], array_filter($r, fn($x) => (int)$x['blocker_id'] === $id))),
          'blockedMe' => array_values(array_map(fn($x) => (int)$x['blocker_id'], array_filter($r, fn($x) => (int)$x['blocked_id'] === $id)))];
}
function h_profiles_block(array $in) {
  $id = (int)need_user()['id']; $o = (int)($in['id'] ?? 0);
  if ($o === $id || !val('SELECT 1 FROM users WHERE id = ?', [$o])) jerr('Usuario no válido');
  if (is_admin_id($o)) jerr('No puedes bloquear a un administrador');
  q('INSERT IGNORE INTO user_blocks (blocker_id, blocked_id) VALUES (?,?)', [$id, $o]); return true;
}
function h_profiles_unblock(array $in) { q('DELETE FROM user_blocks WHERE blocker_id = ? AND blocked_id = ?', [need_user()['id'], (int)($in['id'] ?? 0)]); return true; }

/* =============================================================== ANUNCIOS */
/** Búsqueda de anuncios activos. $max = tope por página (100 desde la API pública; boot usa más). */
function search_listings(array $in, int $max = 100): array {
  $u = me(); $uid = $u ? (int)$u['id'] : 0;
  $w = ["l.status = 'ok'", 'l.paused = 0', 'l.sold = 0', 'u.blocked = 0']; $p = [];
  if (s($in, 'cat', 20) !== '') { $w[] = 'l.category_id = ?'; $p[] = s($in, 'cat', 20); }
  if (s($in, 'mun', 60) !== '') { $w[] = 'l.mun = ?'; $p[] = s($in, 'mun', 60); }
  if ((int)($in['min'] ?? 0) > 0) { $w[] = 'l.price > 0 AND l.price >= ?'; $p[] = (int)$in['min']; }
  if ((int)($in['max'] ?? 0) > 0) { $w[] = 'l.price > 0 AND l.price <= ?'; $p[] = (int)$in['max']; }
  if (s($in, 'barrio', 80) !== '') { $w[] = 'l.barrio LIKE ?'; $p[] = '%' . addcslashes(s($in, 'barrio', 80), '%_\\') . '%'; }
  if (!empty($in['foto'])) $w[] = "l.photos <> '[]'";
  if ((int)($in['before'] ?? 0) > 0) { $w[] = 'l.id < ?'; $p[] = (int)$in['before']; }   // cursor para paginar el feed (orden reciente)
  if ($uid) { $w[] = 'NOT EXISTS (SELECT 1 FROM user_blocks b WHERE (b.blocker_id = ? AND b.blocked_id = l.user_id) OR (b.blocker_id = l.user_id AND b.blocked_id = ?))'; array_push($p, $uid, $uid); }
  $stop = ['de', 'el', 'la', 'los', 'las', 'en', 'un', 'una', 'con', 'para', 'por', 'del', 'al', 'que', 'se', 'mi', 'busco', 'quiero', 'necesito'];
  $words = array_slice(array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower(s($in, 'q', 100))) ?: [], fn($x) => mb_strlen($x) > 1 && !in_array($x, $stop, true))), 0, 6);
  foreach ($words as $wd) {      // la colación utf8mb4_unicode_ci ignora tildes y mayúsculas: "malecon" encuentra "malecón"
    $w[] = '(l.title LIKE ? OR l.description LIKE ? OR l.barrio LIKE ? OR l.mun LIKE ? OR c.name LIKE ?)';
    $like = '%' . addcslashes($wd, '%_\\') . '%'; array_push($p, $like, $like, $like, $like, $like);
  }
  $ord = match (s($in, 'ord', 10)) { 'menor' => 'CASE WHEN l.price = 0 THEN 9223372036854775807 ELSE l.price END ASC, l.id DESC', 'mayor' => 'l.price DESC, l.id DESC', default => 'l.created_at DESC, l.id DESC' };
  $lim = max(1, min($max, (int)($in['limit'] ?? 24))); $off = max(0, (int)($in['offset'] ?? 0));
  $sql = "SELECT l.* FROM listings l JOIN users u ON u.id = l.user_id JOIN categories c ON c.id = l.category_id WHERE " . implode(' AND ', $w) . " ORDER BY $ord LIMIT $lim OFFSET $off";
  return m_listings(rows($sql, $p));
}
function h_listings_search(array $in) { return search_listings($in, 100); }
/** Feed paginado por cursor: { items, next } — next es el id para pedir la página siguiente (o null si no hay más). */
function h_listings_feed(array $in) {
  $lim = max(1, min(100, (int)($in['limit'] ?? 24)));
  $in['limit'] = $lim; $in['ord'] = 'rec';
  $items = search_listings($in, 100);
  return ['items' => $items, 'next' => count($items) === $lim ? $items[count($items) - 1]['id'] : null];
}
function listing_visible(array $r): bool {
  if ($r['status'] === 'ok' && !$r['paused'] && !$r['sold'] && !val('SELECT blocked FROM users WHERE id = ?', [$r['user_id']])) return true;
  $u = me(); if (!$u) return false;
  return $u['role'] === 'admin' || (int)$u['id'] === (int)$r['user_id']
    || (bool)val('SELECT 1 FROM conversations WHERE listing_id = ? AND (user_a = ? OR user_b = ?)', [$r['id'], $u['id'], $u['id']]);
}
function h_listings_get(array $in) {
  $r = row('SELECT * FROM listings WHERE id = ?', [(int)($in['id'] ?? 0)]);
  return ($r && listing_visible($r)) ? m_listings([$r])[0] : null;
}
function h_listings_mine(array $in) { return m_listings(rows('SELECT * FROM listings WHERE user_id = ? ORDER BY created_at DESC', [need_user()['id']])); }
function h_listings_bySeller(array $in) {
  return m_listings(rows("SELECT l.* FROM listings l JOIN users u ON u.id = l.user_id WHERE l.user_id = ? AND l.status = 'ok' AND l.paused = 0 AND l.sold = 0 AND u.blocked = 0 ORDER BY l.created_at DESC", [(int)($in['id'] ?? 0)]));
}
function listing_fields(array $in, array $u): array {
  $t = s($in, 't', 150); if ($t === '') jerr('Escribe un título');
  $c = s($in, 'c', 20); if (!val('SELECT 1 FROM categories WHERE id = ? AND active = 1', [$c])) jerr('Elige una categoría válida');
  $mun = s($in, 'mun', 60) ?: $u['mun']; if (!val('SELECT 1 FROM municipalities WHERE name = ?', [$mun])) $mun = $u['mun'];
  return ['title' => $t, 'category_id' => $c, 'price' => max(0, min(9_000_000_000_000, (int)($in['p'] ?? 0))), 'barrio' => s($in, 'loc', 80), 'mun' => $mun, 'description' => s($in, 'd', 4000) ?: 'Sin descripción.'];
}
/** Fotos por anuncio: 4 en general; Servicios admite hasta 12 (trabajos terminados, el local, las herramientas). */
function listing_photo_max(string $cat): int { return $cat === 'srv' ? 12 : 4; }
function h_listings_create(array $in) {
  $u = need_user(); $f = listing_fields($in, $u);
  $ph = is_array($in['ph'] ?? null) ? array_slice(array_values($in['ph']), 0, listing_photo_max($f['category_id'])) : [];
  if (count($ph) < 1) jerr('Agrega al menos una foto real');
  $paths = []; foreach ($ph as $d) $paths[] = save_image((string)$d, 'listing', (string)$u['id']);
  try {
    q("INSERT INTO listings (user_id, category_id, title, price, barrio, mun, description, photos, status) VALUES (?,?,?,?,?,?,?,?,?)",
      [$u['id'], $f['category_id'], $f['title'], $f['price'], $f['barrio'], $f['mun'], $f['description'], json_encode($paths), $f['category_id'] === 'srv' ? 'ok' : 'pend']);   // Servicios se publica sin revisión; el resto pasa por el administrador
  } catch (Throwable $e) { rm_files('listing', $paths); throw $e; }
  $id = (int)db()->lastInsertId();
  if ($f['category_id'] !== 'srv') notify_admins('Nuevo anuncio por revisar', '«' . $f['title'] . '»', ['tab' => 'admin']);
  return m_listings([row('SELECT * FROM listings WHERE id = ?', [$id])])[0];
}
function h_listings_update(array $in) {
  $u = need_user(); $id = (int)($in['id'] ?? 0);
  $r = row('SELECT * FROM listings WHERE id = ? AND user_id = ?', [$id, $u['id']]);
  if (!$r) jerr('Anuncio no encontrado', 404);
  $f = listing_fields($in, $u); $old = json_arr($r['photos']); $new = []; $fresh = [];
  foreach (array_slice(array_values(is_array($in['ph'] ?? null) ? $in['ph'] : []), 0, listing_photo_max($f['category_id'])) as $d) {
    $d = (string)$d;
    if (str_starts_with($d, 'data:')) { $x = save_image($d, 'listing', (string)$u['id']); $new[] = $x; $fresh[] = $x; }
    else { $rel = rel_of('listing', $d); if (in_array($rel, $old, true)) $new[] = $rel; }   // solo se aceptan fotos que ya eran suyas
  }
  if (!$new) { rm_files('listing', $fresh); jerr('Deja al menos una foto'); }
  $changed = $f['title'] !== $r['title'] || $f['category_id'] !== $r['category_id'] || $f['price'] !== (int)$r['price'] || $f['barrio'] !== $r['barrio']
    || $f['mun'] !== $r['mun'] || $f['description'] !== $r['description'] || $new !== $old;
  $status = ($f['category_id'] === 'srv' && $r['status'] !== 'rej') ? 'ok' : ($changed ? 'pend' : $r['status']);   // Servicios nunca vuelve a revisión
  q('UPDATE listings SET title=?, category_id=?, price=?, barrio=?, mun=?, description=?, photos=?, status=?, paused=?, reviewed_by=?, reviewed_at=? WHERE id=?',
    [$f['title'], $f['category_id'], $f['price'], $f['barrio'], $f['mun'], $f['description'], json_encode($new), $status, $changed ? 0 : $r['paused'],
     ($changed && $status === 'pend') ? null : $r['reviewed_by'], ($changed && $status === 'pend') ? null : $r['reviewed_at'], $id]);
  rm_files('listing', array_diff($old, $new));
  if ($changed && $status === 'pend' && $r['status'] !== 'pend') notify_admins('Anuncio editado por revisar', '«' . $f['title'] . '»', ['tab' => 'admin']);   // al editar vuelve a revisión
  return m_listings([row('SELECT * FROM listings WHERE id = ?', [$id])])[0];
}
function h_listings_setPaused(array $in) { q("UPDATE listings SET paused = ? WHERE id = ? AND user_id = ? AND status = 'ok'", [empty($in['paused']) ? 0 : 1, (int)($in['id'] ?? 0), need_user()['id']]); return true; }
function h_listings_setSold(array $in) { q('UPDATE listings SET sold = ?, paused = 0 WHERE id = ? AND user_id = ?', [empty($in['sold']) ? 0 : 1, (int)($in['id'] ?? 0), need_user()['id']]); return true; }
function h_listings_remove(array $in) {
  $u = need_user(); $r = row('SELECT * FROM listings WHERE id = ?', [(int)($in['id'] ?? 0)]);
  if (!$r || ((int)$r['user_id'] !== (int)$u['id'] && $u['role'] !== 'admin')) jerr('Anuncio no encontrado', 404);
  q('DELETE FROM listings WHERE id = ?', [$r['id']]); rm_files('listing', json_arr($r['photos']));
  return true;
}
function h_listings_bumpView(array $in) { $u = me(); q("UPDATE listings SET view_count = view_count + 1 WHERE id = ? AND status = 'ok' AND user_id <> ?", [(int)($in['id'] ?? 0), $u ? $u['id'] : 0]); return true; }
function h_listings_pending(array $in) { need_admin(); return m_listings(rows("SELECT * FROM listings WHERE status = 'pend' ORDER BY created_at")); }
function h_listings_counts(array $in) {
  need_admin(); $o = ['pend' => 0, 'ok' => 0, 'rej' => 0];
  foreach (rows('SELECT status, COUNT(*) n FROM listings GROUP BY status') as $x) $o[$x['status']] = (int)$x['n'];
  return $o;
}
function h_listings_decide(array $in) {
  $a = need_admin(); $st = s($in, 'status', 3);
  if (!in_array($st, ['ok', 'rej'], true)) jerr('Estado no válido');
  $r = row('SELECT * FROM listings WHERE id = ?', [(int)($in['id'] ?? 0)]);
  if (!$r) jerr('Anuncio no encontrado', 404);
  if ($r['status'] === $st) return true;
  q('UPDATE listings SET status = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?', [$st, $a['id'], now(), $r['id']]);
  $ret = $st === 'rej' && !empty($in['retired']);   // retirado por un reporte (no por la revisión inicial)
  if ($st === 'ok') notify((int)$r['user_id'], 'Anuncio aprobado', '«' . $r['title'] . '» ya está publicado en ChocoMarket.', ['tab' => 'profile']);
  elseif ($ret) notify((int)$r['user_id'], 'Anuncio retirado', '«' . $r['title'] . '» fue retirado por el equipo de ChocoMarket.', ['tab' => 'profile']);
  else notify((int)$r['user_id'], 'Anuncio rechazado', '«' . $r['title'] . '» no fue aprobado. Revisa tu anuncio y vuelve a enviarlo.', ['tab' => 'profile']);
  log_act($st, ($ret ? 'Retiró' : ($st === 'ok' ? 'Aprobó' : 'Rechazó')) . ' el anuncio «' . $r['title'] . '»');
  return true;
}

/* =============================================================== FAVORITOS */
function h_favorites_ids(array $in) { return array_map('intval', array_column(rows('SELECT listing_id FROM favorites WHERE user_id = ?', [need_user()['id']]), 'listing_id')); }
function h_favorites_add(array $in) {
  $u = need_user(); $id = (int)($in['id'] ?? 0); $r = row('SELECT * FROM listings WHERE id = ?', [$id]);
  if (!$r || !listing_visible($r)) jerr('Anuncio no encontrado', 404);
  if (q('INSERT IGNORE INTO favorites (user_id, listing_id) VALUES (?,?)', [$u['id'], $id])->rowCount()) q('UPDATE listings SET fav_count = fav_count + 1 WHERE id = ?', [$id]);
  return true;
}
function h_favorites_remove(array $in) {
  $id = (int)($in['id'] ?? 0);
  if (q('DELETE FROM favorites WHERE user_id = ? AND listing_id = ?', [need_user()['id'], $id])->rowCount()) q('UPDATE listings SET fav_count = GREATEST(fav_count - 1, 0) WHERE id = ?', [$id]);
  return true;
}
function h_favorites_list(array $in) {
  return m_listings(rows("SELECT l.* FROM listings l JOIN favorites f ON f.listing_id = l.id JOIN users u ON u.id = l.user_id
                          WHERE f.user_id = ? AND l.status = 'ok' AND l.paused = 0 AND l.sold = 0 AND u.blocked = 0 ORDER BY f.created_at DESC", [need_user()['id']]));
}