-- =====================================================================
-- ChocoMarket · database.sql   (MySQL 8 / MariaDB 10.4+)
-- Importar en phpMyAdmin (pestaña "Importar") sobre una base ya creada,
-- o:  mysql -u USUARIO -p NOMBRE_BASE < database.sql
-- Se puede ejecutar de nuevo sin borrar datos (CREATE IF NOT EXISTS / INSERT IGNORE).
-- =====================================================================
SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ---------- Catálogos ----------
CREATE TABLE IF NOT EXISTS municipalities (
  name VARCHAR(60) NOT NULL PRIMARY KEY,
  lat DECIMAL(8,5) NOT NULL,
  lng DECIMAL(8,5) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS barrios (
  name VARCHAR(80) NOT NULL PRIMARY KEY
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
  id VARCHAR(20) NOT NULL PRIMARY KEY,               -- 'arr','prop'... o 'k<timestamp>' si es personalizada
  name VARCHAR(22) NOT NULL UNIQUE,
  icon VARCHAR(20) NOT NULL DEFAULT 'tag',
  is_base TINYINT(1) NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  sort INT NOT NULL DEFAULT 100,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Usuarios (antes cm_users). La clave se guarda con password_hash() de PHP, nunca en texto plano ----------
CREATE TABLE IF NOT EXISTS users (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  pass_hash VARCHAR(255) NULL,                        -- NULL si solo entra con Google
  google_sub VARCHAR(64) NULL UNIQUE,
  name VARCHAR(40) NOT NULL,
  uname VARCHAR(20) NULL UNIQUE,
  bio VARCHAR(240) NULL,
  avatar VARCHAR(255) NULL,
  mun VARCHAR(60) NOT NULL DEFAULT 'Quibdó',
  barrio VARCHAR(80) NULL,
  role ENUM('user','admin') NOT NULL DEFAULT 'user',
  blocked TINYINT(1) NOT NULL DEFAULT 0,
  vf ENUM('none','pend','ok','rej') NOT NULL DEFAULT 'none',
  vf_why VARCHAR(255) NULL,
  show_tel TINYINT(1) NOT NULL DEFAULT 0,
  tel VARCHAR(30) NULL,
  terms_at DATETIME NULL,
  provider VARCHAR(10) NOT NULL DEFAULT 'email',
  onboarding TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY users_role_idx (role),
  CONSTRAINT users_mun_fk FOREIGN KEY (mun) REFERENCES municipalities(name) ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_blocks (
  blocker_id BIGINT UNSIGNED NOT NULL,
  blocked_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (blocker_id, blocked_id),
  KEY ub_blocked_idx (blocked_id),
  FOREIGN KEY (blocker_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (blocked_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS verification_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  doc_path VARCHAR(255) NULL,                         -- carpeta privada storage/vf (se borra al terminar)
  selfie_path VARCHAR(255) NULL,
  status ENUM('pend','ok','rej') NOT NULL DEFAULT 'pend',
  reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  KEY vr_status_idx (status, created_at),
  KEY vr_user_idx (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS password_resets (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  code_hash VARCHAR(255) NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  expires_at DATETIME NOT NULL,
  KEY pr_user_idx (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  k VARCHAR(190) NOT NULL,                            -- ip|correo
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY la_idx (k, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Anuncios (antes cm_listings) ----------
CREATE TABLE IF NOT EXISTS listings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  category_id VARCHAR(20) NOT NULL,
  title VARCHAR(150) NOT NULL,
  price BIGINT UNSIGNED NOT NULL DEFAULT 0,           -- 0 = "A convenir"
  barrio VARCHAR(80) NOT NULL DEFAULT '',
  mun VARCHAR(60) NOT NULL DEFAULT 'Quibdó',
  description TEXT NOT NULL,
  photos TEXT NOT NULL,                               -- JSON: rutas relativas dentro de uploads/listing (máx. 4)
  status ENUM('pend','ok','rej') NOT NULL DEFAULT 'pend',
  paused TINYINT(1) NOT NULL DEFAULT 0,
  sold TINYINT(1) NOT NULL DEFAULT 0,
  view_count INT UNSIGNED NOT NULL DEFAULT 0,
  chat_count INT UNSIGNED NOT NULL DEFAULT 0,
  fav_count INT UNSIGNED NOT NULL DEFAULT 0,
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY l_feed_idx (status, paused, sold, created_at),
  KEY l_user_idx (user_id, created_at),
  KEY l_cat_idx (category_id),
  KEY l_mun_idx (mun),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (category_id) REFERENCES categories(id) ON UPDATE CASCADE,
  FOREIGN KEY (mun) REFERENCES municipalities(name) ON UPDATE CASCADE,
  FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS favorites (
  user_id BIGINT UNSIGNED NOT NULL,
  listing_id BIGINT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, listing_id),
  KEY f_listing_idx (listing_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (listing_id) REFERENCES listings(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Chat (antes cm_chats) ----------
CREATE TABLE IF NOT EXISTS conversations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  pair_key VARCHAR(64) NOT NULL UNIQUE,               -- anuncio-menor-mayor: evita hilos duplicados
  listing_id BIGINT UNSIGNED NULL,
  user_a BIGINT UNSIGNED NOT NULL,
  user_b BIGINT UNSIGNED NOT NULL,
  a_read_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  b_read_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  last_message_at DATETIME(3) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY c_a_idx (user_a, last_message_at),
  KEY c_b_idx (user_b, last_message_at),
  FOREIGN KEY (listing_id) REFERENCES listings(id) ON DELETE SET NULL,
  FOREIGN KEY (user_a) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (user_b) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS messages (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  conversation_id BIGINT UNSIGNED NOT NULL,
  sender_id BIGINT UNSIGNED NOT NULL,
  body VARCHAR(2000) NULL,
  image VARCHAR(255) NULL,                            -- storage/chat (privado)
  created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY m_conv_idx (conversation_id, id),
  FOREIGN KEY (conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
  FOREIGN KEY (sender_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Calificaciones anónimas (antes cm_rates) ----------
CREATE TABLE IF NOT EXISTS ratings (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  to_user BIGINT UNSIGNED NOT NULL,
  from_user BIGINT UNSIGNED NOT NULL,
  stars TINYINT UNSIGNED NOT NULL,
  comment VARCHAR(280) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY r_pair_uq (to_user, from_user),
  FOREIGN KEY (to_user) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (from_user) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Reportes (antes cm_reports) ----------
CREATE TABLE IF NOT EXISTS reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  type ENUM('ad','user','app') NOT NULL,
  target_listing_id BIGINT UNSIGNED NULL,             -- sin FK: si borran el anuncio, el reporte queda
  target_user_id BIGINT UNSIGNED NULL,
  owner_id BIGINT UNSIGNED NULL,
  reporter_id BIGINT UNSIGNED NULL,
  reason VARCHAR(120) NOT NULL,
  detail VARCHAR(400) NOT NULL,
  status ENUM('open','done') NOT NULL DEFAULT 'open',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_by BIGINT UNSIGNED NULL,
  resolved_at DATETIME NULL,
  KEY rp_status_idx (status, created_at),
  FOREIGN KEY (target_user_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (reporter_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Avisos y publicidad (antes cm_avisos / cm_ads) ----------
CREATE TABLE IF NOT EXISTS announcements (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(120) NOT NULL,
  message VARCHAR(600) NOT NULL,
  expires_at DATETIME NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ads (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  title VARCHAR(40) NOT NULL,
  short_text VARCHAR(80) NULL,
  description VARCHAR(500) NULL,
  address VARCHAR(80) NULL,
  whatsapp VARCHAR(30) NULL,
  fallback_idx TINYINT NULL,
  photos TEXT NOT NULL,                               -- JSON, uploads/ad
  active TINYINT(1) NOT NULL DEFAULT 1,
  view_count INT UNSIGNED NOT NULL DEFAULT 0,
  expires_at DATETIME NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Reseñas de la app (antes cm_rvc / cm_rq) ----------
CREATE TABLE IF NOT EXISTS review_campaigns (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  question VARCHAR(90) NOT NULL,
  seconds SMALLINT UNSIGNED NOT NULL DEFAULT 5,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS review_responses (
  campaign_id BIGINT UNSIGNED NOT NULL,
  user_id BIGINT UNSIGNED NOT NULL,
  status ENUM('done','skip','miss') NOT NULL,
  stars TINYINT UNSIGNED NULL,
  comment VARCHAR(300) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (campaign_id, user_id),
  FOREIGN KEY (campaign_id) REFERENCES review_campaigns(id) ON DELETE CASCADE,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------- Notificaciones, push, bitácora, métricas ----------
CREATE TABLE IF NOT EXISTS notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(160) NOT NULL,
  body VARCHAR(140) NULL,
  data TEXT NULL,                                     -- JSON con tab y th, para enrutar al tocar
  delivered TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY n_user_idx (user_id, delivered, id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS push_subscriptions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id BIGINT UNSIGNED NOT NULL,
  endpoint_hash CHAR(64) NOT NULL UNIQUE,
  subscription TEXT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY ps_user_idx (user_id),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS activity_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_id BIGINT UNSIGNED NULL,
  actor_name VARCHAR(40) NULL,
  kind VARCHAR(10) NOT NULL,                          -- ok rej vf vfr vfx blk rep adm
  text VARCHAR(300) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY al_idx (created_at),
  FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS metrics (
  k VARCHAR(4) NOT NULL PRIMARY KEY,
  v BIGINT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
-- DATOS INICIALES
-- =====================================================================
INSERT IGNORE INTO municipalities (name, lat, lng) VALUES
  ('Acandí', 8.52, -77.28),
  ('Alto Baudó', 5.29, -77.09),
  ('Atrato', 5.52, -76.63),
  ('Bagadó', 5.41, -76.4),
  ('Bahía Solano', 6.22, -77.41),
  ('Bajo Baudó', 4.95, -77.37),
  ('Belén de Bajirá', 7.37, -76.72),
  ('Bojayá', 6.55, -76.89),
  ('Cantón de San Pablo', 5.33, -76.73),
  ('Cértegui', 5.37, -76.62),
  ('Condoto', 5.09, -76.65),
  ('El Carmen de Atrato', 5.9, -76.15),
  ('El Litoral del San Juan', 4.25, -77.37),
  ('Istmina', 5.16, -76.68),
  ('Juradó', 7.11, -77.76),
  ('Lloró', 5.5, -76.53),
  ('Medio Atrato', 5.99, -76.69),
  ('Medio Baudó', 5.07, -76.95),
  ('Medio San Juan', 5.1, -76.67),
  ('Nóvita', 4.95, -76.63),
  ('Nuquí', 5.71, -77.27),
  ('Quibdó', 5.69, -76.66),
  ('Río Iró', 5.24, -76.57),
  ('Río Quito', 5.4, -76.58),
  ('Riosucio', 7.44, -77.11),
  ('San José del Palmar', 4.9, -76.23),
  ('Sipí', 4.65, -76.63),
  ('Tadó', 5.27, -76.56),
  ('Unguía', 8.02, -77.08),
  ('Unión Panamericana', 5.3, -76.63);

INSERT IGNORE INTO barrios (name) VALUES
  ('Centro'), ('Cabí'), ('Kennedy'), ('Niño Jesús'), ('Yesca Grande'), ('Los Álamos'), ('La Playita'), ('Barrio Obapo');

INSERT IGNORE INTO categories (id, name, icon, is_base, sort) VALUES
  ('arr','Arriendos','home',1,1), ('prop','Propiedades','building',1,2), ('sol','Solares','tree',1,3),
  ('veh','Vehículos','car',1,4), ('ele','Electro','fridge',1,5), ('cel','Celulares','phone',1,6),
  ('rop','Ropa','shirt',1,7), ('emp','Empleos','case',1,8), ('srv','Servicios','wrench',1,9);

INSERT IGNORE INTO metrics (k, v) VALUES ('v',0),('g',0),('a',0),('c',0),('f',0),('w',0),('p',0),('r',0),('ao',0),('co',0);

INSERT INTO announcements (title, message)
SELECT 'Bienvenido a ChocoMarket', 'Publica gratis y compra con seguridad. Un administrador revisa cada anuncio.'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM announcements);

INSERT INTO ads (title, short_text, description, address, fallback_idx, photos)
SELECT 'Restaurante Atrato', 'Pescado fresco y platos del Pacífico todos los días.',
  'Cocina del Pacífico frente al río Atrato: pescado fresco, sancocho, arroz con coco y jugos naturales. Atendemos todos los días.',
  'Malecón, Centro, Quibdó', 2, '[]'
FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM ads);

-- El primer administrador se crea por consola (NO existe un admin con clave 'admin123'):
--   php crear_admin.php tu-correo@dominio.com UnaClaveSegura "Administrador"

-- ChocoMarket · crear (o promover) al administrador yohanprado04@gmail.com
-- Ejecútalo en phpMyAdmin > pestaña SQL. Si el correo ya existe, esa cuenta pasa a administrador y cambia su clave.
INSERT INTO users (email, pass_hash, name, uname, role, terms_at)
VALUES ('yohanprado04@gmail.com', '$2y$10$Kv1r.Jz1PAzw1hgGjhqmRuq/eRn.7IjSXXymKOKgBEsUPVmmXylTy', 'Yohan Prado', 'yohanprado04', 'admin', NOW())
ON DUPLICATE KEY UPDATE role = 'admin', blocked = 0, vf = 'none', pass_hash = VALUES(pass_hash);