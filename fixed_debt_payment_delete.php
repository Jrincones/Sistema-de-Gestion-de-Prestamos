<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
csrf_validate();
$pdo = db();

$paymentId = (int)($_POST['payment_id'] ?? 0);
$debtId = (int)($_POST['debt_id'] ?? 0);
$from = trim((string)($_POST['from'] ?? ''));
$to = trim((string)($_POST['to'] ?? ''));
$returnTo = trim((string)($_POST['return_to'] ?? 'debt'));
if ($paymentId <= 0 || $debtId <= 0) {
    flash_set('error', 'Abono inválido.');
    redirect('fixed_debts.php');
}

$st = $pdo->prepare('SELECT * FROM fixed_debt_payments WHERE id = ? AND debt_id = ? LIMIT 1');
$st->execute([$paymentId, $debtId]);
$pay = $st->fetch();
if (!$pay) {
    flash_set('error', 'Abono no encontrado.');
    redirect($returnTo === 'reports' && $from !== '' && $to !== '' ? ('reports.php?from=' . urlencode($from) . '&to=' . urlencode($to)) : ('fixed_debt.php?id=' . $debtId));
}

$debtSt = $pdo->prepare('SELECT * FROM fixed_debts WHERE id = ? LIMIT 1');
$debtSt->execute([$debtId]);
$debt = $debtSt->fetch();
if (!$debt) {
    flash_set('error', 'Deuda no encontrada.');
    redirect('fixed_debts.php');
}

$redirectUrl = ($returnTo === 'reports' && $from !== '' && $to !== '')
    ? ('reports.php?from=' . urlencode($from) . '&to=' . urlencode($to))
    : ('fixed_debt.php?id=' . $debtId);

$pdo->beginTransaction();
try {
    $del = $pdo->prepare('DELETE FROM fixed_debt_payments WHERE id = ?');
    $del->execute([$paymentId]);

    // Recalcular estado
    $sum = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM fixed_debt_payments WHERE debt_id = ?');
    $sum->execute([$debtId]);
    $paid = (float)$sum->fetchColumn();
    $total = (float)$debt['amount_total'];
    if ($paid >= $total) {
        $pdo->prepare('UPDATE fixed_debts SET status="closed", closed_at=NOW() WHERE id=?')->execute([$debtId]);
    } else {
        $pdo->prepare('UPDATE fixed_debts SET status="open", closed_at=NULL WHERE id=?')->execute([$debtId]);
    }

    audit_log($pdo, 'delete', 'fixed_debt_payment', $paymentId, $pay, ['deleted' => true]);
    $pdo->commit();
    flash_set('success', 'Cobro devuelto correctamente.');
} catch (Throwable $e) {
    $pdo->rollBack();
    flash_set('error', 'No se pudo devolver: ' . $e->getMessage());
}

redirect($redirectUrl);
