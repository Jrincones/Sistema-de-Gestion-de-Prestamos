<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

function history_safe_date(?string $dateYmd): string
{
    try {
        return $dateYmd ? format_date_dmy($dateYmd) : '—';
    } catch (Throwable $e) {
        return '—';
    }
}

function history_safe_due(?string $startDateYmd, int $termMonths = 1): string
{
    try {
        return $startDateYmd ? format_date_dmy(due_date_from_start($startDateYmd, $termMonths)) : '—';
    } catch (Throwable $e) {
        return '—';
    }
}

$loanId = (int)($_GET['loan_id'] ?? 0);
$clientId = (int)($_GET['client_id'] ?? 0);

// Si viene client_id pero no loan_id, mostrar selector de préstamos
if ($loanId <= 0 && $clientId > 0) {
    $stC = $pdo->prepare('SELECT id, name FROM clients WHERE id = ?');
    $stC->execute([$clientId]);
    $client = $stC->fetch();
    if (!$client) {
        flash_set('error', 'Cliente no encontrado.');
        redirect('clients.php');
    }

    $stL = $pdo->prepare('SELECT id, start_date, interest_rate, active, COALESCE(term_months,1) AS term_months FROM loans WHERE client_id = ? ORDER BY id DESC');
    $stL->execute([$clientId]);
    $loans = $stL->fetchAll();

    require __DIR__ . '/includes/header.php';
    ?>
    <div class="page-head">
      <div>
        <h1 class="page-head__title">Historial de <?= e($client['name']) ?></h1>
        <p class="page-head__desc">Selecciona uno de los préstamos de este cliente para ver su detalle mensual, editarlo o eliminarlo.</p>
      </div>
      <div class="page-head__side">
        <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>clients.php">Volver</a>
      </div>
    </div>

    <div class="card history-selector-card">
      <div class="section-title">
        <h2>Préstamos del cliente</h2>
        <span class="metric-badge"><?= count($loans) ?></span>
      </div>
      <div class="history-loan-list">
        <?php if (!$loans): ?>
          <div class="muted">Este cliente no tiene préstamos aún.</div>
        <?php endif; ?>
        <?php foreach ($loans as $l): ?>
          <div class="history-loan-item">
            <div class="history-loan-item__main">
              <div class="history-loan-item__meta">
                <span class="history-loan-item__id">Préstamo #<?= (int)$l['id'] ?></span>
                <span class="pill pill--rate pill--rate-soft"><?= e(number_format((float)$l['interest_rate'],2)) ?>%</span>
                <?php if ((int)$l['active'] !== 1): ?>
                  <span class="status status--red">Inactivo</span>
                <?php endif; ?>
              </div>
              <a class="btn history-loan-item__btn" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$l['id'] ?>">
                Inicio <?= e(history_safe_date($l['start_date'])) ?>
                &nbsp;|&nbsp; Fin <?= e(history_safe_due($l['start_date'], (int)$l['term_months'])) ?>
                &nbsp;|&nbsp; Plazo <?= (int)$l['term_months'] ?> mes<?= (int)$l['term_months'] > 1 ? 'es' : '' ?>
                &nbsp;|&nbsp; Tasa <?= e(number_format((float)$l['interest_rate'],2)) ?>%
              </a>
            </div>
            <div class="history-loan-item__side">
              <a class="btn btn--ghost btn--sm" href="<?= e(BASE_URL) ?>loan_history_import.php?loan_id=<?= (int)$l['id'] ?>">
                Cargar historial anterior
              </a>
              <form method="post" action="<?= e(BASE_URL) ?>loan_delete.php" style="display:inline"
                    onsubmit="return confirm('¿Seguro que deseas ELIMINAR este préstamo? También se eliminarán todos sus registros mensuales.');">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="loan_id" value="<?= (int)$l['id'] ?>">
                <button class="btn btn--ghost btn--icon btn--trash-soft" type="submit" aria-label="Eliminar préstamo" title="Eliminar préstamo">
                  <span class="action-icon action-icon--solo" aria-hidden="true">
                    <svg viewBox="0 0 20 20" fill="none">
                      <path d="M7 7v7M10 7v7M13 7v7M4 5h12M8 3h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                      <path d="M6 5l.5 11h7L14 5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                  </span>
                </button>
              </form>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php
    require __DIR__ . '/includes/footer.php';
    exit;
}

if ($loanId <= 0) {
    flash_set('error', 'Préstamo inválido.');
    redirect('clients.php');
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
    redirect('clients.php');
}

$stM = $pdo->prepare('SELECT * FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC');
$stM->execute([$loanId]);
$months = $stM->fetchAll();
$termMonths = (int)($loan['term_months'] ?? 1);
$displayStartDate = $months ? (string)$months[0]['month_date'] : (string)$loan['start_date'];

