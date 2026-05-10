<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();

function audit_decode(?string $json): ?array
{
    if ($json === null || trim($json) === '') return null;
    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

function audit_value_label(string $key): string
{
    return [
        'name' => 'Nombre',
        'client_name' => 'Cliente',
        'title' => 'Título',
        'description' => 'Descripción',
        'interest_rate' => 'Tasa',
        'interest_amount' => 'Interés',
        'amount' => 'Monto',
        'amount_total' => 'Monto total',
        'capital' => 'Capital',
        'total' => 'Total',
        'payment' => 'Abono',
        'payment_date' => 'Fecha de pago',
        'month_date' => 'Fecha del mes',
        'start_date' => 'Inicio',
        'due_date' => 'Vence',
        'status' => 'Estado',
        'active' => 'Activo',
        'closed_at' => 'Cierre',
        'reason' => 'Motivo',
        'client_ids' => 'Clientes',
        'debtor_name' => 'Deudor',
    ][$key] ?? ucfirst(str_replace('_', ' ', $key));
}

function audit_format_value(string $key, $value): string
{
    if ($value === null || $value === '') return '—';
    if (in_array($key, ['amount', 'amount_total', 'capital', 'interest_amount', 'total', 'payment'], true)) {
        return format_usd((float)$value);
    }
    if ($key === 'interest_rate') {
        return number_format((float)$value, 2) . '%';
    }
    if (in_array($key, ['payment_date', 'month_date', 'start_date', 'due_date'], true) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$value)) {
        return format_date_dmy((string)$value);
    }
    if ($key === 'active') {
        return ((int)$value === 1) ? 'Sí' : 'No';
    }
    if ($key === 'status') {
        return ((string)$value === 'closed') ? 'Cerrada' : 'Abierta';
    }
    if ($key === 'client_ids' && is_array($value)) {
        return count($value) . ' cliente(s)';
    }
    if (is_bool($value)) {
        return $value ? 'Sí' : 'No';
    }
    if (is_array($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return (string)$value;
}

function audit_detail_source(array $row, ?array $data): ?array
{
    if (!$data) return null;
    $entity = (string)$row['entity_type'];

    if ($entity === 'loan' && isset($data['loan']) && is_array($data['loan'])) return $data['loan'];
    if ($entity === 'client' && isset($data['client']) && is_array($data['client'])) return $data['client'];
    if ($entity === 'fixed_debt' && isset($data['debt']) && is_array($data['debt'])) return $data['debt'];
    return $data;
}

function audit_detail_lines(array $row, ?array $data): array
{
    $src = audit_detail_source($row, $data);
    if (!$src) return [];

    $preferred = [
        'client' => ['name'],
        'loan' => ['id', 'client_name', 'interest_rate', 'start_date', 'active', 'closed_at'],
        'month' => ['month_date', 'capital', 'interest_rate', 'interest_amount', 'total', 'payment', 'payment_date'],
        'fixed_debt' => ['title', 'debtor_name', 'client_name', 'amount_total', 'due_date', 'status'],
        'fixed_debt_payment' => ['amount', 'payment_date', 'debt_id'],
        'share_group' => ['name', 'client_ids'],
    ];

    $entity = (string)$row['entity_type'];
    $fields = $preferred[$entity] ?? array_keys($src);
    $lines = [];

    foreach ($fields as $key) {
        if (!array_key_exists($key, $src)) continue;
        $lines[] = [
            'label' => audit_value_label((string)$key),
            'value' => audit_format_value((string)$key, $src[$key]),
        ];
    }

    if (!$lines) {
        foreach ($src as $key => $value) {
            if (is_array($value) && !in_array($key, ['client_ids'], true)) continue;
            $lines[] = [
                'label' => audit_value_label((string)$key),
                'value' => audit_format_value((string)$key, $value),
            ];
        }
    }

    return $lines;
}

function audit_summary(array $row): string
{
    $action = (string)$row['action'];
    $entity = (string)$row['entity_type'];
    $old = audit_decode($row['old_data'] ?? null);
    $new = audit_decode($row['new_data'] ?? null);

    if ($action === 'delete' && $entity === 'client') {
        $name = $old['client']['name'] ?? ('ID ' . ($row['entity_id'] ?? ''));
        return 'Cliente eliminado: ' . $name;
    }
    if ($action === 'delete' && $entity === 'loan') {
        $loanId = $old['loan']['id'] ?? ($row['entity_id'] ?? '');
        $client = $old['loan']['client_name'] ?? 'cliente';
        return 'Préstamo eliminado: #' . $loanId . ' de ' . $client;
    }
    if ($action === 'delete' && $entity === 'month') {
        $date = $old['month_date'] ?? null;
        return 'Mes eliminado' . ($date ? ' (' . format_date_dmy($date) . ')' : '');
    }
    if ($action === 'create' && $entity === 'fixed_debt_payment') {
        $amount = $new['amount'] ?? null;
        return 'Abono registrado en deuda fija' . ($amount !== null ? ' por ' . format_usd((float)$amount) : '');
    }
    if ($action === 'delete' && $entity === 'fixed_debt_payment') {
        $amount = $old['amount'] ?? null;
        return 'Abono eliminado en deuda fija' . ($amount !== null ? ' por ' . format_usd((float)$amount) : '');
    }
    if ($action === 'create' && $entity === 'fixed_debt') {
        $title = $new['title'] ?? ('#' . ($row['entity_id'] ?? ''));
        return 'Deuda fija creada: ' . $title;
    }
    if ($action === 'delete' && $entity === 'fixed_debt') {
        $title = $old['debt']['title'] ?? ($old['title'] ?? ('#' . ($row['entity_id'] ?? '')));
        return 'Deuda fija eliminada: ' . $title;
    }
    if ($action === 'update' && $entity === 'fixed_debt') {
        $title = $new['title'] ?? ($old['title'] ?? ('#' . ($row['entity_id'] ?? '')));
        return 'Deuda fija actualizada: ' . $title;
    }
    if ($action === 'create' && $entity === 'share_group') {
        $name = $new['name'] ?? ('#' . ($row['entity_id'] ?? ''));
        return 'Grupo frecuente creado: ' . $name;
    }
    if ($action === 'update' && $entity === 'share_group') {
        $name = $new['name'] ?? ('#' . ($row['entity_id'] ?? ''));
        return 'Grupo frecuente actualizado: ' . $name;
    }
    if ($action === 'delete' && $entity === 'share_group') {
        $name = $old['name'] ?? ('#' . ($row['entity_id'] ?? ''));
        return 'Grupo frecuente eliminado: ' . $name;
    }
    if ($action === 'close' && $entity === 'loan') {
        $reason = $new['reason'] ?? ($old['reason'] ?? 'manual');
        if ($reason === 'capital<=0') return 'Préstamo cerrado por pago completo';
        if ($reason === 'no_months_remaining') return 'Préstamo cerrado por quedarse sin meses';
        return 'Préstamo cerrado';
    }
    if ($action === 'restart' && $entity === 'loan') {
        return 'Préstamo reiniciado';
    }
    if ($action === 'transfer' && $entity === 'loan') {
        $from = $old['client_name'] ?? 'cliente anterior';
        $to = $new['client_name'] ?? 'cliente nuevo';
        return 'Préstamo transferido de ' . $from . ' a ' . $to;
    }
    if ($action === 'update' && $entity === 'month') {
        $date = $new['month_date'] ?? ($old['month_date'] ?? null);
        return 'Mes actualizado' . ($date ? ' (' . format_date_dmy($date) . ')' : '');
    }
    if ($action === 'import' && $entity === 'backup') {
        return 'Backup importado';
    }
    if ($action === 'export' && $entity === 'backup') {
        return 'Backup exportado';
    }
    return audit_action_label($action) . ' · ' . audit_entity_label($entity, $row['entity_id'] ?? null, false);
}

function audit_action_label(string $action): string
{
    return [
        'create' => 'Creación',
        'update' => 'Actualización',
        'delete' => 'Eliminación',
        'close' => 'Cierre',
        'restart' => 'Reinicio',
        'transfer' => 'Transferencia',
        'import' => 'Importación',
        'export' => 'Exportación',
    ][$action] ?? ucfirst($action);
}

function audit_action_class(string $action): string
{
    return [
        'create' => 'status status--green',
        'update' => 'status status--yellow',
        'delete' => 'status status--red',
        'close' => 'status status--red',
        'restart' => 'status status--yellow',
        'transfer' => 'status status--green',
        'import' => 'status status--green',
        'export' => 'status status--green',
    ][$action] ?? 'pill';
}

function audit_entity_label(string $entity, $entityId = null, bool $withId = true): string
{
    $base = [
        'client' => 'Cliente',
        'loan' => 'Préstamo',
        'month' => 'Mes',
        'backup' => 'Backup',
        'fixed_debt' => 'Deuda fija',
        'fixed_debt_payment' => 'Abono deuda fija',
        'share_group' => 'Grupo frecuente',
    ][$entity] ?? ucfirst(str_replace('_', ' ', $entity));

    if ($withId && $entityId !== null && $entityId !== '') {
        return $base . ' #' . $entityId;
    }
    return $base;
}

$entity = trim((string)($_GET['entity'] ?? ''));
$action = trim((string)($_GET['action'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));

$sql = "
  SELECT a.*, u.username
  FROM audit_logs a
  LEFT JOIN users u ON u.id = a.user_id
  WHERE 1=1
";
$params = [];

if ($entity !== '') {
    $sql .= " AND a.entity_type = ? ";
    $params[] = $entity;
}
if ($action !== '') {
    $sql .= " AND a.action = ? ";
    $params[] = $action;
}
if ($q !== '') {
    $sql .= " AND (
      a.entity_id LIKE ?
      OR a.old_data LIKE ?
      OR a.new_data LIKE ?
      OR u.username LIKE ?
    ) ";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}

$sql .= " ORDER BY a.created_at DESC LIMIT 300";
$st = $pdo->prepare($sql);
$st->execute($params);
$logs = $st->fetchAll();

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Auditoría</h1>
    <p class="page-head__desc">Revisa cierres manuales, eliminaciones y cambios importantes del sistema.</p>
  </div>
  <div class="page-head__side">
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>dashboard.php">Volver</a>
  </div>
</div>

<div class="card">
  <div class="section-title">
    <h2>Filtros</h2>
    <span class="metric-badge"><?= count($logs) ?> eventos</span>
  </div>
  <form method="get" class="row">
    <div>
      <label>Entidad</label>
      <select name="entity">
        <option value="">Todas</option>
        <?php foreach (['client' => 'Cliente', 'loan' => 'Préstamo', 'month' => 'Mes', 'backup' => 'Backup', 'fixed_debt' => 'Deuda fija', 'fixed_debt_payment' => 'Pago deuda fija'] as $val => $label): ?>
          <option value="<?= e($val) ?>" <?= $entity === $val ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label>Acción</label>
      <select name="action">
        <option value="">Todas</option>
        <?php foreach (['create' => 'Creación', 'update' => 'Actualización', 'delete' => 'Eliminación', 'close' => 'Cierre', 'restart' => 'Reinicio', 'transfer' => 'Transferencia', 'import' => 'Importación', 'export' => 'Exportación'] as $val => $label): ?>
          <option value="<?= e($val) ?>" <?= $action === $val ? 'selected' : '' ?>><?= e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label>Búsqueda</label>
      <input name="q" value="<?= e($q) ?>" placeholder="ID, usuario o texto JSON">
    </div>
    <div style="align-self:flex-end">
      <button class="btn btn--ok" type="submit">Filtrar</button>
    </div>
  </form>
  <div class="audit-chip-row">
    <a class="audit-chip <?= $action === 'delete' ? 'audit-chip--active' : '' ?>" href="<?= e(BASE_URL) ?>auditoria.php?action=delete">Solo eliminaciones</a>
    <a class="audit-chip <?= $action === 'update' ? 'audit-chip--active' : '' ?>" href="<?= e(BASE_URL) ?>auditoria.php?action=update">Solo cambios</a>
    <a class="audit-chip <?= $entity === 'loan' ? 'audit-chip--active' : '' ?>" href="<?= e(BASE_URL) ?>auditoria.php?entity=loan">Préstamos</a>
    <a class="audit-chip <?= $entity === 'fixed_debt' ? 'audit-chip--active' : '' ?>" href="<?= e(BASE_URL) ?>auditoria.php?entity=fixed_debt">Deudas fijas</a>
    <a class="audit-chip <?= $entity === 'fixed_debt_payment' ? 'audit-chip--active' : '' ?>" href="<?= e(BASE_URL) ?>auditoria.php?entity=fixed_debt_payment">Abonos</a>
    <a class="audit-chip" href="<?= e(BASE_URL) ?>auditoria.php">Limpiar</a>
  </div>
</div>

<div class="card">
  <div class="section-title">
    <h2>Eventos recientes</h2>
    <span class="section-note">Últimos 300 registros</span>
  </div>
  <div class="table-modern table-scroll audit-table-wrap">
    <table>
      <thead>
        <tr>
          <th>Fecha</th>
          <th>Usuario</th>
          <th>Acción</th>
          <th>Entidad</th>
          <th>Resumen</th>
          <th>Detalle</th>
        </tr>
      </thead>
      <tbody>
        <?php if (!$logs): ?>
          <tr><td colspan="6" class="muted">No hay registros para estos filtros.</td></tr>
        <?php endif; ?>
        <?php foreach ($logs as $row): ?>
          <?php
            $old = audit_decode($row['old_data'] ?? null);
            $new = audit_decode($row['new_data'] ?? null);
          ?>
          <tr>
            <td><span class="audit-date"><?= e(date('d/m/Y H:i', strtotime((string)$row['created_at']))) ?></span></td>
            <td><?= e($row['username'] ?: 'Sistema') ?></td>
            <td><span class="<?= e(audit_action_class((string)$row['action'])) ?>"><?= e(audit_action_label((string)$row['action'])) ?></span></td>
            <td><span class="audit-entity"><?= e(audit_entity_label((string)$row['entity_type'], $row['entity_id'] ?? null)) ?></span></td>
            <td><?= e(audit_summary($row)) ?></td>
            <td>
              <details class="audit-detail">
                <summary class="audit-detail__summary">Ver detalle</summary>
                <div class="row audit-detail-grid" style="margin-top:10px">
                  <div>
                    <label>Antes</label>
                    <?php $oldLines = audit_detail_lines($row, $old); ?>
                    <?php if ($oldLines): ?>
                      <div class="audit-detail-card">
                        <?php foreach ($oldLines as $line): ?>
                          <div class="audit-detail-line">
                            <span><?= e($line['label']) ?></span>
                            <strong><?= e($line['value']) ?></strong>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    <?php else: ?>
                      <div class="audit-detail-empty">Sin datos anteriores.</div>
                    <?php endif; ?>
                  </div>
                  <div>
                    <label>Después</label>
                    <?php $newLines = audit_detail_lines($row, $new); ?>
                    <?php if ($newLines): ?>
                      <div class="audit-detail-card">
                        <?php foreach ($newLines as $line): ?>
                          <div class="audit-detail-line">
                            <span><?= e($line['label']) ?></span>
                            <strong><?= e($line['value']) ?></strong>
                          </div>
                        <?php endforeach; ?>
                      </div>
                    <?php else: ?>
                      <div class="audit-detail-empty">Sin datos posteriores.</div>
                    <?php endif; ?>
                  </div>
                </div>
                <div class="audit-delete-row">
                  <form method="post" action="<?= e(BASE_URL) ?>audit_log_delete.php" onsubmit="return confirm('¿Eliminar este registro de auditoría?');">
                    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="log_id" value="<?= (int)$row['id'] ?>">
                    <input type="hidden" name="entity" value="<?= e($entity) ?>">
                    <input type="hidden" name="action" value="<?= e($action) ?>">
                    <input type="hidden" name="q" value="<?= e($q) ?>">
                    <button class="btn btn--ghost btn--icon btn--sm btn--trash-soft" type="submit" title="Eliminar registro">
                      <span class="action-icon action-icon--solo" aria-hidden="true">
                        <svg viewBox="0 0 20 20" fill="none">
                          <path d="M7 7v7M10 7v7M13 7v7M4 5h12M8 3h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                          <path d="M6 5l.5 11h7L14 5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                      </span>
                    </button>
                  </form>
                </div>
              </details>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="audit-mobile-list">
    <?php if (!$logs): ?>
      <div class="audit-detail-empty">No hay registros para estos filtros.</div>
    <?php endif; ?>
    <?php foreach ($logs as $row): ?>
      <?php
        $old = audit_decode($row['old_data'] ?? null);
        $new = audit_decode($row['new_data'] ?? null);
      ?>
      <div class="audit-mobile-card">
        <div class="audit-mobile-card__head">
          <span class="audit-date"><?= e(date('d/m/Y H:i', strtotime((string)$row['created_at']))) ?></span>
          <span class="<?= e(audit_action_class((string)$row['action'])) ?>"><?= e(audit_action_label((string)$row['action'])) ?></span>
        </div>
        <div class="audit-mobile-card__entity"><?= e(audit_entity_label((string)$row['entity_type'], $row['entity_id'] ?? null)) ?></div>
        <div class="audit-mobile-card__user">Usuario: <strong><?= e($row['username'] ?: 'Sistema') ?></strong></div>
        <div class="audit-mobile-card__summary"><?= e(audit_summary($row)) ?></div>

        <details class="audit-detail" style="margin-top:10px">
          <summary class="audit-detail__summary">Ver detalle</summary>
          <div class="audit-mobile-card__detail-grid">
            <div>
              <label>Antes</label>
              <?php $oldLines = audit_detail_lines($row, $old); ?>
              <?php if ($oldLines): ?>
                <div class="audit-detail-card">
                  <?php foreach ($oldLines as $line): ?>
                    <div class="audit-detail-line">
                      <span><?= e($line['label']) ?></span>
                      <strong><?= e($line['value']) ?></strong>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <div class="audit-detail-empty">Sin datos anteriores.</div>
              <?php endif; ?>
            </div>
            <div>
              <label>Después</label>
              <?php $newLines = audit_detail_lines($row, $new); ?>
              <?php if ($newLines): ?>
                <div class="audit-detail-card">
                  <?php foreach ($newLines as $line): ?>
                    <div class="audit-detail-line">
                      <span><?= e($line['label']) ?></span>
                      <strong><?= e($line['value']) ?></strong>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php else: ?>
                <div class="audit-detail-empty">Sin datos posteriores.</div>
              <?php endif; ?>
            </div>
          </div>
          <div class="audit-delete-row">
            <form method="post" action="<?= e(BASE_URL) ?>audit_log_delete.php" onsubmit="return confirm('¿Eliminar este registro de auditoría?');">
              <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
              <input type="hidden" name="log_id" value="<?= (int)$row['id'] ?>">
              <input type="hidden" name="entity" value="<?= e($entity) ?>">
              <input type="hidden" name="action" value="<?= e($action) ?>">
              <input type="hidden" name="q" value="<?= e($q) ?>">
              <button class="btn btn--ghost btn--icon btn--sm btn--trash-soft" type="submit" title="Eliminar registro">
                <span class="action-icon action-icon--solo" aria-hidden="true">
                  <svg viewBox="0 0 20 20" fill="none">
                    <path d="M7 7v7M10 7v7M13 7v7M4 5h12M8 3h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                    <path d="M6 5l.5 11h7L14 5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                  </svg>
                </span>
              </button>
            </form>
          </div>
        </details>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
