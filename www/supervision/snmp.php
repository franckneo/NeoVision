<?php
declare(strict_types=1);
require_once '/var/www/common/init.php';
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) { header("Location: index.php"); exit(); }
date_default_timezone_set('Europe/Brussels');
$dataDir = '/opt/supervision/data/snmp';
$logFile = $dataDir . '/snmp.json';
$configFile = $dataDir . '/snmp_config.json';
$stateFile = $dataDir . '/snmp_state.json';
if (!is_dir($dataDir)) @mkdir($dataDir, 0755, true);
function h(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function loadJson(string $path, array $default = []): array {
    if (!is_readable($path)) return $default;
    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) ? $data : $default;
}
function saveJson(string $path, array $data): bool {
    return file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) !== false;
}
$config = loadJson($configFile, ['blacklist' => []]);
$config['blacklist'] = is_array($config['blacklist'] ?? null) ? $config['blacklist'] : [];
$state = loadJson($stateFile, ['ack' => [], 'deleted' => []]);
$state['ack'] = is_array($state['ack'] ?? null) ? $state['ack'] : [];
$state['deleted'] = is_array($state['deleted'] ?? null) ? $state['deleted'] : [];
$syslogLevels = [0 => ['label' => '0 - Emergency'], 1 => ['label' => '1 - Alert'], 2 => ['label' => '2 - Critical'], 3 => ['label' => '3 - Error'], 4 => ['label' => '4 - Warning'], 5 => ['label' => '5 - Notice'], 6 => ['label' => '6 - Info'], 7 => ['label' => '7 - Debug']];
$sevMap = ['emerg' => 0, 'emergency' => 0, 'panic' => 0, 'alert' => 1, 'crit' => 2, 'critical' => 2, 'err' => 3, 'error' => 3, 'warn' => 4, 'warning' => 4, 'notice' => 5, 'info' => 6, 'informational' => 6, 'debug' => 7];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf([], false);
    $action = $_POST['action'] ?? '';
    $id = trim((string)($_POST['id'] ?? ''));
    if ($action === 'toggle_ack' && $id !== '') {
        if (isset($state['ack'][$id])) unset($state['ack'][$id]);
        else $state['ack'][$id] = true;
        saveJson($stateFile, $state);
    } elseif ($action === 'delete_log' && $id !== '') {
        $state['deleted'][$id] = true;
        unset($state['ack'][$id]);
        saveJson($stateFile, $state);
    } elseif ($action === 'save_settings') {
        $blacklistRaw = trim((string)($_POST['blacklist'] ?? ''));
        $newBlacklist = [];
        foreach (explode("\n", $blacklistRaw) as $line) {
            $host = trim($line);
            if ($host !== '' && !str_starts_with($host, '#')) $newBlacklist[] = $host;
        }
        $config['blacklist'] = array_values(array_unique($newBlacklist));
        saveJson($configFile, $config);
    }
    $allowedParams = array_intersect_key($_GET, array_flip(['q', 'severity', 'ack_status']));
    header('Location: snmp.php' . ($allowedParams ? '?' . http_build_query($allowedParams) : ''));
    exit();
}
$searchQuery = trim((string)($_GET['q'] ?? ''));
$severityFilter = trim((string)($_GET['severity'] ?? 'all'));
$ackFilter = trim((string)($_GET['ack_status'] ?? 'all'));
$filteredLogs = [];
if (is_readable($logFile)) {
    $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines !== false) {
        $lines = array_reverse($lines);
        foreach ($lines as $line) {
            $row = json_decode($line, true);
            if (!is_array($row)) continue;
            $id = md5($line);
            if (isset($state['deleted'][$id])) continue;
            $host = (string)($row['host'] ?? '');
            if ($host === 'proxy-api' || in_array($host, $config['blacklist'], true)) continue;
            $sevRaw = strtolower(trim((string)($row['severity'] ?? 'info')));
            $sev = ctype_digit($sevRaw) ? (int)$sevRaw : ($sevMap[$sevRaw] ?? 6);
            if ($severityFilter !== 'all' && ctype_digit($severityFilter) && $sev !== (int)$severityFilter) continue;
            $isAck = isset($state['ack'][$id]);
            if ($ackFilter === 'acked' && !$isAck) continue;
            if ($ackFilter === 'unacked' && $isAck) continue;
            $msg = trim((string)($row['msg'] ?? ''));
            $tag = trim((string)($row['tag'] ?? ''));
            $fullMsg = ($tag !== '' && $tag !== '-') ? "[$tag] $msg" : $msg;
            if ($searchQuery !== '' && stripos($host, $searchQuery) === false && stripos($fullMsg, $searchQuery) === false) continue;
            $ts = (string)($row['timestamp'] ?? '');
            if ($ts !== '') {
                $dt = date_create($ts);
                if ($dt !== false) $ts = $dt->setTimezone(new DateTimeZone('Europe/Brussels'))->format('Y-m-d H:i:s');
            }
            $filteredLogs[] = ['id' => $id, 'timestamp' => $ts, 'host' => $host, 'message' => $fullMsg, 'severity' => $sev, 'ack' => $isAck];
            if (count($filteredLogs) >= 1000) break;
        }
    }
}
$blacklistText = implode("\n", $config['blacklist']);
?>
<!DOCTYPE html>
<html lang="<?= h((string)($currentLang ?? 'fr')) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= __('snmp_page_title', 'Supervision SNMP - Neovision') ?></title>
<link rel="icon" href="pics/favicon.ico" type="image/x-icon">
<link rel="stylesheet" href="/assets/style.css?v=<?= @filemtime('/var/www/assets/style.css') ?>">
</head>
<body class="history-body <?= (!empty($_COOKIE['darkMode']) && $_COOKIE['darkMode'] === 'enabled') ? 'dark-mode' : '' ?>">
<div class="header">
    <h1 class="history-title"><?= __('snmp_title', 'Supervision SNMP') ?></h1>
    <div class="header-buttons">
        <a href="dashboard.php" class="btn btn-gray"><?= __('btn_back_home', 'Retour à l\'accueil') ?></a>
        <a href="history.php" class="btn btn-gray"><?= __('btn_history', 'Historique') ?></a>
        <a href="mailing.php" class="btn btn-blue">✉️</a>
        <button id="toggleDarkMode" class="btn btn-gray"><?= __('btn_dark_mode', 'Mode 🌙') ?></button>
        <a href="logout.php" class="btn btn-red"><?= __('btn_logout', 'Se déconnecter') ?></a>
    </div>
