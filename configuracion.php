<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();
$currentUser = auth_user();

$stats = [
    'clients' => (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn(),
    'active_loans' => (int)$pdo->query('SELECT COUNT(*) FROM loans WHERE active = 1')->fetchColumn(),
    'fixed_debts_open' => (int)$pdo->query("SELECT COUNT(*) FROM fixed_debts WHERE status = 'open'")->fetchColumn(),
];

function backup_tables(): array
{
    return [
        'users',
        'clients',
        'loans',
        'loan_months',
        'fixed_debts',
        'fixed_debt_payments',
        'audit_logs',
    ];
}

function sql_dump_table(PDO $pdo, string $table): string
{
    $out = "\n-- Datos: `$table`\n";
    $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return $out . "-- (sin filas)\n";

    $cols = array_keys($rows[0]);
    $colList = '`' . implode('`,`', $cols) . '`';

    foreach ($rows as $r) {
        $vals = [];
        foreach ($cols as $c) {
            $v = $r[$c];
            if ($v === null) {
                $vals[] = 'NULL';
            } elseif (is_numeric($v) && !preg_match('/^0\d+$/', (string)$v) && $v !== '') {
                $vals[] = (string)$v;
            } else {
                $vals[] = $pdo->quote((string)$v);
            }
        }
        $out .= "INSERT INTO `$table` ($colList) VALUES (" . implode(',', $vals) . ");\n";
    }
    return $out;
}

function split_sql_statements(string $sql): array
{
    $stmts = [];
    $buf = '';
    $inSingle = false;
    $inDouble = false;
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $prev = $i > 0 ? $sql[$i - 1] : '';
        if ($ch === "'" && !$inDouble && $prev !== '\\') $inSingle = !$inSingle;
        if ($ch === '"' && !$inSingle && $prev !== '\\') $inDouble = !$inDouble;
        if ($ch === ';' && !$inSingle && !$inDouble) {
            $stmt = trim($buf);
            if ($stmt !== '') $stmts[] = $stmt;
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    $tail = trim($buf);
    if ($tail !== '') $stmts[] = $tail;

    $clean = [];
    foreach ($stmts as $s) {
        $lines = preg_split("/\r\n|\n|\r/", $s);
        $kept = [];
        foreach ($lines as $ln) {
            $t = ltrim($ln);
            if ($t === '') continue;
            if (str_starts_with($t, '--') || str_starts_with($t, '#')) continue;
            $kept[] = $ln;
        }
        $x = trim(implode("\n", $kept));
        if ($x !== '') $clean[] = $x;
    }
    return $clean;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_credentials') {
    csrf_validate();

    $userId = (int)($currentUser['id'] ?? 0);
    $newUsername = trim((string)($_POST['username'] ?? ''));
    $currentPassword = (string)($_POST['current_password'] ?? '');
    $newPassword = (string)($_POST['new_password'] ?? '');
    $confirmPassword = (string)($_POST['confirm_password'] ?? '');
    $securityAnswer = trim((string)($_POST['security_answer'] ?? ''));

    if ($userId <= 0) {
        flash_set('error', 'Sesión inválida.');
        redirect('configuracion.php');
    }
    if ($newUsername === '') {
        flash_set('error', 'El usuario no puede quedar vacío.');
        redirect('configuracion.php');
    }

    $stUser = $pdo->prepare('SELECT id, username, password_hash FROM users WHERE id = ? LIMIT 1');
    $stUser->execute([$userId]);
    $dbUser = $stUser->fetch();
    if (!$dbUser) {
        flash_set('error', 'Usuario no encontrado.');
        redirect('configuracion.php');
    }

    $stored = (string)$dbUser['password_hash'];
    $currentOk = false;
    if (starts_with($stored, '$2y$') || starts_with($stored, '$argon2')) {
        $currentOk = password_verify($currentPassword, $stored);
    } else {
        $currentOk = hash_equals($stored, $currentPassword);
    }
    if (!$currentOk) {
        flash_set('error', 'La contraseña actual no es correcta.');
        redirect('configuracion.php');
    }

    $stExists = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
    $stExists->execute([$newUsername, $userId]);
    if ($stExists->fetch()) {
        flash_set('error', 'Ese nombre de usuario ya está en uso.');
        redirect('configuracion.php');
    }

    $updateFields = ['username = ?'];
    $params = [$newUsername];

    if ($newPassword !== '' || $confirmPassword !== '' || $securityAnswer !== '') {
        if ($newPassword === '') {
            flash_set('error', 'Escribe la nueva contraseña.');
            redirect('configuracion.php');
        }
        if (strlen($newPassword) < 4) {
            flash_set('error', 'La nueva contraseña debe tener al menos 4 caracteres.');
            redirect('configuracion.php');
        }
        if ($newPassword !== $confirmPassword) {
            flash_set('error', 'La confirmación de contraseña no coincide.');
            redirect('configuracion.php');
        }
        if (strcasecmp($securityAnswer, 'Gato') !== 0) {
            flash_set('error', 'La respuesta de seguridad es incorrecta.');
            redirect('configuracion.php');
        }

        $updateFields[] = 'password_hash = ?';
        $params[] = password_hash($newPassword, PASSWORD_DEFAULT);
    }

    $params[] = $userId;
    $pdo->prepare('UPDATE users SET ' . implode(', ', $updateFields) . ' WHERE id = ?')->execute($params);
    auth_start();
    $_SESSION['user']['username'] = $newUsername;

    flash_set('success', $newPassword !== '' ? 'Credenciales actualizadas correctamente.' : 'Usuario actualizado correctamente.');
    redirect('configuracion.php');
}

// -------- Export --------
if (($_GET['action'] ?? '') === 'export') {
    $months = [
        'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio',
        'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'
    ];
    $day = date('d');
    $monthName = $months[(int)date('n') - 1] ?? date('m');
    $year = date('Y');
    $hour = date('g'); // 12h sin cero
    $min = date('i');
    $ampm = strtolower(date('a')); // am/pm
    // Formato solicitado: "29 de Abril 2026 10_44pm" (para archivo usamos _ en vez de espacios)
    $stamp = "{$day}_de_{$monthName}_{$year}_{$hour}_{$min}{$ampm}";
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="prestamos_backup_' . $stamp . '.sql"');

    echo "-- Backup Gestión de Préstamos\n";
    echo "-- Generado: " . date('Y-m-d H:i:s') . "\n\n";
    echo "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n";
    echo "SET FOREIGN_KEY_CHECKS=0;\n\n";

    $schemaFile = __DIR__ . '/database.sql';
    if (is_readable($schemaFile)) {
        echo "-- -------- Schema --------\n";
        echo file_get_contents($schemaFile) . "\n";
    } else {
        echo "-- (no se pudo leer database.sql)\n";
    }

    echo "\n-- -------- Limpieza (TRUNCATE) --------\n";
    $truncateOrder = [
        'fixed_debt_payments',
        'fixed_debts',
        'loan_months',
        'loans',
        'clients',
        'users',
        'audit_logs',
    ];
    foreach ($truncateOrder as $t) echo "TRUNCATE TABLE `$t`;\n";

    echo "\n-- -------- Datos --------\n";
    foreach (backup_tables() as $t) echo sql_dump_table($pdo, $t);

    echo "\nSET FOREIGN_KEY_CHECKS=1;\n";
    audit_log($pdo, 'export', 'backup', null, null, ['file' => 'prestamos_backup_' . $stamp . '.sql']);
    exit;
}

// -------- Import --------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    csrf_validate();
    if (empty($_POST['confirm_import'])) {
        flash_set('error', 'Confirme la importación para continuar.');
        redirect('configuracion.php');
    }
    if (empty($_FILES['sql_file']['tmp_name'])) {
        flash_set('error', 'Seleccione un archivo .sql.');
        redirect('configuracion.php');
    }
    $tmp = $_FILES['sql_file']['tmp_name'];
    $name = $_FILES['sql_file']['name'] ?? 'backup.sql';
    $sql = @file_get_contents($tmp);
    if ($sql === false || trim($sql) === '') {
        flash_set('error', 'El archivo está vacío o no se pudo leer.');
        redirect('configuracion.php');
    }

    $stmts = split_sql_statements($sql);
    if (!$stmts) {
        flash_set('error', 'No se encontraron instrucciones SQL en el archivo.');
        redirect('configuracion.php');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($stmts as $s) $pdo->exec($s);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        $pdo->commit();
        audit_log($pdo, 'import', 'backup', null, null, ['file' => $name, 'statements' => count($stmts)]);
        flash_set('success', 'Backup importado correctamente.');
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'Error al importar: ' . $e->getMessage());
    }
    redirect('configuracion.php');
}

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Configuración</h1>
    <p class="page-head__desc">Opciones del sistema y herramientas de mantenimiento.</p>
  </div>
