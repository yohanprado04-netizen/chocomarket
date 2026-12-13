# Plan de conexión Frontend ↔ Backend · ChocoMarket

Estado a diciembre de 2026 · Backend PHP + MySQL probado (181 pruebas) · Frontend aún en localStorage

## 1. Estado actual

- El backend (`api.php`, `lib.php`, `handlers_1.php`, `handlers_2.php`, `database.sql`) está desplegado y probado: cuentas, anuncios, chat, calificaciones, reportes, verificación, publicidad, reseñas, notificaciones y administración.
- `db.js` ya se carga en `index.html` y hace ping al servidor, pero **ninguna pantalla lo usa**.
- `app.js` es idéntico al original: 588 líneas (la línea 8 pesa 665 KB de imágenes), 207 funciones y 22 claves de localStorage.
- Todo el código es **síncrono** y lee arreglos globales en memoria: `U` (usuarios), `L` (anuncios), `C` (chats), `R` (calificaciones), `RP` (reportes), `AV` (avisos), `ADS` (publicidad), `RC`/`RQ` (reseñas), `CUST` (categorías), `AL` (bitácora) y `S.me` (sesión).
- Medición de alcance: 32 llamadas a `save()`, 22 puntos que escriben usuarios, 25 `U.find(...)`, 15 ids creados con `Date.now()`, 9 llamadas a `nf()`, 6 usos de contraseña en claro, 25 referencias a usuarios o anuncios de demostración.
- Consecuencia: lo que se hace hoy en la app **no llega a MySQL**.

## 2. Estrategia: no reescribir la app

Reescribir 207 funciones a `async` es lento y arriesgado. En su lugar se agrega una capa intermedia, `store.js`, entre `db.js` y `app.js`:

- **Lectura:** al arrancar, `Store.boot()` pide todo al servidor en una sola petición y llena los mismos arreglos globales. El backend ya devuelve los datos con la forma de `app.js` (`t, c, p, loc, ph, o, uid, s, ts…`), así que la lectura casi no toca la app.
- **Escritura:** cada acción llama a `DB.*`, actualiza el arreglo y vuelve a pintar. Las acciones rápidas (favorito, pausar, marcar leído) se muestran al instante y se confirman después; las críticas (login, publicar, enviar mensaje) esperan al servidor y muestran "cargando".
- **localStorage** queda solo para preferencias visuales.
- Las claves se reparten así:
  - Pasan al servidor: `cm_users`, `cm_listings`, `cm_favs`, `cm_chats`, `cm_rates`, `cm_reports`, `cm_avisos`, `cm_ads`, `cm_rvc`, `cm_rq`, `cm_cats`, `cm_actlog`, `cm_nf`, `cm_stats`.
  - Se reemplaza por cookie de sesión: `cm_sess`.
  - Se eliminan (eran demostración): `cm_vfs`, `cm_vfdemo`.
  - Se quedan locales: `cm_dark`, `cm_theme`, `cm_inst`, `cm_opens`, `cm_nfq`.

## 3. Brechas del backend a cerrar primero

- `admin.createAdmin`: el panel crea administradores con clave; hoy el backend solo permite promover una cuenta existente.
- `app.boot`: un endpoint que devuelva en una sola petición categorías, municipios, barrios, avisos, publicidad, mi perfil, mis favoritos, anuncios activos, mis chats y, si es admin, pendientes, reportes y usuarios.
- `profiles.many`: traer varios usuarios por ids (vendedores y contactos del chat) en una consulta.
- Listado paginado de anuncios para el feed (hoy `listings.search` entrega máximo 100 por página).
- Disponibilidad de nombre de usuario con respuesta rápida mientras se escribe (la función existe; falta usarla con espera corta).
- Envío real de notificaciones push (opcional, al final).

## 4. Fases

### Fase 0 · Limpieza y preparación (≈ 0,5 día)

- Eliminar los 11 anuncios de demostración (líneas 10–21), los usuarios `sd_*`, el administrador fijo `adm` con clave `admin123`, `seedVfDemo`, `demoImg` y la migración `cm_vfs`.
- Cerrar las brechas del backend de la sección 3.
- Dejar `CATS` y `BAR` solo como respaldo si el servidor no responde.
- **Listo cuando:** la app abre sin datos de ejemplo y sin errores en la consola.

### Fase 1 · Arranque y lectura (≈ 1 día)

- Crear `store.js` con `Store.boot()` y hacer que `ST.get` lea primero lo que entregó el servidor.
- Cargar `app.js` solo cuando `boot` termine; si el servidor no responde, mostrar un mensaje claro en lugar de una pantalla vacía.
- Reemplazar el `id > 1e12` de "nuevo hoy" por `x.ts`.
- **Listo cuando:** con datos en la base, la app los muestra; recargar la página conserva la sesión; sin conexión se ve un aviso.

### Fase 2 · Autenticación (≈ 1 día)

- Conectar `reg`, `login`, `logout`, `start`, `obSave`, `chgPw`, `chgMail`, `delAcc`.
- Recuperación de contraseña por correo en `fgFind`, `fgSend`, `fgDone`.
- Validar usuario libre/ocupado contra el servidor (`unTaken`).
- Quitar los 6 usos de `.pw` y la clave `cm_sess`.
- **Listo cuando:** registro, ingreso, recuperación y borrado de cuenta funcionan contra la base; un usuario bloqueado no puede entrar; no quedan contraseñas en el navegador.

