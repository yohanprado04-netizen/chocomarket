<?php
declare(strict_types=1);
defined('CM_API') or exit;
/* handlers_3.php — arranque en una sola petición (app.boot), perfiles por lote y alta de administradores.
 * Se agregó para conectar el frontend (store.js) sin hacer una petición por cada dato. */

const BOOT_FEED_MAX   = 500;   // anuncios activos que se cargan al arrancar (luego: paginación con listings.feed)
const BOOT_MSGS_EACH  = 30;    // últimos mensajes por conversación al arrancar
const MANY_MAX        = 200;   // ids por petición en profiles.many

/* ------------------------------------------------------------ perfiles por lote */
/** profiles.many { ids:[…] } -> perfiles públicos (un solo SELECT). Ignora ids repetidos o inexistentes. */
function h_profiles_many(array $in) {
  $ids = array_values(array_unique(array_filter(array_map('intval', is_array($in['ids'] ?? null) ? $in['ids'] : []), fn($i) => $i > 0)));
  $ids = array_slice($ids, 0, MANY_MAX);
  if (!$ids) return [];
  return array_map(fn($u) => m_user($u), rows('SELECT * FROM users WHERE id IN (' . in_list($ids) . ')', $ids));
}

/* ------------------------------------------------------------ administradores */
/** admin.createAdmin { name, email, password } — crea la cuenta ya como administrador (clave ≥ 8). */
function h_admin_createAdmin(array $in) {
  $a = need_admin();
  $name = s($in, 'name', 40); $email = norm_email(s($in, 'email')); $pass = (string)($in['password'] ?? '');
  if ($name === '') jerr('Escribe el nombre');
  if (!valid_email($email)) jerr('Correo no válido');
  if (strlen($pass) < 8 || strlen($pass) > 200) jerr('La contraseña debe tener al menos 8 caracteres');
  if (in_array(strtolower($pass), ['admin123', '12345678', 'password', '123456789'], true)) jerr('Esa contraseña es demasiado fácil de adivinar');
  if (val('SELECT 1 FROM users WHERE email = ?', [$email])) jerr('Ese correo ya existe');
  q("INSERT INTO users (email, pass_hash, name, uname, role, terms_at) VALUES (?,?,?,?, 'admin', ?)",
    [$email, password_hash($pass, PASSWORD_DEFAULT), $name, free_uname(explode('@', $email)[0]), now()]);
  $id = (int)db()->lastInsertId();
  log_act('adm', 'Creó un administrador: ' . $name);
  return m_user(row('SELECT * FROM users WHERE id = ?', [$id]), true);
}

/** admin.resetMetrics — pone en cero los contadores globales de la sección Métricas. */
function h_admin_resetMetrics(array $in) {
  need_admin();
  q('DELETE FROM metrics');
  log_act('met', 'Reinició los contadores de métricas');
  return true;
}

/* ------------------------------------------------------------ arranque */
/** Últimos mensajes de cada conversación, agrupados por id de conversación. */
function boot_messages(array $convIds): array {
  if (!$convIds) return [];
  $rs = rows('SELECT * FROM (SELECT m.*, ROW_NUMBER() OVER (PARTITION BY conversation_id ORDER BY id DESC) rn FROM messages m WHERE conversation_id IN (' . in_list($convIds) . ')) x WHERE rn <= ' . BOOT_MSGS_EACH . ' ORDER BY id', $convIds);
  $out = [];
  foreach ($rs as $m) $out[(int)$m['conversation_id']][] = map_msg($m);
  return $out;
}

/** app.boot — todo lo que la app necesita para pintar la primera pantalla, en UNA petición.
 *  Visitante: catálogos, avisos, publicidad y anuncios activos.
 *  Con sesión: además mi perfil, favoritos, mis anuncios, mis chats, bloqueos y calificaciones visibles.
 *  Administrador: además pendientes, reportes, usuarios, verificaciones, bitácora, métricas y reseñas. */
