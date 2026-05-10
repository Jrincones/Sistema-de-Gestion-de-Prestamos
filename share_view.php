<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

$mode = trim((string)($_GET['mode'] ?? 'normal'));
if (!in_array($mode, ['normal', 'compact'], true)) $mode = 'normal';
$showStatus = !empty($_GET['show_status']);

$clientIds = [];
$ids = [];

if (!empty($_GET['client_ids']) && is_array($_GET['client_ids'])) {
    foreach ($_GET['client_ids'] as $id) {
        $id = (int)$id;
        if ($id > 0) $ids[$id] = true;
    }
}

$idsParam = trim((string)($_GET['ids'] ?? ''));
if ($idsParam !== '') {
    $parts = array_filter(array_map('trim', explode(',', $idsParam)));
    foreach ($parts as $p) {
        $id = (int)$p;
        if ($id > 0) $ids[$id] = true;
    }
}

$clientIds = array_keys($ids);

if (!$clientIds) {
    flash_set('error', 'No se recibieron clientes.');
    redirect('share.php');
}

// Fuente de datos igual al Dashboard:
// así garantizamos que "Compartir" vea exactamente los mismos préstamos activos
// que ya estás viendo allí.
$sql = "
  SELECT
    c.id AS client_id,
    c.name AS client_name,
    l.id AS loan_id,
    l.start_date,
    l.interest_rate AS loan_rate,
    COALESCE(l.term_months,1) AS term_months,
    lm.id AS month_id,
    lm.month_date,
    lm.capital,
    lm.interest_rate AS month_rate,
    lm.interest_amount,
    lm.total,
    lm.payment
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  INNER JOIN (
    SELECT lm1.*
    FROM loan_months lm1
    INNER JOIN (
      SELECT loan_id, MAX(month_date) AS max_month
      FROM loan_months
      GROUP BY loan_id
    ) x ON x.loan_id = lm1.loan_id AND x.max_month = lm1.month_date
  ) lm ON lm.loan_id = l.id
  WHERE l.active = 1
  ORDER BY c.name ASC, l.id ASC
";
$rowsAll = $pdo->query($sql)->fetchAll();
$allowedClientIds = array_fill_keys($clientIds, true);
$rows = array_values(array_filter($rowsAll, function ($r) use ($allowedClientIds) {
    return isset($allowedClientIds[(int)$r['client_id']]);
}));

// Agrupar por cliente
$byClient = [];
foreach ($rows as $r) {
    $cid = (int)$r['client_id'];
    if (!isset($byClient[$cid])) {
        $byClient[$cid] = [
            'client_name' => (string)$r['client_name'],
            'loans' => [],
        ];
    }
    $byClient[$cid]['loans'][] = $r;
}

function status_info(string $periodStartYmd, int $termMonths = 1): array
{
    $due = due_date_from_start($periodStartYmd, $termMonths);
    $days = days_until($due);
    if ($days <= 3) {
        $cls = 'status status--red';
        $txt = ($days < 0) ? 'Vencido' : 'Crítico';
    } elseif ($days <= 7) {
        $cls = 'status status--yellow';
        $txt = 'Por vencer';
    } else {
        $cls = 'status status--green';
        $txt = 'Al día';
    }
    return [$cls, $txt, $days, $due];
}

