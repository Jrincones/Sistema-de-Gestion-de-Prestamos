<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

$loanId = (int)($_GET['loan_id'] ?? ($_POST['loan_id'] ?? 0));
if ($loanId <= 0) {
    flash_set('error', 'Préstamo inválido.');
    redirect('dashboard.php');
}

$sqlLoan = "
  SELECT l.*, c.name AS client_name
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  WHERE l.id = ?
  LIMIT 1
";
$st = $pdo->prepare($sqlLoan);
$st->execute([$loanId]);
$loan = $st->fetch();
if (!$loan) {
    flash_set('error', 'Préstamo no encontrado.');
    redirect('dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
    $capital = (float)($_POST['capital_restart'] ?? 0);
    $rate = (float)($_POST['rate_restart'] ?? 0);
    $start = trim($_POST['start_date'] ?? date('Y-m-d'));
    $termMonths = (int)($_POST['term_months'] ?? 1);

    if ($capital < 0 || $rate < 0) {
        flash_set('error', 'Capital y tasa no pueden ser negativos.');
        redirect('loan_restart.php?loan_id=' . $loanId);
    }
    if (!$start) $start = date('Y-m-d');
    if (!in_array($termMonths, [1, 2], true)) $termMonths = 1;

    [$interest, $total] = calc_interest($capital, $rate);

    $pdo->beginTransaction();
    try {
        // Auditoría: snapshot previo
        $oldMonths = $pdo->prepare('SELECT * FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC');
        $oldMonths->execute([$loanId]);
        $oldState = [
            'loan' => $loan,
            'months' => $oldMonths->fetchAll(),
        ];

        // Borrar todo el historial mensual
        $del = $pdo->prepare('DELETE FROM loan_months WHERE loan_id = ?');
        $del->execute([$loanId]);

        // Reactivar préstamo y actualizar datos base
        $updLoan = $pdo->prepare('UPDATE loans SET active = 1, start_date = ?, interest_rate = ?, term_months = ? WHERE id = ?');
        $updLoan->execute([$start, $rate, $termMonths, $loanId]);

        // Insertar nuevo mes inicial desde hoy (o fecha seleccionada)
        $ins = $pdo->prepare('
          INSERT INTO loan_months (loan_id, month_date, capital, interest_rate, interest_amount, total, payment)
          VALUES (?, ?, ?, ?, ?, ?, 0)
        ');
        $ins->execute([$loanId, $start, $capital, $rate, $interest, $total]);

        // Auditoría: snapshot nuevo
        $newLoan = $pdo->prepare('SELECT * FROM loans WHERE id = ? LIMIT 1');
        $newLoan->execute([$loanId]);
        $newMonths = $pdo->prepare('SELECT * FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC');
        $newMonths->execute([$loanId]);
        $newState = [
            'loan' => $newLoan->fetch(),
            'months' => $newMonths->fetchAll(),
        ];
        audit_log($pdo, 'restart', 'loan', $loanId, $oldState, $newState);

        $pdo->commit();
        flash_set('success', 'Préstamo reiniciado desde la fecha seleccionada.');
        redirect('history.php?loan_id=' . $loanId);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'No se pudo reiniciar: ' . $e->getMessage());
        redirect('loan_restart.php?loan_id=' . $loanId);
    }
}

require __DIR__ . '/includes/header.php';
?>

<h1>Reiniciar préstamo desde hoy</h1>
<p class="muted">
  Cliente: <strong><?= e($loan['client_name']) ?></strong>
  &nbsp;|&nbsp; Préstamo #<?= (int)$loan['id'] ?>
</p>

<div class="card" style="max-width:900px">
  <div class="alert alert--warning">
    <strong>Advertencia:</strong> esta acción eliminará <strong>todos</strong> los registros mensuales del préstamo y creará un nuevo mes inicial.
  </div>

  <form method="post" onsubmit="return confirm('¿Seguro que deseas REINICIAR este préstamo? Se borrará todo el historial mensual.');">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="loan_id" value="<?= (int)$loanId ?>">

    <div class="row">
      <div>
        <label>Fecha inicio (hoy por defecto)</label>
        <input type="date" name="start_date" value="<?= e(date('Y-m-d')) ?>" required>
      </div>
      <div>
        <label>Capital inicial (USD)</label>
        <input type="number" step="0.01" min="0" name="capital_restart" required>
      </div>
      <div>
        <label>Tasa mensual (%)</label>
        <input type="number" step="0.01" min="0" name="rate_restart" required>
      </div>
      <div>
        <label>Plazo</label>
        <select name="term_months">
          <option value="1" <?= ((int)($loan['term_months'] ?? 1) === 1) ? 'selected' : '' ?>>1 mes</option>
          <option value="2" <?= ((int)($loan['term_months'] ?? 1) === 2) ? 'selected' : '' ?>>2 meses</option>
        </select>
      </div>
    </div>

    <div class="actions" style="margin-top:14px">
      <button class="btn btn--danger" type="submit">Reiniciar préstamo</button>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$loanId ?>">Cancelar</a>
    </div>
  </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
