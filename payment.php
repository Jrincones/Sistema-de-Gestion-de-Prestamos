<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/loan_recalc.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

$monthId = (int)($_GET['month_id'] ?? 0);
if ($monthId <= 0) {
    flash_set('error', 'Registro mensual inválido.');
    redirect('dashboard.php');
}

// Cargar datos
$sql = "
  SELECT
    lm.*,
    l.id AS loan_id,
    l.client_id,
    l.active,
    COALESCE(l.term_months,1) AS term_months,
    c.name AS client_name
  FROM loan_months lm
  INNER JOIN loans l ON l.id = lm.loan_id
  INNER JOIN clients c ON c.id = l.client_id
  WHERE lm.id = ?
  LIMIT 1
";
$st = $pdo->prepare($sql);
$st->execute([$monthId]);
$row = $st->fetch();
if (!$row) {
    flash_set('error', 'Registro no encontrado.');
    redirect('dashboard.php');
}

if ((int)$row['active'] !== 1) {
    flash_set('warning', 'Este préstamo no está activo.');
}

$termMonths = (int)$row['term_months'];
$nextMonthDate = add_months_keep_day($row['month_date'], $termMonths);
$chkNext = $pdo->prepare('SELECT id FROM loan_months WHERE loan_id = ? AND month_date = ? LIMIT 1');
$chkNext->execute([(int)$row['loan_id'], $nextMonthDate]);
$nextExistsRow = $chkNext->fetch();
$nextExists = (bool)$nextExistsRow;

$inlineWarning = '';
$postedPayment = null;
$postedPaymentDate = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();

    $payment = (float)($_POST['payment'] ?? 0);
    $paymentDate = trim($_POST['payment_date'] ?? '');
    if ($paymentDate === '') $paymentDate = null;
    $postedPayment = $payment;
    $postedPaymentDate = $paymentDate;

    if ($payment < 0) {
        $inlineWarning = 'El abono no puede ser negativo.';
    }

    // Protección anti-doble acción:
    // 1) Si ya hay un pago registrado y se intenta cambiar, exigir confirmación
    $needsOverwriteConfirm = ((float)$row['payment'] > 0) && (round((float)$row['payment'], 2) !== round($payment, 2));
    if ($inlineWarning === '' && $needsOverwriteConfirm && empty($_POST['confirm_overwrite'])) {
        $inlineWarning = 'Este mes ya tiene un pago registrado. Marca "Confirmar sobrescritura" para cambiarlo.';
    }

    // 2) Si ya existe el mes siguiente, exigir confirmación (porque se recalculará en cascada)
    if ($inlineWarning === '' && $nextExists && empty($_POST['confirm_next_exists'])) {
        $inlineWarning = 'El mes siguiente ya existe. Marca "Confirmar recálculo" para recalcular los meses posteriores.';
    }

    if ($inlineWarning === '') {
        $pdo->beginTransaction();
        try {
            // Releer y bloquear el mes actual para evitar condiciones de carrera
            $stLock = $pdo->prepare('SELECT * FROM loan_months WHERE id = ? FOR UPDATE');
            $stLock->execute([$monthId]);
            $current = $stLock->fetch();
            if (!$current) {
                throw new RuntimeException('Registro mensual no encontrado.');
            }

            $oldMonth = $current;

            // 1) actualizar pago + payment_date
            $pd = ($payment > 0) ? ($paymentDate ?: date('Y-m-d')) : null;
            $upd = $pdo->prepare('UPDATE loan_months SET payment = ?, payment_date = ? WHERE id = ?');
            $upd->execute([$payment, $pd, $monthId]);

            // 2) Si el préstamo se paga completo => cerrar automáticamente
            $remainingCapital = round(((float)$current['total']) - $payment, 2);
            if ($remainingCapital <= 0) {
                // eliminar meses futuros para evitar inconsistencias
                $delFuture = $pdo->prepare('DELETE FROM loan_months WHERE loan_id = ? AND month_date > ?');
                $delFuture->execute([(int)$row['loan_id'], (string)$current['month_date']]);

                $close = $pdo->prepare('UPDATE loans SET active = 0, closed_at = NOW() WHERE id = ?');
                $close->execute([(int)$row['loan_id']]);

                $newMonthSt = $pdo->prepare('SELECT * FROM loan_months WHERE id = ? LIMIT 1');
                $newMonthSt->execute([$monthId]);
                $newMonth = $newMonthSt->fetch();
                audit_log($pdo, 'update', 'month', $monthId, $oldMonth, $newMonth);
                audit_log($pdo, 'close', 'loan', (int)$row['loan_id'], ['reason' => 'capital<=0', 'at_month' => $current['month_date']], ['active' => 0]);

                $pdo->commit();
                flash_set('success', 'Pago registrado. El préstamo quedó saldado y se cerró automáticamente.');
                redirect('history.php?loan_id=' . (int)$row['loan_id']);
            }

            // 3) Si sigue activo, asegurar active=1 y closed_at NULL (por si estaba cerrado y lo reabrieron editando)
            $open = $pdo->prepare('UPDATE loans SET active = 1, closed_at = NULL WHERE id = ?');
            $open->execute([(int)$row['loan_id']]);

            // 4) Generar siguiente mes si no existe; si existe, recalcular en cascada desde ese mes
            $newCapital = $remainingCapital;
            if ($newCapital < 0) $newCapital = 0.00;
            $rate = (float)$current['interest_rate'];
            [$newInterest, $newTotal] = calc_interest($newCapital, $rate);

            $chk = $pdo->prepare('SELECT id FROM loan_months WHERE loan_id = ? AND month_date = ? LIMIT 1');
            $chk->execute([(int)$row['loan_id'], $nextMonthDate]);
            $exists = $chk->fetch();

            if (!$exists) {
                $ins = $pdo->prepare('
                  INSERT INTO loan_months (loan_id, month_date, capital, interest_rate, interest_amount, total, payment, payment_date)
                  VALUES (?, ?, ?, ?, ?, ?, 0, NULL)
                ');
                $ins->execute([(int)$row['loan_id'], $nextMonthDate, $newCapital, $rate, $newInterest, $newTotal]);
                $msg = 'Pago registrado y siguiente mes generado automáticamente.';
            } else {
                // El siguiente mes ya existe: recalcular cadena desde el siguiente mes (y posteriores)
                recalc_from_date($pdo, (int)$row['loan_id'], $nextMonthDate);
                $msg = 'Pago registrado. El siguiente mes ya existía; se recalculó la cadena desde ese mes.';
            }

            $newMonthSt = $pdo->prepare('SELECT * FROM loan_months WHERE id = ? LIMIT 1');
            $newMonthSt->execute([$monthId]);
            $newMonth = $newMonthSt->fetch();
            audit_log($pdo, 'update', 'month', $monthId, $oldMonth, $newMonth);

            $pdo->commit();
            flash_set('success', $msg);
            redirect('history.php?loan_id=' . (int)$row['loan_id']);
        } catch (Throwable $e) {
            $pdo->rollBack();
            flash_set('error', 'Error al registrar/generar: ' . $e->getMessage());
            redirect('payment.php?month_id=' . $monthId);
        }
    }
}

