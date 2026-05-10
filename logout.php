<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

logout();
flash_set('success', 'Sesión cerrada.');
redirect('login.php');

