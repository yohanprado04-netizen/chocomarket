# ChocoMarket

El mercado local del Chocó. Aquí se compra, se vende y se arrienda. Publicar es gratis, los anuncios los revisa un administrador y los vendedores pueden verificar su identidad para dar más confianza.

Funciona desde el navegador y se puede instalar en el celular como una app.

## Qué incluye

**Para las personas**

- Anuncios en 9 categorías: Arriendos, Propiedades, Solares, Vehículos, Electro, Celulares, Ropa, Empleos y Servicios.
- Servicios es para quien quiere mostrar su trabajo o su negocio. Admite hasta 12 fotos por anuncio; las demás categorías, 4.
- Búsqueda por texto, categoría y municipio. Entiende tildes y palabras parecidas.
- Chat entre comprador y vendedor, con fotos.
- Favoritos, calificaciones, reportes y bloqueo de usuarios.
- Verificación de vendedor con documento y selfie.
- Avisos dentro de la app y notificaciones push.
- Modo claro y oscuro.

**Para la administración**

- Revisión y aprobación de anuncios.
- Atención de reportes y solicitudes de verificación.
- Avisos, publicidad y encuestas de opinión sobre la app.
- Gestión de usuarios, categorías y administradores.
- Métricas de uso y bitácora de acciones.

## Tecnología

| Parte | Con qué está hecha |
|---|---|
| Servidor | PHP 8.1 o superior, sin Composer |
| Base de datos | MySQL o MariaDB (22 tablas) |
| Interfaz | JavaScript, HTML y CSS, sin frameworks |
| App instalable | Manifest y service worker |
| Hosting | Cualquiera con cPanel y Apache |

## Estructura

```
index.html, style.css      Pantalla principal y estilos
app.js                     Interfaz de la app
store.js, db.js            Conexión entre la interfaz y el servidor
sw.js, manifest.webmanifest  App instalable y notificaciones
icon-*.png, apple-touch-icon.png, badge-96.png, robots.txt, sitemap.xml

api.php                    Punto de entrada de la API
lib.php, handlers_*.php    Lógica del servidor
push.php                   Envío de notificaciones push
google.php                 Ingreso con Google (opcional)

config.example.php         Plantilla de configuración (copiar a config.php; no se sube)
database.sql               Tablas y datos iniciales
generar_vapid.php          Activa las notificaciones push
conexion-test.php          Diagnóstico de la instalación (desactivar al terminar)

bin/                       Herramientas de consola (no accesibles desde la web)
  crear_admin.php            Crea un administrador
  cron_limpieza.php          Limpieza diaria y rotación del log
  migrar.php                 Aplica los cambios de base de datos
  semilla.php                Datos de prueba con volumen (solo desarrollo)
migrations/                Cambios de base de datos numerados
docs/                      Documentación (instalación, entornos, planes)
uploads/, storage/         Fotos y archivos privados (no se versionan)
```

## Documentación

- [`docs/INSTALAR.md`](docs/INSTALAR.md): instalación paso a paso en cPanel.
- [`docs/ENTORNOS.md`](docs/ENTORNOS.md): entornos, registro de errores, migraciones y datos de prueba.
- [`docs/plan-seguridad-escalabilidad.md`](docs/plan-seguridad-escalabilidad.md): plan por fases de seguridad y escalabilidad.
- [`docs/plan-conexion-frontend-backend.md`](docs/plan-conexion-frontend-backend.md): cómo se conecta la interfaz con el servidor.

## Instalación

1. En cPanel, crea una base de datos y un usuario con todos los privilegios.
2. En phpMyAdmin, importa `database.sql`.
3. Copia `config.example.php` como `config.php` y completa tus datos: base de datos, usuario, clave y correo remitente.
4. Sube todos los archivos a `public_html`. El `.htaccess` protege los archivos internos.
5. Abre `https://tudominio.com/conexion-test.php`. Todo debe salir en verde. Después bórralo, o pon `ALLOW_TEST_PAGE = false` en `config.php`.
6. Crea el primer administrador desde la terminal:
   ```
   php bin/crear_admin.php correo@dominio.com UnaClaveSegura "Tu nombre"
   ```
7. Programa una tarea Cron diaria para la limpieza:
   ```
   /usr/local/bin/php /home/TU_USUARIO/public_html/bin/cron_limpieza.php
   ```
8. Activa el SSL gratuito (AutoSSL) y quita el comentario de la redirección a HTTPS en `.htaccess`.

Si ya tienes la base instalada y solo quieres agregar la categoría Servicios:

```sql
INSERT IGNORE INTO categories (id, name, icon, is_base, sort)
VALUES ('srv', 'Servicios', 'wrench', 1, 9);
```

## Notificaciones push (opcional)

Sin esto, la app avisa mientras está abierta o minimizada. Con esto, también llegan con la app cerrada.

1. Ejecuta una sola vez `php generar_vapid.php`.
2. Agrega en `config.php` un correo de contacto:
   ```php
   const VAPID_SUBJECT = 'mailto:tu-correo@tudominio.com';
   ```

No borres ni cambies `storage/vapid_private.pem`: los dispositivos ya suscritos dejarían de recibir avisos.

## Seguridad

- Contraseñas cifradas con bcrypt y sesión con cookie protegida.
- Todas las consultas usan sentencias preparadas.
- Las fotos se validan y se vuelven a procesar antes de guardarse.
- Los chats y los documentos de verificación están en `storage/`, fuera del alcance de la web. Ni el administrador lee chats ajenos.
- Los documentos de verificación se borran al revisarlos, o a los 7 días si nadie los revisa.
- `config.php`, `uploads/` y `storage/` no se suben al repositorio.

## Limitaciones

- El chat consulta al servidor cada pocos segundos; no es tiempo real.
- Los correos de recuperación usan `mail()` de PHP. Si tu hosting lo bloquea, hay que cambiar a SMTP.
- No incluye recuperación de contraseña por SMS.
- Las notificaciones push dependen del navegador: en iPhone solo funcionan con la app instalada en la pantalla de inicio.
