<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/loan_recalc.php';
require_once __DIR__ . '/includes/audit.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

function import_history_parse_date(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;

    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
        return $raw;
    }
    if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $raw, $m)) {
        return $m[3] . '-' . $m[2] . '-' . $m[1];
    }
    return null;
}

function import_history_parse_amount(string $raw): ?float
{
    $raw = trim($raw);
    if ($raw === '') return null;

    $raw = str_replace(['$', 'USD', 'usd', ' '], '', $raw);
    if (strpos($raw, ',') !== false && strpos($raw, '.') !== false) {
        if (strrpos($raw, ',') > strrpos($raw, '.')) {
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        } else {
            $raw = str_replace(',', '', $raw);
        }
    } elseif (strpos($raw, ',') !== false) {
        $raw = str_replace(',', '.', $raw);
    }

    if (!is_numeric($raw)) return null;
    return round((float)$raw, 2);
}

function import_history_split_line(string $line): array
{
    if (strpos($line, "\t") !== false) {
        return array_map('trim', explode("\t", $line));
    }
    foreach ([';', '|', ','] as $delimiter) {
        if (strpos($line, $delimiter) !== false) {
            return array_map('trim', str_getcsv($line, $delimiter));
        }
    }
    if (preg_match('/\s+/', trim($line))) {
        return preg_split('/\s+/', trim($line)) ?: [trim($line)];
    }
    return [trim($line)];
}

$loanId = (int)($_GET['loan_id'] ?? $_POST['loan_id'] ?? 0);
if ($loanId <= 0) {
    flash_set('error', 'Préstamo inválido.');
    redirect('clients.php');
}

