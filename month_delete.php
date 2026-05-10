<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/loan_recalc.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
csrf_validate();

$pdo = db();

$monthId = (int)($_POST['month_id'] ?? 0);
if ($monthId <= 0) {
    flash_set('error', 'Registro mensual inválido.');
    redirect('dashboard.php');
}

$st = $pdo->prepare('SELECT id, loan_id, month_date FROM loan_months WHERE id = ? LIMIT 1');
$st->execute([$monthId]);
$m = $st->fetch();
if (!$m) {
    flash_set('error', 'Registro no encontrado.');
    redirect('dashboard.php');
}

$loanId = (int)$m['loan_id'];
$deletedDate = (string)$m['month_date'];

$pdo->beginTransaction();
try {
    $old = $m;
    // borrar el mes
    $del = $pdo->prepare('DELETE FROM loan_months WHERE id = ?');
    $del->execute([$monthId]);

    // Si ya no quedan meses, desactivar el préstamo (para que "préstamos activos" pase a 0)
    $cnt = $pdo->prepare('SELECT COUNT(*) FROM loan_months WHERE loan_id = ?');
    $cnt->execute([$loanId]);
    $remaining = (int)$cnt->fetchColumn();
    if ($remaining === 0) {
        $loanOld = ['active' => 1];
        $updLoan = $pdo->prepare('UPDATE loans SET active = 0 WHERE id = ?');
        $updLoan->execute([$loanId]);
        audit_log($pdo, 'close', 'loan', $loanId, $loanOld, ['active' => 0, 'reason' => 'no_months_remaining']);
    }

    // buscar el siguiente mes existente y recalcular desde ahí (deja hueco)
    $next = $pdo->prepare('SELECT month_date FROM loan_months WHERE loan_id = ? AND month_date > ? ORDER BY month_date ASC LIMIT 1 FOR UPDATE');
    $next->execute([$loanId, $deletedDate]);
    $row = $next->fetch();
    if ($row) {
        recalc_from_date($pdo, $loanId, (string)$row['month_date']);
    }

    audit_log($pdo, 'delete', 'month', $monthId, $old, ['deleted' => true]);

    $pdo->commit();
    if ($remaining === 0) {
        flash_set('success', 'Mes eliminado. El préstamo quedó sin meses y fue marcado como inactivo.');
    } else {
        flash_set('success', 'Mes eliminado. Se recalcularon los meses posteriores existentes.');
    }
    redirect('history.php?loan_id=' . $loanId);
} catch (Throwable $e) {
    $pdo->rollBack();
    flash_set('error', 'No se pudo eliminar: ' . $e->getMessage());
    redirect('history.php?loan_id=' . $loanId);
}
