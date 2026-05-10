<?php
require_once __DIR__ . '/config.php';

/**
 * Retorna una instancia PDO lista para usar.
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        // Evitar pantalla blanca 500 silenciosa en cPanel
        @ini_set('log_errors', '1');
        @ini_set('error_reporting', (string)E_ALL);
        @ini_set('display_errors', '0');

        $logDir = dirname(__DIR__) . '/storage';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0755, true);
        }
        $logFile = $logDir . '/error.log';
        @ini_set('error_log', $logFile);
        error_log('[DB] ' . $e->getMessage());

        http_response_code(500);
        echo '<h2>Error de conexión a la base de datos</h2>';
        echo '<p>Verifique los datos en <code>config/config.php</code> (DB_HOST, DB_NAME, DB_USER, DB_PASS).</p>';
        echo '<p>Si necesita el detalle técnico, revise el archivo: <code>storage/error.log</code> (si el hosting permite escritura).</p>';
        exit;
    }
    return $pdo;
}
