<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/config/db.php';

require_login();
csrf_validate();

$pdo = db();
$logId = (int)($_POST['log_id'] ?? 0);
$entity = trim((string)($_POST['entity'] ?? ''));
$action = trim((string)($_POST['action'] ?? ''));
$q = trim((string)($_POST['q'] ?? ''));

$query = [];
if ($entity !== '') $query['entity'] = $entity;
if ($action !== '') $query['action'] = $action;
if ($q !== '') $query['q'] = $q;
$redirectUrl = 'auditoria.php' . ($query ? ('?' . http_build_query($query)) : '');

if ($logId <= 0) {
    flash_set('error', 'Registro inválido.');
    redirect($redirectUrl);
}

$st = $pdo->prepare('SELECT id FROM audit_logs WHERE id = ? LIMIT 1');
$st->execute([$logId]);
if (!$st->fetch()) {
    flash_set('error', 'Registro no encontrado.');
    redirect($redirectUrl);
}

try {
    $pdo->prepare('DELETE FROM audit_logs WHERE id = ?')->execute([$logId]);
    flash_set('success', 'Registro de auditoría eliminado.');
} catch (Throwable $e) {
    flash_set('error', 'No se pudo eliminar el registro: ' . $e->getMessage());
}

redirect($redirectUrl);

