<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();

// Crear deuda fija
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_debt') {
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
        redirect('fixed_debts.php');
    }
    if ($clientId <= 0 && $debtorName === '') {
        flash_set('error', 'Seleccione un cliente o escriba un nombre.');
        redirect('fixed_debts.php');
    }

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare('
          INSERT INTO fixed_debts (client_id, debtor_name, title, description, amount_total, due_date, status)
          VALUES (?, ?, ?, ?, ?, ?, "open")
        ');
        $ins->execute([
            $clientId > 0 ? $clientId : null,
            $clientId > 0 ? null : $debtorName,
            $title,
            $description ?: null,
            $amount,
            $dueDate,
        ]);
        $id = (int)$pdo->lastInsertId();
        audit_log($pdo, 'create', 'fixed_debt', $id, null, [
            'client_id' => $clientId > 0 ? $clientId : null,
            'debtor_name' => $clientId > 0 ? null : $debtorName,
            'title' => $title,
            'amount_total' => $amount,
            'due_date' => $dueDate,
        ]);
        $pdo->commit();
        flash_set('success', 'Deuda fija creada.');
        redirect('fixed_debt.php?id=' . $id);
    } catch (Throwable $e) {
        $pdo->rollBack();
        flash_set('error', 'No se pudo crear: ' . $e->getMessage());
        redirect('fixed_debts.php');
    }
}

$clients = $pdo->query('SELECT id, name FROM clients ORDER BY name ASC')->fetchAll();

$sql = "
  SELECT
    d.*,
    c.name AS client_name,
    COALESCE((SELECT SUM(p.amount) FROM fixed_debt_payments p WHERE p.debt_id = d.id), 0) AS paid_total
  FROM fixed_debts d
  LEFT JOIN clients c ON c.id = d.client_id
  ORDER BY d.status ASC, COALESCE(d.due_date, '9999-12-31') ASC, d.id DESC
";
$debts = $pdo->query($sql)->fetchAll();

$openCount = 0;
$closedCount = 0;
$totalPending = 0.0;
foreach ($debts as $d) {
    $paid = (float)$d['paid_total'];
    $total = (float)$d['amount_total'];
    $bal = max(0, round($total - $paid, 2));
    if ((string)$d['status'] === 'closed') {
        $closedCount++;
    } else {
        $openCount++;
    }
    $totalPending += $bal;
}

require __DIR__ . '/includes/header.php';
?>

<div class="fd-page">
<div class="page-head fd-page-head">
  <div>
    <div class="fd-title-row">
      <a class="fd-back" href="<?= e(BASE_URL) ?>dashboard.php" aria-label="Volver al dashboard" title="Volver">
        <svg viewBox="0 0 20 20" fill="none">
          <path d="M12.5 4.5 7 10l5.5 5.5" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
      </a>
      <h1 class="page-head__title">Deudas fijas</h1>
    </div>
    <p class="page-head__desc">Cuentas por cobrar con monto fijo. Registra abonos parciales y controla el saldo pendiente con una vista más clara y moderna.</p>
  </div>
</div>

<div class="card fd-form-card fd-form-card--horizontal">
  <div class="section-title">
    <h2>Nueva deuda</h2>
    <span class="section-note">Registro rápido</span>
  </div>
  <p class="fd-form-note">Asocia la deuda a un cliente o regístrala manualmente si aún no existe en tu cartera.</p>
  <form method="post" class="fd-form fd-form--horizontal">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <input type="hidden" name="action" value="add_debt">

    <div class="fd-field">
      <label class="fd-label">Vincular a cliente</label>
      <select name="client_id">
        <option value="0">— No vincular —</option>
        <?php foreach ($clients as $c): ?>
          <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>

    <div class="fd-field">
      <label class="fd-label">O nombre manual</label>
      <input name="debtor_name" placeholder="Nombre de la persona/cuenta">
    </div>

    <div class="fd-field">
      <label class="fd-label">Título</label>
      <input name="title" placeholder="Ej: Cuenta por cobrar" required>
    </div>

    <div class="fd-field">
      <label class="fd-label">Descripción</label>
      <input name="description" placeholder="Nota breve">
    </div>

    <div class="fd-field fd-field--money">
      <label class="fd-label">Monto total (USD)</label>
      <input name="amount_total" type="number" step="0.01" min="0" required>
    </div>

    <div class="fd-field fd-field--date">
      <label class="fd-label">Vence</label>
      <input name="due_date" type="date">
    </div>

    <div class="fd-field fd-field--submit">
      <label class="fd-label fd-label--ghost">Acción</label>
      <button class="btn fd-btn-primary" type="submit">Crear</button>
    </div>
  </form>
</div>

