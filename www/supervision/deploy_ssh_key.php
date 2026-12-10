<?php
require_once '/var/www/common/init.php';
header('Content-Type: application/json; charset=utf-8');
function ssh_json_response(array $data): void
{
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit();
}
if (($_SESSION['loggedin'] ?? false) !== true) {
    ssh_json_response([
        'success' => false,
        'error' => __('msg_unauthorized', 'Non autorisé')
    ]);
}
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    ssh_json_response([
        'success' => false,
        'error' => __('msg_missing_fields_wol', 'Données reçues invalides.')
    ]);
}
check_csrf($input);
$ip = trim((string)($input['ip'] ?? ''));
$remoteUser = trim((string)($input['remote_user'] ?? $input['user'] ?? ''));
$password = (string)($input['password'] ?? '');
if ($ip === '' || $remoteUser === '' || $password === '') {
    ssh_json_response([
        'success' => false,
        'error' => __('ssh_err_missing_fields', 'Erreur : IP, utilisateur distant ou mot de passe manquant.')
    ]);
}
if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
    ssh_json_response([
        'success' => false,
        'error' => __('ssh_err_bad_ip', 'Erreur : adresse IP invalide.')
    ]);
}
if (
    !preg_match('/^[A-Za-z_][A-Za-z0-9._-]{0,31}$/', $remoteUser)
    || $remoteUser === 'neovision'
) {
    ssh_json_response([
        'success' => false,
        'error' => __('ssh_err_bad_user', "Erreur : nom d'utilisateur distant invalide.")
    ]);
}
if (strpbrk($password, "\r\n") !== false) {
    ssh_json_response([
        'success' => false,
        'error' => __('ssh_err_missing_fields', 'Le mot de passe ne peut pas contenir de retour à la ligne.')
    ]);
}
$pubKeyPath = '/var/lib/neovision/.ssh/id_ed25519.pub';
if (!is_readable($pubKeyPath)) {
    ssh_json_response([
        'success' => false,
        'error' => "Clé publique locale illisible : {$pubKeyPath}"
    ]);
}
$command = [
    '/usr/bin/sudo',
    '-n',
    '-H',
    '-u',
    'neovision',
    '/usr/local/sbin/neovision-ssh'
];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['pipe', 'w'],
    2 => ['pipe', 'w']
];
$process = proc_open($command, $descriptors, $pipes);
if (!is_resource($process)) {
    ssh_json_response([
        'success' => false,
        'error' => __('ssh_err_proc', 'Erreur : impossible de lancer la commande SSH.')
    ]);
}
fwrite($pipes[0], "ssh-copy\n{$ip}\n{$remoteUser}\n{$password}\n");
fclose($pipes[0]);
$stdout = stream_get_contents($pipes[1]);
fclose($pipes[1]);
$stderr = stream_get_contents($pipes[2]);
fclose($pipes[2]);
$exitCode = proc_close($process);
$output = trim($stdout . ($stderr !== '' ? "\n" . $stderr : ''));
if ($exitCode === 0) {
    ssh_json_response([
        'success' => true,
        'message' => __('ssh_installed_success_short', 'Clé déployée avec succès !'),
        'output' => $output
    ]);
}
ssh_json_response([
    'success' => false,
    'error' => $output !== ''
        ? $output
        : sprintf('Échec du déploiement de la clé (code %d).', $exitCode),
    'output' => $output
]);
