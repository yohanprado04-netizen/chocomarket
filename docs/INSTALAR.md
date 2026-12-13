# ChocoMarket · Instalación con PHP + MySQL

Funciona en cualquier hosting con **cPanel** (Apache, PHP 8.1+, MySQL/MariaDB). No necesita Node, Composer ni servicios externos.

## Archivos y dónde van

Todos van en la **misma carpeta** donde ya tienes `app.js`, `style.css`, los íconos, etc. (normalmente `public_html`). Reemplaza `index.html` y `sw.js` por los nuevos.

| Archivo | Para qué sirve |
|---|---|
| `database.sql` | Crea las 21 tablas y los datos iniciales (**no se sube**, se importa) |
| `config.php` | **Tus datos**: clave de MySQL, correo, Google |
| `api.php` | Puerta de entrada de la API |
| `lib.php`, `handlers_1.php`, `handlers_2.php` | Lógica del servidor |
| `db.js` | Conexión desde la app (`window.DB`) |
| `htaccess.txt` | **Renómbralo a `.htaccess`** (protege archivos internos) |
| `bin/crear_admin.php` | Crea el primer administrador (solo consola) |
| `bin/cron_limpieza.php` | Limpieza diaria (solo consola) |
| `conexion-test.php` | Diagnóstico de instalación (**bórralo al terminar**) |
| `index.html`, `sw.js` | Los de siempre, ya con `db.js` y sin caché de la API |

## Pasos

1. **Base de datos** (cPanel › *Bases de datos MySQL*): crea una base y un usuario, y asígnale todos los privilegios.
2. **Importar**: cPanel › *phpMyAdmin* › elige tu base › pestaña **Importar** › sube `database.sql`.
3. **Configurar**: edita `config.php` con el nombre de la base, usuario y clave (y `MAIL_FROM` con un correo de tu dominio).
4. **Subir** todos los archivos y renombrar `htaccess.txt` → `.htaccess`.
5. **Verificar**: abre `https://tudominio.com/conexion-test.php`. Todo debe salir ✓.
6. **Primer administrador**. En *Terminal* de cPanel o por SSH:
   ```
   php bin/crear_admin.php tu-correo@dominio.com UnaClaveSegura "Tu nombre"
   ```
   Si tu hosting no tiene terminal: regístrate normal en la app y, en phpMyAdmin, ejecuta
   `UPDATE users SET role='admin' WHERE email='tu-correo@dominio.com';`
7. **Borra `conexion-test.php`** (o pon `ALLOW_TEST_PAGE = false`).
8. **Tarea Cron** (cPanel › *Tareas Cron*, una vez al día):
   `/usr/local/bin/php /home/TU_USUARIO/public_html/bin/cron_limpieza.php`
   Rechaza verificaciones de más de 7 días **y borra las fotos de la cédula**.
9. Activa el **SSL gratuito** (AutoSSL) y descomenta la redirección a HTTPS en `.htaccess`.

## Seguridad (qué cambió frente al prototipo)

- Contraseñas con `password_hash()` (bcrypt). **No existe el admin `admin123`.**
- Sesión con cookie `HttpOnly` + `SameSite`; protección anti-CSRF; bloqueo tras 8 intentos fallidos.
- Nadie puede darse rol de admin, verificarse ni cambiar contadores: la API solo acepta campos permitidos.
- Todas las consultas usan sentencias preparadas (sin inyección SQL).
- Las fotos se validan, se **reducen y re-codifican** con GD (un archivo PHP disfrazado de imagen se rechaza), y `uploads/` no ejecuta código.
- Chat y cédulas viven en `storage/` (bloqueado desde la web) y solo se sirven con permiso: ni el admin lee chats ajenos.
- Calificaciones y reseñas de la app son anónimas también para el admin.
- Si una petición falla, las fotos que alcanzó a subir se borran solas.

## Usar `db.js` desde la app

```js
await DB.auth.signUp({email, password, name, uname, tel, mun, terms:true});
await DB.auth.signIn(email, password);
const items = await DB.listings.search({q:'casa', cat:'arr', mun:'Quibdó', ord:'menor'});
await DB.listings.create({c:'arr', t:'Casa', p:850000, loc:'Centro', d:'…', ph:[dataUrl]});
const th = await DB.chat.open(sellerId, listingId);  await DB.chat.send(th, 'Hola');
const stop = DB.chat.subscribe(msg => …);            // consulta cada 4 s
```
Módulos: `auth, catalog, profiles, listings, favorites, chat, ratings, reports, content, reviews, notifications, verification, admin, track`.

## Pendiente: conectar `app.js`

`app.js` **todavía lee y escribe localStorage**. Hay que migrarlo módulo por módulo (primero registro/ingreso, luego catálogo, anuncios, chat). Cosas a tener en cuenta:

- Los `id` ahora son números cortos: "Nuevo hoy" debe usar `x.ts` en lugar de `x.id > 1e12`.
- Contraseña mínima: 6 (el registro actual acepta 4).
- Las llamadas son `async`: las pantallas deben esperar los datos.
- La búsqueda ignora tildes y mayúsculas, pero **no** corrige errores de escritura ni usa el diccionario de sinónimos de la app (eso sigue siendo del cliente).

## Limitaciones conocidas

- **Tiempo real** = consulta cada 4–6 s (PHP clásico no mantiene conexiones abiertas).
- **Correo** usa `mail()` de PHP: si tu hosting lo restringe, los códigos de recuperación no llegarán (habría que usar SMTP). La recuperación por **SMS** no está incluida.
- **Notificaciones push con la app cerrada** requieren la librería `web-push` (Composer) y claves VAPID; la tabla `push_subscriptions` y `DB.notifications.savePush` ya están listas, falta el envío.
- **Entrar con Google**: pon tu `GOOGLE_CLIENT_ID` en `config.php`; el botón (Google Identity Services) debe agregarse en la pantalla de ingreso y llamar a `DB.auth.signInWithGoogle(credential)`.
- `htaccess.txt` es para **Apache**. En Nginx hay que bloquear a mano `storage/`, `config.php`, `lib.php`, `handlers_*.php` y `*.sql`.
