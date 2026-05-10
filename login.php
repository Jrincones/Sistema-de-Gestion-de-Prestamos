<?php
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/functions.php';

// Si no está instalado, ir al instalador
if (!file_exists(__DIR__ . '/config/installed.lock')) {
    redirect('install.php');
}

if (auth_user()) {
    redirect('dashboard.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_validate();
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if ($username === '' || $password === '') {
        flash_set('error', 'Ingrese usuario y contraseña.');
    } else {
        if (login_attempt($username, $password)) {
            flash_set('success', 'Bienvenido/a.');
            redirect('dashboard.php');
        }
        flash_set('error', 'Credenciales inválidas.');
    }
}

require __DIR__ . '/includes/header.php';
?>

<div class="card" style="max-width:520px;margin:30px auto;">
  <h1>Iniciar sesión</h1>

  <form method="post" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(csrf_token()) ?>">
    <label>Usuario</label>
    <input name="username" value="<?= e($_POST['username'] ?? '') ?>" required>

    <label>Contraseña</label>
    <input name="password" type="password" required>

    <div style="margin-top:14px">
      <button class="btn btn--ok" type="submit">Entrar</button>
    </div>
  </form>
</div>

<?php require __DIR__ . '/includes/footer.php'; ?>