### Fase 3 · Perfil y fotos (≈ 0,5 día)

- Conectar `saveProf`, `photo`, `rmPhoto`, `addPh`, `delPh`. La compresión `rs()` se mantiene en el navegador para reducir el peso antes de subir.
- Perfil público de otras personas (`profiles.get` y sus anuncios).
- **Listo cuando:** los cambios persisten tras recargar y el teléfono solo es público si la persona lo activa.

### Fase 4 · Anuncios (≈ 1,5 días)

- Publicar (`pub`), editar, pausar, marcar vendido, eliminar y contar vistas (`open_`, `fv`).
- Favoritos, feed y búsqueda, enlaces compartidos con id.
- Moderación en `adm`: aprobar y rechazar.
- **Listo cuando:** publicar deja el anuncio pendiente, el admin lo aprueba y aparece para todos; editarlo lo devuelve a revisión; las fotos se ven desde el servidor.

### Fase 5 · Chat (≈ 1 día)

- Conectar `openChat`, `openChatUser`, `openTh`, `sendMsg`, `sendImg`, `pushMsg`, `chatBtn`, `chatAct`.
- Mensajes nuevos por consulta cada 4 segundos (se pausa con la pestaña oculta); no leídos y distintivos.
- **Listo cuando:** dos navegadores conversan con texto e imágenes, los no leídos se actualizan y un bloqueo impide escribir.

### Fase 6 · Calificaciones, reportes y bloqueos (≈ 0,5 día)

- Calificar solo tras haber escrito por chat, reportar anuncios y personas (`rpt`, `rpSend`, `rmAd`), bloquear (`blk`).
- **Listo cuando:** las reglas de calificar y bloquear se cumplen y el reportado no ve quién lo reportó.

### Fase 7 · Administración (≈ 1,5 días)

- Verificación de vendedores: `vfSend`, `vfToggle`, `vfPurge`.
- Usuarios y cuentas: `usersV`, `blkU`, `newAdm`.
- Avisos, publicidad, categorías, reseñas de la app, bitácora y métricas (`track`, `metV`).
- **Listo cuando:** todo el panel opera contra la base y la bitácora registra las acciones.

### Fase 8 · Notificaciones y PWA (≈ 1 día)

- Eliminar las 9 llamadas a `nf()`: ahora las crea el servidor al ocurrir cada evento.
- `nfFlush` y `nfTick` consultan al servidor; guardar la suscripción push con `DB.notifications.savePush`.
- Quitar el evento `storage` que sincronizaba pestañas.
- **Listo cuando:** cada notificación llega solo a quien corresponde y sin duplicados.

### Fase 9 · Pruebas y puesta en producción (≈ 1 día)

- Pruebas automáticas de la app contra el backend y revisión de rendimiento con miles de anuncios.
- Usuario de MySQL propio con permisos limitados (hoy se usa `root`, aceptable solo en local), HTTPS activo, copias de seguridad, tarea programada de limpieza y checklist de despliegue.

## 5. Estimación

Aproximadamente 9 a 10 jornadas de trabajo en total. Las fases se entregan en orden y cada una deja la app funcionando.

## 6. Decisiones tomadas por defecto

- **Recuperación de contraseña:** solo por correo. El flujo por SMS requiere contratar un proveedor.
- **Entrar con Google:** hoy es una simulación que pide el correo. Se integra el botón real con un `GOOGLE_CLIENT_ID` o se quita.
- **Feed y búsqueda:** al inicio se cargan hasta unos 500 anuncios activos y se mantienen los filtros, sinónimos y distancia que ya calcula la app; luego se pasa a paginación en el servidor.
- **Tiempo real:** consultas periódicas, porque PHP clásico no mantiene conexiones abiertas.
- **Ids:** ahora son números cortos; los enlaces y el "nuevo hoy" deben adaptarse.

## 7. Riesgos

- `app.js` está compactado y con muchas funciones en la misma línea: cada edición requiere cuidado y pruebas.
- El rendimiento del feed depende del volumen; la paginación en servidor está prevista pero no incluida al inicio.
- Si el hosting limita `mail()`, los códigos de recuperación no llegarán (habría que pasar a SMTP).
- Las notificaciones push con la app cerrada requieren una librería adicional y claves VAPID.
- Una verificación real en Chrome, Safari y celulares debe hacerla una persona; las pruebas automáticas no la reemplazan.

## 8. Checklist de aceptación manual

- Registrarse, cerrar sesión, volver a entrar y recuperar la contraseña.
- Publicar con fotos, ver el estado pendiente, aprobar desde el administrador y verlo como visitante.
- Editar un anuncio aprobado y comprobar que vuelve a revisión.
- Chatear entre dos navegadores, enviar una imagen y verificar los no leídos.
- Calificar a alguien después de chatear y comprobar que no se ve quién calificó.
- Reportar, bloquear y verificar que el bloqueo impide escribir.
- Solicitar verificación con fotos y comprobar que se borran al aprobar o rechazar.
- Recargar la página y confirmar que todo persiste; abrir la app en el celular.
