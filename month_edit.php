<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/loan_recalc.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();

$monthId = (int)($_GET['month_id'] ?? 0);
if ($monthId <= 0) {
    flash_set('error', 'Registro mensual inválido.');
    redirect('dashboard.php');
}

$sql = "
  SELECT
    lm.*,
    l.id AS loan_id,
    l.interest_rate AS loan_rate,
    c.name AS client_name
  FROM loan_months lm
  INNER JOIN loans l ON l.id = lm.loan_id
  INNER JOIN clients c ON c.id = l.client_id
  WHERE lm.id = ?
  LIMIT 1
";
$st = $pdo->prepare($sql);
$st->execute([$monthId]);
$m = $st->fetch();
if (!$m) {
    flash_set('error', 'Registro no encontrado.');
    redirect('dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();

    $monthDate = trim($_POST['month_date'] ?? '');
    $capital = (float)($_POST['capital'] ?? 0);
    $rate = (float)($_POST['interest_rate'] ?? 0);
    $payment = (float)($_POST['payment'] ?? 0);
    $paymentDate = trim($_POST['payment_date'] ?? '');
    if ($paymentDate === '') $paymentDate = null;

    if (!$monthDate) {
        flash_set('error', 'La fecha es requerida.');
        redirect('month_edit.php?month_id=' . $monthId);
    }
    if ($capital < 0 || $rate < 0 || $payment < 0) {
        flash_set('error', 'Capital, tasa y abono no pueden ser negativos.');
        redirect('month_edit.php?month_id=' . $monthId);
    }

    $pdo->beginTransaction();
    try {
        $old = $m;

        // Validación de posición de fecha (posterior al anterior y anterior al siguiente)
        validate_month_date_position($pdo, (int)$m['loan_id'], $monthDate, $monthId);

        // Evitar duplicados por UNIQUE(loan_id, month_date)
        $dup = $pdo->prepare('SELECT id FROM loan_months WHERE loan_id = ? AND month_date = ? AND id <> ? LIMIT 1');
        $dup->execute([(int)$m['loan_id'], $monthDate, $monthId]);
        if ($dup->fetch()) {
            throw new RuntimeException('Ya existe un registro para esa fecha en este préstamo.');
        }

        $upd = $pdo->prepare('
          UPDATE loan_months
          SET month_date = ?, capital = ?, interest_rate = ?, payment = ?, payment_date = ?
          WHERE id = ?
        ');
        // Si payment=0, vaciar payment_date
        $pd = ($payment > 0) ? ($paymentDate ?: date('Y-m-d')) : null;
        $upd->execute([$monthDate, $capital, $rate, $payment, $pd, $monthId]);

        // Recalcular desde el mes editado (incluido) hacia adelante
        recalc_from_date($pdo, (int)$m['loan_id'], $monthDate);

        // Mantener sincronizado el inicio base del préstamo con el primer mes real
        $firstMonthSt = $pdo->prepare('SELECT month_date FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC, id ASC LIMIT 1');
        $firstMonthSt->execute([(int)$m['loan_id']]);
        $firstMonthDate = $firstMonthSt->fetchColumn();
        if ($firstMonthDate) {
            $pdo->prepare('UPDATE loans SET start_date = ? WHERE id = ?')->execute([$firstMonthDate, (int)$m['loan_id']]);
        }

        // Auditoría
        $newRow = $pdo->prepare('SELECT * FROM loan_months WHERE id = ? LIMIT 1');
        $newRow->execute([$monthId]);
        $new = $newRow->fetch();
        audit_log($pdo, 'update', 'month', $monthId, $old, $new);

        $pdo->commit();
        flash_set('success', 'Mes actualizado y cadena recalculada.');
        redirect('history.php?loan_id=' . (int)$m['loan_id']);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'No se pudo actualizar: ' . $e->getMessage());
        redirect('month_edit.php?month_id=' . $monthId);
    }
}

require __DIR__ . '/includes/header.php';
?>

<h1>Editar mes</h1>
<p class="muted">
  Cliente: <strong><?= e($m['client_name']) ?></strong>
  &nbsp;|&nbsp; Préstamo #<?= (int)$m['loan_id'] ?>
</p>

<div class="card" style="max-width:900px">
  <div class="alert alert--warning">
    Este cambio recalculará automáticamente los <strong>meses posteriores existentes</strong> (saltando huecos).
    La fecha debe ser <strong>posterior</strong> al mes anterior y <strong>anterior</strong> al mes siguiente.
  </div>

  <form method="post">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">

    <div class="row">
      <div>
        <label>Fecha inicio del periodo</label>
        <input name="month_date" type="date" value="<?= e($m['month_date']) ?>" required>
      </div>
      <div>
        <label>Capital (USD)</label>
        <input name="capital" type="number" step="0.01" min="0" value="<?= e(number_format((float)$m['capital'], 2, '.', '')) ?>" required>
      </div>
      <div>
        <label>Tasa (%) (mensual)</label>
        <input name="interest_rate" type="number" step="0.01" min="0" value="<?= e(number_format((float)$m['interest_rate'], 2, '.', '')) ?>" required>
      </div>
      <div>
        <label>Abono (USD)</label>
        <input name="payment" type="number" step="0.01" min="0" value="<?= e(number_format((float)$m['payment'], 2, '.', '')) ?>" required>
      </div>
    </div>

    <div class="row">
      <div>
        <label>Fecha del pago (opcional)</label>
        <input name="payment_date" type="date" value="<?= e($m['payment_date'] ?? '') ?>">
        <div class="muted" style="margin-top:6px">Se usa para el reporte de caja. Si abono &gt; 0 y está vacío, se usa la fecha de hoy.</div>
      </div>
    </div>

    <div class="actions" style="margin-top:14px">
      <button class="btn btn--ok" type="submit">Guardar cambios</button>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$m['loan_id'] ?>">Cancelar</a>
    </div>
  </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
