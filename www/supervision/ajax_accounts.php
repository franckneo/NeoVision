<?php
require_once '/var/www/common/init.php';
header('Content-Type: application/json; charset=utf-8');
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    echo json_encode(['success' => false, 'error' => 'Non autorisé']);
    exit();
}
$accountsFile = '/opt/supervision/data/accounts.json';
$secretKeyFile = '/opt/supervision/secret.key';
$input = json_decode(file_get_contents('php://input'), true);
check_csrf($input);
$action = $input['action'] ?? '';
function encryptFernetPwd(string $plain, string $secretKeyFile): array {
    $pyBin = file_exists('/opt/supervision/venv/bin/python') ? '/opt/supervision/venv/bin/python' : 'python3';
    $pyScript = "import sys\nfrom cryptography.fernet import Fernet\nkey = open('{$secretKeyFile}', 'rb').read().strip()\nprint(Fernet(key).encrypt(sys.stdin.read().encode()).decode())";
    $proc = proc_open([$pyBin, '-c', $pyScript], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return [false, 'Impossible de lancer Python'];
    fwrite($pipes[0], $plain); fclose($pipes[0]);
    $encOut = trim(stream_get_contents($pipes[1])); $errOut = trim(stream_get_contents($pipes[2]));
    fclose($pipes[1]); fclose($pipes[2]);
    return (proc_close($proc) === 0 && $encOut !== '') ? [true, $encOut] : [false, $errOut];
}
if ($action === 'encrypt_pwd') {
    $pwd = (string)($input['password'] ?? '');
    if ($pwd === '') { echo json_encode(['success' => false, 'error' => 'Mot de passe vide']); exit(); }
    [$ok, $res] = encryptFernetPwd($pwd, $secretKeyFile);
    echo json_encode($ok ? ['success' => true, 'enc_password' => $res] : ['success' => false, 'error' => "Erreur lors du chiffrement : " . $res]);
    exit();
}
if ($action === 'save_all') {
    $companyName = trim($input['company_name'] ?? '');
    $sshAccounts = $input['ssh_accounts'] ?? [];
    $winrmAccounts = $input['winrm_accounts'] ?? [];
    $cleanSsh = [];
    foreach ($sshAccounts as $ssh) {
        $name = trim($ssh['name'] ?? '');
        $user = trim($ssh['user'] ?? '');
        if ($user !== '') $cleanSsh[] = ['id' => $ssh['id'] ?? ('ssh_' . uniqid()), 'name' => $name ?: $user, 'user' => $user];
    }
    $cleanWinrm = [];
    foreach ($winrmAccounts as $w) {
        $name = trim($w['name'] ?? '');
        $domain = trim($w['domain'] ?? '');
        $user = trim($w['user'] ?? '');
        $newPwd = $w['new_password'] ?? '';
        $encPwd = $w['enc_password'] ?? '';
        if ($user === '') continue;
        if (!empty($newPwd)) {
            [$ok, $res] = encryptFernetPwd($newPwd, $secretKeyFile);
            if (!$ok) { echo json_encode(['success' => false, 'error' => "Erreur lors du chiffrement : " . $res]); exit(); }
            $encPwd = $res;
        }
        $cleanWinrm[] = [
            'id' => $w['id'] ?? ('win_' . uniqid()),
            'name' => $name ?: ($domain ? "$domain\\$user" : $user),
            'domain' => $domain,
            'user' => $user,
            'enc_password' => $encPwd
        ];
    }
    $dataToSave = [
        'company_name' => $companyName,
        'ssh_accounts' => $cleanSsh,
        'winrm_accounts' => $cleanWinrm
    ];
    if (file_put_contents($accountsFile, json_encode($dataToSave, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) !== false) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Impossible d\'écrire dans accounts.json']);
    }
    exit();
}
echo json_encode(['success' => false, 'error' => 'Action inconnue']);
