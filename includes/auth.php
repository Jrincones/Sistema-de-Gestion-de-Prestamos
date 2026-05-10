<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/functions.php';

function auth_start(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function auth_user(): ?array
{
    auth_start();
    return $_SESSION['user'] ?? null;
}

function require_login(): void
{
    if (!auth_user()) {
        redirect('login.php');
    }
}

/**
 * Login seguro:
 * - Soporta contraseña almacenada como hash (password_hash)
 * - Soporta (solo para primer despliegue) contraseña en texto plano,
 *   y la migra a hash automáticamente al primer login exitoso.
 */
function login_attempt(string $username, string $password): bool
{
    auth_start();
    $pdo = db();
    $st = $pdo->prepare('SELECT id, username, password_hash FROM users WHERE username = ? LIMIT 1');
    $st->execute([$username]);
    $row = $st->fetch();
    if (!$row) {
        return false;
    }

    $stored = (string)$row['password_hash'];
    $ok = false;

    if (starts_with($stored, '$2y$') || starts_with($stored, '$argon2')) {
        $ok = password_verify($password, $stored);
    } else {
        // Modo despliegue inicial (texto plano)
        $ok = hash_equals($stored, $password);
        if ($ok) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $upd = $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?');
            $upd->execute([$newHash, (int)$row['id']]);
        }
    }

    if (!$ok) {
        return false;
    }

    $_SESSION['user'] = [
        'id' => (int)$row['id'],
        'username' => (string)$row['username'],
    ];
    session_regenerate_id(true);
    return true;
}

function logout(): void
{
    auth_start();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}
