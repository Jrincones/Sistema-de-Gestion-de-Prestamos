<?php
/**
 * Configuración del sistema (cPanel friendly)
 * Edite SOLO estas variables según su hosting.
 */

// ---- Base de datos (MySQL) ----
define('DB_HOST', 'sql name');
define('DB_NAME', 'data_prestamos');
define('DB_USER', 'user_08');
define('DB_PASS', 'PASSW');
define('DB_CHARSET', 'utf8mb4');

// ---- App ----
define('APP_NAME', 'Gestión de Préstamos');

/**
 * BASE_URL (opcional):
 * - Si su proyecto está en el root del dominio: '/'
 * - Si está en subcarpeta, por ejemplo https://dominio.com/prestamos : '/prestamos/'
 */
define('BASE_URL', '/');

// Zona horaria (ajuste si aplica)
date_default_timezone_set('America/New_York');