// calcular último mes para acciones
$lastMonth = $months ? end($months) : null;
$monthCount = count($months);
$lastDue = null;
if ($lastMonth) {
    try {
        $lastDue = due_date_from_start($lastMonth['month_date'], $termMonths);
    } catch (Throwable $e) {
        $lastDue = null;
    }
}
$lastDays = $lastDue ? days_until($lastDue) : null;

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Historial mes a mes</h1>
    <p class="page-head__desc">
      Cliente <strong><?= e($loan['client_name']) ?></strong> · Préstamo #<?= (int)$loan['id'] ?> · Tasa <?= e(number_format((float)$loan['interest_rate'],2)) ?>%
    </p>
  </div>
  <div class="page-head__side actions">
    <a class="btn" href="<?= e(BASE_URL) ?>loan_transfer.php?loan_id=<?= (int)$loanId ?>">
      Cambiar cliente
    </a>
    <a class="btn btn--danger" href="<?= e(BASE_URL) ?>loan_restart.php?loan_id=<?= (int)$loanId ?>"
       onclick="return confirm('¿Reiniciar este préstamo desde hoy? Esto borrará todo el historial mensual.');">
      Reiniciar desde hoy
    </a>
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>clients.php">Volver</a>
    <form method="post" action="<?= e(BASE_URL) ?>loan_delete.php" style="display:inline"
          onsubmit="return confirm('¿Seguro que deseas ELIMINAR este préstamo? También se eliminarán todos sus registros mensuales.');">
      <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
      <input type="hidden" name="loan_id" value="<?= (int)$loanId ?>">
      <button class="btn btn--ghost btn--icon btn--trash-soft" type="submit" aria-label="Eliminar préstamo" title="Eliminar préstamo">
        <span class="action-icon action-icon--solo" aria-hidden="true">
          <svg viewBox="0 0 20 20" fill="none">
            <path d="M7 7v7M10 7v7M13 7v7M4 5h12M8 3h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
            <path d="M6 5l.5 11h7L14 5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
          </svg>
        </span>
      </button>
    </form>
  </div>
</div>

<div class="grid history-summary-grid">
  <div class="col-3">
    <div class="kpi">
      <div class="kpi__label">Inicio</div>
      <div class="kpi__value history-kpi__value"><?= e(history_safe_date($displayStartDate)) ?></div>
    </div>
  </div>
  <div class="col-3">
    <div class="kpi">
      <div class="kpi__label">Vencimiento base</div>
      <div class="kpi__value history-kpi__value"><?= e(history_safe_due($displayStartDate, $termMonths)) ?></div>
    </div>
  </div>
  <div class="col-3">
    <div class="kpi">
      <div class="kpi__label">Meses registrados</div>
      <div class="kpi__value"><?= $monthCount ?></div>
    </div>
  </div>
  <div class="col-3">
    <div class="kpi">
      <div class="kpi__label">Último vencimiento / plazo</div>
      <div class="kpi__value history-kpi__value"><?= $lastDue ? e(history_safe_date($lastDue)) : '—' ?></div>
      <?php if ($lastDays !== null): ?>
        <div class="muted"><?= $termMonths ?> mes<?= $termMonths > 1 ? 'es' : '' ?> · <?= $lastDays >= 0 ? $lastDays . ' día(s)' : 'Vencido hace ' . abs($lastDays) . ' día(s)' ?></div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card">
  <div class="section-title">
    <h2>Registros mensuales</h2>
    <div class="actions">
      <a class="btn" href="<?= e(BASE_URL) ?>export.php?loan_id=<?= (int)$loanId ?>&format=csv">Exportar Excel (CSV)</a>
      <a class="btn" href="<?= e(BASE_URL) ?>export.php?loan_id=<?= (int)$loanId ?>&format=pdf">Exportar PDF</a>
      <?php if ($lastMonth): ?>
        <a class="btn btn--ok" href="<?= e(BASE_URL) ?>payment.php?month_id=<?= (int)$lastMonth['id'] ?>">Registrar abono del último mes</a>
      <?php endif; ?>
    </div>
  </div>

  <div class="table-modern table-scroll" style="margin-top:10px">
    <table class="history-table">
      <thead>
        <tr>
          <th>Inicio</th>
          <th>Vence</th>
          <th>Capital</th>
          <th>Tasa</th>
          <th>Intereses</th>
          <th>Total</th>
          <th>Abono</th>
          <th>Acción</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$months): ?>
          <tr><td colspan="8" class="muted">Sin registros mensuales.</td></tr>
        <?php endif; ?>
        <?php foreach ($months as $m): ?>
          <?php
            try {
                $due = due_date_from_start($m['month_date'], $termMonths);
                $days = days_until($due);
            } catch (Throwable $e) {
                $due = null;
                $days = 999;
            }
            if ($days <= 3) {
                $statusClass = 'status status--red';
                $statusText = ($days < 0) ? 'Vencido' : 'Crítico';
            } elseif ($days <= 7) {
                $statusClass = 'status status--yellow';
                $statusText = 'Por vencer';
            } else {
                $statusClass = 'status status--green';
                $statusText = 'Al día';
            }
          ?>
          <tr>
            <td><?= e(history_safe_date($m['month_date'])) ?></td>
            <td class="history-table__due">
              <div class="history-table__due-date"><?= e(history_safe_date($due)) ?></div>
              <div class="history-table__due-status"><span class="<?= e($statusClass) ?>"><?= e($statusText) ?></span></div>
            </td>
            <td><?= e(format_usd($m['capital'])) ?></td>
            <td><?= e(number_format((float)$m['interest_rate'],2)) ?>%</td>
            <td><?= e(format_usd($m['interest_amount'])) ?></td>
            <td><strong><?= e(format_usd($m['total'])) ?></strong></td>
            <td><?= e(format_usd($m['payment'])) ?></td>
            <td class="actions">
              <a class="btn btn--sm" href="<?= e(BASE_URL) ?>payment.php?month_id=<?= (int)$m['id'] ?>">Abono / generar</a>
              <a class="btn btn--ghost btn--sm" href="<?= e(BASE_URL) ?>month_edit.php?month_id=<?= (int)$m['id'] ?>">Editar</a>
              <form method="post" action="<?= e(BASE_URL) ?>month_delete.php" style="display:inline"
                    onsubmit="return confirm('¿Seguro que deseas ELIMINAR este mes? Se recalcularán los meses posteriores existentes.');">
                <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="month_id" value="<?= (int)$m['id'] ?>">
                <button class="btn btn--danger btn--sm" type="submit">Eliminar</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