require __DIR__ . '/includes/header.php';
$dueDate = due_date_from_start($row['month_date'], $termMonths);
?>

<h1>Registrar pago</h1>
<p class="muted">
  Cliente: <strong><?= e($row['client_name']) ?></strong>
  &nbsp;|&nbsp; Inicio: <strong><?= e(format_date_dmy($row['month_date'])) ?></strong>
  &nbsp;|&nbsp; Vence: <strong><?= e(format_date_dmy($dueDate)) ?></strong>
</p>

<div class="grid">
  <div class="col-6">
    <div class="card">
      <h2>Datos del mes</h2>
      <table>
        <tr><th>Fecha inicio</th><td><?= e(format_date_dmy($row['month_date'])) ?></td></tr>
        <tr><th>Fecha vencimiento</th><td><?= e(format_date_dmy($dueDate)) ?></td></tr>
        <tr><th>Capital</th><td><?= e(format_usd($row['capital'])) ?></td></tr>
        <tr><th>Tasa</th><td><?= e(number_format((float)$row['interest_rate'], 2)) ?>%</td></tr>
        <tr><th>Intereses</th><td><?= e(format_usd($row['interest_amount'])) ?></td></tr>
        <tr><th>Total</th><td><strong><?= e(format_usd($row['total'])) ?></strong></td></tr>
        <tr><th>Abono actual</th><td><?= e(format_usd($row['payment'])) ?></td></tr>
      </table>
      <p class="muted" style="margin-top:10px">
        Si el cliente no paga, registre abono 0. El sistema aplicará interés sobre el total anterior (interés sobre interés).
      </p>
    </div>
  </div>

  <div class="col-6">
    <div class="card">
      <h2>Registrar abono</h2>
      <?php if ($inlineWarning): ?>
        <div class="alert alert--warning"><?= e($inlineWarning) ?></div>
      <?php endif; ?>
      <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <label>Abono del mes (USD)</label>
        <input name="payment" type="number" step="0.01" min="0" value="<?= e(number_format((float)($postedPayment ?? $row['payment']), 2, '.', '')) ?>" required>

        <label style="margin-top:10px">Fecha del pago (para reporte de caja)</label>
        <input name="payment_date" type="date" value="<?= e($postedPaymentDate ?? ($row['payment_date'] ?? date('Y-m-d'))) ?>">

        <?php if ((float)$row['payment'] > 0): ?>
          <label style="margin-top:10px; display:flex; gap:10px; align-items:center">
            <input type="checkbox" name="confirm_overwrite" value="1" style="width:auto">
            <span class="muted">Confirmar sobrescritura (ya había un pago registrado)</span>
          </label>
        <?php endif; ?>

        <?php if ($nextExists): ?>
          <label style="margin-top:10px; display:flex; gap:10px; align-items:center">
            <input type="checkbox" name="confirm_next_exists" value="1" style="width:auto">
            <span class="muted">Confirmar recálculo (el mes siguiente ya existe)</span>
          </label>
        <?php endif; ?>

        <div class="actions" style="margin-top:14px">
          <button class="btn btn--ok" type="submit">Guardar</button>
          <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$row['loan_id'] ?>">Volver</a>
        </div>
      </form>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
