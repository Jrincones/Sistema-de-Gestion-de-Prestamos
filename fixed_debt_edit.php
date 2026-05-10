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

$st = $pdo->prepare('SELECT * FROM fixed_debts WHERE id = ? LIMIT 1');
$st->execute([$id]);
$debt = $st->fetch();
if (!$debt) {
    flash_set('error', 'Deuda no encontrada.');
    redirect('fixed_debts.php');
}

$clients = $pdo->query('SELECT id, name FROM clients ORDER BY name ASC')->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
    $clientId = (int)($_POST['client_id'] ?? 0);
    $debtorName = trim($_POST['debtor_name'] ?? '');
    $title = trim($_POST['title'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $amount = (float)($_POST['amount_total'] ?? 0);
    $dueDate = trim($_POST['due_date'] ?? '');
    if ($dueDate === '') $dueDate = null;

    if ($title === '' || $amount <= 0) {
        flash_set('error', 'Título y monto (mayor a 0) son requeridos.');
        redirect('fixed_debt_edit.php?id=' . $id);
    }
    if ($clientId <= 0 && $debtorName === '') {
        flash_set('error', 'Seleccione un cliente o escriba un nombre.');
        redirect('fixed_debt_edit.php?id=' . $id);
    }

    $pdo->beginTransaction();
    try {
        $old = $debt;
        $upd = $pdo->prepare('
          UPDATE fixed_debts
          SET client_id = ?, debtor_name = ?, title = ?, description = ?, amount_total = ?, due_date = ?
          WHERE id = ?
        ');
        $upd->execute([
            $clientId > 0 ? $clientId : null,
            $clientId > 0 ? null : $debtorName,
            $title,
            $description ?: null,
            $amount,
            $dueDate,
            $id
        ]);

        // Recalcular estado según pagos
        $sum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM fixed_debt_payments WHERE debt_id = ?');
        $sum->execute([$id]);
        $paid = (float)$sum->fetchColumn();
        if ($paid >= $amount) {
            $pdo->prepare('UPDATE fixed_debts SET status="closed", closed_at=NOW() WHERE id=?')->execute([$id]);
        } else {
            $pdo->prepare('UPDATE fixed_debts SET status="open", closed_at=NULL WHERE id=?')->execute([$id]);
        }

        $newRow = $pdo->prepare('SELECT * FROM fixed_debts WHERE id = ? LIMIT 1');
        $newRow->execute([$id]);
        $new = $newRow->fetch();
        audit_log($pdo, 'update', 'fixed_debt', $id, $old, $new);

        $pdo->commit();
        flash_set('success', 'Deuda actualizada.');
        redirect('fixed_debt.php?id=' . $id);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'No se pudo actualizar: ' . $e->getMessage());
        redirect('fixed_debt_edit.php?id=' . $id);
    }
}

require __DIR__ . '/includes/header.php';
?>

<h1>Editar deuda fija</h1>

<div class="card" style="max-width:900px">
  <form method="post">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">

    <label>Vincular a cliente (opcional)</label>
    <select name="client_id">
      <option value="0">— No vincular —</option>
      <?php foreach ($clients as $c): ?>
        <option value="<?= (int)$c['id'] ?>" <?= ((int)$debt['client_id'] === (int)$c['id']) ? 'selected' : '' ?>>
          <?= e($c['name']) ?>
        </option>
      <?php endforeach; ?>
    </select>

    <label>O nombre (si no se vincula)</label>
    <input name="debtor_name" value="<?= e($debt['debtor_name'] ?? '') ?>">

    <label>Título</label>
    <input name="title" value="<?= e($debt['title']) ?>" required>

    <label>Descripción (opcional)</label>
    <input name="description" value="<?= e($debt['description'] ?? '') ?>">

    <div class="row">
      <div>
        <label>Monto total (USD)</label>
        <input name="amount_total" type="number" step="0.01" min="0" value="<?= e(number_format((float)$debt['amount_total'], 2, '.', '')) ?>" required>
      </div>
      <div>
        <label>Vence (opcional)</label>
        <input name="due_date" type="date" value="<?= e($debt['due_date'] ?? '') ?>">
      </div>
    </div>

    <div class="actions" style="margin-top:14px">
      <button class="btn btn--ok" type="submit">Guardar</button>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>fixed_debt.php?id=<?= (int)$id ?>">Cancelar</a>
    </div>
  </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>

