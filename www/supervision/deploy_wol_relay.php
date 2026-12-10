<?php
require_once '/var/www/common/init.php';
header('Content-Type: application/json; charset=utf-8');

function wol_json_response(array $data): void
{
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}

function wol_string(array $input, string $key): ?string
{
    if (!array_key_exists($key, $input)) {
        return '';
    }
    return is_string($input[$key]) ? $input[$key] : null;
}

function wol_save_relay(string $path, array $relay): ?string
{
    $lock = @fopen($path . '.lock', 'c');
    if ($lock === false) {
        return 'Impossible d’ouvrir le verrou du fichier des relais.';
    }
    if (!flock($lock, LOCK_EX)) {
        fclose($lock);
        return 'Impossible de verrouiller le fichier des relais.';
    }

    $tmp = null;

    try {
        $data = ['relays' => []];

        if (file_exists($path)) {
            $contents = @file_get_contents($path);
            if ($contents === false) {
                return 'Impossible de lire wol_relays.json.';
            }

            $decoded = json_decode($contents, true);
            if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                return 'Le contenu de wol_relays.json est invalide.';
            }
            if (!isset($decoded['relays']) || !is_array($decoded['relays'])) {
                return 'Le champ relays de wol_relays.json est invalide.';
            }
            $data = $decoded;
        }

        $relays = [];
        foreach ($data['relays'] as $oldRelay) {
            if (!is_array($oldRelay) || ($oldRelay['alias'] ?? '') !== $relay['alias']) {
                $relays[] = $oldRelay;
            }
        }
        $relays[] = $relay;
        $data['relays'] = array_values($relays);

        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            return 'Impossible d’encoder wol_relays.json.';
        }

        $mode = file_exists($path) ? (fileperms($path) & 0777) : 0640;
        $tmp = @tempnam(dirname($path), '.wol-relays-');
        if ($tmp === false) {
            $tmp = null;
            return 'Impossible de créer un fichier temporaire pour wol_relays.json.';
        }
        if (!@chmod($tmp, $mode)) {
            return 'Impossible de définir les permissions du fichier temporaire.';
        }

        $contents = $json . "\n";
        $written = @file_put_contents($tmp, $contents, LOCK_EX);
        if ($written === false || $written !== strlen($contents)) {
            return 'Écriture incomplète de wol_relays.json.';
        }
        if (!@rename($tmp, $path)) {
            return 'Impossible de remplacer wol_relays.json.';
        }

        $tmp = null;
        return null;
    } catch (Throwable $e) {
        return 'Erreur pendant l’enregistrement du relais : ' . $e->getMessage();
    } finally {
        if ($tmp !== null && file_exists($tmp)) {
            @unlink($tmp);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

if (($_SESSION['loggedin'] ?? false) !== true) {
    wol_json_response([
        'success' => false,
        'error' => __('msg_unauthorized', 'Non autorisé')
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    wol_json_response(['success' => false, 'error' => 'Méthode non autorisée.']);
}

$raw = file_get_contents('php://input');
$input = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($input)) {
    wol_json_response(['success' => false, 'error' => 'Données JSON invalides.']);
}

check_csrf($input);

$name = wol_string($input, 'name');
$ip = wol_string($input, 'ip');
$subnetsText = wol_string($input, 'subnets');
$remoteUser = wol_string($input, 'remote_user');

if ($name === null || $ip === null || $subnetsText === null || $remoteUser === null) {
    wol_json_response(['success' => false, 'error' => 'Les champs doivent être du texte.']);
}

$name = trim($name);
$ip = trim($ip);
$subnetsText = trim($subnetsText);
$remoteUser = trim($remoteUser);

if ($ip === '' || $remoteUser === '') {
    wol_json_response([
        'success' => false,
        'error' => __('msg_missing_fields_wol', 'Champs obligatoires manquants (IP, utilisateur)')
    ]);
}

if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
    wol_json_response(['success' => false, 'error' => 'Adresse IPv4 invalide.']);
}

if (!preg_match('/^[A-Za-z_][A-Za-z0-9._-]{0,31}$/', $remoteUser)) {
    wol_json_response(['success' => false, 'error' => 'Nom d’utilisateur distant invalide.']);
}

$subnets = [];
foreach (explode(',', $subnetsText) as $cidr) {
    $cidr = trim($cidr);
    if ($cidr === '') {
        continue;
    }

    $parts = explode('/', $cidr);
    if (
        count($parts) !== 2 ||
        filter_var($parts[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ||
        !ctype_digit($parts[1]) ||
        (int)$parts[1] > 32
    ) {
        wol_json_response([
            'success' => false,
            'error' => 'Sous-réseau IPv4 invalide : ' . $cidr
        ]);
    }

    $subnets[] = $cidr;
}

$subnets = array_values(array_unique($subnets));
if (!$subnets) {
    wol_json_response(['success' => false, 'error' => 'Aucun sous-réseau valide fourni.']);
}

$aliasBase = strtolower($name !== '' ? $name : $ip);
$aliasBase = preg_replace('/[^a-z0-9_-]/', '', $aliasBase);
if ($aliasBase === '') {
    wol_json_response(['success' => false, 'error' => 'Impossible de créer l’alias du relais.']);
}

$alias = 'relai_' . substr($aliasBase, 0, 48);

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
    wol_json_response(['success' => false, 'error' => 'Impossible de lancer le test SSH.']);
}

$helperInput = "ssh-test\n{$remoteUser}\n{$ip}\necho OK\n";
$bytes = fwrite($pipes[0], $helperInput);
fclose($pipes[0]);

$stdout = stream_get_contents($pipes[1]);
fclose($pipes[1]);

$stderr = stream_get_contents($pipes[2]);
fclose($pipes[2]);

$exitCode = proc_close($process);
$output = trim($stdout . ($stderr !== '' ? "\n" . $stderr : ''));

if ($bytes === false || $bytes !== strlen($helperInput) || $exitCode !== 0 || trim($stdout) !== 'OK') {
    wol_json_response([
        'success' => false,
        'error' => $output !== '' ? $output : 'Échec du test de connexion SSH par clé.',
        'output' => $output
    ]);
}

$saveError = wol_save_relay(
    '/opt/supervision/data/wol_relays.json',
    [
        'name' => $name,
        'alias' => $alias,
        'ip' => $ip,
        'subnets' => $subnets,
        'remote_user' => $remoteUser
    ]
);

if ($saveError !== null) {
    wol_json_response([
        'success' => false,
        'error' => $saveError,
        'output' => $output
    ]);
}

wol_json_response([
    'success' => true,
    'message' => "Connexion SSH vérifiée et relais enregistré sous l’alias {$alias}.",
    'output' => $output
]);
