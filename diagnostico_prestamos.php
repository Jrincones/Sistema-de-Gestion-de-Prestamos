<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();

$clientFilter = (int)($_GET['client_id'] ?? 0);

$clients = $pdo->query('SELECT id, name FROM clients ORDER BY name ASC')->fetchAll();

$sqlLoans = "
  SELECT
    l.id AS loan_id,
    l.client_id,
    c.name AS client_name,
    l.start_date,
    l.interest_rate,
    l.active,
    l.closed_at,
    COUNT(lm.id) AS month_count,
    MAX(lm.month_date) AS latest_month
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  LEFT JOIN loan_months lm ON lm.loan_id = l.id
  WHERE l.active = 1
";
$params = [];
if ($clientFilter > 0) {
    $sqlLoans .= " AND l.client_id = ? ";
    $params[] = $clientFilter;
}
$sqlLoans .= "
  GROUP BY l.id, l.client_id, c.name, l.start_date, l.interest_rate, l.active, l.closed_at
  ORDER BY c.name ASC, l.id DESC
";
$stLoans = $pdo->prepare($sqlLoans);
$stLoans->execute($params);
$loans = $stLoans->fetchAll();

$clientSummary = [];
foreach ($loans as $loan) {
    $cid = (int)$loan['client_id'];
    if (!isset($clientSummary[$cid])) {
        $clientSummary[$cid] = [
            'client_id' => $cid,
            'client_name' => (string)$loan['client_name'],
            'active_loans' => 0,
            'visible_loans' => 0,
        ];
    }
    $clientSummary[$cid]['active_loans']++;
    if ((int)$loan['month_count'] > 0) {
        $clientSummary[$cid]['visible_loans']++;
    }
}

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Diagnóstico de préstamos</h1>
    <p class="page-head__desc">Revise qué préstamos activos sí tienen registros mensuales visibles para Dashboard y Compartir, y detecte inconsistencias por cliente.</p>
  </div>
  <div class="page-head__side">
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>configuracion.php">Volver</a>
  </div>
</div>

<div class="card">
  <div class="section-title">
    <h2>Filtro</h2>
  </div>
  <form method="get" class="row">
    <div>
      <label>Cliente</label>
      <select name="client_id">
        <option value="0">Todos</option>
        <?php foreach ($clients as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $clientFilter === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div style="align-self:flex-end">
      <button class="btn btn--ok" type="submit">Filtrar</button>
    </div>
  </form>
</div>

<div class="card">
  <div class="section-title">
    <h2>Resumen por cliente</h2>
    <span class="section-note">Si hay diferencia entre activos y visibles, Dashboard/Compartir no está viendo todos.</span>
  </div>
  <div class="table-modern table-scroll">
    <table>
      <thead>
        <tr>
          <th>Cliente</th>
          <th>Activos</th>
          <th>Visibles</th>
          <th>Estado</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$clientSummary): ?>
          <tr><td colspan="4" class="muted">No hay préstamos activos para este filtro.</td></tr>
        <?php endif; ?>
        <?php foreach ($clientSummary as $row): ?>
          <?php $ok = ((int)$row['active_loans'] === (int)$row['visible_loans']); ?>
          <tr>
            <td><strong><?= e($row['client_name']) ?></strong></td>
            <td><span class="metric-badge"><?= (int)$row['active_loans'] ?></span></td>
            <td><span class="metric-badge"><?= (int)$row['visible_loans'] ?></span></td>
            <td>
              <?php if ($ok): ?>
                <span class="status status--green">Consistente</span>
              <?php else: ?>
                <span class="status status--red">Diferencia detectada</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="card">
  <div class="section-title">
    <h2>Detalle por préstamo activo</h2>
    <span class="section-note">“Visible” significa que debería aparecer en Dashboard y Compartir.</span>
  </div>
  <div class="table-modern table-scroll">
    <table>
      <thead>
        <tr>
          <th>Cliente</th>
          <th>Préstamo</th>
          <th>Inicio</th>
          <th>Tasa</th>
          <th>Meses</th>
          <th>Último mes</th>
          <th>Visible</th>
          <th>Diagnóstico</th>
          <th>Acciones</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$loans): ?>
          <tr><td colspan="9" class="muted">No hay préstamos activos para este filtro.</td></tr>
        <?php endif; ?>
        <?php foreach ($loans as $loan): ?>
          <?php
            $monthCount = (int)$loan['month_count'];
            $visible = $monthCount > 0;
            $diagnostic = $visible
              ? 'Correcto: tiene registros mensuales'
              : 'Inconsistente: activo sin registros mensuales';
          ?>
          <tr>
            <td><strong><?= e($loan['client_name']) ?></strong></td>
            <td>#<?= (int)$loan['loan_id'] ?></td>
            <td><?= e(format_date_dmy($loan['start_date'])) ?></td>
            <td><?= e(number_format((float)$loan['interest_rate'], 2)) ?>%</td>
            <td><?= $monthCount ?></td>
            <td><?= $loan['latest_month'] ? e(format_date_dmy($loan['latest_month'])) : '—' ?></td>
            <td>
              <?php if ($visible): ?>
                <span class="status status--green">Sí</span>
              <?php else: ?>
                <span class="status status--red">No</span>
              <?php endif; ?>
            </td>
            <td><?= e($diagnostic) ?></td>
            <td class="actions">
              <a class="btn btn--ghost btn--sm" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$loan['loan_id'] ?>">Historial</a>
              <a class="btn btn--ghost btn--sm" href="<?= e(BASE_URL) ?>loan_transfer.php?loan_id=<?= (int)$loan['loan_id'] ?>">Cambiar cliente</a>
              <a class="btn btn--danger btn--sm" href="<?= e(BASE_URL) ?>loan_restart.php?loan_id=<?= (int)$loan['loan_id'] ?>"
                 onclick="return confirm('¿Reiniciar este préstamo desde hoy? Esto borrará todo el historial mensual.');">
                Reiniciar
              </a>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>

