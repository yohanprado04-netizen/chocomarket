# Migraciones de base de datos

`database.sql` crea la base **desde cero** (versión inicial). Todo cambio posterior (una tabla nueva, una columna, un índice) va aquí como un archivo numerado, para que cada servidor (tu PC, staging, producción) se pueda poner al día con un solo comando.

## Flujo de trabajo

```bash
php bin/migrar.php --nueva agregar_indice_busqueda   # crea migrations/001_agregar_indice_busqueda.sql
# edita el archivo con tus ALTER TABLE / CREATE TABLE
php bin/migrar.php --estado                          # qué está aplicada y qué pendiente
php bin/migrar.php                                   # aplica las pendientes, en orden
```

El mismo archivo se sube al repositorio y se ejecuta en staging y producción con `php bin/migrar.php`.

## Reglas

1. **Una migración ya aplicada no se edita.** Si te equivocaste, crea otra nueva que lo corrija.
2. **Un cambio por archivo.** MySQL no puede deshacer un `ALTER TABLE`: si falla la segunda sentencia, la primera ya quedó hecha y la migración no se registra. Con un cambio por archivo eso no pasa.
3. Haz primero una copia de seguridad de la base antes de migrar en producción.
4. Los archivos se llaman `NNN_descripcion.sql` (tres dígitos); se aplican por orden numérico.
5. Si ya tenías la base creada y los archivos de esta carpeta ya están reflejados en ella, ejecuta una sola vez `php bin/migrar.php --baseline` para marcarlos como aplicados sin ejecutarlos.
