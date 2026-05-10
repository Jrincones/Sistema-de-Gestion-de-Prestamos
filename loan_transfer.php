<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();

$loanId = (int)($_GET['loan_id'] ?? ($_POST['loan_id'] ?? 0));
if ($loanId <= 0) {
    flash_set('error', 'Préstamo inválido.');
    redirect('dashboard.php');
}

$st = $pdo->prepare("
  SELECT l.*, c.name AS client_name
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  WHERE l.id = ?
  LIMIT 1
");
$st->execute([$loanId]);
$loan = $st->fetch();
if (!$loan) {
    flash_set('error', 'Préstamo no encontrado.');
    redirect('dashboard.php');
}

$clientsSt = $pdo->prepare('SELECT id, name FROM clients WHERE id <> ? ORDER BY name ASC');
$clientsSt->execute([(int)$loan['client_id']]);
$clients = $clientsSt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();

    $newClientId = (int)($_POST['new_client_id'] ?? 0);
    $confirm = (string)($_POST['confirm_transfer'] ?? '');

    if ($newClientId <= 0) {
        flash_set('error', 'Seleccione el nuevo cliente.');
        redirect('loan_transfer.php?loan_id=' . $loanId);
    }
    if ($newClientId === (int)$loan['client_id']) {
        flash_set('error', 'El préstamo ya pertenece a ese cliente.');
        redirect('loan_transfer.php?loan_id=' . $loanId);
    }
    if ($confirm !== '1') {
        flash_set('error', 'Debe confirmar el cambio de cliente.');
        redirect('loan_transfer.php?loan_id=' . $loanId);
    }

    $newClientSt = $pdo->prepare('SELECT id, name FROM clients WHERE id = ? LIMIT 1');
    $newClientSt->execute([$newClientId]);
    $newClient = $newClientSt->fetch();
    if (!$newClient) {
        flash_set('error', 'El nuevo cliente no existe.');
        redirect('loan_transfer.php?loan_id=' . $loanId);
    }

    $pdo->beginTransaction();
    try {
        $oldState = [
            'loan_id' => (int)$loan['id'],
            'client_id' => (int)$loan['client_id'],
            'client_name' => (string)$loan['client_name'],
        ];

        $upd = $pdo->prepare('UPDATE loans SET client_id = ? WHERE id = ?');
        $upd->execute([$newClientId, $loanId]);

        $newState = [
            'loan_id' => (int)$loan['id'],
            'client_id' => (int)$newClient['id'],
            'client_name' => (string)$newClient['name'],
        ];

        audit_log($pdo, 'transfer', 'loan', $loanId, $oldState, $newState);

        $pdo->commit();
        flash_set('success', 'Préstamo reasignado correctamente a ' . $newClient['name'] . '.');
        redirect('history.php?loan_id=' . $loanId);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'No se pudo cambiar el cliente: ' . $e->getMessage());
        redirect('loan_transfer.php?loan_id=' . $loanId);
    }
}

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Cambiar cliente del préstamo</h1>
    <p class="page-head__desc">Reasigna este préstamo al cliente correcto sin perder historial mensual ni trazabilidad.</p>
  </div>
  <div class="page-head__side">
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$loanId ?>">Volver</a>
  </div>
</div>

<div class="card" style="max-width:900px">
  <div class="section-title">
    <h2>Confirmación de reasignación</h2>
  </div>

  <div class="row">
    <div class="form-stack">
      <label>Cliente actual</label>
      <input value="<?= e($loan['client_name']) ?>" disabled>
    </div>
    <div class="form-stack">
      <label>Préstamo</label>
      <input value="Préstamo #<?= (int)$loan['id'] ?> | Tasa <?= e(number_format((float)$loan['interest_rate'],2)) ?>% | Inicio <?= e(format_date_dmy($loan['start_date'])) ?>" disabled>
    </div>
  </div>

  <form method="post" style="margin-top:14px" onsubmit="return confirm('¿Confirmas cambiar este préstamo al cliente seleccionado? El historial mensual se mantendrá y quedará auditado.');">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="loan_id" value="<?= (int)$loanId ?>">

    <label>Nuevo cliente</label>
    <select name="new_client_id" required>
      <option value="">Seleccione un cliente</option>
      <?php foreach ($clients as $c): ?>
        <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
      <?php endforeach; ?>
    </select>

    <label style="margin-top:12px; display:flex; gap:10px; align-items:center; text-transform:none; letter-spacing:0; font-size:14px; color:#cbd5e1;">
      <input type="checkbox" name="confirm_transfer" value="1" style="width:auto">
      <span>Confirmo que este préstamo realmente pertenece a otro cliente y que el historial debe mantenerse.</span>
    </label>

    <div class="actions" style="margin-top:14px">
      <button class="btn btn--ok" type="submit">Cambiar cliente</button>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$loanId ?>">Cancelar</a>
    </div>
  </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>

