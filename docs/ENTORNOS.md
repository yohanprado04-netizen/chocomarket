# ChocoMarket · Entornos, registros, migraciones y datos de prueba

## 1. Entornos

Hay tres, cada uno con **su propio `config.php`** (nunca se sube al repositorio; se parte de `config.example.php`).

| | development (tu PC) | staging (pruebas) | production (público) |
|---|---|---|---|
| `APP_ENV` | `'development'` | `'staging'` | `'production'` |
| Base de datos | local | propia, copia de producción sin datos reales | propia |
| Usuario de MySQL | uno propio, no `root` | uno propio | uno propio, contraseña fuerte |
| `DEBUG_RETURN_CODE` | puede ser `true` | `false` | **`false`** (si es `true` la app no arranca) |
| `ALLOW_TEST_PAGE` | `false` | `false` | `false` |
| Datos de prueba (`bin/semilla.php`) | sí | sí | **nunca** (el script se niega) |

Si `APP_ENV` no está en `config.php`, se asume `production` (lo más seguro).

## 2. Registro de errores

- Los errores de PHP **no se muestran en pantalla** en la web (romperían las respuestas y revelarían rutas); se guardan en un archivo.
- Por defecto: `storage/logs/php-errors.log` (esa carpeta está protegida por `storage/.htaccess`).
- Mejor aún, fuera de la carpeta pública: en `config.php` define `const LOG_DIR = '/home/TU_USUARIO/logs/chocomarket';` (la carpeta debe poder escribirse).
- Ver el log en vivo: `tail -f storage/logs/php-errors.log`.
- `bin/cron_limpieza.php` (diario) archiva el log cuando pasa de 5 MB y conserva 3 copias.

## 3. Migraciones de base de datos

Ver [`migrations/README.md`](../migrations/README.md). Resumen: `php bin/migrar.php --nueva nombre`, editar, `php bin/migrar.php`.

## 4. Datos de prueba con volumen

Solo en `development` o `staging`:

```bash
php bin/semilla.php                                   # 200 usuarios, 2000 anuncios, 500 chats, 5000 mensajes
php bin/semilla.php --usuarios=1000 --anuncios=10000 --conversaciones=3000 --mensajes=100000
php bin/semilla.php --con-admin --clave=UnaClave123   # además crea un administrador de prueba
php bin/semilla.php --borrar                          # elimina todo lo que creó el script
```

**Cuentas de prueba** (las crea el script; la contraseña se muestra al terminar y no se guarda en ningún archivo):

| Cuenta | Rol |
|---|---|
| `semilla+1@choco.test`, `semilla+2@choco.test`, … | usuarios (compradores y vendedores) |
| `semilla+admin@choco.test` (solo con `--con-admin`) | administrador |

En un staging público no uses `--con-admin` con una contraseña simple. Los anuncios de semilla no tienen fotos.

## 5. Antes de subir al repositorio

`git status` no debe mostrar `config.php`, `uploads/` ni `storage/` (salvo sus `.htaccess` e `index.html`, que **sí** deben versionarse porque protegen esas carpetas).