</div>
<div class="history-container">
    <form class="history-filters" method="get">
        <div>
            <label class="history-label" for="q"><?= __('lbl_search', 'Recherche') ?></label>
            <input class="history-input" id="q" type="text" name="q" value="<?= h($searchQuery) ?>" placeholder="Nom du serveur, texte...">
        </div>
        <div>
            <label class="history-label" for="severity"><?= __('lbl_urgency', 'Urgence Syslog') ?></label>
            <select class="history-select" id="severity" name="severity">
                <option value="all"><?= __('opt_all', 'Tous') ?></option>
                <?php foreach ($syslogLevels as $lvl => $info): ?>
                    <option value="<?= $lvl ?>" <?= $severityFilter === (string)$lvl ? 'selected' : '' ?>><?= h($info['label']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="history-label" for="ack_status"><?= __('lbl_status_ack', 'État ACK') ?></label>
            <select class="history-select" id="ack_status" name="ack_status">
                <option value="all" <?= $ackFilter === 'all' ? 'selected' : '' ?>><?= __('opt_status_all', 'Tous') ?></option>
                <option value="unacked" <?= $ackFilter === 'unacked' ? 'selected' : '' ?>><?= __('opt_unacked', 'Non acquitté') ?></option>
                <option value="acked" <?= $ackFilter === 'acked' ? 'selected' : '' ?>><?= __('opt_acked', 'Acquitté') ?></option>
            </select>
        </div>
        <div><button class="btn btn-gray" type="submit"><?= __('btn_filter', 'Filtrer') ?></button></div>
        <div><a class="btn btn-gray" href="?"><?= __('btn_reset', 'Réinitialiser') ?></a></div>
        <div><button type="button" class="btn btn-gray" onclick="openSettingsModal()" title="<?= __('btn_settings', 'Paramètres') ?>">⚙️</button></div>
    </form>
    <div class="history-summary" id="historyCount"><?= sprintf(__('snmp_summary_count', '%d message(s) affiché(s)'), count($filteredLogs)) ?></div>
    <div class="history-table-wrap">
        <table class="history-table">
            <thead>
                <tr>
                    <th class="col-date-snmp"><?= __('col_date', 'Date / Heure') ?></th>
                    <th class="col-server-snmp"><?= __('col_servers', 'Serveur') ?></th>
                    <th><?= __('col_message', 'Message') ?></th>
                    <th class="col-urgency-snmp"><?= __('col_urgency', 'Urgence') ?></th>
                    <th class="col-ack-snmp"><?= __('col_ack', 'ACK') ?></th>
                    <th class="col-action-snmp"><?= __('col_delete', 'Action') ?></th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$filteredLogs): ?>
                <tr><td colspan="6" class="history-muted text-center p-20"><?= __('msg_no_logs_found', 'Aucun événement SNMP enregistré.') ?></td></tr>
            <?php else: ?>
                <?php foreach ($filteredLogs as $entry):
                    $host = $entry['host'];
                    $sev = $entry['severity'];
                    $isAck = $entry['ack'];
                    $id = $entry['id'];
                ?>
                    <tr class="<?= $isAck ? 'row-acked' : '' ?>">
                        <td class="history-nowrap"><?= h($entry['timestamp']) ?></td>
                        <td><strong><?= h($host) ?></strong></td>
                        <td class="text-break"><?= nl2br(h($entry['message'])) ?></td>
                        <td class="text-center"><span class="badge-sev badge-sev-<?= $sev ?>"><?= h($syslogLevels[$sev]['label'] ?? (string)$sev) ?></span></td>
                        <td class="text-center">
                            <form method="post">
                                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                                <input type="hidden" name="action" value="toggle_ack">
                                <input type="hidden" name="id" value="<?= h($id) ?>">
                                <button type="submit" class="btn-icon" title="<?= $isAck ? 'Marquer non-lu' : 'Acquitter' ?>"><?= $isAck ? '✅' : '⬜' ?></button>
                            </form>
                        </td>
                        <td class="text-center">
                            <form method="post" onsubmit="return confirm('Supprimer ce log ?');">
                                <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
                                <input type="hidden" name="action" value="delete_log">
                                <input type="hidden" name="id" value="<?= h($id) ?>">
                                <button type="submit" class="btn-icon" title="Supprimer">🗑️</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<div id="settingsModal" class="modal-overlay">
    <div class="modal-card">
        <h2>⚙️ <?= __('title_snmp_settings', 'Configuration SNMP') ?></h2>
        <form method="post">
            <input type="hidden" name="csrf_token" value="<?= h($_SESSION['csrf_token'] ?? '') ?>">
            <input type="hidden" name="action" value="save_settings">
            <p><strong><?= __('lbl_blacklist', 'Liste noire Hostnames (anti-spam)') ?></strong></p>
            <small class="modal-hint"><?= __('hint_blacklist_host', 'Un hostname par ligne à ignorer') ?></small>
            <textarea name="blacklist" rows="6"><?= h($blacklistText) ?></textarea>
            <div class="modal-actions">
                <button type="button" class="btn btn-gray" onclick="closeSettingsModal()"><?= __('btn_cancel', 'Annuler') ?></button>
                <button type="submit" class="btn btn-blue"><?= __('btn_save', 'Enregistrer') ?></button>
            </div>
        </form>
    </div>
</div>
<script src="/assets/darkmode.js"></script>
<script>
function openSettingsModal() { document.getElementById('settingsModal').classList.add('active'); }
function closeSettingsModal() { document.getElementById('settingsModal').classList.remove('active'); }
window.onclick = function(event) {
    var modal = document.getElementById('settingsModal');
    if (event.target === modal) closeSettingsModal();
}
</script>
</body>
</html>
