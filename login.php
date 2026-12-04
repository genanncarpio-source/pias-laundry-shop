<?php
require_once __DIR__ . '/includes/auth.php';

if (current_user()) {
    redirect('dashboard.php');
}

$error = '';
$errorField = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf'] ?? null)) {
        $error = 'This form has expired. Refresh the page and try again.';
    } else {
        $username = (string)($_POST['username'] ?? '');
        $password = (string)($_POST['password'] ?? '');

        if (preg_match('/\\s/u', $username)) {
            $error = 'Spaces are not allowed in the username.';
            $errorField = 'username';
        } elseif (preg_match('/\\s/u', $password)) {
            $error = 'Spaces are not allowed in the password.';
            $errorField = 'password';
        }

        $user = null;
        if ($error === '') {
            $stmt = db()->prepare("SELECT * FROM users WHERE username = ?");
            $stmt->execute([$username]);
            $user = $stmt->fetch();
        }

        if ($error !== '') {
            // Keep the validation error beside the field that needs attention.
        } elseif ($user && password_verify($password, $user['password'])) {
            if (!$user['is_active']) {
                $error = 'This account has been deactivated. Please contact the administrator.';
            } else {
                session_regenerate_id(true);
                unset($_SESSION['customer_id']);
                $_SESSION['user_id'] = $user['id'];
                redirect('dashboard.php');
            }
        } else {
            $error = 'Invalid username or password.';
            $errorField = 'password';
        }
    }
}

$shopName = get_setting('shop_name', "Pia's Laundry Shop");
$loginScript = basename($_SERVER['SCRIPT_NAME'] ?? 'login.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login · <?= e($shopName) ?></title>
<link rel="stylesheet" href="assets/css/style.css?v=8">
<meta name="theme-color" content="#f5e8ff">
<style>
.login-page .login-wrap{position:relative;isolation:isolate;overflow:hidden;min-height:100vh;padding:30px 18px;background:#f5e8ff url('assets/img/login-lavender.svg') center/cover no-repeat}
.login-page .login-card{background:rgba(255,250,255,.94);border:1px solid #dfc5ef;border-top:4px solid #7b31a8;box-shadow:0 22px 65px rgba(61,24,82,.2);backdrop-filter:blur(8px)}
.login-page .login-brand .icon{filter:drop-shadow(0 4px 12px rgba(123,49,168,.22))}
.login-page .login-brand .icon{display:none}
.login-page .login-brand img.shop-logo{display:block;width:76px;height:76px;margin:0 auto 8px;object-fit:contain;border-radius:50%}
.login-page .login-brand h1{color:#321a3d}
.login-page .login-brand p{color:#78617f}
.login-page .login-card label{color:#4b3154}
.login-page .login-card input{background:#fffaff;border-color:#d9c5e2;color:#29182d}
.login-page .login-card input:focus{border-color:#8d48c2;box-shadow:0 0 0 3px rgba(141,72,194,.16)}
.login-page .login-card .btn-primary{background:#58265f;border-color:#58265f;color:#fff}
.login-page .login-card .btn-primary:hover{background:#49204f}
.login-page .login-wrap>p a{color:#704478}
.login-page .field-error{display:block;min-height:18px;margin:4px 0 8px;color:#a43e4a;font-size:12px;font-weight:700}
.login-page .password-field input{padding-right:52px}
.login-page .toggle-password{top:1px;right:1px;width:42px;height:42px;padding:10px;transform:none;display:grid;place-items:center;font-size:0;color:#704478}
.login-page .toggle-password svg{width:20px;height:20px;fill:none;stroke:currentColor;stroke-width:1.8;stroke-linecap:round;stroke-linejoin:round}
@media(max-width:560px){.login-page .login-wrap{padding:20px 16px;background-position:center}}
</style>
</head>
<body class="login-page">
<div class="login-wrap">
  <div class="login-card">
    <div class="login-brand">
      <div class="icon">🧺</div>
      <img class="shop-logo" src="assets/img/pias-laundry-shop-logo.png?v=1" alt="Pia's Laundry Shop logo">
      <h1><?= e($shopName) ?></h1>
      <p>Laundry Management System</p>
    </div>

    <?php if ($error && !$errorField): ?><div class="login-err" role="alert"><?= e($error) ?></div><?php endif; ?>

    <form method="post" action="<?= e($loginScript) ?>" autocomplete="off">
      <?= csrf_field() ?>
      <label for="username">Username</label>
      <input type="text" id="username" name="username" required autofocus
             value="<?= e($_POST['username'] ?? '') ?>" aria-describedby="username-error">
      <span class="field-error" id="username-error"><?= $errorField === 'username' ? e($error) : '' ?></span>

      <label for="password">Password</label>
      <div class="password-field">
        <input type="password" id="password" name="password" required aria-describedby="password-error">
        <button type="button" class="toggle-password" id="togglePassword"
                aria-label="Show password" title="Show password"><svg viewBox="0 0 24 24" aria-hidden="true"><path class="eye-open" d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle class="eye-open" cx="12" cy="12" r="3"/><path class="eye-closed" d="m3 3 18 18M10.6 5.1A10.8 10.8 0 0 1 12 5c6.4 0 10 7 10 7a17 17 0 0 1-3.1 3.9M6.2 6.2C3.5 8 2 12 2 12s3.6 7 10 7c1.1 0 2.2-.2 3.1-.6"/><path class="eye-closed" d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/></svg></button>
      </div>
      <span class="field-error" id="password-error"><?= $errorField === 'password' ? e($error) : '' ?></span>

      <div class="form-actions">
        <button type="submit" class="btn btn-primary btn-block">Sign In</button>
      </div>
    </form>
    <p style="text-align:center;margin:16px 0 0"><a href="staff_forgot_password.php" style="color:#704478">Forgot password?</a></p>

  </div>
</div>

<script>
(function () {
  var field = document.getElementById('password');
  var toggle = document.getElementById('togglePassword');
  document.querySelectorAll('#username, #password').forEach(function (input) {
    input.addEventListener('beforeinput', function (event) {
      if (event.data && event.data.split('').some(function (character) { return character.trim() === ''; })) event.preventDefault();
    });
    input.addEventListener('paste', function (event) {
      var pasted = (event.clipboardData || window.clipboardData).getData('text');
      if (pasted.split('').some(function (character) { return character.trim() === ''; })) event.preventDefault();
    });
  });
  if (field && toggle) {
    toggle.addEventListener('click', function () {
      var show = field.type === 'password';
      field.type = show ? 'text' : 'password';
      toggle.querySelectorAll('.eye-open').forEach(function (part) { part.style.display = show ? 'inline' : 'none'; });
      toggle.querySelectorAll('.eye-closed').forEach(function (part) { part.style.display = show ? 'none' : ''; });
      toggle.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
      toggle.setAttribute('title', show ? 'Hide password' : 'Show password');
      field.focus();
    });
  }
  if (toggle) toggle.querySelectorAll('.eye-open').forEach(function (part) { part.style.display = 'none'; });
})();
</script>
</body>
</html>
