# ChocoMarket — Plan de seguridad y escalabilidad

Plan por fases para endurecer y preparar ChocoMarket **antes** de salir a producción. Se basa en la revisión del código actual (PHP puro + MySQL, PWA en JavaScript, chat y notificaciones por polling, fotos en disco). Como todavía no hay usuarios reales, ahora es el mejor momento para cambiar la arquitectura sin migrar datos.

## 1. Principios

- **Primero lo barato y de mayor riesgo:** configuración y accesos antes que rediseños.
- **Nada de secretos en el repositorio:** credenciales solo en el servidor.
- **Medir antes de optimizar:** las mejoras de escalabilidad se deciden con pruebas de carga, no por intuición.
- **Un entorno de pruebas (staging) igual a producción** antes de publicar cualquier cambio.

## 2. Resumen de prioridades

| Fase | Cuándo | Objetivo | Esfuerzo aprox. |
| --- | --- | --- | --- |
| 0 | Ahora (desarrollo) | Hábitos y base segura | 1–2 días |
| 1 | Antes del staging | Cerrar riesgos críticos de seguridad | 3–5 días |
| 2 | Pre-producción | Escalabilidad base y pruebas de carga | 1–2 semanas |
| 3 | Lanzamiento | Despliegue, respaldos y monitoreo | 2–3 días |
| 4 | Post-lanzamiento | Crecer según métricas reales | continuo |

## 3. Fase 0 — Ahora, durante el desarrollo

No bloquea el desarrollo, pero evita deuda desde el inicio.

- [ ] `.gitignore` con `config.php`, `uploads/` y `storage/`; subir solo `config.example.php` con valores vacíos.
- [ ] Confirmar que ninguna contraseña real se subió a GitHub. Si se subió, cambiarla y limpiar el historial.
- [ ] Separar configuración por entorno: desarrollo, staging y producción (variables en `config.php` distinto por servidor).
- [ ] Script de base de datos versionado (`database.sql` + migraciones numeradas) para recrear la base desde cero.
- [ ] Registrar errores en un archivo de log fuera de la carpeta pública y con `display_errors` apagado fuera de desarrollo.
- [ ] Lista de cuentas de prueba y datos semilla para poder probar con volumen (ver Fase 2).

## 4. Fase 1 — Seguridad crítica (antes de abrir un staging público)

### 4.1 Accesos y configuración

- [ ] Crear un usuario de MySQL propio con permisos solo sobre la base de ChocoMarket; dejar de usar `root` sin contraseña.
- [ ] Contraseñas fuertes y distintas por entorno; rotarlas si alguna vez se compartieron.
- [ ] Desactivar `ALLOW_TEST_PAGE` y **eliminar** `conexion-test.php` del servidor.
- [ ] Bloquear en `.htaccess` los PHP internos que no deben ser públicos: `conexion-test.php`, `push.php`, `generar_vapid.php`, `crear_admin.php` y cualquier script de mantenimiento.
- [ ] `cron_limpieza.php` ejecutable solo desde cron o línea de comandos, nunca desde la web.
- [ ] Guardar las claves VAPID y las credenciales de Google fuera de la carpeta pública.

### 4.2 Transporte y cabeceras

- [ ] Certificado HTTPS y redirección forzada (activar la regla comentada en `.htaccess`).
- [ ] Cabecera `Strict-Transport-Security` una vez verificado que HTTPS funciona.
- [ ] Cookie de sesión con `Secure`, `HttpOnly` y `SameSite`.
- [ ] `Content-Security-Policy` restrictiva (sin scripts de terceros innecesarios) para limitar el daño de cualquier XSS.
- [ ] Cabeceras `X-Content-Type-Options: nosniff`, `Referrer-Policy` y `Permissions-Policy`.

### 4.3 Abuso y límites de frecuencia

