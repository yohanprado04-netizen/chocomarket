<?php
/* ChocoMarket · Configuración de EJEMPLO.
 * Copia este archivo como "config.php" en cada servidor (tu PC, staging, producción) y
 * edita los valores. config.php NUNCA se sube al repositorio (está en .gitignore).
 * Más detalles en docs/ENTORNOS.md */

// --- Entorno: 'development' (tu PC) | 'staging' (pruebas) | 'production' (público) ---
// Si falta, se asume 'production' (lo más seguro).
const APP_ENV = 'production';

// --- Base de datos: un usuario propio con permisos solo sobre esta base (no uses root) ---
const DB_HOST = '127.0.0.1';
const DB_NAME = 'TU_BASE_DE_DATOS';
const DB_USER = 'TU_USUARIO';
const DB_PASS = 'TU_CONTRASENA_FUERTE';

// --- General ---
const APP_NAME  = 'ChocoMarket';
const MAIL_FROM = 'no-reply@tudominio.com';   // remitente de los códigos de recuperación
const TIMEZONE  = 'America/Bogota';

// --- Registro de errores (opcional) ---
// Mejor fuera de la carpeta pública, por ejemplo: '/home/TU_USUARIO/logs/chocomarket'
// Si lo omites se usa storage/logs (protegido por .htaccess).
// const LOG_DIR = '/home/TU_USUARIO/logs/chocomarket';

// --- Iniciar sesión con Google (opcional). Deja '' para desactivarlo.
const GOOGLE_CLIENT_ID = '';

// --- Límites de archivos ---
const MAX_IMAGE_BYTES = 6 * 1024 * 1024;   // por imagen, ya decodificada
const MAX_IMAGE_SIDE  = 1600;              // las fotos se reducen a este lado máximo

// --- Solo desarrollo: devuelve el código de recuperación en la respuesta (sin correo).
// En 'production' la app se niega a arrancar si esto está en true.
const DEBUG_RETURN_CODE = false;

// --- conexion-test.php: déjalo en false (y bórralo del servidor) ---
const ALLOW_TEST_PAGE = false;