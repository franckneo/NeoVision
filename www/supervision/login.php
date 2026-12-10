<?php
require_once '/var/www/common/init.php';
require_once '/var/www/common/login_handler.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit(); }
check_csrf();
$username = trim($_POST['username'] ?? '');
$password = $_POST['password'] ?? '';
$failKey = 'login_fail_' . md5(strtolower($username));
if ((int)($_SESSION[$failKey] ?? 0) >= 5) { sleep(2); }
if (ldapLogin($username, $password)) {
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    $_SESSION['loggedin'] = true;
    $_SESSION['username'] = $username;
    header('Location: dashboard.php');
    exit();
}
$_SESSION[$failKey] = (int)($_SESSION[$failKey] ?? 0) + 1;
$errorMsg = __('login_invalid_credentials', "Nom d'utilisateur ou mot de passe incorrect.");
header('Location: index.php?error=' . urlencode($errorMsg));
exit();
