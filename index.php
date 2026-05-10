<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/config.php';

// Instalación automática (si no existe el lock)
if (!file_exists(__DIR__ . '/config/installed.lock')) {
    header('Location: ' . BASE_URL . 'install.php');
    exit;
}

if (auth_user()) {
    header('Location: ' . BASE_URL . 'dashboard.php');
    exit;
}
header('Location: ' . BASE_URL . 'login.php');
exit;