- [ ] Corregir la detección de IP para que funcione detrás de Cloudflare o un proxy de confianza (si no, el límite de intentos bloquea a todos a la vez).
- [ ] Extender los límites que hoy solo cubren login, registro y recuperación a: enviar mensajes, publicar anuncios, subir fotos, reportar, calificar y solicitar verificación.
- [ ] Cuotas por usuario: anuncios nuevos por día, fotos por anuncio, tamaño total de fotos.
- [ ] Considerar CAPTCHA (por ejemplo Cloudflare Turnstile) en registro y recuperación de contraseña.

### 4.4 Cuentas y sesiones

- [ ] Verificar la firma del token de Google con las claves públicas de Google, además de emisor, audiencia y vencimiento.
- [ ] Pedir la contraseña actual para cambiar correo, cambiar contraseña y eliminar la cuenta.
- [ ] Pantalla «Sesiones activas» con cierre de sesión en otros dispositivos.
- [ ] Revisar la caducidad de las sesiones (hoy 30 días) y el cierre al cambiar contraseña.
- [ ] Mensajes de error de login que no revelen si el correo existe.

### 4.5 Datos y privacidad

- [ ] Confirmar que las fotos de verificación y los chats solo los sirve el servidor con permisos (ya implementado; añadir pruebas automáticas).
- [ ] Registro de acciones de administración (quién verificó, bloqueó o eliminó y cuándo).
- [ ] Política de privacidad y términos actualizados con lo que realmente se guarda; flujo de eliminación de cuenta que borre fotos y mensajes.
- [ ] Cifrado en reposo del disco o de la base si el hosting lo permite.

### 4.6 Revisión y pruebas

- [ ] Revisión manual de todos los lugares donde se arma HTML con datos del usuario (usar siempre `esc()`).
- [ ] Prueba con una herramienta de análisis (OWASP ZAP) sobre el staging.
- [ ] Pruebas manuales de permisos: un usuario no debe poder ver ni modificar anuncios, chats o verificaciones ajenos.

## 5. Fase 2 — Escalabilidad base (pre-producción)

### 5.1 Reducir el polling (mayor cuello de botella)

Hoy el chat consulta cada 4 segundos y las notificaciones cada 6, por cada persona conectada.

- [ ] **Corto plazo:** consultar solo con la pestaña visible; intervalo largo (30–60 s) cuando no hay un chat abierto y corto solo en el chat activo; retroceso progresivo si no hay novedades.
- [ ] Endpoint ligero de «¿hay novedades?» que devuelva solo contadores, sin abrir toda la lógica.
- [ ] **Mediano plazo:** Server-Sent Events o WebSocket (servicio aparte, o un servicio gestionado tipo Pusher/Ably) para el chat y los avisos.

### 5.2 Arranque más liviano

- [ ] Paginar el feed de anuncios (por ejemplo 20–30 por página con scroll infinito) en lugar de cargar hasta 500.
- [ ] Cargar el panel de administración bajo demanda (usuarios, reportes, verificaciones) y no en el arranque de todos.
- [ ] Enviar miniaturas en las listas y la foto completa solo en el detalle.
- [ ] Activar compresión (gzip o brotli) y caché del navegador para `app.js`, `style.css` e imágenes.

### 5.3 Fotos

- [ ] Generar varios tamaños al subir (miniatura, media, grande) en formato WebP.
- [ ] Guardar en almacenamiento de objetos (S3, Cloudflare R2 o similar) detrás de una CDN, en vez del disco del servidor web.
- [ ] Reducir el límite de petición (hoy hasta 40 MB) a lo estrictamente necesario.

### 5.4 Base de datos

- [ ] Revisar con `EXPLAIN` las consultas del feed, búsqueda, chat y panel; añadir los índices que falten.
- [ ] Búsqueda con índice FULLTEXT (o un buscador dedicado cuando crezca) en lugar de `LIKE`.
- [ ] Contadores (vistas, favoritos, chats) en tablas o caché para no recalcularlos en cada consulta.
- [ ] Limpieza periódica de mensajes, intentos de login y notificaciones antiguas.

### 5.5 Sesiones y caché

