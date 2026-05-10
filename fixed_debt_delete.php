<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
csrf_validate();

$pdo = db();
$id = (int)($_POST['id'] ?? 0);
$from = trim((string)($_POST['from'] ?? ''));
$to = trim((string)($_POST['to'] ?? ''));
$returnTo = trim((string)($_POST['return_to'] ?? 'fixed_debts'));
if ($id <= 0) {
    flash_set('error', 'Deuda inválida.');
    redirect('fixed_debts.php');
}

$st = $pdo->prepare('SELECT * FROM fixed_debts WHERE id = ? LIMIT 1');
$st->execute([$id]);
$debt = $st->fetch();
if (!$debt) {
    flash_set('error', 'Deuda no encontrada.');
    redirect('fixed_debts.php');
}

$redirectUrl = ($returnTo === 'reports' && $from !== '' && $to !== '')
    ? ('reports.php?from=' . urlencode($from) . '&to=' . urlencode($to))
    : 'fixed_debts.php';

$pdo->beginTransaction();
try {
    $pays = $pdo->prepare('SELECT * FROM fixed_debt_payments WHERE debt_id = ? ORDER BY payment_date ASC');
    $pays->execute([$id]);
    $old = ['debt' => $debt, 'payments' => $pays->fetchAll()];

    $del = $pdo->prepare('DELETE FROM fixed_debts WHERE id = ?');
    $del->execute([$id]);

    audit_log($pdo, 'delete', 'fixed_debt', $id, $old, ['deleted' => true]);
    $pdo->commit();
    flash_set('success', 'Deuda eliminada.');
} catch (Throwable $e) {
    $pdo->rollBack();
    flash_set('error', 'No se pudo eliminar: ' . $e->getMessage());
}

redirect($redirectUrl);
