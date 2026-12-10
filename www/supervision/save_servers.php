<?php
require_once '/var/www/common/init.php';
header('Content-Type: application/json; charset=utf-8');
function writeSaveLog($message) {
    $logFile = '/var/log/supervision/save_servers.log';
    $date = date('Y-m-d H:i:s');
    @file_put_contents($logFile, "[$date] $message\n", FILE_APPEND);
}
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    writeSaveLog("ACCÈS REFUSÉ : Tentative non autorisée.");
    echo json_encode(['success' => false, 'error' => __('msg_unauthorized', 'Non autorisé')]);
    exit();
}
$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);
check_csrf($input);
if (!isset($input['servers']) || !is_array($input['servers'])) {
    writeSaveLog("ERREUR : Données JSON reçues invalides. Contenu brut : " . substr($rawInput, 0, 200));
    echo json_encode(['success' => false, 'error' => __('msg_invalid_data', 'Données invalides')]);
    exit();
}
$serversFile = '/opt/supervision/data/servers.json';
$alertConfigFile = '/opt/supervision/data/alert_config.json';
$dataDir = '/opt/supervision/data/';
$oldServersData = file_exists($serversFile) ? json_decode(@file_get_contents($serversFile), true) : [];
$oldServers = [];
if (is_array($oldServersData)) {
    $oldServers = isset($oldServersData['servers']) ? $oldServersData['servers'] : $oldServersData;
}
$oldServersMap = [];
foreach ($oldServers as $s) {
    if (!empty($s['name'])) {
        $oldServersMap[$s['name']] = $s;
    }
}
$newServers = [];
$renames = [];
foreach ($input['servers'] as $srv) {
    $name = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($srv['name'] ?? ''));
    if (empty($name)) continue;
    $oldName = preg_replace('/[^a-zA-Z0-9_\-]/', '', trim($srv['old_name'] ?? ''));
    if (!empty($oldName) && $oldName !== $name) {
        $renames[$oldName] = $name;
    }
    $existingKey = (!empty($oldName) && isset($oldServersMap[$oldName])) ? $oldName : (isset($oldServersMap[$name]) ? $name : null);
    $existing = $existingKey ? $oldServersMap[$existingKey] : [];
    $ip = trim($srv['ip'] ?? '');
    if ($ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP)) continue;
    $entry = ['name' => $name, 'ip' => $ip];
    $type = strtolower(trim($srv['type'] ?? $existing['type'] ?? 'windows'));
    $entry['type'] = $type;
    if (!empty($srv['user'])) {
        $entry['user'] = trim($srv['user']);
    } elseif (!empty($existing['user'])) {
        $entry['user'] = $existing['user'];
    }
    if (!empty($srv['enc_password'])) {
        $entry['enc_password'] = trim($srv['enc_password']);
    } elseif (!empty($existing['enc_password'])) {
        $entry['enc_password'] = $existing['enc_password'];
    }
    $newServers[] = $entry;
}
$oldNames = array_column($oldServers, 'name');
$newNames = array_column($newServers, 'name');
$unmatchedOld = array_diff($oldNames, $newNames, array_keys($renames));
$unmatchedNew = array_diff($newNames, $oldNames, array_values($renames));
if (count($unmatchedOld) === 1 && count($unmatchedNew) === 1) {
    $autoOld = reset($unmatchedOld);
    $autoNew = reset($unmatchedNew);
    $renames[$autoOld] = $autoNew;
    writeSaveLog("RENOMMAGE AUTO-DÉTECTÉ : '$autoOld' -> '$autoNew'");
} elseif (!empty($unmatchedOld) && !empty($unmatchedNew)) {
    $oldIpMap = [];
    foreach ($oldServers as $s) {
        if (!empty($s['ip']) && in_array($s['name'], $unmatchedOld, true)) {
            $oldIpMap[$s['ip']] = $s['name'];
        }
    }
    foreach ($newServers as $s) {
        if (!empty($s['ip']) && in_array($s['name'], $unmatchedNew, true) && isset($oldIpMap[$s['ip']])) {
            $matchedOld = $oldIpMap[$s['ip']];
            $renames[$matchedOld] = $s['name'];
            writeSaveLog("RENOMMAGE AUTO-DÉTECTÉ (via IP {$s['ip']}) : '$matchedOld' -> '{$s['name']}'");
        }
    }
}
$alertConfig = file_exists($alertConfigFile) ? json_decode(@file_get_contents($alertConfigFile), true) : [];
if (!is_array($alertConfig)) {
    $alertConfig = [];
}
foreach ($renames as $old => $new) {
    writeSaveLog("APPLICATION RENOMMAGE : '$old' -> '$new'");
    if (isset($alertConfig[$old])) {
        $alertConfig[$new] = $alertConfig[$old];
        unset($alertConfig[$old]);
        writeSaveLog("MIGRATION CONFIG ALERTE : '$old' -> '$new'");
    }
    $files = glob($dataDir . $old . '_*.json');
    if ($files) {
        $prefixOld = $dataDir . $old . '_';
        $prefixNew = $dataDir . $new . '_';
        foreach ($files as $file) {
            if (strpos($file, $prefixOld) === 0) {
                $suffix = substr($file, strlen($prefixOld));
                $target = $prefixNew . $suffix;
                if (file_exists($target)) {
                    @unlink($target);
                }
                if (@rename($file, $target)) {
                    writeSaveLog("RENOMMAGE FICHIER (mv) : " . basename($file) . " -> " . basename($target));
                } else {
                    writeSaveLog("ERREUR RENOMMAGE : Impossible de renommer " . basename($file));
                }
            }
        }
    }
}
$deletedNames = array_diff($oldNames, $newNames, array_keys($renames));
foreach ($deletedNames as $delName) {
    if (isset($alertConfig[$delName])) {
        unset($alertConfig[$delName]);
        writeSaveLog("SUPPRESSION CONFIG ALERTE : Serveur '$delName'");
    }
    $files = glob($dataDir . $delName . '_*.json');
    if ($files) {
        foreach ($files as $file) {
            @unlink($file);
            writeSaveLog("SUPPRESSION FICHIER : " . basename($file));
        }
    }
}
$serversJson = json_encode($newServers, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$alertJson = json_encode($alertConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
if ($serversJson === false || $alertJson === false) {
    writeSaveLog("ERREUR CRITIQUE : Échec de conversion JSON.");
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => "Erreur de génération JSON"]);
    exit();
}
$writeAtomic = function ($file, $content) {
    $tmp = tempnam(dirname($file), basename($file) . '.tmp.');
    if ($tmp === false) return false;
    $written = file_put_contents($tmp, $content, LOCK_EX);
    if ($written !== strlen($content) || !chmod($tmp, 0640) || !rename($tmp, $file)) {
        @unlink($tmp);
        return false;
    }
    return true;
};
if (!$writeAtomic($serversFile, $serversJson)) {
    writeSaveLog("ERREUR CRITIQUE : Échec d'écriture dans $serversFile");
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => "Erreur d'écriture dans servers.json"]);
    exit();
}
if (!$writeAtomic($alertConfigFile, $alertJson)) {
    writeSaveLog("ERREUR CRITIQUE : Échec d'écriture dans $alertConfigFile");
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => "Erreur d'écriture dans alert_config.json"]);
    exit();
}
writeSaveLog("SUCCÈS : Enregistrement de " . count($newServers) . " serveurs terminé avec succès.");
$py = file_exists('/opt/supervision/venv/bin/python') ? '/opt/supervision/venv/bin/python' : 'python3';
@exec("$py /opt/supervision/scripts/build_dashboard.py > /dev/null 2>&1 &");
echo json_encode(['success' => true]);
