<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();

$clientId = (int)($_GET['id'] ?? 0);
if ($clientId <= 0) {
    flash_set('error', 'Cliente inválido.');
    redirect('clients.php');
}

$st = $pdo->prepare('SELECT id, name FROM clients WHERE id = ? LIMIT 1');
$st->execute([$clientId]);
$client = $st->fetch();
if (!$client) {
    flash_set('error', 'Cliente no encontrado.');
    redirect('clients.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        flash_set('error', 'El nombre es requerido.');
        redirect('client_edit.php?id=' . $clientId);
    }
    $old = $client;
    $upd = $pdo->prepare('UPDATE clients SET name = ? WHERE id = ?');
    $upd->execute([$name, $clientId]);
    $new = ['id' => $clientId, 'name' => $name];
    audit_log($pdo, 'update', 'client', $clientId, $old, $new);
    flash_set('success', 'Cliente actualizado.');
    redirect('clients.php');
}

require __DIR__ . '/includes/header.php';
?>

<h1>Editar cliente</h1>
<div class="card" style="max-width:760px">
  <form method="post">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <label>Nombre del cliente</label>
    <input name="name" value="<?= e($client['name']) ?>" required>
    <div class="actions" style="margin-top:14px">
      <button class="btn btn--ok" type="submit">Guardar</button>
      <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>clients.php">Cancelar</a>
    </div>
  </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
