<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/audit.php';

/**
 * Obtiene todos los meses de un préstamo y bloquea filas (para recálculo consistente).
 */
function loan_months_for_update(PDO $pdo, int $loanId): array
{
    $st = $pdo->prepare('SELECT * FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC FOR UPDATE');
    $st->execute([$loanId]);
    return $st->fetchAll();
}

function loan_month_prev_date(PDO $pdo, int $loanId, string $monthDate, ?int $excludeMonthId = null): ?string
{
    $sql = 'SELECT month_date FROM loan_months WHERE loan_id = ? AND month_date < ?';
    $params = [$loanId, $monthDate];
    if ($excludeMonthId) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeMonthId;
    }
    $sql .= ' ORDER BY month_date DESC LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row ? (string)$row['month_date'] : null;
}

function loan_month_next_date(PDO $pdo, int $loanId, string $monthDate, ?int $excludeMonthId = null): ?string
{
    $sql = 'SELECT month_date FROM loan_months WHERE loan_id = ? AND month_date > ?';
    $params = [$loanId, $monthDate];
    if ($excludeMonthId) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeMonthId;
    }
    $sql .= ' ORDER BY month_date ASC LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row ? (string)$row['month_date'] : null;
}

/**
 * Valida que la fecha editada cumpla:
 * - siempre posterior al mes anterior existente
 * - (recomendado) siempre anterior al mes siguiente existente
 */
function validate_month_date_position(PDO $pdo, int $loanId, string $newDate, int $monthId): void
{
    $prev = loan_month_prev_date($pdo, $loanId, $newDate, $monthId);
    if ($prev !== null) {
        if (strtotime($newDate) <= strtotime($prev)) {
            throw new RuntimeException('La fecha debe ser posterior al mes anterior (' . format_date_dmy($prev) . ').');
        }
    }

    $next = loan_month_next_date($pdo, $loanId, $newDate, $monthId);
    if ($next !== null) {
        if (strtotime($newDate) >= strtotime($next)) {
            throw new RuntimeException('La fecha debe ser anterior al mes siguiente (' . format_date_dmy($next) . ').');
        }
    }
}

/**
 * Recalcula montos en cascada desde una fecha (incluida) hacia adelante.
 * Importante: NO rellena huecos ni reordena fechas; solo recalcula meses existentes.
 */
function recalc_from_date(PDO $pdo, int $loanId, string $fromDate): void
{
    $months = loan_months_for_update($pdo, $loanId);
    if (!$months) return;

    $startIndex = null;
    foreach ($months as $i => $m) {
        if ((string)$m['month_date'] >= $fromDate) {
            $startIndex = $i;
            break;
        }
    }
    if ($startIndex === null) return;

    for ($i = $startIndex; $i < count($months); $i++) {
        // Capital del mes:
        // - Si es el primer registro del préstamo => se respeta el capital guardado (editable)
        // - Si no => se deriva del mes anterior existente (saltando huecos)
        if ($i > 0) {
            $prevTotal = (float)$months[$i - 1]['total'];
            $prevPay = (float)$months[$i - 1]['payment'];
            $capital = round($prevTotal - $prevPay, 2);
            if ($capital < 0) $capital = 0.00;
            $months[$i]['capital'] = $capital;
        }

        $rate = (float)$months[$i]['interest_rate']; // tasa mensual
        [$interest, $total] = calc_interest((float)$months[$i]['capital'], $rate);
        $months[$i]['interest_amount'] = $interest;
        $months[$i]['total'] = $total;

        $upd = $pdo->prepare('UPDATE loan_months SET capital = ?, interest_amount = ?, total = ? WHERE id = ?');
        $upd->execute([
            (float)$months[$i]['capital'],
            (float)$months[$i]['interest_amount'],
            (float)$months[$i]['total'],
            (int)$months[$i]['id'],
        ]);
    }

    // Protección:
    // El recálculo NO debe cerrar NI reabrir préstamos automáticamente.
    // El estado active/closed_at se conserva tal como esté y solo debe cambiar
    // desde flujos manuales explícitos (por ejemplo "Registrar pago" o acciones administrativas).
}

/**
 * Recalcula en cascada a partir de un month_id (incluido).
 */
function recalc_from_month_id(PDO $pdo, int $monthId): void
{
    $st = $pdo->prepare('SELECT loan_id, month_date FROM loan_months WHERE id = ? LIMIT 1');
    $st->execute([$monthId]);
    $m = $st->fetch();
    if (!$m) return;
    recalc_from_date($pdo, (int)$m['loan_id'], (string)$m['month_date']);
}
