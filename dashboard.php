<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

// KPIs: capital actual (último mes) y ganancias proyectadas (interés del último mes)
// Tomamos una sola fila determinística por préstamo.
$sqlLatest = "
  SELECT lm.*
  FROM loans l
  INNER JOIN loan_months lm ON lm.id = (
    SELECT lm2.id
    FROM loan_months lm2
    WHERE lm2.loan_id = l.id
    ORDER BY lm2.month_date DESC, lm2.id DESC
    LIMIT 1
  )
  WHERE l.active = 1
";
$latestRows = $pdo->query($sqlLatest)->fetchAll();

$totalCapital = 0.0;
$projectedInterest = 0.0;
foreach ($latestRows as $r) {
    $totalCapital += (float)$r['capital'];
    $projectedInterest += (float)$r['interest_amount'];
}

// Lista para tabla (cliente + préstamo + mes actual)
$sqlTable = "
  SELECT
    c.id AS client_id,
    c.name AS client_name,
    l.id AS loan_id,
    l.interest_rate AS loan_rate,
    COALESCE(l.term_months,1) AS term_months,
    lm.id AS month_id,
    lm.month_date,
    lm.capital,
    lm.interest_amount,
    lm.total,
    lm.payment
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  INNER JOIN loan_months lm ON lm.id = (
    SELECT lm2.id
    FROM loan_months lm2
    WHERE lm2.loan_id = l.id
    ORDER BY lm2.month_date DESC, lm2.id DESC
    LIMIT 1
  )
  WHERE l.active = 1
  ORDER BY c.name ASC, l.id DESC
";
$rows = $pdo->query($sqlTable)->fetchAll();

// Orden automático (PC): primero los que vencen más pronto (más urgentes arriba).
// Como el vencimiento = inicio + 1 mes, ordenar por "days_until(due_date)" cumple:
// - Los que iniciaron antes (dentro del mes) suelen vencer antes.
usort($rows, function ($a, $b) {
    $dueA = due_date_from_start($a['month_date'], (int)$a['term_months']);
    $dueB = due_date_from_start($b['month_date'], (int)$b['term_months']);
    $daysA = days_until($dueA);
    $daysB = days_until($dueB);
    if ($daysA === $daysB) {
        return strcmp((string)$a['client_name'], (string)$b['client_name']);
    }
    return $daysA <=> $daysB; // menor => vence antes => más arriba
});

$groupedRows = [];
foreach ($rows as $r) {
    $cid = (int)$r['client_id'];
    if (!isset($groupedRows[$cid])) {
        $groupedRows[$cid] = [
            'client_id' => $cid,
            'client_name' => (string)$r['client_name'],
            'loans' => [],
        ];
    }
    $groupedRows[$cid]['loans'][] = $r;
}

require __DIR__ . '/includes/header.php';
?>

<h1>Dashboard</h1>
<p class="muted">Resumen general del dinero prestado en USD y la proyección de intereses del mes actual.</p>

<div class="grid">
  <div class="col-6">
    <div class="kpi">
      <div class="kpi__label">Total de capital en la calle</div>
      <div class="kpi__value"><?= e(format_usd($totalCapital)) ?></div>
      <div class="muted">Suma del capital del último mes por préstamo.</div>
    </div>
  </div>
  <div class="col-6">
    <div class="kpi">
      <div class="kpi__label">Ganancias proyectadas (intereses)</div>
      <div class="kpi__value"><?= e(format_usd($projectedInterest)) ?></div>
      <div class="muted">Suma de los intereses del último mes por préstamo.</div>
    </div>
  </div>
</div>

