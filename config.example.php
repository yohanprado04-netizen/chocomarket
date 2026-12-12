<?php
/* ChocoMarket · Configuración de Ejemplo. 
 * Copia este archivo como "config.php" y edita tus credenciales locales. */

// --- Base de datos (Configura tus datos locales aquí) ---
const DB_HOST = '127.0.0.1';
const DB_NAME = 'TU_BASE_DE_DATOS';
const DB_USER = 'TU_USUARIO';
const DB_PASS = '';

// --- General ---
const APP_NAME      = 'ChocoMarket';
const MAIL_FROM     = 'no-reply@tudominio.com';  // Remitente de los códigos de recuperación
const TIMEZONE      = 'America/Bogota';

// --- Iniciar sesión con Google (opcional). Deja '' para desactivarlo.
const GOOGLE_CLIENT_ID = '';

// --- Límites de archivos ---
const MAX_IMAGE_BYTES = 6 * 1024 * 1024;   // Por imagen, ya decodificada
const MAX_IMAGE_SIDE  = 1600;              // Las fotos se reducen a este lado máximo

// --- Solo para pruebas locales: DEBE ser false en producción.
const DEBUG_RETURN_CODE = true;

// --- conexion-test.php: ponlo en false en producción ---
const ALLOW_TEST_PAGE = true;
