<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();

// Crear cliente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_client') {
    csrf_validate();
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        flash_set('error', 'Ingrese el nombre del cliente.');
        redirect('clients.php');
    }
    $st = $pdo->prepare('INSERT INTO clients (name) VALUES (?)');
    $st->execute([$name]);
    flash_set('success', 'Cliente creado.');
    redirect('clients.php');
}

// Listado con último préstamo (si existe)
$sql = "
  SELECT
    c.id,
    c.name,
    (SELECT COUNT(*) FROM loans l WHERE l.client_id = c.id AND l.active = 1) AS active_loans,
    (
      SELECT COUNT(*)
      FROM loans l
      WHERE l.client_id = c.id
        AND l.active = 1
        AND EXISTS (
          SELECT 1 FROM loan_months lm WHERE lm.loan_id = l.id
        )
    ) AS visible_loans
  FROM clients c
  ORDER BY c.name ASC
";
$clients = $pdo->query($sql)->fetchAll();

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Clientes</h1>
    <p class="page-head__desc">Cree clientes y registre préstamos. Cada préstamo lleva su historial mes a mes.</p>
  </div>
  <div class="page-head__side">
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>dashboard.php">Volver al dashboard</a>
  </div>
</div>

<div class="grid">
  <div class="col-3">
    <div class="card">
      <div class="section-title">
        <h2>Nuevo cliente</h2>
      </div>
      <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="add_client">
        <label>Nombre del cliente</label>
        <input name="name" required>
        <div style="margin-top:12px">
          <button class="btn btn--ok" type="submit">Guardar</button>
        </div>
      </form>
    </div>
  </div>

  <div class="col-9">
    <div class="card">
      <div class="section-title">
        <h2>Listado</h2>
        <span class="metric-badge"><?= count($clients) ?></span>
      </div>
      <div class="table-modern table-scroll clients-table-wrap">
        <table class="clients-table">
          <colgroup>
            <col class="clients-col-client">
            <col class="clients-col-metric">
            <col class="clients-col-metric">
            <col class="clients-col-state">
            <col class="clients-col-actions">
          </colgroup>
          <thead>
            <tr>
              <th>Cliente</th>
              <th class="clients-table__compact-col" style="white-space:nowrap">Préstamos activos</th>
              <th class="clients-table__compact-col">Visibles</th>
              <th class="clients-table__state-col">Estado</th>
              <th>Acciones</th>
            </tr>
          </thead>
          <tbody>
            <?php if (!$clients): ?>
              <tr><td colspan="5" class="muted">No hay clientes aún.</td></tr>
            <?php endif; ?>
            <?php foreach ($clients as $c): ?>
              <?php
                $activeLoans = (int)$c['active_loans'];
                $visibleLoans = (int)$c['visible_loans'];
                $isConsistent = ($activeLoans === $visibleLoans);
              ?>
              <tr class="clients-table__row">
                <td class="clients-table__name" data-label="Cliente">
                  <strong><?= e($c['name']) ?></strong>
                </td>
                <td class="clients-table__metric" data-label="Préstamos activos">
                  <span class="metric-badge"><?= $activeLoans ?></span>
                </td>
                <td class="clients-table__metric" data-label="Visibles">
                  <span class="metric-badge"><?= $visibleLoans ?></span>
                </td>
                <td class="clients-table__state" data-label="Estado">
                  <?php if ($isConsistent): ?>
                    <span class="status-indicator status-indicator--ok" title="Todo está bien" aria-label="Todo está bien">
                      <svg viewBox="0 0 20 20" fill="none">
                        <path d="M5 10.5 8.2 13.5 15 6.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                      </svg>
                    </span>
                  <?php else: ?>
                    <span class="status-indicator status-indicator--bad" title="Hay una diferencia que revisar" aria-label="Hay una diferencia que revisar">
                      <svg viewBox="0 0 20 20" fill="none">
                        <path d="M6 6 14 14M14 6 6 14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                      </svg>
                    </span>
                  <?php endif; ?>
                </td>
                <td class="client-actions-cell" data-label="Acciones">
                  <div class="client-actions-toolbar">
                    <a class="btn btn--sm client-action-primary" href="<?= e(BASE_URL) ?>loan_new.php?client_id=<?= (int)$c['id'] ?>">
                      <span class="action-icon" aria-hidden="true">
                        <svg viewBox="0 0 20 20" fill="none">
                          <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                      </span>
                      Nuevo
                    </a>
                    <a class="btn btn--sm client-action-secondary" href="<?= e(BASE_URL) ?>history.php?client_id=<?= (int)$c['id'] ?>">
                      <span class="action-icon" aria-hidden="true">
                        <svg viewBox="0 0 20 20" fill="none">
                          <path d="M10 5v5l3 2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                          <path d="M10 17a7 7 0 1 0-7-7" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                        </svg>
                      </span>
                      Historial
                    </a>
                    <div class="client-actions-icons">
                      <a class="btn btn--ghost btn--icon btn--sm client-icon-btn" href="<?= e(BASE_URL) ?>client_edit.php?id=<?= (int)$c['id'] ?>" aria-label="Editar cliente" title="Editar">
                        <span class="action-icon" aria-hidden="true">
                          <svg viewBox="0 0 20 20" fill="none">
                            <path d="M4 13.5V16h2.5L15 7.5 12.5 5 4 13.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
                          </svg>
                        </span>
                      </a>
                      <form method="post" action="<?= e(BASE_URL) ?>client_delete.php" style="display:inline"
                            onsubmit="return confirm('¿Seguro que deseas ELIMINAR este cliente? También se eliminarán sus préstamos e historial.');">
                        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>">
                        <button class="btn btn--ghost btn--icon btn--sm btn--trash-soft client-trash-btn" type="submit" aria-label="Eliminar cliente" title="Eliminar cliente">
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
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div class="clients-mobile-list">
        <?php if (!$clients): ?>
          <div class="clients-mobile-empty muted">No hay clientes aún.</div>
        <?php endif; ?>
        <?php foreach ($clients as $c): ?>
          <?php
            $activeLoans = (int)$c['active_loans'];
            $visibleLoans = (int)$c['visible_loans'];
            $isConsistent = ($activeLoans === $visibleLoans);
          ?>
          <div class="clients-mobile-card">
            <div class="clients-mobile-card__head">
              <div class="clients-mobile-card__name"><?= e($c['name']) ?></div>
              <div class="clients-mobile-card__state">
                <?php if ($isConsistent): ?>
                  <span class="status-indicator status-indicator--ok" title="Todo está bien" aria-label="Todo está bien">
                    <svg viewBox="0 0 20 20" fill="none">
                      <path d="M5 10.5 8.2 13.5 15 6.8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                  </span>
                <?php else: ?>
                  <span class="status-indicator status-indicator--bad" title="Hay una diferencia que revisar" aria-label="Hay una diferencia que revisar">
                    <svg viewBox="0 0 20 20" fill="none">
                      <path d="M6 6 14 14M14 6 6 14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    </svg>
                  </span>
                <?php endif; ?>
              </div>
            </div>

            <div class="clients-mobile-card__metrics">
              <div class="clients-mobile-card__metric">
                <span class="clients-mobile-card__label">Préstamos activos</span>
                <span class="metric-badge"><?= $activeLoans ?></span>
              </div>
              <div class="clients-mobile-card__metric">
                <span class="clients-mobile-card__label">Visibles</span>
                <span class="metric-badge"><?= $visibleLoans ?></span>
              </div>
            </div>

            <div class="clients-mobile-card__actions">
              <a class="btn btn--sm client-action-primary" href="<?= e(BASE_URL) ?>loan_new.php?client_id=<?= (int)$c['id'] ?>">
                <span class="action-icon" aria-hidden="true">
                  <svg viewBox="0 0 20 20" fill="none">
                    <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                  </svg>
                </span>
                Nuevo
              </a>
              <a class="btn btn--sm client-action-secondary" href="<?= e(BASE_URL) ?>history.php?client_id=<?= (int)$c['id'] ?>">
                <span class="action-icon" aria-hidden="true">
                  <svg viewBox="0 0 20 20" fill="none">
                    <path d="M10 5v5l3 2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                    <path d="M10 17a7 7 0 1 0-7-7" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                  </svg>
                </span>
                Historial
              </a>
              <div class="client-actions-icons">
                <a class="btn btn--ghost btn--icon btn--sm client-icon-btn" href="<?= e(BASE_URL) ?>client_edit.php?id=<?= (int)$c['id'] ?>" aria-label="Editar cliente" title="Editar">
                  <span class="action-icon" aria-hidden="true">
                    <svg viewBox="0 0 20 20" fill="none">
                      <path d="M4 13.5V16h2.5L15 7.5 12.5 5 4 13.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
                    </svg>
                  </span>
                </a>
                <form method="post" action="<?= e(BASE_URL) ?>client_delete.php" style="display:inline"
                      onsubmit="return confirm('¿Seguro que deseas ELIMINAR este cliente? También se eliminarán sus préstamos e historial.');">
                  <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
                  <input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>">
                  <button class="btn btn--ghost btn--icon btn--sm btn--trash-soft client-trash-btn" type="submit" aria-label="Eliminar cliente" title="Eliminar cliente">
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
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
