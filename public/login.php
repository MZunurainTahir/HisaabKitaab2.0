<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/Ledger.php';

security_headers();
header('Cache-Control: no-store');
start_secure_session();

if (current_trip_id() !== null) {
    header('Location: index.php');
    exit;
}

$error = '';
$notice = '';
$mode = (($_POST['mode'] ?? $_GET['mode'] ?? 'login') === 'register') ? 'register' : 'login';
$username = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');

    if (!csrf_valid($_POST['csrf'] ?? null)) {
        http_response_code(403);
        $error = 'Security token missing or expired. Please try again.';
    } elseif (!preg_match('/^[A-Za-z0-9_.-]{3,24}$/', $username)) {
        http_response_code(422);
        $error = 'Username must be 3-24 characters: letters, digits, dot, dash or underscore.';
    } elseif ($mode === 'register') {
        if (strlen($password) < 8 || strlen($password) > 72) {
            http_response_code(422);
            $error = 'Password must be between 8 and 72 characters.';
        } else {
            try {
                $uid = Ledger::createAccount($username, $password);
                session_regenerate_id(true);               // new session id after privilege change
                $_SESSION['uid'] = $uid;
                unset($_SESSION['csrf']);
                header('Location: index.php');
                exit;
            } catch (PDOException $ex) {
                http_response_code(409);
                $error = 'That username is already taken.';
            }
        }
    } else {
        $st = db()->prepare('SELECT id, password_hash FROM users WHERE username = :u');
        $st->execute([':u' => $username]);
        $row = $st->fetch();
        // Always run password_verify so a missing user takes the same time as a wrong password.
        $hash = $row['password_hash'] ?? '$2y$10$usesomesillystringforsalt.invalidinvalidinvalidinvali';
        if ($row && password_verify($password, $hash)) {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int) $row['id'];
            unset($_SESSION['csrf']);
            header('Location: index.php');
            exit;
        }
        http_response_code(401);
        $error = 'Incorrect username or password.';
    }
}
if (($_GET['msg'] ?? '') === 'loggedout') {
    $notice = 'You have been signed out.';
}
$token = csrf_token();
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $mode === 'register' ? 'Create account' : 'Sign in' ?> – HisaabKitab</title>
<link rel="icon" href="icon.svg" type="image/svg+xml">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="css/styles.css">
<link rel="stylesheet" href="css/auth.css">
</head>
<body class="auth-body">
<main class="auth-card" id="main">
  <div class="auth-brand">
    <span class="flag-icon" aria-hidden="true">🇵🇰</span>
    <div>
      <h1 class="brand-title">HisaabKitab</h1>
      <p class="brand-sub">Group Expense Tracker · CS-344 Assignment 2</p>
    </div>
  </div>

  <h2 class="auth-title"><?= $mode === 'register' ? 'Create your account' : 'Sign in to your ledger' ?></h2>
  <p class="auth-sub">Your trip, members and expenses are private to your account and stored on the server.</p>

  <?php if ($error): ?><p class="form-alert auth-alert" role="alert"><?= e($error) ?></p><?php endif; ?>
  <?php if ($notice): ?><p class="auth-notice" role="status"><?= e($notice) ?></p><?php endif; ?>

  <form method="post" action="login.php" class="auth-form" novalidate>
    <input type="hidden" name="csrf" value="<?= e($token) ?>">
    <input type="hidden" name="mode" value="<?= e($mode) ?>">
    <div class="form-group">
      <label for="username">Username</label>
      <input id="username" name="username" type="text" required minlength="3" maxlength="24" autocomplete="username" value="<?= e($username) ?>">
    </div>
    <div class="form-group">
      <label for="password">Password</label>
      <input id="password" name="password" type="password" required minlength="<?= $mode === 'register' ? 8 : 1 ?>" maxlength="72"
             autocomplete="<?= $mode === 'register' ? 'new-password' : 'current-password' ?>">
      <?php if ($mode === 'register'): ?><span class="field-hint">At least 8 characters.</span><?php endif; ?>
    </div>
    <button type="submit" class="btn btn-primary auth-submit"><?= $mode === 'register' ? 'Create account' : 'Sign in' ?></button>
  </form>

  <p class="auth-switch">
    <?php if ($mode === 'register'): ?>
      Already have an account? <a href="login.php">Sign in</a>
    <?php else: ?>
      New here? <a href="login.php?mode=register">Create an account</a>
    <?php endif; ?>
  </p>
</main>
</body>
</html>