?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e(APP_NAME) ?> — Modo captura</title>
  <link rel="stylesheet" href="<?= e(BASE_URL) ?>assets/style.css">
  <style>
    /* Vista limpia para screenshot, pero usando la paleta original */
    body{background:linear-gradient(180deg,#070b16 0%, #0b1020 100%);}
    .capture-shell--compact{max-width:1280px;margin:0 auto;padding-bottom:20px}
    .compact-clients-grid{
      column-width:320px;
      column-gap:14px;
      margin-top:14px;
    }
    .capture-top{
      display:flex;
      justify-content:space-between;
      gap:12px;
      align-items:flex-end;
      flex-wrap:wrap;
      margin-top:10px;
    }
    .capture-title{margin:0;font-size:18px}
    .capture-note{color:var(--muted);font-size:13px}
    .loan-line{color:var(--muted);font-size:13px;margin-top:8px}
    .kvgrid{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-top:10px}
    .kv{
      background:rgba(255,255,255,.03);
      border:1px solid var(--border);
      border-radius:14px;
      padding:12px;
    }
    .kv .k{color:var(--muted);font-size:12px}
    .kv .v{font-size:16px;font-weight:800;margin-top:4px}
    .compact-card{
      padding:14px 16px;
      border-radius:18px;
      background:linear-gradient(180deg, rgba(15,23,42,.98) 0%, rgba(15,23,42,.90) 100%);
      border:1px solid var(--border);
      box-shadow:0 10px 24px rgba(2,6,23,.16);
      margin-top:12px;
    }
    .compact-clients-grid .compact-card{
      margin:0 0 14px;
      break-inside:avoid;
      display:inline-block;
      width:100%;
      height:auto;
    }
    .compact-head{
      display:flex;
      justify-content:space-between;
      gap:10px;
      align-items:center;
    }
    .compact-name{
      font-size:16px;
      font-weight:800;
      letter-spacing:-.02em;
      color:#fff;
      margin:0;
    }
    .compact-status .status{
      font-size:11px;
      padding:5px 10px;
    }
    .compact-list{
      display:flex;
      flex-direction:column;
      gap:10px;
      margin-top:10px;
    }
    .compact-loan{
      border-top:1px solid rgba(255,255,255,.06);
      padding-top:10px;
    }
    .compact-grid{
      display:grid;
      grid-template-columns:1fr auto;
      gap:8px 14px;
      align-items:end;
    }
    .compact-meta{
      color:#94a3b8;
      font-size:11px;
      line-height:1.5;
    }
    .compact-total{
      text-align:right;
    }
    .compact-total .k{
      color:#64748b;
      font-size:10px;
      text-transform:uppercase;
      letter-spacing:.12em;
    }
    .compact-total .v{
      color:#fff;
      font-size:18px;
      font-weight:800;
      letter-spacing:-.03em;
      margin-top:4px;
    }
    .compact-subgrid{
      display:grid;
      grid-template-columns:repeat(3, minmax(0,1fr));
      gap:8px;
      margin-top:10px;
    }
    .compact-pill{
      background:rgba(255,255,255,.03);
      border:1px solid rgba(255,255,255,.06);
      border-radius:12px;
      padding:8px 10px;
    }
    .compact-pill .k{
      color:#64748b;
      font-size:10px;
      text-transform:uppercase;
      letter-spacing:.12em;
    }
    .compact-pill .v{
      color:#e2e8f0;
      font-size:13px;
      font-weight:700;
      margin-top:4px;
    }
    .capture-loan-tag{
      display:inline-flex;
      align-items:center;
      padding:4px 8px;
      border-radius:999px;
      background:rgba(255,255,255,.04);
      border:1px solid rgba(255,255,255,.08);
      color:#94a3b8;
      font-size:11px;
      font-weight:700;
      margin-top:8px;
    }
    .capture-client-count{
      display:inline-flex;
      align-items:center;
      justify-content:center;
      min-width:28px;
      height:28px;
      padding:0 8px;
      border-radius:999px;
      background:rgba(37,99,235,.12);
      border:1px solid rgba(37,99,235,.18);
      color:#dbeafe;
      font-size:12px;
      font-weight:800;
    }
    .compact-summary-card{
      margin-top:10px;
      padding:12px;
      border-radius:14px;
      border:1px solid rgba(255,255,255,.06);
      background:rgba(255,255,255,.025);
    }
    .compact-summary-card .compact-grid{
      align-items:center;
    }
    .compact-mini-list{
      display:flex;
      flex-direction:column;
      gap:8px;
      margin-top:10px;
    }
    .compact-mini-row{
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:12px;
      padding:10px 12px;
      border-radius:12px;
      background:rgba(255,255,255,.022);
      border:1px solid rgba(255,255,255,.05);
    }
    .compact-mini-row__left{
      color:#94a3b8;
      font-size:11px;
      line-height:1.45;
    }
    .compact-mini-row__right{
      text-align:right;
      white-space:nowrap;
    }
    .compact-mini-row__right .k{
      color:#64748b;
      font-size:10px;
      text-transform:uppercase;
      letter-spacing:.12em;
    }
    .compact-mini-row__right .v{
      color:#fff;
      font-size:16px;
      font-weight:800;
      margin-top:4px;
    }
    @media (max-width: 900px){ .kvgrid{grid-template-columns:repeat(2,1fr);} }
    @media (max-width: 760px){
      .compact-clients-grid{
        column-width:auto;
        columns:1;
      }
    }
    @media (max-width: 520px){
      .compact-subgrid{grid-template-columns:1fr 1fr 1fr}
    }
    @media print{
      .no-print{display:none}
      .topbar{display:none}
      body{background:#0b1020}
    }
  </style>
</head>
<body>
  <div class="container <?= $mode === 'compact' ? 'capture-shell--compact' : '' ?>">
    <div class="capture-top">
      <div>
        <h1 class="capture-title"><?= e(APP_NAME) ?> — <?= $mode === 'compact' ? 'Compacto móvil' : 'Modo captura' ?> (mes actual)</h1>
        <div class="capture-note">Generado: <?= e(date('d/m/Y H:i')) ?></div>
      </div>
      <div class="no-print">
        <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>share.php">Volver</a>
      </div>
    </div>

    <?php if (!$byClient): ?>
      <div class="card" style="margin-top:14px">
        <div class="muted">No se encontraron préstamos activos para los clientes seleccionados.</div>
      </div>
    <?php endif; ?>

    <?php if ($mode === 'compact'): ?>
      <div class="compact-clients-grid">
    <?php endif; ?>

    <?php foreach ($byClient as $cid => $c): ?>
      <?php if ($mode === 'compact'): ?>
        <?php
          $clientStatusCls = 'status status--green';
          $clientStatusTxt = 'Al día';
          $clientStatusDays = 999;
          $clientCapital = 0.0;
          $clientInterest = 0.0;
          $clientPayment = 0.0;
          $clientTotal = 0.0;
          foreach ($c['loans'] as $r) {
              [$tmpCls, $tmpTxt, $tmpDays, $tmpDue] = status_info($r['month_date'], (int)$r['term_months']);
              if ($tmpDays < $clientStatusDays) {
                  $clientStatusCls = $tmpCls;
                  $clientStatusTxt = $tmpTxt;
                  $clientStatusDays = $tmpDays;
              }
              $clientCapital += (float)$r['capital'];
              $clientInterest += (float)$r['interest_amount'];
              $clientPayment += (float)$r['payment'];
              $clientTotal += (float)$r['total'];
          }
          $hasMultipleLoans = count($c['loans']) > 1;
        ?>
        <div class="compact-card">
          <div class="compact-head">
            <div>
              <h2 class="compact-name"><?= e($c['client_name']) ?></h2>
              <div class="capture-loan-tag" style="margin-top:6px">Préstamos activos: <?= count($c['loans']) ?></div>
            </div>
            <?php if ($showStatus): ?>
              <div class="compact-status">
                <span class="<?= e($clientStatusCls) ?>"><?= e($clientStatusTxt) ?></span>
              </div>
            <?php endif; ?>
          </div>

          <?php if ($hasMultipleLoans): ?>
            <div class="compact-summary-card">
              <div class="compact-grid">
                <div class="compact-meta">
                  Resumen combinado<br>
                  <?= count($c['loans']) ?> préstamos activos
                </div>
                <div class="compact-total">
                  <div class="k">Total general</div>
                  <div class="v"><?= e(format_usd($clientTotal)) ?></div>
                </div>
              </div>
              <div class="compact-subgrid">
                <div class="compact-pill">
                  <div class="k">Capital</div>
                  <div class="v"><?= e(format_usd($clientCapital)) ?></div>
                </div>
                <div class="compact-pill">
                  <div class="k">Interés</div>
                  <div class="v"><?= e(format_usd($clientInterest)) ?></div>
                </div>
                <div class="compact-pill">
                  <div class="k">Abono</div>
                  <div class="v"><?= e(format_usd($clientPayment)) ?></div>
                </div>
              </div>
            </div>

            <div class="compact-mini-list">
              <?php foreach ($c['loans'] as $index => $r): ?>
                <?php [$cls, $txt, $days, $due] = status_info($r['month_date'], (int)$r['term_months']); ?>
                <div class="compact-mini-row">
                  <div class="compact-mini-row__left">
                    <?= ($index + 1) ?>. Inicio <strong><?= e(format_date_dmy($r['month_date'])) ?></strong><br>
                    Vence <strong><?= e(format_date_dmy($due)) ?></strong> · Tasa <strong><?= e(number_format((float)$r['month_rate'],2)) ?>%</strong>
                  </div>
                  <div class="compact-mini-row__right">
                    <div class="k">Total</div>
                    <div class="v"><?= e(format_usd($r['total'])) ?></div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <div class="compact-list">
              <?php foreach ($c['loans'] as $r): ?>
                <?php [$cls, $txt, $days, $due] = status_info($r['month_date'], (int)$r['term_months']); ?>
                <div class="compact-loan">
                  <div class="compact-grid">
                    <div class="compact-meta">
                      Inicio <strong><?= e(format_date_dmy($r['month_date'])) ?></strong><br>
                      Vence <strong><?= e(format_date_dmy($due)) ?></strong><br>
                      Tasa <strong><?= e(number_format((float)$r['month_rate'],2)) ?>%</strong>
                    </div>
                    <div class="compact-total">
                      <div class="k">Total</div>
                      <div class="v"><?= e(format_usd($r['total'])) ?></div>
                    </div>
                  </div>
                  <div class="compact-subgrid">
                    <div class="compact-pill">
                      <div class="k">Capital</div>
                      <div class="v"><?= e(format_usd($r['capital'])) ?></div>
                    </div>
                    <div class="compact-pill">
                      <div class="k">Interés</div>
                      <div class="v"><?= e(format_usd($r['interest_amount'])) ?></div>
                    </div>
                    <div class="compact-pill">
                      <div class="k">Abono</div>
                      <div class="v"><?= e(format_usd($r['payment'])) ?></div>
                    </div>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
        </div>
      <?php else: ?>
        <div class="card">
          <div class="actions" style="justify-content:space-between;align-items:flex-start">
            <div>
              <h2 style="margin:0"><?= e($c['client_name']) ?></h2>
              <div class="muted" style="margin-top:6px">Mes actual (último registro)</div>
            </div>
            <div class="capture-client-count"><?= count($c['loans']) ?></div>
          </div>

          <?php foreach ($c['loans'] as $r): ?>
            <?php [$cls, $txt, $days, $due] = status_info($r['month_date'], (int)$r['term_months']); ?>
            <div class="actions" style="justify-content:space-between;align-items:center;margin-top:10px">
              <div class="loan-line">
                Inicio: <strong><?= e(format_date_dmy($r['month_date'])) ?></strong>
                &nbsp;|&nbsp; Vence: <strong><?= e(format_date_dmy($due)) ?></strong>
                &nbsp;|&nbsp; Tasa mes: <strong><?= e(number_format((float)$r['month_rate'],2)) ?>%</strong>
              </div>
              <?php if ($showStatus): ?>
                <div>
                  <span class="<?= e($cls) ?>"><?= e($txt) ?> <span class="muted" style="font-weight:600">(<?= (int)$days ?>d)</span></span>
                </div>
              <?php endif; ?>
            </div>

            <div class="kvgrid">
              <div class="kv"><div class="k">Capital (USD)</div><div class="v"><?= e(format_usd($r['capital'])) ?></div></div>
              <div class="kv"><div class="k">Interés (USD)</div><div class="v"><?= e(format_usd($r['interest_amount'])) ?></div></div>
              <div class="kv"><div class="k">Total (USD)</div><div class="v"><?= e(format_usd($r['total'])) ?></div></div>
              <div class="kv"><div class="k">Abono (USD)</div><div class="v"><?= e(format_usd($r['payment'])) ?></div></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($mode === 'compact'): ?>
      </div>
    <?php endif; ?>
  </div>
</body>
</html>
