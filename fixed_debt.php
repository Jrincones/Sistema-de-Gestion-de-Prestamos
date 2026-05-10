<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();

$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) {
    flash_set('error', 'Deuda inválida.');
    redirect('fixed_debts.php');
}

$st = $pdo->prepare('
  SELECT d.*, c.name AS client_name
  FROM fixed_debts d
  LEFT JOIN clients c ON c.id = d.client_id
  WHERE d.id = ?
  LIMIT 1
');
$st->execute([$id]);
$debt = $st->fetch();
if (!$debt) {
    flash_set('error', 'Deuda no encontrada.');
    redirect('fixed_debts.php');
}

// Registrar abono
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_payment') {
    csrf_validate();
    $amount = (float)($_POST['amount'] ?? 0);
    $date = trim($_POST['payment_date'] ?? date('Y-m-d'));
    $note = trim($_POST['note'] ?? '');

    if ($amount <= 0) {
        flash_set('error', 'El abono debe ser mayor a 0.');
        redirect('fixed_debt.php?id=' . $id);
    }

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare('INSERT INTO fixed_debt_payments (debt_id, payment_date, amount, note) VALUES (?, ?, ?, ?)');
        $ins->execute([$id, $date, $amount, $note ?: null]);
        $payId = (int)$pdo->lastInsertId();

        // Recalcular estado
        $sum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM fixed_debt_payments WHERE debt_id = ?');
        $sum->execute([$id]);
        $paid = (float)$sum->fetchColumn();
        $total = (float)$debt['amount_total'];
        if ($paid >= $total) {
            $upd = $pdo->prepare('UPDATE fixed_debts SET status="closed", closed_at=NOW() WHERE id=?');
            $upd->execute([$id]);
        } else {
            $upd = $pdo->prepare('UPDATE fixed_debts SET status="open", closed_at=NULL WHERE id=?');
            $upd->execute([$id]);
        }

        audit_log($pdo, 'create', 'fixed_debt_payment', $payId, null, ['debt_id' => $id, 'amount' => $amount, 'payment_date' => $date, 'note' => $note ?: null]);

        $pdo->commit();
        flash_set('success', 'Abono registrado.');
        redirect('fixed_debt.php?id=' . $id);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'No se pudo registrar: ' . $e->getMessage());
        redirect('fixed_debt.php?id=' . $id);
    }
}

// Datos para vista
$sum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM fixed_debt_payments WHERE debt_id = ?');
$sum->execute([$id]);
$paid = (float)$sum->fetchColumn();
$total = (float)$debt['amount_total'];
$balance = max(0, round($total - $paid, 2));

$payments = $pdo->prepare('SELECT * FROM fixed_debt_payments WHERE debt_id = ? ORDER BY payment_date DESC, id DESC');
$payments->execute([$id]);
$payments = $payments->fetchAll();

$name = $debt['client_name'] ?: $debt['debtor_name'];
$paidPercent = $total > 0 ? min(100, round(($paid / $total) * 100, 1)) : 0;
$focusPayment = (string)($_GET['focus'] ?? '') === 'payment';

require __DIR__ . '/includes/header.php';
?>

<div class="actions" style="justify-content:space-between;align-items:flex-end">
  <div>
    <h1>Deuda fija</h1>
    <p class="muted">
      Persona/Cliente: <strong><?= e($name) ?></strong>
      &nbsp;|&nbsp; Estado: <strong><?= e($debt['status'] === 'closed' ? 'Saldado' : 'Pendiente') ?></strong>
      <?php if (!empty($debt['due_date'])): ?>
        &nbsp;|&nbsp; Vence: <strong><?= e(format_date_dmy($debt['due_date'])) ?></strong>
      <?php endif; ?>
    </p>
  </div>
  <div class="actions">
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>fixed_debts.php">Volver</a>
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>fixed_debt_edit.php?id=<?= (int)$id ?>">Editar</a>
    <form method="post" action="<?= e(BASE_URL) ?>fixed_debt_delete.php" style="display:inline"
          onsubmit="return confirm('¿Seguro que deseas ELIMINAR esta deuda fija y sus abonos?');">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="id" value="<?= (int)$id ?>">
      <button class="btn btn--danger" type="submit">Eliminar</button>
    </form>
  </div>
