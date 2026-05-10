<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

$clientId = (int)($_GET['client_id'] ?? 0);
if ($clientId <= 0) {
    flash_set('error', 'Cliente inválido.');
    redirect('clients.php');
}

$st = $pdo->prepare('SELECT id, name FROM clients WHERE id = ?');
$st->execute([$clientId]);
$client = $st->fetch();
if (!$client) {
    flash_set('error', 'Cliente no encontrado.');
    redirect('clients.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
    $capital = (float)($_POST['capital'] ?? 0);
    $rate = (float)($_POST['interest_rate'] ?? 0);
    $date = trim($_POST['start_date'] ?? date('Y-m-d'));
    $termMonths = (int)($_POST['term_months'] ?? 1);

    if ($capital <= 0) {
        flash_set('error', 'El capital debe ser mayor a 0.');
        redirect('loan_new.php?client_id=' . $clientId);
    }
    if ($rate < 0) {
        flash_set('error', 'La tasa no puede ser negativa.');
        redirect('loan_new.php?client_id=' . $clientId);
    }
    if (!$date) {
        $date = date('Y-m-d');
    }
    if (!in_array($termMonths, [1, 2], true)) {
        $termMonths = 1;
    }

    $monthDate = $date;
    [$interest, $total] = calc_interest($capital, $rate);

    $pdo->beginTransaction();
    try {
        $insLoan = $pdo->prepare('INSERT INTO loans (client_id, interest_rate, start_date, term_months, active) VALUES (?, ?, ?, ?, 1)');
        $insLoan->execute([$clientId, $rate, $date, $termMonths]);
        $loanId = (int)$pdo->lastInsertId();

        $insMonth = $pdo->prepare('
          INSERT INTO loan_months (loan_id, month_date, capital, interest_rate, interest_amount, total, payment)
          VALUES (?, ?, ?, ?, ?, ?, 0)
        ');
        $insMonth->execute([$loanId, $monthDate, $capital, $rate, $interest, $total]);

        $pdo->commit();
        flash_set('success', 'Préstamo creado y mes inicial registrado.');
        redirect('history.php?loan_id=' . $loanId);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'No se pudo crear el préstamo. ' . $e->getMessage());
        redirect('loan_new.php?client_id=' . $clientId);
    }
}

require __DIR__ . '/includes/header.php';
?>

<h1>Nuevo préstamo</h1>
<p class="muted">Cliente: <strong><?= e($client['name']) ?></strong></p>

<div class="card" style="max-width:820px">
  <form method="post">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">

    <div class="row">
      <div>
        <label>Capital (USD)</label>
        <input name="capital" type="number" step="0.01" min="0" required>
      </div>
      <div>
        <label>Tasa de interés (%)</label>
        <input name="interest_rate" type="number" step="0.01" min="0" required>
      </div>
      <div>
        <label>Fecha inicio</label>
        <input name="start_date" type="date" value="<?= e(date('Y-m-d')) ?>" required>
      </div>
      <div>
        <label>Duración</label>
        <select name="term_months">
          <option value="1">1 mes</option>
          <option value="2">2 meses</option>
        </select>
      </div>
    </div>

    <p class="muted" style="margin-top:10px">
      Si no cambias nada, el préstamo se maneja a <strong>1 mes</strong>. También puedes marcar <strong>2 meses</strong> para los pocos casos especiales.<br>
      El sistema calcula: intereses = capital × (%/100) y total = capital + intereses.
    </p>

    <div class="actions" style="margin-top:14px">
      <button class="btn btn--ok" type="submit">Crear préstamo</button>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>clients.php">Volver</a>
    </div>
  </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
