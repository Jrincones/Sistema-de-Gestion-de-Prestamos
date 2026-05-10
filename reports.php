<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();

$from = $_GET['from'] ?? (new DateTime('first day of this month'))->format('Y-m-d');
$to = $_GET['to'] ?? (new DateTime('today'))->format('Y-m-d');

try {
    $fromDt = new DateTime($from);
    $toDt = new DateTime($to);
} catch (Throwable $e) {
    $fromDt = new DateTime('first day of this month');
    $toDt = new DateTime('today');
}
if ($fromDt > $toDt) {
    [$fromDt, $toDt] = [$toDt, $fromDt];
}
$from = $fromDt->format('Y-m-d');
$to = $toDt->format('Y-m-d');

$stTotalLoans = $pdo->prepare('
  SELECT
    COALESCE(SUM(payment),0) AS total_paid,
    COUNT(*) AS payments_count
  FROM loan_months
  WHERE payment > 0 AND payment_date IS NOT NULL AND payment_date BETWEEN ? AND ?
');
$stTotalLoans->execute([$from, $to]);
$totLoans = $stTotalLoans->fetch() ?: ['total_paid' => 0, 'payments_count' => 0];

$stTotalFixed = $pdo->prepare('
  SELECT
    COALESCE(SUM(amount),0) AS total_paid,
    COUNT(*) AS payments_count
  FROM fixed_debt_payments
  WHERE amount > 0 AND payment_date BETWEEN ? AND ?
');
$stTotalFixed->execute([$from, $to]);
$totFixed = $stTotalFixed->fetch() ?: ['total_paid' => 0, 'payments_count' => 0];

$totals = [
  'total_paid' => (float)$totLoans['total_paid'] + (float)$totFixed['total_paid'],
  'payments_count' => (int)$totLoans['payments_count'] + (int)$totFixed['payments_count'],
  'loans_paid' => (float)$totLoans['total_paid'],
  'fixed_paid' => (float)$totFixed['total_paid'],
];

$stInterest = $pdo->prepare('
  SELECT COALESCE(SUM(interest_amount),0) AS interest_sum, COUNT(*) AS months_count
  FROM loan_months
  WHERE month_date BETWEEN ? AND ?
');
$stInterest->execute([$from, $to]);
$interest = $stInterest->fetch() ?: ['interest_sum' => 0, 'months_count' => 0];

$stByDay = $pdo->prepare('
  SELECT payment_date, SUM(amount) AS total_paid, SUM(cnt) AS cnt
  FROM (
    SELECT payment_date, payment AS amount, 1 AS cnt
    FROM loan_months
    WHERE payment > 0 AND payment_date IS NOT NULL AND payment_date BETWEEN ? AND ?
    UNION ALL
    SELECT payment_date, amount AS amount, 1 AS cnt
    FROM fixed_debt_payments
    WHERE amount > 0 AND payment_date BETWEEN ? AND ?
  ) x
  GROUP BY payment_date
  ORDER BY payment_date ASC
');
$stByDay->execute([$from, $to, $from, $to]);
$byDay = $stByDay->fetchAll();

$stByClient = $pdo->prepare('
  SELECT client_name, SUM(amount) AS total_paid
  FROM (
    SELECT c.name AS client_name, lm.payment AS amount
    FROM loan_months lm
    INNER JOIN loans l ON l.id = lm.loan_id
    INNER JOIN clients c ON c.id = l.client_id
    WHERE lm.payment > 0 AND lm.payment_date IS NOT NULL AND lm.payment_date BETWEEN ? AND ?

    UNION ALL

    SELECT COALESCE(c.name, d.debtor_name) AS client_name, p.amount AS amount
    FROM fixed_debt_payments p
    INNER JOIN fixed_debts d ON d.id = p.debt_id
    LEFT JOIN clients c ON c.id = d.client_id
    WHERE p.amount > 0 AND p.payment_date BETWEEN ? AND ?
  ) x
  GROUP BY client_name
  ORDER BY total_paid DESC
');
$stByClient->execute([$from, $to, $from, $to]);
$byClient = $stByClient->fetchAll();

$movements = [];

$stLoanMovements = $pdo->prepare('
  SELECT
    lm.id AS month_id,
    lm.loan_id,
    lm.month_date,
    lm.payment_date,
    lm.payment,
    c.name AS client_name
  FROM loan_months lm
  INNER JOIN loans l ON l.id = lm.loan_id
  INNER JOIN clients c ON c.id = l.client_id
  WHERE lm.payment > 0
    AND lm.payment_date IS NOT NULL
    AND lm.payment_date BETWEEN ? AND ?
  ORDER BY lm.payment_date DESC, lm.id DESC
');
$stLoanMovements->execute([$from, $to]);
foreach ($stLoanMovements->fetchAll() as $row) {
    $movements[] = [
        'source_type' => 'loan',
        'source_id' => (int)$row['month_id'],
        'entity_id' => (int)$row['loan_id'],
        'payment_date' => (string)$row['payment_date'],
        'client_name' => (string)$row['client_name'],
        'reference_text' => 'Préstamo #' . (int)$row['loan_id'] . ' · Periodo ' . format_date_dmy((string)$row['month_date']),
        'amount' => (float)$row['payment'],
    ];
}

$stFixedMovements = $pdo->prepare('
  SELECT
    p.id AS payment_id,
    d.id AS debt_id,
    d.title,
    p.payment_date,
    p.amount,
    COALESCE(c.name, d.debtor_name) AS client_name
  FROM fixed_debt_payments p
  INNER JOIN fixed_debts d ON d.id = p.debt_id
  LEFT JOIN clients c ON c.id = d.client_id
  WHERE p.amount > 0
    AND p.payment_date BETWEEN ? AND ?
  ORDER BY p.payment_date DESC, p.id DESC
');
$stFixedMovements->execute([$from, $to]);
foreach ($stFixedMovements->fetchAll() as $row) {
    $movements[] = [
        'source_type' => 'fixed_debt',
        'source_id' => (int)$row['payment_id'],
        'entity_id' => (int)$row['debt_id'],
        'payment_date' => (string)$row['payment_date'],
        'client_name' => (string)$row['client_name'],
        'reference_text' => 'Deuda fija · ' . (string)$row['title'],
        'amount' => (float)$row['amount'],
    ];
}

usort($movements, function ($a, $b) {
    $dateCompare = strcmp((string)$b['payment_date'], (string)$a['payment_date']);
    if ($dateCompare !== 0) {
        return $dateCompare;
    }
    if ((float)$b['amount'] === (float)$a['amount']) {
        return 0;
    }
    return ((float)$b['amount'] > (float)$a['amount']) ? 1 : -1;
});

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Reporte de caja</h1>
    <p class="page-head__desc">Basado en <strong>payment_date</strong> (fecha real del pago). Si un pago no tiene fecha, no contará en caja.</p>
  </div>
</div>

<div class="card" style="max-width:980px">
  <form method="get" class="row">
    <div>
      <label>Desde</label>
      <input type="date" name="from" value="<?= e($from) ?>" required>
    </div>
    <div>
      <label>Hasta</label>
      <input type="date" name="to" value="<?= e($to) ?>" required>
    </div>
    <div style="align-self:flex-end">
      <button class="btn btn--ok" type="submit">Ver reporte</button>
    </div>
  </form>
</div>

<div class="grid">
  <div class="col-6">
    <div class="kpi">
      <div class="kpi__label">Total cobrado (caja)</div>
      <div class="kpi__value"><?= e(format_usd($totals['total_paid'])) ?></div>
      <div class="muted">
        Pagos en el rango: <?= (int)$totals['payments_count'] ?>
        &nbsp;|&nbsp; Préstamos: <?= e(format_usd($totals['loans_paid'])) ?>
        &nbsp;|&nbsp; Deudas fijas: <?= e(format_usd($totals['fixed_paid'])) ?>
      </div>
    </div>
  </div>
  <div class="col-6">
    <div class="kpi">
      <div class="kpi__label">Intereses generados (periodos)</div>
      <div class="kpi__value"><?= e(format_usd($interest['interest_sum'])) ?></div>
      <div class="muted">Registros mensuales en el rango: <?= (int)$interest['months_count'] ?></div>
    </div>
  </div>
</div>

<div class="grid">
  <div class="col-6">
    <div class="card">
      <div class="section-title">
        <h2>Cobros por día</h2>
      </div>
      <div class="table-modern table-scroll reports-day-table">
        <table>
          <thead>
            <tr>
              <th>Fecha</th>
              <th>Cantidad</th>
              <th>Total</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$byDay): ?>
              <tr><td colspan="3" class="muted">Sin cobros en el rango.</td></tr>
            <?php endif; ?>
            <?php foreach ($byDay as $d): ?>
              <tr>
                <td><?= e(format_date_dmy($d['payment_date'])) ?></td>
                <td><?= (int)$d['cnt'] ?></td>
                <td><strong><?= e(format_usd($d['total_paid'])) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="reports-mobile-list">
        <?php if (!$byDay): ?>
          <div class="reports-empty">Sin cobros en el rango.</div>
        <?php endif; ?>
        <?php foreach ($byDay as $d): ?>
          <div class="reports-mobile-card">
            <div class="reports-mobile-card__head">
              <strong><?= e(format_date_dmy($d['payment_date'])) ?></strong>
              <span class="metric-badge"><?= (int)$d['cnt'] ?> mov.</span>
            </div>
            <div class="reports-mobile-card__value"><?= e(format_usd($d['total_paid'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div class="col-6">
    <div class="card">
      <div class="section-title">
        <h2>Cobros por cliente</h2>
      </div>
      <div class="table-modern table-scroll reports-client-table">
        <table>
          <thead>
            <tr>
              <th>Cliente</th>
              <th>Total</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$byClient): ?>
              <tr><td colspan="2" class="muted">Sin cobros en el rango.</td></tr>
            <?php endif; ?>
            <?php foreach ($byClient as $c): ?>
              <tr>
                <td><?= e($c['client_name']) ?></td>
                <td><strong><?= e(format_usd($c['total_paid'])) ?></strong></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <div class="reports-mobile-list">
        <?php if (!$byClient): ?>
          <div class="reports-empty">Sin cobros en el rango.</div>
        <?php endif; ?>
        <?php foreach ($byClient as $c): ?>
          <div class="reports-mobile-card">
            <div class="reports-mobile-card__head">
              <strong><?= e($c['client_name']) ?></strong>
            </div>
            <div class="reports-mobile-card__value"><?= e(format_usd($c['total_paid'])) ?></div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<div class="card" style="margin-top:18px">
  <div class="section-title">
    <h2>Cobros reportados</h2>
    <span class="section-note"><?= count($movements) ?> movimiento(s)</span>
  </div>
  <div class="table-modern table-scroll reports-movements-table">
    <table>
      <thead>
        <tr>
          <th>Fecha</th>
          <th>Cliente</th>
          <th>Referencia</th>
          <th>Monto</th>
          <th style="white-space:nowrap">Acciones</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$movements): ?>
          <tr><td colspan="5" class="muted">Sin cobros registrados en el rango.</td></tr>
        <?php endif; ?>
        <?php foreach ($movements as $m): ?>
          <tr>
            <td><?= e(format_date_dmy($m['payment_date'])) ?></td>
            <td><?= e($m['client_name']) ?></td>
            <td><?= e($m['reference_text']) ?></td>
            <td><strong><?= e(format_usd($m['amount'])) ?></strong></td>
            <td class="actions" style="gap:8px; white-space:nowrap">
              <?php if ($m['source_type'] === 'loan'): ?>
                <form method="post" action="<?= e(BASE_URL) ?>loan_payment_delete.php" style="display:inline" onsubmit="return confirm('¿Revertir este cobro? Se quitará de caja y volverá al préstamo.');">
                  <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="month_id" value="<?= (int)$m['source_id'] ?>">
                  <input type="hidden" name="from" value="<?= e($from) ?>">
                  <input type="hidden" name="to" value="<?= e($to) ?>">
                  <input type="hidden" name="return_to" value="reports">
                  <button class="btn btn--ghost btn--sm" type="submit">Revertir</button>
                </form>
                <form method="post" action="<?= e(BASE_URL) ?>loan_delete.php" style="display:inline" onsubmit="return confirm('¿Eliminar este préstamo completo? Se borrará todo su historial y ya no contará en cobrado.');">
                  <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="loan_id" value="<?= (int)$m['entity_id'] ?>">
                  <input type="hidden" name="from" value="<?= e($from) ?>">
                  <input type="hidden" name="to" value="<?= e($to) ?>">
                  <input type="hidden" name="return_to" value="reports">
                  <button class="btn btn--danger btn--sm" type="submit">Eliminar</button>
                </form>
              <?php else: ?>
                <form method="post" action="<?= e(BASE_URL) ?>fixed_debt_payment_delete.php" style="display:inline" onsubmit="return confirm('¿Revertir este cobro? Se quitará de caja y volverá a la deuda fija.');">
                  <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="payment_id" value="<?= (int)$m['source_id'] ?>">
                  <input type="hidden" name="debt_id" value="<?= (int)$m['entity_id'] ?>">
                  <input type="hidden" name="from" value="<?= e($from) ?>">
                  <input type="hidden" name="to" value="<?= e($to) ?>">
                  <input type="hidden" name="return_to" value="reports">
                  <button class="btn btn--ghost btn--sm" type="submit">Revertir</button>
                </form>
                <form method="post" action="<?= e(BASE_URL) ?>fixed_debt_delete.php" style="display:inline" onsubmit="return confirm('¿Eliminar esta deuda fija completa? Se borrará toda su data y ya no contará en cobrado.');">
                  <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="id" value="<?= (int)$m['entity_id'] ?>">
                  <input type="hidden" name="from" value="<?= e($from) ?>">
                  <input type="hidden" name="to" value="<?= e($to) ?>">
                  <input type="hidden" name="return_to" value="reports">
                  <button class="btn btn--danger btn--sm" type="submit">Eliminar</button>
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="reports-mobile-list reports-mobile-list--movements">
    <?php if (!$movements): ?>
      <div class="reports-empty">Sin cobros registrados en el rango.</div>
    <?php endif; ?>
    <?php foreach ($movements as $m): ?>
      <div class="reports-mobile-card reports-mobile-card--movement">
        <div class="reports-mobile-card__head">
          <strong><?= e($m['client_name']) ?></strong>
          <span class="section-note"><?= e(format_date_dmy($m['payment_date'])) ?></span>
        </div>
        <div class="reports-mobile-card__sub"><?= e($m['reference_text']) ?></div>
        <div class="reports-mobile-card__value"><?= e(format_usd($m['amount'])) ?></div>
        <div class="reports-mobile-card__actions">
          <?php if ($m['source_type'] === 'loan'): ?>
            <form method="post" action="<?= e(BASE_URL) ?>loan_payment_delete.php" onsubmit="return confirm('¿Revertir este cobro? Se quitará de caja y volverá al préstamo.');">
              <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="month_id" value="<?= (int)$m['source_id'] ?>">
              <input type="hidden" name="from" value="<?= e($from) ?>">
              <input type="hidden" name="to" value="<?= e($to) ?>">
              <input type="hidden" name="return_to" value="reports">
              <button class="btn btn--ghost btn--sm reports-return-btn" type="submit">Revertir</button>
            </form>
            <form method="post" action="<?= e(BASE_URL) ?>loan_delete.php" onsubmit="return confirm('¿Eliminar este préstamo completo? Se borrará todo su historial y ya no contará en cobrado.');">
              <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="loan_id" value="<?= (int)$m['entity_id'] ?>">
              <input type="hidden" name="from" value="<?= e($from) ?>">
              <input type="hidden" name="to" value="<?= e($to) ?>">
              <input type="hidden" name="return_to" value="reports">
              <button class="btn btn--danger btn--sm reports-delete-btn" type="submit">Eliminar</button>
            </form>
          <?php else: ?>
            <form method="post" action="<?= e(BASE_URL) ?>fixed_debt_payment_delete.php" onsubmit="return confirm('¿Revertir este cobro? Se quitará de caja y volverá a la deuda fija.');">
              <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="payment_id" value="<?= (int)$m['source_id'] ?>">
              <input type="hidden" name="debt_id" value="<?= (int)$m['entity_id'] ?>">
              <input type="hidden" name="from" value="<?= e($from) ?>">
              <input type="hidden" name="to" value="<?= e($to) ?>">
              <input type="hidden" name="return_to" value="reports">
              <button class="btn btn--ghost btn--sm reports-return-btn" type="submit">Revertir</button>
            </form>
            <form method="post" action="<?= e(BASE_URL) ?>fixed_debt_delete.php" onsubmit="return confirm('¿Eliminar esta deuda fija completa? Se borrará toda su data y ya no contará en cobrado.');">
              <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="id" value="<?= (int)$m['entity_id'] ?>">
              <input type="hidden" name="from" value="<?= e($from) ?>">
              <input type="hidden" name="to" value="<?= e($to) ?>">
              <input type="hidden" name="return_to" value="reports">
              <button class="btn btn--danger btn--sm reports-delete-btn" type="submit">Eliminar</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