</div>

<div class="grid">
  <div class="col-6">
    <div class="kpi">
      <div class="kpi__label">Monto total</div>
      <div class="kpi__value"><?= e(format_usd($total)) ?></div>
    </div>
  </div>
  <div class="col-3">
    <div class="kpi">
      <div class="kpi__label">Pagado</div>
      <div class="kpi__value"><?= e(format_usd($paid)) ?></div>
    </div>
  </div>
  <div class="col-3">
    <div class="kpi">
      <div class="kpi__label">Saldo</div>
      <div class="kpi__value"><?= e(format_usd($balance)) ?></div>
    </div>
  </div>
</div>

<div class="card fd-detail-progress">
  <div class="fd-detail-progress__head">
    <div>
      <h2 style="margin:0">Progreso de cobro</h2>
      <div class="muted" style="margin-top:6px">Ya se ha pagado <?= e(format_usd($paid)) ?> de <?= e(format_usd($total)) ?>.</div>
    </div>
    <div class="fd-detail-progress__percent"><?= e(number_format($paidPercent, 1)) ?>%</div>
  </div>
  <div class="fd-progressbar" aria-hidden="true">
    <span style="width:<?= e(number_format($paidPercent, 1, '.', '')) ?>%"></span>
  </div>
  <div class="fd-detail-progress__foot">
    <span class="fd-summary-pill fd-summary-pill--wide" style="margin:0">
      <span class="fd-summary-pill__k">Saldo pendiente</span>
      <span class="fd-summary-pill__v"><?= e(format_usd($balance)) ?></span>
    </span>
  </div>
</div>

<div class="grid">
  <div class="col-6">
    <div id="registrar-abono" class="card <?= $focusPayment ? 'fd-payment-focus' : '' ?>">
      <h2>Registrar abono</h2>
      <p class="muted" style="margin-top:-4px">Registra el monto abonado y el sistema recalculará el saldo restante de inmediato.</p>
      <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="add_payment">

        <div class="row">
          <div>
            <label>Fecha del abono</label>
            <input type="date" name="payment_date" value="<?= e(date('Y-m-d')) ?>" required>
          </div>
          <div>
            <label>Monto (USD)</label>
            <input type="number" step="0.01" min="0" name="amount" required <?= $focusPayment ? 'autofocus' : '' ?>>
          </div>
        </div>

        <label>Nota (opcional)</label>
        <input name="note" placeholder="Ej: transferencia, efectivo, etc.">

        <div style="margin-top:12px" class="actions">
          <button class="btn btn--ok" type="submit">Guardar abono</button>
        </div>
      </form>
    </div>
  </div>

  <div class="col-6">
    <div class="card">
      <h2>Historial de abonos</h2>
      <div class="table-modern table-scroll">
        <table>
          <thead>
            <tr>
              <th>Fecha</th>
              <th>Monto</th>
              <th>Nota</th>
              <th></th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$payments): ?>
              <tr><td colspan="4" class="muted">Sin abonos registrados.</td></tr>
            <?php endif; ?>
            <?php foreach ($payments as $p): ?>
              <tr>
                <td><?= e(format_date_dmy($p['payment_date'])) ?></td>
                <td><strong><?= e(format_usd($p['amount'])) ?></strong></td>
                <td class="muted"><?= e($p['note'] ?? '') ?></td>
                <td class="actions">
                  <form method="post" action="<?= e(BASE_URL) ?>fixed_debt_payment_delete.php"
                        onsubmit="return confirm('¿Eliminar este abono?');" style="display:inline">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="payment_id" value="<?= (int)$p['id'] ?>">
                    <input type="hidden" name="debt_id" value="<?= (int)$id ?>">
                    <button class="btn btn--danger btn--sm btn--icon" type="submit" title="Eliminar">X</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
