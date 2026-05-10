<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');
    header('Expires: 0');
}
$user = auth_user();
$flash = flash_get();
$cssVersion = @filemtime(__DIR__ . '/../assets/style.css') ?: time();
$currentFile = basename(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '');
$sectionMap = [
    'dashboard.php' => 'dashboard',
    'clients.php' => 'clients',
    'client_edit.php' => 'clients',
    'loan_new.php' => 'clients',
    'history.php' => 'clients',
    'loan_transfer.php' => 'clients',
    'loan_restart.php' => 'clients',
    'loan_history_import.php' => 'clients',
    'month_edit.php' => 'clients',
    'payment.php' => 'clients',
    'fixed_debts.php' => 'fixed_debts',
    'fixed_debt.php' => 'fixed_debts',
    'fixed_debt_edit.php' => 'fixed_debts',
    'share.php' => 'share',
    'share_view.php' => 'share',
    'reports.php' => 'reports',
    'auditoria.php' => 'audit',
    'configuracion.php' => 'config',
];
$currentSection = $sectionMap[$currentFile] ?? '';
$navItems = [
    ['key' => 'dashboard', 'href' => 'dashboard.php', 'label' => 'Dashboard', 'icon' => '<svg viewBox="0 0 20 20" fill="none"><path d="M4 10.5 10 4l6 6.5V16H4v-5.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/></svg>'],
    ['key' => 'clients', 'href' => 'clients.php', 'label' => 'Clientes', 'icon' => '<svg viewBox="0 0 20 20" fill="none"><path d="M6.5 9a2.5 2.5 0 1 0 0-5 2.5 2.5 0 0 0 0 5ZM13.5 10a2 2 0 1 0 0-4 2 2 0 0 0 0 4ZM3.5 15.5c.4-2 2.1-3 4.1-3s3.7 1 4.1 3M11.5 15.5c.25-1.3 1.3-2.2 2.9-2.2 1.05 0 2.1.4 2.6 1.3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
    ['key' => 'fixed_debts', 'href' => 'fixed_debts.php', 'label' => 'Deudas fijas', 'icon' => '<svg viewBox="0 0 20 20" fill="none"><path d="M5 5.5h10M5 10h10M5 14.5h6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><path d="M13.5 13.5 15 15l2-2.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
    ['key' => 'share', 'href' => 'share.php', 'label' => 'Compartir', 'icon' => '<svg viewBox="0 0 20 20" fill="none"><path d="M7 10 13 6M7 10l6 4M5 11.5a2 2 0 1 0 0-4 2 2 0 0 0 0 4ZM15 8a2 2 0 1 0 0-4 2 2 0 0 0 0 4ZM15 18a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
    ['key' => 'reports', 'href' => 'reports.php', 'label' => 'Reportes', 'icon' => '<svg viewBox="0 0 20 20" fill="none"><path d="M4.5 15.5v-11h11v11h-11Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M7.5 12v-3M10 12V8M12.5 12V6.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>'],
    ['key' => 'audit', 'href' => 'auditoria.php', 'label' => 'Auditoría', 'icon' => '<svg viewBox="0 0 20 20" fill="none"><path d="M10 4 15 6v4.5c0 2.8-2 5.3-5 6.5-3-1.2-5-3.7-5-6.5V6l5-2Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M8 10.2 9.4 11.6 12.4 8.6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>'],
    ['key' => 'config', 'href' => 'configuracion.php', 'label' => 'Configuración', 'icon' => '<svg viewBox="0 0 20 20" fill="none"><path d="M10 5.5a4.5 4.5 0 1 0 0 9 4.5 4.5 0 0 0 0-9Z" stroke="currentColor" stroke-width="1.7"/><path d="M10 2.8v1.4M10 15.8v1.4M4.2 5.1l1 1M14.8 15.7l1 1M2.8 10h1.4M15.8 10h1.4M4.2 14.9l1-1M14.8 4.3l1-1" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>'],
];
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e(APP_NAME) ?></title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?= e(BASE_URL) ?>assets/style.css?v=<?= (int)$cssVersion ?>">
</head>
<body>
  <header class="topbar">
    <div class="container topbar__inner">
      <div class="brand">
        <a href="<?= e(BASE_URL) ?>dashboard.php"><?= e(APP_NAME) ?></a>
      </div>
      <?php if ($user): ?>
        <button class="nav-toggle" type="button" aria-label="Menú" aria-expanded="false" aria-controls="topnav">
          <span class="nav-toggle__dots" aria-hidden="true"></span>
        </button>
        <nav id="topnav" class="nav" aria-label="Principal">
          <div class="nav__mobile-head">
            <div class="nav__mobile-title">Menú</div>
            <div class="nav__mobile-subtitle">Accesos rápidos del sistema</div>
          </div>
          <div class="nav__group">
            <?php foreach ($navItems as $item): ?>
              <?php $isActive = $currentSection === $item['key']; ?>
              <a class="<?= $isActive ? 'is-active' : '' ?>" href="<?= e(BASE_URL) . e($item['href']) ?>" <?= $isActive ? 'aria-current="page"' : '' ?>>
                <span class="nav__icon" aria-hidden="true"><?= $item['icon'] ?></span>
                <span><?= e($item['label']) ?></span>
              </a>
            <?php endforeach; ?>
          </div>
          <div class="nav__footer">
            <a class="danger" href="<?= e(BASE_URL) ?>logout.php">
              <span class="nav__icon" aria-hidden="true">
                <svg viewBox="0 0 20 20" fill="none"><path d="M8 4.5H5.8A1.8 1.8 0 0 0 4 6.3v7.4c0 1 .8 1.8 1.8 1.8H8M11.5 13.5 15 10l-3.5-3.5M15 10H8" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
              </span>
              <span>Salir</span>
            </a>
          </div>
        </nav>
        <button class="nav-backdrop" type="button" aria-label="Cerrar menú"></button>
        <script>
          (function () {
            const btn = document.querySelector('.nav-toggle');
            const nav = document.getElementById('topnav');
            const backdrop = document.querySelector('.nav-backdrop');
            if (!btn || !nav) return;

            function setOpen(open) {
              nav.classList.toggle('nav--open', open);
              document.body.classList.toggle('nav-open', open);
              btn.setAttribute('aria-expanded', open ? 'true' : 'false');
            }

            btn.addEventListener('click', function () {
              const open = !nav.classList.contains('nav--open');
              setOpen(open);
            });
            nav.addEventListener('click', function (e) {
              if (e.target && e.target.tagName === 'A' && window.matchMedia('(max-width: 768px)').matches) {
                setOpen(false);
              }
            });
            if (backdrop) {
              backdrop.addEventListener('click', function () {
                setOpen(false);
              });
            }
            window.addEventListener('resize', function () {
              if (!window.matchMedia('(max-width: 768px)').matches) {
                setOpen(false);
              }
            });
          })();
        </script>
      <?php endif; ?>
    </div>
  </header>

  <main class="container">
    <?php if ($flash): ?>
      <div class="alert alert--<?= e($flash['type']) ?>"><?= e($flash['message']) ?></div>
    <?php endif; ?>
