<?php
require_once '/var/www/common/init.php';
header('Content-Type: application/json; charset=utf-8');

function wol_delete_response(array $data, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit();
}

if (($_SESSION['loggedin'] ?? false) !== true) {
    wol_delete_response([
        'success' => false,
        'error' => __('msg_unauthorized', 'Non autorisé')
    ], 401);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    wol_delete_response([
        'success' => false,
        'error' => 'Méthode non autorisée.'
    ], 405);
}

$raw = file_get_contents('php://input');
$input = is_string($raw) ? json_decode($raw, true) : null;

if (!is_array($input)) {
    wol_delete_response([
        'success' => false,
        'error' => 'Données JSON invalides.'
    ], 400);
}

check_csrf($input);

$alias = trim((string)($input['alias'] ?? ''));

if ($alias === '') {
    wol_delete_response([
        'success' => false,
        'error' => 'Alias du relais manquant.'
    ], 400);
}

$path = '/opt/supervision/data/wol_relays.json';
$lock = @fopen($path . '.lock', 'c');

if ($lock === false) {
    wol_delete_response([
        'success' => false,
        'error' => 'Impossible d’ouvrir le verrou du fichier des relais.'
    ], 500);
}

if (!flock($lock, LOCK_EX)) {
    fclose($lock);
    wol_delete_response([
        'success' => false,
        'error' => 'Impossible de verrouiller le fichier des relais.'
    ], 500);
}

$tmp = null;

try {
    if (!is_file($path) || !is_readable($path)) {
        wol_delete_response([
            'success' => false,
            'error' => 'Fichier wol_relays.json introuvable ou illisible.'
        ], 500);
    }

    $contents = file_get_contents($path);
    $data = is_string($contents) ? json_decode($contents, true) : null;

    if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE ||
        !isset($data['relays']) || !is_array($data['relays'])) {
        wol_delete_response([
            'success' => false,
            'error' => 'Le contenu de wol_relays.json est invalide.'
        ], 500);
    }

    $before = count($data['relays']);
    $data['relays'] = array_values(array_filter(
        $data['relays'],
        static fn($relay): bool =>
            !is_array($relay) || (string)($relay['alias'] ?? '') !== $alias
    ));

    if (count($data['relays']) === $before) {
        wol_delete_response([
            'success' => false,
            'error' => 'Relais introuvable.'
        ], 404);
    }

    $json = json_encode(
        $data,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );

    if ($json === false) {
        wol_delete_response([
            'success' => false,
            'error' => 'Impossible d’encoder les données des relais.'
        ], 500);
    }

    $tmp = tempnam(dirname($path), '.wol-relays-');

    if ($tmp === false) {
        wol_delete_response([
            'success' => false,
            'error' => 'Impossible de préparer le fichier des relais.'
        ], 500);
    }

    $written = file_put_contents($tmp, $json . "\n", LOCK_EX);

    if ($written !== strlen($json . "\n")) {
        wol_delete_response([
            'success' => false,
            'error' => 'Écriture incomplète du fichier des relais.'
        ], 500);
    }

    @chmod($tmp, fileperms($path) & 0777);

    if (!rename($tmp, $path)) {
        wol_delete_response([
            'success' => false,
            'error' => 'Impossible de remplacer wol_relays.json.'
        ], 500);
    }

    $tmp = null;

    wol_delete_response([
        'success' => true,
        'message' => 'Relais supprimé.'
    ]);
} finally {
    if ($tmp !== null && is_string($tmp) && file_exists($tmp)) {
        @unlink($tmp);
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}
