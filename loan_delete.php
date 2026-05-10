<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
csrf_validate();

$pdo = db();
$loanId = (int)($_POST['loan_id'] ?? 0);
$from = trim((string)($_POST['from'] ?? ''));
$to = trim((string)($_POST['to'] ?? ''));
$returnTo = trim((string)($_POST['return_to'] ?? 'clients'));

if ($loanId <= 0) {
    flash_set('error', 'Préstamo inválido.');
    redirect('dashboard.php');
}

$st = $pdo->prepare("
  SELECT l.*, c.name AS client_name
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  WHERE l.id = ?
  LIMIT 1
");
$st->execute([$loanId]);
$loan = $st->fetch();

if (!$loan) {
    flash_set('error', 'Préstamo no encontrado.');
    redirect('dashboard.php');
}

$redirectUrl = ($returnTo === 'reports' && $from !== '' && $to !== '')
    ? ('reports.php?from=' . urlencode($from) . '&to=' . urlencode($to))
    : 'clients.php';

$pdo->beginTransaction();
try {
    $monthsSt = $pdo->prepare('SELECT * FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC');
    $monthsSt->execute([$loanId]);
    $months = $monthsSt->fetchAll();

    $oldState = [
        'loan' => $loan,
        'months' => $months,
    ];

    $del = $pdo->prepare('DELETE FROM loans WHERE id = ?');
    $del->execute([$loanId]);

    audit_log($pdo, 'delete', 'loan', $loanId, $oldState, ['deleted' => true]);

    $pdo->commit();
    flash_set('success', 'Préstamo eliminado correctamente.');
    redirect($redirectUrl);
} catch (Throwable $e) {
    $pdo->rollBack();
    flash_set('error', 'No se pudo eliminar el préstamo: ' . $e->getMessage());
    redirect($redirectUrl);
}
