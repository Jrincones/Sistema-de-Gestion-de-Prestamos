<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
csrf_validate();

$pdo = db();

$clientId = (int)($_POST['client_id'] ?? 0);
if ($clientId <= 0) {
    flash_set('error', 'Cliente inválido.');
    redirect('clients.php');
}

// Validar existencia
$st = $pdo->prepare('SELECT id, name FROM clients WHERE id = ? LIMIT 1');
$st->execute([$clientId]);
$client = $st->fetch();
if (!$client) {
    flash_set('error', 'Cliente no encontrado.');
    redirect('clients.php');
}

// Eliminar cliente de prueba: borrar primero sus préstamos (y por cascade, sus meses), luego el cliente.
$pdo->beginTransaction();
try {
    $old = $client;
    $loansSt = $pdo->prepare('SELECT * FROM loans WHERE client_id = ?');
    $loansSt->execute([$clientId]);
    $oldLoans = $loansSt->fetchAll();

    $delLoans = $pdo->prepare('DELETE FROM loans WHERE client_id = ?');
    $delLoans->execute([$clientId]);

    $delClient = $pdo->prepare('DELETE FROM clients WHERE id = ?');
    $delClient->execute([$clientId]);

    audit_log($pdo, 'delete', 'client', $clientId, ['client' => $old, 'loans' => $oldLoans], ['deleted' => true]);

    $pdo->commit();
    flash_set('success', 'Cliente eliminado (incluyendo sus préstamos e historial).');
} catch (Throwable $e) {
    $pdo->rollBack();
    flash_set('error', 'No se pudo eliminar: ' . $e->getMessage());
}

redirect('clients.php');