</div>

<div class="grid">
  <div class="col-6">
    <div class="card">
      <div class="section-title">
        <h2>Respaldo y restauración</h2>
      </div>
      <div class="config-block config-block--safe">
        <div class="config-block__head">
          <h3>Respaldo</h3>
          <span class="config-safe-badge">Seguro</span>
        </div>
        <p class="muted config-block__text">Descarga una copia completa del sistema en formato <strong>.sql</strong> antes de hacer cambios mayores.</p>
        <div class="actions">
          <a class="btn btn--ok" href="<?= e(BASE_URL) ?>configuracion.php?action=export">Descargar backup SQL</a>
        </div>
      </div>

      <div class="config-block config-block--danger">
        <div class="config-block__head">
          <h3>Restauración</h3>
          <span class="config-danger-badge">Sobrescribe datos</span>
        </div>
        <div class="alert alert--warning config-warning">
          La restauración reemplaza la información actual. Se recomienda descargar un backup antes de continuar.
        </div>
        <form method="post" enctype="multipart/form-data">
          <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="import">

          <label>Importar backup (.sql)</label>
          <div class="config-file-wrap">
            <input class="config-file-input" type="file" name="sql_file" accept=".sql" required>
          </div>

          <label class="config-confirm">
            <input type="checkbox" name="confirm_import" value="1" style="width:auto" required>
            <span class="muted">Confirmo que deseo restaurar este archivo y sobrescribir los datos actuales.</span>
          </label>

          <div class="actions" style="margin-top:12px">
            <button class="btn btn--danger" type="submit">Importar backup</button>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div class="col-6">
    <div class="card">
      <div class="section-title">
        <h2>Credenciales</h2>
      </div>
      <div class="config-block" style="margin-bottom:16px">
        <div class="config-block__head">
          <h3>Acceso al sistema</h3>
          <span class="metric-badge">Protegido</span>
        </div>
        <p class="muted config-block__text">Puedes cambiar el usuario y, si lo deseas, la contraseña. Para cambiar la contraseña se pedirá la pregunta de seguridad.</p>
        <form method="post">
          <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="change_credentials">

          <div class="row">
            <div>
              <label>Usuario</label>
              <input name="username" value="<?= e($currentUser['username'] ?? '') ?>" required>
            </div>
            <div>
              <label>Contraseña actual</label>
              <input name="current_password" type="password" required>
            </div>
          </div>

          <div class="row" style="margin-top:10px">
            <div>
              <label>Nueva contraseña</label>
              <input name="new_password" type="password" placeholder="Opcional">
            </div>
            <div>
              <label>Confirmar nueva contraseña</label>
              <input name="confirm_password" type="password" placeholder="Opcional">
            </div>
          </div>

          <div class="alert" style="margin-top:12px;background:rgba(245,158,11,.08);border-color:rgba(245,158,11,.14);color:#f8fafc">
            <strong>Pregunta de seguridad:</strong> Perro
          </div>
          <div style="margin-top:10px">
            <label>Respuesta de seguridad</label>
            <input name="security_answer" placeholder="Solo si vas a cambiar la contraseña">
          </div>

          <div class="actions" style="margin-top:14px">
            <button class="btn btn--ok" type="submit">Guardar credenciales</button>
          </div>
        </form>
      </div>

      <div class="section-title">
        <h2>Información</h2>
      </div>
      <div class="config-info-list">
        <div class="config-info-row">
          <span>App</span>
          <strong><?= e(APP_NAME) ?></strong>
        </div>
        <div class="config-info-row">
          <span>PHP</span>
          <strong><?= e(PHP_VERSION) ?></strong>
        </div>
        <div class="config-info-row">
          <span>Zona horaria</span>
          <strong><?= e(date_default_timezone_get()) ?></strong>
        </div>
      </div>

      <div class="config-stats">
        <div class="config-stat">
          <span class="config-stat__k">Clientes</span>
          <strong class="config-stat__v"><?= $stats['clients'] ?></strong>
        </div>
        <div class="config-stat">
          <span class="config-stat__k">Préstamos activos</span>
          <strong class="config-stat__v"><?= $stats['active_loans'] ?></strong>
        </div>
        <div class="config-stat">
          <span class="config-stat__k">Deudas fijas abiertas</span>
          <strong class="config-stat__v"><?= $stats['fixed_debts_open'] ?></strong>
        </div>
      </div>

      <div class="section-title" style="margin-top:16px">
        <h2>Diagnóstico</h2>
      </div>
      <div class="config-diagnostic">
        <p class="muted">Revisa préstamos activos inconsistentes y valida cuáles deberían verse en Dashboard y Compartir.</p>
        <span class="config-diagnostic__hint">Recomendado después de importar un backup.</span>
      </div>
      <div class="actions" style="margin-top:10px">
        <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>diagnostico_prestamos.php">Abrir diagnóstico de préstamos</a>
      </div>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