function h_app_boot(array $in) {
  $u = me(); $uid = $u ? (int)$u['id'] : 0; $admin = $u && $u['role'] === 'admin';

  /* anuncios: activos + los míos + mis favoritos + (admin) pendientes, sin repetir */
  $ls = search_listings(['limit' => BOOT_FEED_MAX], BOOT_FEED_MAX);
  $favIds = []; $blocks = ['iBlocked' => [], 'blockedMe' => []];
  if ($u) {
    foreach (array_merge(h_listings_mine([]), h_favorites_list([]), $admin ? h_listings_pending([]) : []) as $l) {
      $ls[] = $l;
    }
    $favIds = h_favorites_ids([]);
    $blocks = h_profiles_blockedIds([]);
  }
  $byId = []; foreach ($ls as $l) $byId[$l['id']] = $l;
  $ls = array_values($byId);
  usort($ls, fn($a, $b) => $b['ts'] <=> $a['ts'] ?: $b['id'] <=> $a['id']);

  /* chats */
  $chats = [];
  if ($u) {
    $list = h_chat_list([]);
    $msgs = boot_messages(array_map(fn($c) => (int)$c['id'], $list));
    foreach ($list as $c) $chats[] = ['id' => $c['id'], 'lid' => $c['lid'], 'listingTitle' => $c['listingTitle'], 'other' => $c['other'], 'unread' => $c['unread'], 'm' => $msgs[$c['id']] ?? []];
  }

  /* personas: dueños de anuncios, contactos del chat y yo. El administrador recibe todas las cuentas. */
  $users = [];
  if ($admin) {
    $users = h_admin_users([]);
  } else {
    $ids = [];
    foreach ($ls as $l) $ids[] = (int)$l['uid'];
    foreach ($chats as $c) $ids[] = (int)$c['other']['id'];
    foreach ($blocks['iBlocked'] as $i) $ids[] = (int)$i;
    $ids = array_values(array_unique(array_filter($ids)));
    $users = $ids ? array_map(fn($x) => m_user($x), rows('SELECT * FROM users WHERE id IN (' . in_list($ids) . ')', $ids)) : [];
    if ($u) $users[] = m_user($u, true);
  }

  /* calificaciones (anónimas: nunca traen quién las dio; "mine" marca las mías) */
  $uIds = array_values(array_unique(array_map(fn($x) => (int)$x['id'], $users)));
  $ratings = [];
  if ($uIds) {
    foreach (rows('SELECT id, to_user, from_user, stars, comment, created_at FROM ratings WHERE to_user IN (' . in_list($uIds) . ') ORDER BY id DESC', $uIds) as $r) {
      $ratings[] = ['id' => (int)$r['id'], 'to' => (int)$r['to_user'], 'n' => (int)$r['stars'], 't' => $r['comment'] ?? '', 'ts' => ms($r['created_at']), 'mine' => (int)$r['from_user'] === $uid];
    }
  }

  $out = [
    'now'      => (int)round(microtime(true) * 1000),
    'google'   => GOOGLE_CLIENT_ID,   // público por diseño; '' = acceso con Google desactivado
    'vapid'    => vapid_public(),     // llave pública para las notificaciones push; '' = push apagado
    'me'       => $u ? m_user($u, true) : null,
    'cats'     => h_catalog_categories(['all' => $admin]),
    'mun'      => h_catalog_municipalities([]),
    'barrios'  => h_catalog_barrios([]),
    'notices'  => $admin ? h_content_announcementsAll([]) : h_content_announcements([]),
    'ads'      => h_content_ads(['all' => $admin]),
    'listings' => $ls,
    'users'    => $users,
    'ratings'  => $ratings,
    'favs'     => $favIds,
    'blocks'   => $blocks,
    'chats'    => $chats,
    'reviews'  => [],
    'admin'    => null,
  ];

  if ($u && !$admin) {   // reseñas de la app que aún no he visto
    $out['reviews'] = array_map(fn($c) => ['id' => (int)$c['id'], 't' => $c['question'], 'sec' => (int)$c['seconds'], 'dts' => ms($c['created_at'])],
      rows('SELECT c.* FROM review_campaigns c WHERE c.active = 1 AND NOT EXISTS (SELECT 1 FROM review_responses r WHERE r.campaign_id = c.id AND r.user_id = ?) ORDER BY c.created_at DESC', [$uid]));
  }
  if ($admin) {
    $out['admin'] = [
      'pending'  => array_values(array_filter($ls, fn($l) => $l['s'] === 'pend')),
      'reports'  => h_reports_list([]),
      'vf'       => h_verification_pending([]),
      'activity' => h_admin_activity(['limit' => 100]),
      'metrics'  => h_admin_metrics([]),
      'reviews'  => h_reviews_results([]),
      'counts'   => h_listings_counts([]),
    ];
  }
  return $out;
}