- [ ] Mover las sesiones de archivos a base de datos o Redis cuando se use más de un servidor.
- [ ] Caché (Redis o APCu) para categorías, municipios, anuncios destacados y publicidad.
- [ ] OPcache de PHP activado y con memoria suficiente.

### 5.6 Pruebas de carga

- [ ] Cargar el staging con datos semilla: por ejemplo 10 000 anuncios, 2 000 usuarios y 100 000 mensajes.
- [ ] Probar con k6 o JMeter: navegación del feed, búsqueda, login, publicación y chat con 100, 500 y 1 000 usuarios simultáneos.
- [ ] Registrar los resultados (tiempo de respuesta, errores, uso de CPU y memoria) y corregir los cuellos de botella antes de seguir.

## 6. Fase 3 — Lanzamiento

- [ ] Hosting dimensionado según las pruebas, con posibilidad de subir recursos sin migrar.
- [ ] Dominio, HTTPS, DNS y CDN (Cloudflare) con protección básica contra ataques.
- [ ] **Copias de seguridad automáticas** de la base de datos y de las fotos, con **prueba de restauración** documentada.
- [ ] Monitoreo: disponibilidad (UptimeRobot o similar), errores (Sentry o logs centralizados), CPU, memoria, disco y consultas lentas.
- [ ] Alertas por correo o mensajería cuando el sitio caiga o el disco pase del 80 %.
- [ ] Plan de respuesta a incidentes: quién actúa, cómo se bloquea una cuenta o un anuncio, cómo se avisa a los usuarios.
- [ ] Procedimiento de despliegue y de retroceso (rollback) escrito y ensayado en staging.

## 7. Fase 4 — Después del lanzamiento

- [ ] Revisar semanalmente métricas, errores y reportes de usuarios.
- [ ] Actualizar PHP, MySQL y dependencias con parches de seguridad.
- [ ] Revisión de seguridad completa cada 6 meses y después de cambios grandes.
- [ ] Decidir con datos reales: WebSocket, caché distribuida, réplica de lectura de la base, buscador dedicado o separar el chat en su propio servicio.

## 8. Criterios para pasar a producción (go / no-go)

No se publica hasta cumplir **todo** esto:

1. Ningún acceso a la base con `root` ni credenciales por defecto, y sin páginas de prueba públicas.
2. HTTPS forzado, cabeceras de seguridad y límites de frecuencia activos en todas las acciones de escritura.
3. Copias de seguridad automáticas con una restauración probada.
4. Pruebas de carga superadas con el doble de la audiencia esperada en el primer mes.
5. Monitoreo y alertas funcionando.
6. Política de privacidad, términos y flujo de eliminación de cuenta publicados.
7. Revisión de permisos y análisis de vulnerabilidades sin hallazgos críticos abiertos.

## 9. Riesgos principales y respuesta

| Riesgo | Impacto | Mitigación |
| --- | --- | --- |
| Credenciales expuestas en el repositorio | Acceso a la base y a los datos | `.gitignore`, rotar claves, usuario de BD con permisos mínimos |
| Polling masivo | Servidor saturado con pocos usuarios | Intervalos adaptativos y luego WebSocket/SSE |
| Spam y abuso (mensajes, anuncios, fotos) | Costos, mala reputación | Límites por usuario, CAPTCHA, moderación |
| Pérdida de datos | Pérdida del negocio | Copias automáticas y restauración probada |
| Fotos llenan el disco | Caída del sitio | Almacenamiento de objetos, cuotas y limpieza |
| Fuga de chats o documentos de verificación | Daño a usuarios y legal | Acceso solo por el servidor, auditoría, cifrado |

## 10. Siguiente paso sugerido

Empezar por la **Fase 0 y la 4.1** (accesos, página de prueba, `.htaccess`, usuario de base de datos), que es rápido y no cambia el diseño de la app. Luego la 4.3 (IP real y límites) y el intervalo adaptativo del polling de la 5.1, que dan el mayor beneficio con menos esfuerzo.
