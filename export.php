<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
$pdo = db();
ensure_loans_term_months_column($pdo);

$loanId = (int)($_GET['loan_id'] ?? 0);
$format = strtolower(trim($_GET['format'] ?? 'csv'));
if ($loanId <= 0) {
    http_response_code(400);
    exit('loan_id inválido');
}
if (!in_array($format, ['csv', 'pdf'], true)) {
    http_response_code(400);
    exit('format inválido');
}

$sqlLoan = "
  SELECT l.*, c.name AS client_name
  FROM loans l
  INNER JOIN clients c ON c.id = l.client_id
  WHERE l.id = ?
  LIMIT 1
";
$st = $pdo->prepare($sqlLoan);
$st->execute([$loanId]);
$loan = $st->fetch();
if (!$loan) {
    http_response_code(404);
    exit('Préstamo no encontrado');
}

$stM = $pdo->prepare('SELECT * FROM loan_months WHERE loan_id = ? ORDER BY month_date ASC');
$stM->execute([$loanId]);
$months = $stM->fetchAll();

$safeClient = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $loan['client_name']);
$filenameBase = 'historial_' . $safeClient . '_loan_' . $loanId;

if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filenameBase . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Cliente', 'Prestamo', 'Inicio', 'Vence', 'Capital (USD)', 'Tasa (%)', 'Intereses (USD)', 'Total (USD)', 'Abono (USD)']);
    foreach ($months as $m) {
        $due = due_date_from_start($m['month_date'], (int)($loan['term_months'] ?? 1));
        fputcsv($out, [
            $loan['client_name'],
            $loanId,
            format_date_dmy($m['month_date']),
            format_date_dmy($due),
            number_format((float)$m['capital'], 2, '.', ''),
            number_format((float)$m['interest_rate'], 2, '.', ''),
            number_format((float)$m['interest_amount'], 2, '.', ''),
            number_format((float)$m['total'], 2, '.', ''),
            number_format((float)$m['payment'], 2, '.', ''),
        ]);
    }
    fclose($out);
    exit;
}

// ---------------------- PDF (simple, sin librerías) ----------------------
function pdf_escape(string $s): string
{
    $s = str_replace("\\", "\\\\", $s);
    $s = str_replace("(", "\\(", $s);
    $s = str_replace(")", "\\)", $s);
    // evitar caracteres de control
    $s = preg_replace('/[\x00-\x1F\x7F]/u', '', $s);
    return $s;
}

/**
 * Genera un PDF básico con texto (A4), multi-página.
 * Ideal para cPanel sin dependencias.
 */
function output_simple_pdf(string $title, array $lines, string $filename): void
{
    $pageW = 595;
    $pageH = 842;
    $marginX = 40;
    $startY = 800;
    $fontSize = 10;
    $leading = 14;
    $maxLinesPerPage = (int)floor(($startY - 60) / $leading);
    if ($maxLinesPerPage < 10) $maxLinesPerPage = 10;

    $pages = array_chunk($lines, $maxLinesPerPage);
    if (!$pages) $pages = [[]];

    // Object numbers:
    // 1 Catalog, 2 Pages, 3 Font, luego alternar Page/Content
    $objects = [];

    $objNum = 1;
    $catalogNum = $objNum++;
    $pagesNum = $objNum++;
    $fontNum = $objNum++;

    // Font object
    $objects[$fontNum] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>";

    $pageNums = [];
    $contentNums = [];

    foreach ($pages as $pageLines) {
        $pageObjNum = $objNum++;
        $contentObjNum = $objNum++;
        $pageNums[] = $pageObjNum;
        $contentNums[] = $contentObjNum;

        $text = "BT\n/F1 {$fontSize} Tf\n{$leading} TL\n{$marginX} {$startY} Td\n";
        $text .= "(" . pdf_escape($title) . ") Tj\nT*\n";
        $text .= "(" . pdf_escape(str_repeat('-', 95)) . ") Tj\nT*\n";
        foreach ($pageLines as $ln) {
            $text .= "(" . pdf_escape($ln) . ") Tj\nT*\n";
        }
        $text .= "ET\n";

        $stream = $text;
        $objects[$contentObjNum] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";

        $objects[$pageObjNum] = "<< /Type /Page /Parent {$pagesNum} 0 R /MediaBox [0 0 {$pageW} {$pageH}] /Resources << /Font << /F1 {$fontNum} 0 R >> >> /Contents {$contentObjNum} 0 R >>";
    }

    $kids = implode(' ', array_map(fn($n) => "{$n} 0 R", $pageNums));
    $objects[$pagesNum] = "<< /Type /Pages /Kids [ {$kids} ] /Count " . count($pageNums) . " >>";
    $objects[$catalogNum] = "<< /Type /Catalog /Pages {$pagesNum} 0 R >>";

    // Build PDF file
    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    ksort($objects);

    foreach ($objects as $n => $body) {
        $offsets[$n] = strlen($pdf);
        $pdf .= "{$n} 0 obj\n{$body}\nendobj\n";
    }

    $xrefPos = strlen($pdf);
    $maxObj = max(array_keys($objects));
    $pdf .= "xref\n0 " . ($maxObj + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= $maxObj; $i++) {
        $off = $offsets[$i] ?? 0;
        $pdf .= str_pad((string)$off, 10, '0', STR_PAD_LEFT) . " 00000 n \n";
    }
    $pdf .= "trailer\n<< /Size " . ($maxObj + 1) . " /Root {$catalogNum} 0 R >>\n";
    $pdf .= "startxref\n{$xrefPos}\n%%EOF";

    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}

$lines = [];
$lines[] = "Cliente: {$loan['client_name']}  |  Prestamo #{$loanId}  |  Tasa: " . number_format((float)$loan['interest_rate'], 2) . "%";
$lines[] = "Inicio: {$loan['start_date']}";
$lines[] = "";
$lines[] = "INICIO     | VENCE      | CAPITAL      | INTERES     | TOTAL       | ABONO";
$lines[] = str_repeat('-', 82);

foreach ($months as $m) {
    $ini = format_date_dmy($m['month_date']);
    $ven = format_date_dmy(due_date_from_start($m['month_date'], (int)($loan['term_months'] ?? 1)));
    $cap = str_pad(number_format((float)$m['capital'], 2, '.', ''), 11, ' ', STR_PAD_LEFT);
    $int = str_pad(number_format((float)$m['interest_amount'], 2, '.', ''), 10, ' ', STR_PAD_LEFT);
    $tot = str_pad(number_format((float)$m['total'], 2, '.', ''), 10, ' ', STR_PAD_LEFT);
    $pay = str_pad(number_format((float)$m['payment'], 2, '.', ''), 10, ' ', STR_PAD_LEFT);
    $lines[] = "{$ini} | {$ven} | {$cap} | {$int} | {$tot} | {$pay}";
}

output_simple_pdf('Historial mensual (USD)', $lines, $filenameBase . '.pdf');
