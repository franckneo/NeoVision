<?php
date_default_timezone_set('Europe/Brussels');
$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params(['lifetime' => 28800, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $secure]);
    session_start();
}
$isDark = ($_COOKIE['darkMode'] ?? '') === 'enabled';
$allowedLang = ['fr', 'en', 'it', 'es', 'de', 'nl', 'pt'];
$defaultLang = 'fr';
if (isset($_GET['lang']) && in_array((string)$_GET['lang'], $allowedLang, true)) {
    $_SESSION['lang'] = (string)$_GET['lang'];
    setcookie('lang', $_SESSION['lang'], time() + 2592000, '/', '.cerp.be', $secure, true);
}
if (empty($_SESSION['lang']) && !empty($_COOKIE['lang']) && in_array((string)$_COOKIE['lang'], $allowedLang, true)) {
    $_SESSION['lang'] = (string)$_COOKIE['lang'];
}
$currentLang = $_SESSION['lang'] ?? $defaultLang;
$LANG = [];
$langFile = "/var/www/common/lang/{$currentLang}.json";
if (file_exists($langFile)) { $decoded = json_decode(file_get_contents($langFile), true); if (is_array($decoded)) $LANG = $decoded; }
function __($key, $default = '') { global $LANG; return $LANG[$key] ?? ($default !== '' ? $default : $key); }
if (empty($_SESSION['csrf_token'])) { $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); }
function check_csrf($input = [], $json = true) {
    $hdr = function_exists('getallheaders') ? getallheaders() : [];
    $token = $_POST['csrf_token'] ?? $input['csrf_token'] ?? $hdr['X-CSRF-Token'] ?? $hdr['x-csrf-token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (empty($_SESSION['csrf_token']) || !is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        if (!$json) { exit('Invalid CSRF token'); }
        exit(json_encode(['success' => false, 'error' => 'Invalid CSRF token']));
    }
}
