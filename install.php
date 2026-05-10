<?php
/**
 * Instalador / Restaurador automático
 * Objetivo: que al restaurar/subir archivos, el sistema cree tablas/datos sin ir a phpMyAdmin.
 *
 * LIMITACIÓN IMPORTANTE (cPanel):
 * - En la mayoría de hostings compartidos NO se permite crear la base de datos ni el usuario MySQL desde PHP.
 * - Este instalador intentará crear la BD si su usuario MySQL tiene permisos; si no, mostrará el mensaje correspondiente.
 */

require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/functions.php';

// Si ya está instalado, no permitir reinstalar sin borrar el lock manualmente.
$lockFile = __DIR__ . '/config/installed.lock';
if (file_exists($lockFile)) {
    require_once __DIR__ . '/includes/auth.php';
    if (auth_user()) {
        flash_set('warning', 'El sistema ya está instalado. Para reinstalar, borre config/installed.lock.');
        redirect('dashboard.php');
    }
    redirect('login.php');
}

function pdo_connect_server(): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';charset=' . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    return new PDO($dsn, DB_USER, DB_PASS, $options);
}

function pdo_connect_db(): PDO
{
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];
    return new PDO($dsn, DB_USER, DB_PASS, $options);
}

function db_exists(PDO $pdoServer, string $dbName): bool
{
    $st = $pdoServer->prepare('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = ?');
    $st->execute([$dbName]);
    return (bool)$st->fetch();
}

/**
 * Parser simple de SQL:
 * - elimina líneas de comentario que comienzan con --
 * - separa por ; (fin de sentencia)
 */
function parse_sql_statements(string $sql): array
{
    $lines = preg_split("/\r\n|\n|\r/", $sql);
    $clean = [];
    foreach ($lines as $ln) {
        $trim = ltrim($ln);
        if ($trim === '' || strpos($trim, '--') === 0) {
            continue;
        }
        $clean[] = $ln;
    }
    $sql = implode("\n", $clean);

    $statements = [];
    $buffer = '';
    $inString = false;
    $stringChar = '';
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];

        // manejar strings '...'
        if (($ch === "'" || $ch === '"')) {
            if (!$inString) {
                $inString = true;
                $stringChar = $ch;
            } elseif ($stringChar === $ch) {
                // si no es escape
                $prev = $sql[$i - 1] ?? '';
                if ($prev !== '\\') {
                    $inString = false;
                    $stringChar = '';
                }
            }
        }

        if ($ch === ';' && !$inString) {
            $stmt = trim($buffer);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $tail = trim($buffer);
    if ($tail !== '') {
        $statements[] = $tail;
    }
    return $statements;
}

$error = '';
$success = '';

try {
    // 1) Conectar al servidor MySQL (sin DB)
    $pdoServer = pdo_connect_server();

    // 2) Intentar crear la BD si no existe (puede fallar por permisos en cPanel)
    if (!db_exists($pdoServer, DB_NAME)) {
        try {
            $pdoServer->exec('CREATE DATABASE `' . str_replace('`', '``', DB_NAME) . '` CHARACTER SET ' . DB_CHARSET . ' COLLATE utf8mb4_unicode_ci');
        } catch (Throwable $e) {
            $error = "No se pudo crear la base de datos automáticamente.\n\n"
                . "En la mayoría de hostings cPanel esto es normal (por permisos).\n"
                . "Solución: cree la BD y el usuario en cPanel → MySQL Databases, y luego vuelva a abrir /install.php.\n\n"
                . "Detalle: " . $e->getMessage();
        }
    }

    // 3) Conectar a la BD (si existe)
    if ($error === '') {
        $pdo = pdo_connect_db();

        $sqlFile = __DIR__ . '/database.sql';
        if (!file_exists($sqlFile)) {
            throw new RuntimeException('No se encontró database.sql');
        }

        $sql = file_get_contents($sqlFile);
        $stmts = parse_sql_statements($sql);
        foreach ($stmts as $stmt) {
            $pdo->exec($stmt);
        }

        // Crear usuario admin inicial si aún no existe ninguno
        $generatedPassword = '';
        $adminUser = getenv('APP_ADMIN_USER') ?: 'admin';
        $adminPass = getenv('APP_ADMIN_PASS') ?: '';
        if ($adminPass === '') {
            $generatedPassword = bin2hex(random_bytes(6)); // 12 chars aprox
            $adminPass = $generatedPassword;
        }

        $cnt = (int)$pdo->query('SELECT COUNT(*) AS c FROM users')->fetchColumn();
        if ($cnt === 0) {
            $hash = password_hash($adminPass, PASSWORD_DEFAULT);
            $insU = $pdo->prepare('INSERT INTO users (username, password_hash) VALUES (?, ?)');
            $insU->execute([$adminUser, $hash]);
        }

        // lock para no reinstalar por accidente
        file_put_contents($lockFile, "installed_at=" . date('c') . "\n");

        $success = "Instalación completada. Ya puede iniciar sesión.\n";
        $success .= "Usuario: {$adminUser}\n";
        $success .= $generatedPassword ? "Contraseña generada: {$generatedPassword}\n" : "Contraseña: (la definida en APP_ADMIN_PASS)\n";
        $success .= "Recomendación: ingrese y cambie usuario/contraseña en el menú Credenciales.";
    }
} catch (Throwable $e) {
    if ($error === '') {
        $error = 'Error: ' . $e->getMessage();
    }
}

require __DIR__ . '/includes/header.php';
?>

<div class="card" style="max-width:900px;margin:24px auto;">
  <h1>Instalador automático</h1>
  <p class="muted">
    Este asistente crea las tablas y el usuario inicial automáticamente usando <code>database.sql</code>.
    Moneda: USD ($).
  </p>

  <?php if ($success): ?>
    <div class="alert alert--success"><?= nl2br(e($success)) ?></div>
    <div class="actions">
      <a class="btn btn--ok" href="<?= e(BASE_URL) ?>login.php">Ir a Login</a>
    </div>
  <?php else: ?>
    <?php if ($error): ?>
      <div class="alert alert--error"><?= nl2br(e($error)) ?></div>
    <?php endif; ?>

    <div class="alert alert--warning">
      <strong>Importante sobre “cero interacción” en cPanel:</strong><br>
      En la mayoría de hostings compartidos, PHP no puede crear la base de datos/usuario MySQL por permisos.
      Si tu opción de “Restaurar copia de seguridad” es una restauración completa de cuenta, podría crearlo todo.
      Si no, tendrás que crear la BD/usuario 1 vez en cPanel.
    </div>

    <div class="card" style="background:rgba(255,255,255,.03)">
      <h2>Configuración actual detectada</h2>
      <table>
        <tr><th>DB_HOST</th><td><?= e(DB_HOST) ?></td></tr>
        <tr><th>DB_NAME</th><td><?= e(DB_NAME) ?></td></tr>
        <tr><th>DB_USER</th><td><?= e(DB_USER) ?></td></tr>
      </table>
      <p class="muted" style="margin-top:10px">
        Si estos datos no son correctos, edite <code>config/config.php</code> y recargue esta página.
      </p>
    </div>

    <div class="actions">
      <a class="btn btn--ok" href="<?= e(BASE_URL) ?>install.php">Reintentar instalación</a>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>login.php">Ir a Login</a>
    </div>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