<div class="card">
  <div class="actions" style="justify-content:space-between">
    <h2 style="margin:0">Préstamos activos (mes actual)</h2>
    <a class="btn btn--ok" href="<?= e(BASE_URL) ?>clients.php">Gestionar clientes</a>
  </div>

  <?php if (!$rows): ?>
    <div class="muted" style="margin-top:12px">Aún no hay préstamos activos. Cree un cliente y registre un préstamo.</div>
  <?php else: ?>
    <?php foreach ($groupedRows as $group): ?>
      <?php
        $firstLoan = $group['loans'][0];
        $initial = mb_strtoupper(mb_substr(trim((string)$group['client_name']), 0, 1));
        if ($initial === '') $initial = 'C';
        $avatarThemes = ['indigo', 'emerald', 'amber', 'sky', 'violet'];
        $avatarTheme = $avatarThemes[((int)$group['client_id']) % count($avatarThemes)];

        $groupWorstDays = 9999;
        $groupStatusTone = 'success';
        $groupStatusText = 'Al día';
        foreach ($group['loans'] as $tmpLoan) {
            $tmpDue = due_date_from_start($tmpLoan['month_date'], (int)$tmpLoan['term_months']);
            $tmpDays = days_until($tmpDue);
            if ($tmpDays < $groupWorstDays) {
                $groupWorstDays = $tmpDays;
                if ($tmpDays <= 3) {
                    $groupStatusTone = 'danger';
                    $groupStatusText = ($tmpDays < 0) ? 'Vencido' : 'Crítico';
                } elseif ($tmpDays <= 7) {
                    $groupStatusTone = 'warning';
                    $groupStatusText = 'Por vencer';
                } else {
                    $groupStatusTone = 'success';
                    $groupStatusText = 'Al día';
                }
            }
        }
      ?>
      <details class="loan-item loan-collapsible loan-item--<?= e($groupStatusTone) ?>">
        <summary class="loan-summary">
          <div class="loan-summary__left">
            <span class="loan-summary__avatar loan-summary__avatar--<?= e($avatarTheme) ?>" aria-hidden="true"><?= e($initial) ?></span>
            <div class="loan-summary__identity">
              <div class="loan-summary__name-row">
                <span class="loan-name"><?= e($group['client_name']) ?></span>
                <?php if (count($group['loans']) > 1): ?>
                  <span class="loan-mini-tag loan-mini-tag--count"><?= count($group['loans']) ?> activos</span>
                <?php endif; ?>
              </div>
              <div class="loan-summary__subline">
                <?= count($group['loans']) ?> préstamo<?= count($group['loans']) > 1 ? 's' : '' ?> activo<?= count($group['loans']) > 1 ? 's' : '' ?>
              </div>
            </div>
          </div>
          <div class="loan-summary__right">
            <span class="loan-summary__chevron" aria-hidden="true">
              <svg viewBox="0 0 20 20" fill="none">
                <path d="M7 4l6 6-6 6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
              </svg>
            </span>
          </div>
        </summary>

        <div class="loan-body">
          <?php foreach ($group['loans'] as $r): ?>
            <?php
              $due = due_date_from_start($r['month_date'], (int)$r['term_months']);
              $days = days_until($due);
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
              $ratePretty = rtrim(rtrim(number_format((float)$r['loan_rate'], 2, '.', ''), '0'), '.');
            ?>
            <div class="dashboard-group-loan">
              <div class="dashboard-group-loan__head">
                <div class="dashboard-group-loan__title">
                  <span class="loan-mini-tag">Préstamo #<?= (int)$r['loan_id'] ?></span>
                  <span class="pill pill--rate pill--rate-soft"><?= e($ratePretty) ?>%</span>
                </div>
                <span class="<?= e($statusClass) ?>"><?= e($statusText) ?> <span class="muted" style="font-weight:600">(<?= (int)$days ?>d)</span></span>
              </div>

              <div class="loan-meta">
                Periodo: <strong><?= e(format_date_dmy($r['month_date'])) ?></strong>
                &nbsp;|&nbsp; Vence: <strong><?= e(format_date_dmy($due)) ?></strong>
                &nbsp;|&nbsp; Plazo: <strong><?= (int)$r['term_months'] ?> mes<?= (int)$r['term_months'] > 1 ? 'es' : '' ?></strong>
              </div>

              <div class="loan-amounts">
                <div class="amt">
                  <div class="k">Capital</div>
                  <div class="v"><?= e(format_usd($r['capital'])) ?></div>
                </div>
                <div class="amt">
                  <div class="k">Intereses</div>
                  <div class="v"><?= e(format_usd($r['interest_amount'])) ?></div>
                </div>
                <div class="amt">
                  <div class="k">Total</div>
                  <div class="v"><?= e(format_usd($r['total'])) ?></div>
                </div>
                <div class="amt">
                  <div class="k">Abono</div>
                  <div class="v"><?= e(format_usd($r['payment'])) ?></div>
                </div>
              </div>

              <div class="loan-actions">
                <a class="btn btn--sm btn--pay-green" href="<?= e(BASE_URL) ?>payment.php?month_id=<?= (int)$r['month_id'] ?>">
                  <span class="action-icon" aria-hidden="true">
                    <svg viewBox="0 0 20 20" fill="none">
                      <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                    </svg>
                  </span>
                  Registrar pago
                </a>
                <a class="btn btn--ghost btn--sm" href="<?= e(BASE_URL) ?>month_edit.php?month_id=<?= (int)$r['month_id'] ?>">
                  <span class="action-icon" aria-hidden="true">
                    <svg viewBox="0 0 20 20" fill="none">
                      <path d="M4 13.5V16h2.5L15 7.5 12.5 5 4 13.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
                    </svg>
                  </span>
                  Editar
                </a>
                <a class="btn btn--ghost btn--sm" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$r['loan_id'] ?>">
                  <span class="action-icon" aria-hidden="true">
                    <svg viewBox="0 0 20 20" fill="none">
                      <path d="M10 5v5l3 2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                      <path d="M10 17a7 7 0 1 0-7-7" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                    </svg>
                  </span>
                  Historial
                </a>
                <form method="post" action="<?= e(BASE_URL) ?>month_delete.php"
                      onsubmit="return confirm('¿Seguro que deseas ELIMINAR este mes? Se recalcularán los meses posteriores existentes.');">
                  <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="month_id" value="<?= (int)$r['month_id'] ?>">
                  <button class="btn btn--ghost btn--icon btn--sm btn--trash-soft" type="submit" aria-label="Eliminar mes" title="Eliminar mes">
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
      </details>
    <?php endforeach; ?>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
