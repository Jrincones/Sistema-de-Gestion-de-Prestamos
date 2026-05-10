<?php

function e($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function starts_with(string $haystack, string $needle): bool
{
    if ($needle === '') return true;
    return substr($haystack, 0, strlen($needle)) === $needle;
}

function redirect(string $path): void
{
    header('Location: ' . BASE_URL . ltrim($path, '/'));
    exit;
}

function format_usd($amount): string
{
    return '$' . number_format((float)$amount, 2, '.', ',');
}

function format_date_dmy(?string $dateYmd): string
{
    if (!$dateYmd) return '';
    $dt = new DateTime($dateYmd);
    return $dt->format('d/m/Y');
}

/**
 * Suma 1 mes preservando el día. Si el mes destino no tiene ese día,
 * ajusta al último día del mes destino.
 *
 * Ejemplo: 28/04 -> 28/05 (OK)
 *          31/01 -> 28/02 (o 29 si bisiesto)
 */
function add_months_keep_day(string $dateYmd, int $months = 1): string
{
    $dt = new DateTime($dateYmd);
    $day = (int)$dt->format('d');
    if ($months < 1) $months = 1;

    $dt->modify('first day of +' . $months . ' month');
    $daysInTarget = (int)$dt->format('t');
    $dt->setDate((int)$dt->format('Y'), (int)$dt->format('m'), min($day, $daysInTarget));

    return $dt->format('Y-m-d');
}

function add_one_month_keep_day(string $dateYmd): string
{
    return add_months_keep_day($dateYmd, 1);
}

function due_date_from_start(string $startDateYmd, int $termMonths = 1): string
{
    return add_months_keep_day($startDateYmd, $termMonths);
}

function ensure_loans_term_months_column(PDO $pdo): void
{
    static $done = false;
    if ($done) return;

    $st = $pdo->query("SHOW COLUMNS FROM loans LIKE 'term_months'");
    $exists = $st ? $st->fetch() : false;
    if (!$exists) {
        $pdo->exec("ALTER TABLE loans ADD COLUMN term_months TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER start_date");
    }
    $done = true;
}

/**
 * Días restantes hasta una fecha (due_date - hoy).
 * Negativo => vencido.
 */
function days_until(string $dateYmd): int
{
    $today = new DateTime('today');
    $target = new DateTime($dateYmd);
    $diff = $today->diff($target);
    return (int)$diff->format('%r%a');
}

function calc_interest(float $capital, float $ratePercent): array
{
    $interest = round($capital * ($ratePercent / 100), 2);
    $total = round($capital + $interest, 2);
    return [$interest, $total];
}

function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['_csrf'];
}

function csrf_validate(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $token = $_POST['_csrf'] ?? '';
    if (!$token || empty($_SESSION['_csrf']) || !hash_equals($_SESSION['_csrf'], $token)) {
        http_response_code(400);
        exit('CSRF token inválido.');
    }
}

function flash_set(string $type, string $message): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $_SESSION['_flash'] = ['type' => $type, 'message' => $message];
}

function flash_get(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (empty($_SESSION['_flash'])) {
        return null;
    }
    $f = $_SESSION['_flash'];
    unset($_SESSION['_flash']);
    return $f;
}