$stLoan = $pdo->prepare('
  SELECT l.*, c.name AS client_name
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  WHERE l.id = ?
  LIMIT 1
');
$stLoan->execute([$loanId]);
$loan = $stLoan->fetch();
if (!$loan) {
    flash_set('error', 'Préstamo no encontrado.');
    redirect('clients.php');
}

$stMonths = $pdo->prepare('SELECT * FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC');
$stMonths->execute([$loanId]);
$months = $stMonths->fetchAll();
if (!$months) {
    flash_set('error', 'Este préstamo no tiene meses registrados aún.');
    redirect('history.php?loan_id=' . $loanId);
}

$firstMonth = $months[0];
$firstMonthDate = (string)$firstMonth['month_date'];
$termMonths = (int)($loan['term_months'] ?? 1);
$inlineError = '';
$postedCapital = number_format((float)$firstMonth['capital'], 2, '.', '');
$postedRows = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();

    $postedCapital = trim((string)($_POST['initial_capital'] ?? ''));
    $postedRows = trim((string)($_POST['history_rows'] ?? ''));

    $initialCapital = import_history_parse_amount($postedCapital);
    if ($initialCapital === null || $initialCapital <= 0) {
        $inlineError = 'Escribe el capital inicial real del préstamo.';
    }
    if ($inlineError === '' && $postedRows === '') {
        $inlineError = 'Pega al menos una fila de historial.';
    }

    $parsedRows = [];
    if ($inlineError === '') {
        $lines = preg_split("/\r\n|\n|\r/", $postedRows);
        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($line === '') continue;

            $parts = import_history_split_line($line);
            if (!$parts) continue;

            $firstCol = strtolower((string)($parts[0] ?? ''));
            if (strpos($firstCol, 'fecha') !== false) {
                continue;
            }

            if (count($parts) < 2) {
                $inlineError = 'Cada fila debe tener al menos: fecha_inicio y abono.';
                break;
            }

            $monthDate = import_history_parse_date((string)$parts[0]);
            $payment = import_history_parse_amount((string)$parts[1]);
            $paymentDate = isset($parts[2]) ? import_history_parse_date((string)$parts[2]) : null;

            if (!$monthDate) {
                $inlineError = 'Hay una fecha de inicio inválida en la fila ' . ($i + 1) . '. Usa YYYY-MM-DD o DD/MM/YYYY.';
                break;
            }
            if ($payment === null || $payment < 0) {
                $inlineError = 'Hay un abono inválido en la fila ' . ($i + 1) . '.';
                break;
            }

            $parsedRows[] = [
                'month_date' => $monthDate,
                'payment' => $payment,
                'payment_date' => $paymentDate,
            ];
        }
    }

    if ($inlineError === '' && !$parsedRows) {
        $inlineError = 'No se detectaron filas válidas para importar.';
    }

    if ($inlineError === '') {
        usort($parsedRows, function ($a, $b) {
            return strcmp($a['month_date'], $b['month_date']);
        });

        $seen = [];
        foreach ($parsedRows as $idx => $row) {
            if (isset($seen[$row['month_date']])) {
                $inlineError = 'Hay meses duplicados en el historial pegado.';
                break;
            }
            $seen[$row['month_date']] = true;

            if ($row['month_date'] > $firstMonthDate) {
                $inlineError = 'No puedes pegar meses posteriores al primer mes actual del préstamo (' . format_date_dmy($firstMonthDate) . ').';
                break;
            }

            if ($row['payment_date'] !== null && $row['payment_date'] < $row['month_date']) {
                $inlineError = 'La fecha de pago no puede ser anterior al inicio del periodo en ' . format_date_dmy($row['month_date']) . '.';
                break;
            }

            if ($idx > 0) {
                $expected = add_months_keep_day($parsedRows[$idx - 1]['month_date'], $termMonths);
                if ($row['month_date'] !== $expected) {
                    $inlineError = 'Los meses deben venir consecutivos. Se esperaba ' . format_date_dmy($expected) . '.';
                    break;
                }
            }
        }
    }

    if ($inlineError === '' && $parsedRows) {
        $lastImportedDate = $parsedRows[count($parsedRows) - 1]['month_date'];
        if ($lastImportedDate !== $firstMonthDate) {
            $expectedCurrentFirst = add_months_keep_day($lastImportedDate, $termMonths);
            if ($expectedCurrentFirst !== $firstMonthDate) {
                $inlineError = 'El último mes importado debe conectar con el primer mes actual (' . format_date_dmy($firstMonthDate) . ').';
            }
        }
    }

    if ($inlineError === '') {
        $pdo->beginTransaction();
        try {
            $lockLoan = $pdo->prepare('SELECT * FROM loans WHERE id = ? FOR UPDATE');
            $lockLoan->execute([$loanId]);
            $lockedLoan = $lockLoan->fetch();
            if (!$lockedLoan) {
                throw new RuntimeException('Préstamo no encontrado.');
            }

            $existingMonths = loan_months_for_update($pdo, $loanId);
            $existingDates = [];
            foreach ($existingMonths as $m) {
                $existingDates[(string)$m['month_date']] = true;
            }

            $rowsToInsert = [];
            $overwriteCurrent = null;
            foreach ($parsedRows as $row) {
                if ($row['month_date'] === $firstMonthDate) {
                    $overwriteCurrent = $row;
                    continue;
                }
                if (isset($existingDates[$row['month_date']])) {
                    throw new RuntimeException('El mes ' . format_date_dmy($row['month_date']) . ' ya existe en el préstamo.');
                }
                $rowsToInsert[] = $row;
            }

            $oldLoanState = [
                'loan' => $lockedLoan,
                'first_month_before' => $firstMonthDate,
                'imported_rows' => count($rowsToInsert),
                'overwrite_current' => $overwriteCurrent,
            ];

            $capital = round((float)$initialCapital, 2);
            $rate = (float)$lockedLoan['interest_rate'];
            $ins = $pdo->prepare('
              INSERT INTO loan_months (loan_id, month_date, capital, interest_rate, interest_amount, total, payment, payment_date)
              VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ');

            foreach ($rowsToInsert as $row) {
                list($interestAmount, $total) = calc_interest($capital, $rate);
                $payment = round((float)$row['payment'], 2);
                $paymentDate = $payment > 0 ? ($row['payment_date'] ?: null) : null;

                $ins->execute([
                    $loanId,
                    $row['month_date'],
                    $capital,
                    $rate,
                    $interestAmount,
                    $total,
                    $payment,
                    $paymentDate,
                ]);

                $capital = round($total - $payment, 2);
                if ($capital < 0) $capital = 0.00;
            }

            if ($overwriteCurrent !== null) {
                $payment = round((float)$overwriteCurrent['payment'], 2);
                $paymentDate = $payment > 0 ? ($overwriteCurrent['payment_date'] ?: null) : null;
                $pdo->prepare('UPDATE loan_months SET payment = ?, payment_date = ? WHERE id = ?')->execute([
                    $payment,
                    $paymentDate,
                    (int)$firstMonth['id'],
                ]);
            }

            $newStartDate = $rowsToInsert ? $rowsToInsert[0]['month_date'] : $firstMonthDate;
            if ($newStartDate !== (string)$lockedLoan['start_date']) {
                $pdo->prepare('UPDATE loans SET start_date = ? WHERE id = ?')->execute([$newStartDate, $loanId]);
            }

            recalc_from_date($pdo, $loanId, $newStartDate);

            audit_log($pdo, 'update', 'loan', $loanId, $oldLoanState, [
                'history_imported' => true,
                'new_start_date' => $newStartDate,
                'rows' => $parsedRows,
                'initial_capital' => $initialCapital,
            ]);

            $pdo->commit();
            $extra = $overwriteCurrent ? ' y el primer mes actual fue actualizado' : '';
            flash_set('success', 'Historial anterior cargado correctamente: ' . count($rowsToInsert) . ' mes(es) agregados' . $extra . '.');
            redirect('history.php?loan_id=' . $loanId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            $inlineError = 'No se pudo cargar el historial: ' . $e->getMessage();
        }
    }
}

require __DIR__ . '/includes/header.php';
?>

<div class="page-head">
  <div>
    <h1 class="page-head__title">Cargar historial anterior</h1>
    <p class="page-head__desc">
      Cliente <strong><?= e($loan['client_name']) ?></strong> · Préstamo #<?= (int)$loan['id'] ?> · Primer mes actual <?= e(format_date_dmy($firstMonthDate)) ?>
      · Plazo <?= $termMonths ?> mes<?= $termMonths > 1 ? 'es' : '' ?>
    </p>
  </div>
  <div class="page-head__side">
    <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$loanId ?>">Volver</a>
  </div>
</div>

<div class="grid">
  <div class="col-6">
    <div class="card">
      <div class="section-title">
        <h2>Pegar historial viejo</h2>
        <span class="section-note">Desde Excel</span>
      </div>

      <?php if ($inlineError): ?>
        <div class="alert alert--warning"><?= e($inlineError) ?></div>
      <?php endif; ?>

      <form method="post">
        <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="loan_id" value="<?= (int)$loanId ?>">

        <div class="row">
          <div>
            <label>Capital inicial real</label>
            <input name="initial_capital" type="number" step="0.01" min="0" value="<?= e($postedCapital) ?>" required>
          </div>
          <div>
            <label>Tasa aplicada</label>
            <input type="text" value="<?= e(number_format((float)$loan['interest_rate'], 2)) ?>%" disabled>
          </div>
        </div>

        <label style="margin-top:12px">Filas del historial</label>
        <textarea name="history_rows" style="min-height:220px;resize:vertical;font-family:monospace;line-height:1.45" placeholder="2026-01-03	50	2026-01-03
2026-02-03	40	2026-02-05
2026-03-03	0

También puedes usar:
03/01/2026;50;03/01/2026" required><?= e($postedRows) ?></textarea>

        <div class="alert" style="margin-top:12px;background:rgba(37,99,235,.08);border-color:rgba(37,99,235,.16);color:#cbd5e1">
          <strong>Formato por fila:</strong> fecha de inicio, abono, fecha de pago opcional.<br>
          Puedes pegar directamente columnas desde Excel o usar espacios, `;`, `,` o `|` como separadores.<br>
          Si incluyes el primer mes actual (por ejemplo abril), ese mes se actualizará en vez de duplicarse.
        </div>

        <div class="actions" style="margin-top:14px">
          <button class="btn btn--ok" type="submit">Cargar historial anterior</button>
          <a class="btn btn--ghost" href="<?= e(BASE_URL) ?>history.php?loan_id=<?= (int)$loanId ?>">Cancelar</a>
        </div>
      </form>
    </div>
  </div>

  <div class="col-6">
    <div class="card">
      <div class="section-title">
        <h2>Reglas</h2>
      </div>
      <div style="display:flex;flex-direction:column;gap:10px">
        <div class="card" style="margin:0;padding:14px;border-radius:16px">
          Solo importa meses anteriores al primer mes actual del préstamo.
        </div>
        <div class="card" style="margin:0;padding:14px;border-radius:16px">
          Los meses deben venir consecutivos y conectar exactamente con el historial actual.
        </div>
        <div class="card" style="margin:0;padding:14px;border-radius:16px">
          El sistema recalcula el préstamo completo desde el primer mes importado.
        </div>
        <div class="card" style="margin:0;padding:14px;border-radius:16px">
          Si ya registraste abril en el sistema, pega solo enero, febrero y marzo.
        </div>
      </div>
    </div>
  </div>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
