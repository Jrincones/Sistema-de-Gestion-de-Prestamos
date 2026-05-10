<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/auth.php';

/**
 * Registra acciones en audit_logs.
 * $oldData / $newData deben ser arrays (se guardan como JSON) o null.
 */
function audit_log(PDO $pdo, string $action, string $entityType, $entityId = null, $oldData = null, $newData = null): void
{
    try {
        $user = auth_user();
        $userId = $user ? (int)$user['id'] : null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;

        $oldJson = $oldData === null ? null : json_encode($oldData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $newJson = $newData === null ? null : json_encode($newData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $st = $pdo->prepare('
          INSERT INTO audit_logs (user_id, action, entity_type, entity_id, old_data, new_data, ip_address, user_agent)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $st->execute([
            $userId,
            $action,
            $entityType,
            $entityId === null ? null : (string)$entityId,
            $oldJson,
            $newJson,
            $ip,
            $ua ? substr($ua, 0, 255) : null,
        ]);
    } catch (Throwable $e) {
        // No romper la app si falla la auditoría
    }
}

