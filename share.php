<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();

function ensure_share_groups_schema(PDO $pdo): void
{
    static $done = false;
    if ($done) return;

    $pdo->exec("
      CREATE TABLE IF NOT EXISTS share_groups (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(120) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_share_groups_name (name)
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
      CREATE TABLE IF NOT EXISTS share_group_clients (
        group_id INT UNSIGNED NOT NULL,
        client_id INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (group_id, client_id),
        KEY idx_sgc_client (client_id),
        CONSTRAINT fk_sgc_group FOREIGN KEY (group_id) REFERENCES share_groups(id) ON DELETE CASCADE ON UPDATE CASCADE,
        CONSTRAINT fk_sgc_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE ON UPDATE CASCADE
      ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $done = true;
}

ensure_share_groups_schema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save_group') {
        $name = trim((string)($_POST['group_name'] ?? ''));
        $rawIds = $_POST['client_ids'] ?? [];
        $ids = [];
        if (is_array($rawIds)) {
            foreach ($rawIds as $id) {
                $id = (int)$id;
                if ($id > 0) $ids[$id] = true;
            }
        }
        $clientIdsForGroup = array_keys($ids);

        if ($name === '') {
            flash_set('error', 'Escribe un nombre para el grupo.');
            redirect('share.php');
        }
        if (!$clientIdsForGroup) {
            flash_set('error', 'Selecciona al menos un cliente para guardar el grupo.');
            redirect('share.php');
        }

        $pdo->beginTransaction();
        try {
            $find = $pdo->prepare('SELECT id FROM share_groups WHERE name = ? LIMIT 1');
            $find->execute([$name]);
            $existingId = (int)($find->fetchColumn() ?: 0);

            if ($existingId > 0) {
                $groupId = $existingId;
                $pdo->prepare('UPDATE share_groups SET name = ?, updated_at = NOW() WHERE id = ?')->execute([$name, $groupId]);
                $pdo->prepare('DELETE FROM share_group_clients WHERE group_id = ?')->execute([$groupId]);
                $auditAction = 'update';
            } else {
                $pdo->prepare('INSERT INTO share_groups (name) VALUES (?)')->execute([$name]);
                $groupId = (int)$pdo->lastInsertId();
                $auditAction = 'create';
            }

            $ins = $pdo->prepare('INSERT INTO share_group_clients (group_id, client_id) VALUES (?, ?)');
            foreach ($clientIdsForGroup as $clientId) {
                $ins->execute([$groupId, $clientId]);
            }

            audit_log($pdo, $auditAction, 'share_group', $groupId, null, ['name' => $name, 'client_ids' => $clientIdsForGroup]);
            $pdo->commit();
            flash_set('success', 'Grupo guardado correctamente.');
            redirect('share.php?group_id=' . $groupId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            flash_set('error', 'No se pudo guardar el grupo: ' . $e->getMessage());
            redirect('share.php');
        }
    }

    if ($action === 'delete_group') {
        $groupId = (int)($_POST['group_id'] ?? 0);
        if ($groupId <= 0) {
            flash_set('error', 'Grupo inválido.');
            redirect('share.php');
        }

        $st = $pdo->prepare('SELECT * FROM share_groups WHERE id = ? LIMIT 1');
        $st->execute([$groupId]);
        $group = $st->fetch();
        if (!$group) {
            flash_set('error', 'Grupo no encontrado.');
            redirect('share.php');
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM share_groups WHERE id = ?')->execute([$groupId]);
            audit_log($pdo, 'delete', 'share_group', $groupId, $group, ['deleted' => true]);
            $pdo->commit();
            flash_set('success', 'Grupo eliminado.');
            redirect('share.php');
        } catch (Throwable $e) {
            $pdo->rollBack();
            flash_set('error', 'No se pudo eliminar el grupo: ' . $e->getMessage());
            redirect('share.php');
        }
    }
}

$selectedGroupId = (int)($_GET['group_id'] ?? 0);
$selectedIds = [];
$selectedGroup = null;

$groups = $pdo->query("
  SELECT
    g.id,
    g.name,
    COUNT(sgc.client_id) AS client_count
  FROM share_groups g
  LEFT JOIN share_group_clients sgc ON sgc.group_id = g.id
  GROUP BY g.id, g.name
  ORDER BY g.updated_at DESC, g.id DESC
")->fetchAll();

if ($selectedGroupId > 0) {
    $stGroup = $pdo->prepare('SELECT * FROM share_groups WHERE id = ? LIMIT 1');
    $stGroup->execute([$selectedGroupId]);
    $selectedGroup = $stGroup->fetch();
    if ($selectedGroup) {
        $stMembers = $pdo->prepare('SELECT client_id FROM share_group_clients WHERE group_id = ?');
        $stMembers->execute([$selectedGroupId]);
        foreach ($stMembers->fetchAll() as $row) {
            $selectedIds[(int)$row['client_id']] = true;
        }
    }
}

// Listado de clientes (para seleccionar manualmente)
$clients = $pdo->query("
  SELECT
    c.id,
    c.name,
    (
      SELECT COUNT(*)
      FROM loans l
      WHERE l.client_id = c.id AND l.active = 1
    ) AS active_loans
  FROM clients c
  ORDER BY c.name ASC
")->fetchAll();

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Compartir (modo captura)</h1>
    <p class="page-head__desc">
      Seleccione los clientes y genere una vista limpia para tomar screenshot.
      Se mostrará el <strong>mes actual</strong> de cada préstamo activo.
    </p>
  </div>
</div>

<div class="card" style="max-width:900px">
  <div class="section-title">
    <h2>Grupos frecuentes</h2>
    <span class="metric-badge"><?= count($groups) ?></span>
  </div>
  <?php if ($selectedGroup): ?>
    <div class="share-selection-note" style="margin-bottom:12px">
      Grupo activo: <strong><?= e($selectedGroup['name']) ?></strong>
    </div>
  <?php endif; ?>
  <div class="share-groups">
    <?php if (!$groups): ?>
      <div class="muted">Aún no has guardado grupos frecuentes.</div>
    <?php endif; ?>
    <?php foreach ($groups as $g): ?>
      <div class="share-group-chip <?= $selectedGroupId === (int)$g['id'] ? 'share-group-chip--active' : '' ?>">
        <a class="share-group-chip__main" href="<?= e(BASE_URL) ?>share.php?group_id=<?= (int)$g['id'] ?>">
          <strong><?= e($g['name']) ?></strong>
          <span><?= (int)$g['client_count'] ?> cliente(s)</span>
        </a>
        <form method="post" onsubmit="return confirm('¿Eliminar este grupo frecuente?');">
          <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
          <input type="hidden" name="action" value="delete_group">
          <input type="hidden" name="group_id" value="<?= (int)$g['id'] ?>">
          <button class="btn btn--ghost btn--icon btn--sm btn--trash-soft" type="submit" aria-label="Eliminar grupo" title="Eliminar grupo">
            <span class="action-icon action-icon--solo" aria-hidden="true">
              <svg viewBox="0 0 20 20" fill="none">
                <path d="M7 7v7M10 7v7M13 7v7M4 5h12M8 3h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                <path d="M6 5l.5 11h7L14 5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
              </svg>
            </span>
          </button>
        </form>
      </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="card" style="max-width:900px">
  <div class="section-title">
    <h2>Seleccionar clientes</h2>
    <span id="share-selection-count" class="metric-badge">0</span>
  </div>
  <form method="get" action="<?= e(BASE_URL) ?>share_view.php" id="share-form">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <div class="share-tools">
      <input id="share-search" class="share-search" type="text" placeholder="Buscar cliente...">
      <div class="actions share-tools__actions">
        <button class="btn btn--ghost btn--sm" type="button" id="share-select-all">Seleccionar todos</button>
        <button class="btn btn--ghost btn--sm" type="button" id="share-clear-all">Limpiar</button>
      </div>
    </div>

    <div class="share-selection-note" id="share-selection-note">Selecciona uno o más clientes para generar la captura.</div>

    <div class="select-grid">
      <?php if (!$clients): ?>
      <?php endif; ?>
      <?php foreach ($clients as $c): ?>
        <label class="select-card share-client-card" data-client-name="<?= e(mb_strtolower((string)$c['name'])) ?>">
          <input class="share-client-checkbox" type="checkbox" name="client_ids[]" value="<?= (int)$c['id'] ?>" <?= isset($selectedIds[(int)$c['id']]) ? 'checked' : '' ?> style="width:auto;min-width:18px">
          <span class="share-client-card__body">
            <strong><?= e($c['name']) ?></strong>
            <span class="share-client-card__meta">
              <span class="share-client-card__badge"><?= (int)$c['active_loans'] ?></span>
              <span><?= (int)$c['active_loans'] === 1 ? '1 préstamo activo' : (int)$c['active_loans'] . ' préstamos activos' ?></span>
            </span>
          </span>
        </label>
      <?php endforeach; ?>
    </div>

    <label class="share-toggle">
      <input type="checkbox" name="show_status" value="1" checked style="width:auto">
      <span>Mostrar estados en la captura (`Al día`, `Crítico`, `Por vencer`, etc.)</span>
    </label>

    <div class="share-save-row">
      <input class="share-search" type="text" name="group_name" placeholder="Guardar selección como grupo frecuente" value="<?= e($selectedGroup['name'] ?? '') ?>">
      <button class="btn btn--ghost" type="submit" name="action" value="save_group" formmethod="post" formaction="<?= e(BASE_URL) ?>share.php">Guardar grupo</button>
    </div>

    <div class="actions" style="margin-top:14px">
      <button class="btn btn--ok" type="submit" name="mode" value="compact">Generar compacto móvil</button>
      <button class="btn btn--ghost" type="submit" name="mode" value="normal">Generar vista normal</button>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>dashboard.php">Volver</a>
    </div>
  </form>
</div>

<script>
  (function () {
    const search = document.getElementById('share-search');
    const cards = Array.from(document.querySelectorAll('.share-client-card'));
    const checkboxes = Array.from(document.querySelectorAll('.share-client-checkbox'));
    const countNode = document.getElementById('share-selection-count');
    const noteNode = document.getElementById('share-selection-note');
    const selectAllBtn = document.getElementById('share-select-all');
    const clearAllBtn = document.getElementById('share-clear-all');

    function visibleCards() {
      return cards.filter((card) => card.style.display !== 'none');
    }

    function updateSelectionState() {
      const selected = checkboxes.filter((cb) => cb.checked);
      countNode.textContent = String(selected.length);
      if (!selected.length) {
        noteNode.textContent = 'Selecciona uno o más clientes para generar la captura.';
      } else {
        const totalLoans = selected.reduce((sum, cb) => {
          const badge = cb.closest('.share-client-card')?.querySelector('.share-client-card__badge');
          return sum + Number(badge ? badge.textContent : 0);
        }, 0);
        noteNode.textContent = selected.length + ' cliente(s) seleccionado(s) • ' + totalLoans + ' préstamo(s) activo(s).';
      }
    }

    function applyFilter() {
      const q = (search.value || '').toLowerCase().trim();
      cards.forEach((card) => {
        const name = card.getAttribute('data-client-name') || '';
        card.style.display = (!q || name.includes(q)) ? '' : 'none';
      });
    }

    search?.addEventListener('input', applyFilter);
    selectAllBtn?.addEventListener('click', function () {
      visibleCards().forEach((card) => {
        const cb = card.querySelector('.share-client-checkbox');
        if (cb) cb.checked = true;
      });
      updateSelectionState();
    });
    clearAllBtn?.addEventListener('click', function () {
      checkboxes.forEach((cb) => cb.checked = false);
      updateSelectionState();
    });
    checkboxes.forEach((cb) => cb.addEventListener('change', updateSelectionState));
    updateSelectionState();
  })();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
