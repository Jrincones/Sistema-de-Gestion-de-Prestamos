<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/loan_recalc.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
csrf_validate();

$pdo = db();
ensure_loans_term_months_column($pdo);
$monthId = (int)($_POST['month_id'] ?? 0);
$from = trim((string)($_POST['from'] ?? ''));
$to = trim((string)($_POST['to'] ?? ''));
$returnTo = trim((string)($_POST['return_to'] ?? 'history'));

if ($monthId <= 0) {
    flash_set('error', 'Cobro inválido.');
    redirect('reports.php');
}

$st = $pdo->prepare('SELECT * FROM loan_months WHERE id = ? LIMIT 1');
$st->execute([$monthId]);
$month = $st->fetch();
if (!$month) {
    flash_set('error', 'Cobro no encontrado.');
    redirect('reports.php');
}

$loanId = (int)$month['loan_id'];
$redirectUrl = ($returnTo === 'reports' && $from !== '' && $to !== '')
    ? ('reports.php?from=' . urlencode($from) . '&to=' . urlencode($to))
    : ('history.php?loan_id=' . $loanId);

if ((float)$month['payment'] <= 0 && empty($month['payment_date'])) {
    flash_set('warning', 'Ese mes no tiene un cobro registrado para devolver.');
    redirect($redirectUrl);
}

$pdo->beginTransaction();
try {
    $lockLoan = $pdo->prepare('SELECT *, COALESCE(term_months,1) AS term_months FROM loans WHERE id = ? FOR UPDATE');
    $lockLoan->execute([$loanId]);
    $loan = $lockLoan->fetch();
    if (!$loan) {
        throw new RuntimeException('Préstamo no encontrado.');
    }

    $lockMonth = $pdo->prepare('SELECT * FROM loan_months WHERE id = ? FOR UPDATE');
    $lockMonth->execute([$monthId]);
    $current = $lockMonth->fetch();
    if (!$current) {
        throw new RuntimeException('Mes no encontrado.');
    }

    $oldMonth = $current;

    $pdo->prepare('UPDATE loan_months SET payment = 0, payment_date = NULL WHERE id = ?')->execute([$monthId]);
    $pdo->prepare('UPDATE loans SET active = 1, closed_at = NULL WHERE id = ?')->execute([$loanId]);

    $nextMonthDate = add_months_keep_day((string)$current['month_date'], (int)$loan['term_months']);
    $chk = $pdo->prepare('SELECT id FROM loan_months WHERE loan_id = ? AND month_date = ? LIMIT 1');
    $chk->execute([$loanId, $nextMonthDate]);
    $next = $chk->fetch();

    $remainingCapital = round((float)$current['total'], 2);
    if (!$next && $remainingCapital > 0) {
        $rate = (float)$current['interest_rate'];
        [$interest, $total] = calc_interest($remainingCapital, $rate);
        $ins = $pdo->prepare('
          INSERT INTO loan_months (loan_id, month_date, capital, interest_rate, interest_amount, total, payment, payment_date)
          VALUES (?, ?, ?, ?, ?, ?, 0, NULL)
        ');
        $ins->execute([$loanId, $nextMonthDate, $remainingCapital, $rate, $interest, $total]);
    } else {
        recalc_from_date($pdo, $loanId, $nextMonthDate);
    }

    $newSt = $pdo->prepare('SELECT * FROM loan_months WHERE id = ? LIMIT 1');
    $newSt->execute([$monthId]);
    $newMonth = $newSt->fetch();
    audit_log($pdo, 'update', 'month', $monthId, $oldMonth, $newMonth);

    $pdo->commit();
    flash_set('success', 'Cobro devuelto correctamente.');
} catch (Throwable $e) {
    $pdo->rollBack();
    flash_set('error', 'No se pudo devolver el cobro: ' . $e->getMessage());
}

redirect($redirectUrl);