<div class="grid fd-grid">
  <div class="col-12">
    <div class="card fd-list-card">
      <div class="section-title">
        <h2>Listado</h2>
        <span class="metric-badge"><?= count($debts) ?></span>
      </div>
      <div class="fd-summary-strip">
        <div class="fd-summary-pill">
          <span class="fd-summary-pill__k">Pendientes</span>
          <span class="fd-summary-pill__v"><?= $openCount ?></span>
        </div>
        <div class="fd-summary-pill">
          <span class="fd-summary-pill__k">Saldadas</span>
          <span class="fd-summary-pill__v"><?= $closedCount ?></span>
        </div>
        <div class="fd-summary-pill fd-summary-pill--wide">
          <span class="fd-summary-pill__k">Saldo total pendiente</span>
          <span class="fd-summary-pill__v"><?= e(format_usd($totalPending)) ?></span>
        </div>
      </div>
      <div class="table-modern table-scroll">
        <table class="fd-table">
          <thead>
            <tr>
              <th>Persona / Cliente</th>
              <th>Título</th>
              <th>Monto</th>
              <th>Pagado</th>
              <th>Saldo</th>
              <th>Estado</th>
              <th>Acciones</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$debts): ?>
              <tr><td colspan="7" class="muted">No hay deudas fijas registradas.</td></tr>
            <?php endif; ?>
            <?php foreach ($debts as $d): ?>
              <?php
                $paid = (float)$d['paid_total'];
                $total = (float)$d['amount_total'];
                $bal = max(0, round($total - $paid, 2));
                $status = (string)$d['status'];
              ?>
              <tr>
                <td>
                  <div class="fd-person">
                    <div class="fd-person__name"><?= e($d['client_name'] ?: $d['debtor_name']) ?></div>
                  </div>
                </td>
                <td>
                  <div class="fd-title-cell"><?= e($d['title']) ?></div>
                  <?php if (!empty($d['description'])): ?>
                    <div class="fd-title-cell__sub"><?= e($d['description']) ?></div>
                  <?php endif; ?>
                </td>
                <td class="fd-money"><?= e(format_usd($total)) ?></td>
                <td class="fd-paid"><?= e(format_usd($paid)) ?></td>
                <td class="fd-balance"><?= e(format_usd($bal)) ?></td>
                <td>
                  <?php if ($status === 'closed'): ?>
                    <span class="status status--green">Saldado</span>
                  <?php else: ?>
                    <span class="status status--yellow">Pendiente</span>
                  <?php endif; ?>
                </td>
                <td class="actions fd-actions-cell">
                  <a class="btn btn--icon btn--sm fd-icon-btn fd-icon-btn--success" href="<?= e(BASE_URL) ?>fixed_debt.php?id=<?= (int)$d['id'] ?>&focus=payment#registrar-abono" aria-label="Registrar abono" title="Registrar abono">
                    <span class="action-icon" aria-hidden="true">
                      <svg viewBox="0 0 20 20" fill="none">
                        <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                      </svg>
                    </span>
                  </a>
                  <a class="btn btn--ghost btn--icon btn--sm fd-icon-btn" href="<?= e(BASE_URL) ?>fixed_debt.php?id=<?= (int)$d['id'] ?>" aria-label="Abrir deuda" title="Abrir deuda">
                    <span class="action-icon" aria-hidden="true">
                      <svg viewBox="0 0 20 20" fill="none">
                        <path d="M4 13.5V16h2.5L15 7.5 12.5 5 4 13.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
                      </svg>
                    </span>
                  </a>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="fd-mobile-list">
        <?php if (!$debts): ?>
          <div class="fd-mobile-empty muted">No hay deudas fijas registradas.</div>
        <?php endif; ?>
        <?php foreach ($debts as $d): ?>
          <?php
            $paid = (float)$d['paid_total'];
            $total = (float)$d['amount_total'];
            $bal = max(0, round($total - $paid, 2));
            $status = (string)$d['status'];
          ?>
          <div class="fd-mobile-card">
            <div class="fd-mobile-card__head">
              <div>
                <div class="fd-person__name"><?= e($d['client_name'] ?: $d['debtor_name']) ?></div>
                <div class="fd-title-cell" style="margin-top:6px"><?= e($d['title']) ?></div>
                <?php if (!empty($d['description'])): ?>
                  <div class="fd-title-cell__sub"><?= e($d['description']) ?></div>
                <?php endif; ?>
              </div>
              <div>
                <?php if ($status === 'closed'): ?>
                  <span class="status status--green">Saldado</span>
                <?php else: ?>
                  <span class="status status--yellow">Pendiente</span>
                <?php endif; ?>
              </div>
            </div>

            <div class="fd-mobile-card__metrics">
              <div class="fd-mobile-card__metric">
                <span class="fd-mobile-card__label">Monto</span>
                <strong class="fd-money"><?= e(format_usd($total)) ?></strong>
              </div>
              <div class="fd-mobile-card__metric">
                <span class="fd-mobile-card__label">Pagado</span>
                <strong class="fd-paid"><?= e(format_usd($paid)) ?></strong>
              </div>
              <div class="fd-mobile-card__metric">
                <span class="fd-mobile-card__label">Saldo</span>
                <strong class="fd-balance"><?= e(format_usd($bal)) ?></strong>
              </div>
            </div>

            <div class="fd-mobile-card__actions">
              <a class="btn btn--sm fd-mobile-card__primary" href="<?= e(BASE_URL) ?>fixed_debt.php?id=<?= (int)$d['id'] ?>&focus=payment#registrar-abono">Registrar abono</a>
              <a class="btn btn--ghost btn--sm" href="<?= e(BASE_URL) ?>fixed_debt.php?id=<?= (int)$d['id'] ?>">Abrir deuda</a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
