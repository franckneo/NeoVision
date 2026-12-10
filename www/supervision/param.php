<?php
require_once '/var/www/common/init.php';
require_once '/opt/supervision/mailing/smtp_transport.php';
if (!isset($_SESSION['loggedin']) || $_SESSION['loggedin'] !== true) {
    header("Location:index.php");
    exit();
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    check_csrf();
    header('Content-Type: application/json; charset=utf-8');
    if($_POST['action']==='save_smtp'){
    try{
    $old=cvSmtpLoad();
    $password=(string)($_POST['password']??'');
    $c=['enabled'=>($_POST['enabled']??'0')==='1','host'=>trim((string)($_POST['host']??'')),'port'=>$_POST['port']??587,'encryption'=>(string)($_POST['encryption']??'starttls'),'auth'=>($_POST['auth']??'0')==='1','username'=>trim((string)($_POST['username']??'')),'password'=>$password!==''?$password:$old['password'],'from_email'=>trim((string)($_POST['from_email']??'')),'from_name'=>trim((string)($_POST['from_name']??''))];
    cvSmtpSave($c);
    echo json_encode(['success'=>true]);
    }catch(Throwable $e){echo json_encode(['success'=>false,'error'=>$e->getMessage()]);}
    exit();
    }
    if($_POST['action']==='save_admin_auth'){
    $cfgFile='/var/www/common/auth_config.json';
    $cfg=file_exists($cfgFile)?(json_decode((string)file_get_contents($cfgFile),true)?:[]):[];
    $rawUsers=json_decode((string)($_POST['local_users']??'[]'),true);
    $rawLdapAllowed=json_decode((string)($_POST['ldap_allowed']??'[]'),true);
    if(!is_array($rawLdapAllowed))$rawLdapAllowed=[];
    $ldapAllowed=array_values(array_filter(array_map(fn($v)=>trim((string)$v),$rawLdapAllowed),fn($v)=>$v!==''));
    if(!is_array($rawUsers)){echo json_encode(['success'=>false,'error'=>'Format utilisateurs invalide']);exit();}
    $oldMap=[];
    if(!empty($cfg['local_admin']['username'])&&!empty($cfg['local_admin']['password_hash'])){$oldMap[(string)$cfg['local_admin']['username']]=(string)$cfg['local_admin']['password_hash'];}
    foreach(($cfg['local_users']??[]) as $u){if(!empty($u['username'])&&!empty($u['password_hash'])){$oldMap[(string)$u['username']]=(string)$u['password_hash'];}}
    $localUsers=[];
    foreach($rawUsers as $u){
    $uname=trim((string)($u['username']??''));$pwd=(string)($u['password']??'');
    if($uname==='')continue;
    $hash=$pwd!==''?password_hash($pwd,PASSWORD_DEFAULT):($oldMap[$uname]??'');
    if($hash===''){echo json_encode(['success'=>false,'error'=>"Mot de passe requis pour $uname"]);exit();}
    $localUsers[]=['username'=>$uname,'password_hash'=>$hash];
    }
    $first=$localUsers[0]??['username'=>'','password_hash'=>''];
    $ldapServer=trim((string)($_POST['ldap_server']??''));
    $ldapDomain=trim((string)($_POST['ldap_domain']??''));
    $ldapBaseDn=trim((string)($_POST['ldap_base_dn']??''));
    if($ldapBaseDn===''&&$ldapDomain!==''){$ldapBaseDn='DC='.implode(',DC=',array_filter(explode('.',$ldapDomain)));}
    $newCfg=['local_admin'=>['enabled'=>!empty($localUsers),'username'=>$first['username'],'password_hash'=>$first['password_hash']],'local_users'=>$localUsers,'ldap'=>['enabled'=>($ldapDomain!==''&&!empty($ldapAllowed)),'server'=>$ldapServer,'port'=>(int)($_POST['ldap_port']??389),'domain'=>$ldapDomain,'base_dn'=>$ldapBaseDn,'user_group'=>$ldapAllowed[0]??'','allowed_users'=>$ldapAllowed]];
    if(file_put_contents($cfgFile,json_encode($newCfg,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL,LOCK_EX)!==false){echo json_encode(['success'=>true]);}else{echo json_encode(['success'=>false,'error'=>"Erreur d'écriture sur $cfgFile (vérifier chmod 660)"]); }
    exit();
    }
    if ($_POST['action'] === 'test_ping') {
    $ip = trim($_POST['ip'] ?? '');
    if (!filter_var($ip, FILTER_VALIDATE_IP)) { echo json_encode(['success' => false, 'error' => 'IP invalide']); exit(); }
    exec(sprintf("ping -c 2 -W 2 %s", escapeshellarg($ip)), $output, $status);
    echo json_encode(['success' => ($status === 0), 'error' => $status === 0 ? '' : 'Hôte injoignable']);
    exit();
} elseif ($_POST['action'] === 'save_pcs') {
$rawPcs = json_decode($_POST['pcs_data'] ?? '[]', true);
if (!is_array($rawPcs)) { echo json_encode(['success' => false, 'error' => 'Format invalide']); exit(); }
$usersPcFile = '/opt/supervision/data/pc/users.json';
$currentData = file_exists($usersPcFile) ? (json_decode(file_get_contents($usersPcFile), true) ?: []) : [];
if (file_exists($usersPcFile)) @copy($usersPcFile, $usersPcFile . '.bak');
$newData = [];
foreach ($rawPcs as $row) {
$name = trim($row['computer'] ?? '');
if ($name === '') continue;
    $oldName = trim($row['old_computer'] ?? '');
    $existing = $currentData[$oldName !== '' ? $oldName : $name] ?? [];
    $newData[$name] = array_merge($existing, [
        'user' => trim($row['user'] ?? ''),
        'site' => trim($row['site'] ?? ''),
        'detail' => trim($row['detail'] ?? ''),
        'mac' => trim($row['mac'] ?? '')
    ]);
}
if (file_put_contents($usersPcFile, json_encode($newData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false) { echo json_encode(['success' => true]); } else { echo json_encode(['success' => false, 'error' => "Erreur d'écriture sur $usersPcFile"]); }
exit();
} elseif ($_POST['action'] === 'save_wifis' || $_POST['action'] === 'save_switchs' || $_POST['action'] === 'save_others') {
$type = str_replace('save_', '', $_POST['action']);
$fileMap = ['wifis' => '/opt/supervision/data/wifi.json', 'switchs' => '/opt/supervision/data/switchs.json', 'others' => '/opt/supervision/data/others.json'];
$filePath = $fileMap[$type] ?? null;
if (!$filePath) { echo json_encode(['success' => false, 'error' => 'Type invalide']); exit(); }
$rawData = json_decode($_POST['devices_data'] ?? '{}', true);
if (!is_array($rawData)) { echo json_encode(['success' => false, 'error' => 'Format invalide']); exit(); }
if (!function_exists('enc_fernet')) { function enc_fernet($plain) { $py = 'import sys;from cryptography.fernet import Fernet;print(Fernet(open("/opt/supervision/secret.key","rb").read().strip()).encrypt(sys.stdin.read().encode()).decode())'; $d = [0 => ["pipe", "r"], 1 => ["pipe", "w"], 2 => ["pipe", "w"]]; $pr = proc_open("/opt/supervision/venv/bin/python -c " . escapeshellarg($py), $d, $pipes); if (!is_resource($pr)) return ''; fwrite($pipes[0], $plain); fclose($pipes[0]); $out = trim(stream_get_contents($pipes[1])); fclose($pipes[1]); fclose($pipes[2]); return proc_close($pr) === 0 ? $out : ''; } }
$oldPwd = [];
if ($type === 'others' && file_exists($filePath)) { $prevRaw = json_decode(file_get_contents($filePath), true) ?: []; foreach ($prevRaw as $ps => $pdevs) { if (!is_array($pdevs)) continue; foreach ($pdevs as $pd) { if (!is_array($pd)) continue; $ok = $ps . '|' . trim($pd['name'] ?? '') . '|' . trim($pd['ip'] ?? ''); foreach (['auth_password', 'privacy_password'] as $pf) { if (!empty($pd[$pf])) { $oldPwd[$ok][$pf] = $pd[$pf]; $oldPwd[$ps . '|' . trim($pd['name'] ?? '')][$pf] = $pd[$pf]; $oldPwd[$ps . '|' . trim($pd['ip'] ?? '')][$pf] = $pd[$pf]; } } } } }
$groupedData = [];
foreach ($rawData as $device) {
    $site = trim($device['site'] ?? 'Defaut');
    if (!isset($groupedData[$site])) $groupedData[$site] = [];
    $devEntry = ['name' => trim($device['name'] ?? ''), 'ip' => trim($device['ip'] ?? '')];
    if ($type === 'others') {
        $devEntry['type'] = trim($device['type'] ?? '');
        if (trim($device['type'] ?? '') === 'snmp') {
            $devEntry['snmp_version'] = trim($device['snmp_version'] ?? '1');
            $devEntry['community'] = trim($device['community'] ?? 'public');
            if ($devEntry['snmp_version'] === '3') {
                $devEntry['username'] = trim($device['username'] ?? '');
                $ok = $site . '|' . $devEntry['name'] . '|' . $devEntry['ip'];
                foreach (['auth_password', 'privacy_password'] as $pf) {
                    $pwd = (string)($device[$pf] ?? '');
                    if ($pwd !== '' && strlen($pwd) < 8) { echo json_encode(['success' => false, 'error' => 'Mot de passe SNMPv3 : 8 caractères minimum']); exit(); }
                    if ($pwd !== '') { $enc = enc_fernet($pwd); if ($enc === '') { echo json_encode(['success' => false, 'error' => 'Chiffrement SNMP impossible']); exit(); } $devEntry[$pf] = $enc; }
                    else { $cand = $oldPwd[$ok][$pf] ?? $oldPwd[$site . '|' . $devEntry['name']][$pf] ?? $oldPwd[$site . '|' . $devEntry['ip']][$pf] ?? ''; if ($cand !== '') $devEntry[$pf] = $cand; }
                }
                if (!empty($device['auth_protocol'])) $devEntry['auth_protocol'] = trim($device['auth_protocol']);
                if (!empty($device['priv_protocol'])) $devEntry['priv_protocol'] = trim($device['priv_protocol']);
            }
            $devEntry['oid'] = trim($device['oid'] ?? '');
        }
    }
    $groupedData[$site][] = $devEntry;
}
if (file_put_contents($filePath, json_encode($groupedData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false) {
    echo json_encode(['success' => true]);
} else {
    echo json_encode(['success' => false, 'error' => "Erreur d'écriture"]);
}
exit();
}
}
$activeTab = isset($_GET['lang']) ? 'langue' : ($_COOKIE['activeParamView'] ?? 'comptes');
$serversJsonPath = '/opt/supervision/data/servers.json';
$serversRaw = file_exists($serversJsonPath) ? (json_decode(file_get_contents($serversJsonPath), true) ?? []) : [];
$servers = isset($serversRaw['servers']) && is_array($serversRaw['servers']) ? $serversRaw['servers'] : $serversRaw;
$accountsJsonPath = '/opt/supervision/data/accounts.json';
$accountsData = json_decode(@file_get_contents($accountsJsonPath), true) ?? [];
$companyName = $accountsData['company_name'] ?? '';
$sshAccounts = $accountsData['ssh_accounts'] ?? [];
$usersPcFile = '/opt/supervision/data/pc/users.json';
$pcsList = file_exists($usersPcFile) ? json_decode(file_get_contents($usersPcFile), true) : [];
if (!is_array($pcsList)) $pcsList = [];
$winrmAccounts = $accountsData['winrm_accounts'] ?? [];
$wolJsonPath = '/opt/supervision/data/wol_relays.json';
$wolData = file_exists($wolJsonPath) ? (json_decode(file_get_contents($wolJsonPath), true) ?? []) : [];
$wolRelays = $wolData['relays'] ?? [];
$wifisPath = '/opt/supervision/data/wifi.json';
$wifisRaw = file_exists($wifisPath) ? (json_decode(file_get_contents($wifisPath), true) ?? []) : [];
$wifis = [];
foreach ($wifisRaw as $site => $devices) { if (is_array($devices)) { foreach ($devices as $d) { if (is_array($d)) { $d['site'] = $site; $wifis[] = $d; } } } }
$switchsPath = '/opt/supervision/data/switchs.json';
$switchsRaw = file_exists($switchsPath) ? (json_decode(file_get_contents($switchsPath), true) ?? []) : [];
$switchs = [];
foreach ($switchsRaw as $site => $devices) { if (is_array($devices)) { foreach ($devices as $d) { if (is_array($d)) { $d['site'] = $site; $switchs[] = $d; } } } }
$othersPath = '/opt/supervision/data/others.json';
$othersRaw = file_exists($othersPath) ? (json_decode(file_get_contents($othersPath), true) ?? []) : [];
$others = [];
foreach ($othersRaw as $site => $devices) { if (is_array($devices)) { foreach ($devices as $d) { if (is_array($d)) { $d['site'] = $site; $others[] = $d; } } } }
?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars($currentLang ?? 'fr') ?>">
<head>
<meta charset="UTF-8">
<meta name="csrf-token" content="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '', ENT_QUOTES) ?>">
<title><?= __('settings_page_title', 'Paramètres - Supervision') ?></title>
<link rel="icon" href="pics/favicon.ico">
<script>(function(){const isDark=document.cookie.split("; ").reduce((r,v)=>{const p=v.split("=");return p[0].trim()==="darkMode"?p[1]==="enabled":r;},false);if(isDark){document.documentElement.classList.add('dark-mode');}})();</script>
<link rel="stylesheet" href="/assets/style.css?v=<?= @filemtime('/var/www/assets/style.css') ?>">
</head>
<body class="dashboard <?= (!empty($_COOKIE['darkMode']) && $_COOKIE['darkMode'] === 'enabled') ? 'dark-mode' : '' ?>">
<div id="sidebar">
<h2><?= __('settings_title', 'Paramètres') ?></h2>
<div class="sidebar-servers-container">
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'comptes' ? 'active' : '' ?>" data-param="comptes"><?= __('tab_accounts', 'Comptes') ?></button>
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'serveurs' ? 'active' : '' ?>" data-param="serveurs"><?= __('tab_servers', 'Serveurs') ?></button>
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'pcs' ? 'active' : '' ?>" data-param="pcs"><?= __('tab_computers', 'Ordinateurs') ?></button>
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'wifis' ? 'active' : '' ?>" data-param="wifis"><?= __('tab_wifi', 'Bornes Wifi') ?></button>
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'switchs' ? 'active' : '' ?>" data-param="switchs"><?= __('tab_switchs', 'Switchs') ?></button>
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'others' ? 'active' : '' ?>" data-param="others"><?= __('tab_others', 'Autres Équipements') ?></button>
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'wol' ? 'active' : '' ?>" data-param="wol"><?= __('tab_wol', 'Relais WOL') ?></button>
<button class="btn btn-blue all-disks-link param-nav-btn <?= $activeTab === 'langue' ? 'active' : '' ?>" data-param="langue"><?= __('tab_language', 'Langue') ?></button>
</div>
</div>
<div id="main">
<div class="header-main">
<h1><?= __('settings_title', 'Paramètres') ?></h1>
<div class="header-buttons">
<a href="dashboard.php" class="btn btn-gray"><?= __('btn_dashboard', 'Dashboard') ?></a>
<button id="toggleDarkMode" class="btn btn-gray"><?= __('btn_dark_mode', 'Mode 🌙') ?></button>
<a href="logout.php" class="btn btn-red"><?= __('btn_logout', 'Se déconnecter') ?></a>
</div>
</div>

<div id="view-comptes" class="view-section param-view <?= $activeTab === 'comptes' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('accounts_main_title', 'Gestion des Comptes & Accès') ?></h1>
<div class="section-header-actions">
<button type="button" id="btnCancelAccounts" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" id="btnSaveAccounts" class="btn btn-red"><?= __('btn_save', 'Enregistrer') ?></button>
</div>
<p><?= __('accounts_desc', 'Définissez les comptes utilisés pour déployer les clés SSH et pour la connexion WinRM aux serveurs Windows.') ?></p>
<div class="modal-section"><label><strong><?= __('company_name_label', "Nom d'entreprise") ?> :</strong></label><input type="text" id="inputCompanyName" class="field-input" value="<?= htmlspecialchars($companyName) ?>" placeholder="ex: Mon Entreprise"></div>
<h3>🐧 <?= __('ssh_accounts_title', 'Comptes SSH (Ubuntu / Linux)') ?></h3>
<table class="table-servers-config" id="tableSshAccounts">
<thead><tr><th><?= __('col_friendly_name', 'Nom convivial') ?></th><th><?= __('col_remote_user', 'Utilisateur distant') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody>
<?php foreach ($sshAccounts as $ssh): ?>
<tr data-ssh-id="<?= htmlspecialchars($ssh['id'] ?? '') ?>">
<td><input type="text" class="table-input ssh-name" value="<?= htmlspecialchars($ssh['name'] ?? '') ?>" placeholder="ex: Compte User"></td>
<td><input type="text" class="table-input ssh-user" value="<?= htmlspecialchars($ssh['user'] ?? '') ?>" placeholder="ex: user"></td>
<td class="text-center"><button type="button" class="btn-trash" title="<?= __('action_delete', 'Supprimer') ?>" onclick="removeAccountRow(this)">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" class="btn btn-blue" onclick="addSshRow()">+ <?= __('btn_add_ssh_account', 'Ajouter un compte SSH') ?></button>
<hr class="section-divider">
<h3>🪟 <?= __('winrm_accounts_title', 'Comptes Windows / WinRM') ?></h3>
<table class="table-servers-config" id="tableWinrmAccounts">
<thead><tr><th><?= __('col_friendly_name', 'Nom convivial') ?></th><th><?= __('col_domain', 'Domaine (Optionnel)') ?></th><th><?= __('col_user', 'Utilisateur') ?></th><th><?= __('col_password', 'Mot de passe') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody>
<?php foreach ($winrmAccounts as $win): ?>
<tr data-win-id="<?= htmlspecialchars($win['id'] ?? '') ?>" data-enc-password="<?= htmlspecialchars($win['enc_password'] ?? '') ?>">
<td><input type="text" class="table-input win-name" value="<?= htmlspecialchars($win['name'] ?? '') ?>" placeholder="ex: Admin Domaine"></td>
<td><input type="text" class="table-input win-domain" value="<?= htmlspecialchars($win['domain'] ?? '') ?>" placeholder="ex: user"></td>
<td><input type="text" class="table-input win-user" value="<?= htmlspecialchars($win['user'] ?? '') ?>" placeholder="ex: admin"></td>
<td><input type="password" class="table-input win-pwd" placeholder="•••••••• (inchangé)"></td>
<td class="text-center"><button type="button" class="btn-trash" title="<?= __('action_delete', 'Supprimer') ?>" onclick="removeAccountRow(this)">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" class="btn btn-blue" onclick="addWinrmRow()">+ <?= __('btn_add_win_account', 'Ajouter un compte Windows') ?></button>
</div>
</div>
<div id="view-serveurs" class="view-section param-view <?= $activeTab === 'serveurs' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('tab_servers', 'Serveurs') ?></h1>
<div class="section-header-actions">
<button type="button" id="btnCancelServers" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" id="btnSaveServers" class="btn btn-red">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
<p><?= __('servers_desc', 'Configuration et gestion des serveurs supervisés.') ?></p>
<table class="table-servers-config" id="tableServers">
<thead><tr><th><?= __('col_server_name', 'Nom du serveur') ?></th><th><?= __('col_ip_address', 'Adresse IP') ?></th><th><?= __('col_type', 'Type') ?></th><th><?= __('col_user', 'Utilisateur') ?></th><th><?= __('col_access', 'Accès') ?></th><th><?= __('col_test', 'Test') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody>
<?php foreach ($servers as $s): $isLinux = strtolower($s['type'] ?? $s['os'] ?? '') === 'linux'; ?>
<tr class="server-row" data-original-name="<?= htmlspecialchars($s['name'] ?? '') ?>" data-enc-password="<?= htmlspecialchars($s['enc_password'] ?? '') ?>">
<td><input type="text" class="input-srv-name" value="<?= htmlspecialchars($s['name'] ?? '') ?>" placeholder="ex: BSSRV01"></td>
<td><input type="text" class="input-srv-ip" value="<?= htmlspecialchars($s['ip'] ?? '') ?>" placeholder="ex: 10.101.0.31"></td>
<td><select class="server-type-select input-srv-type"><option value="windows" <?= !$isLinux ? 'selected' : '' ?>>Windows</option><option value="linux" <?= $isLinux ? 'selected' : '' ?>>Linux</option></select></td>
<td><input type="text" class="input-srv-user" value="<?= htmlspecialchars($s['user'] ?? '') ?>" placeholder="ex: domain\admin"></td>
<td><?= $isLinux ? '<button type="button" class="btn btn-sm btn-blue btn-ssh-key">'.__('btn_send_key', 'Envoyer la clé').'</button>' : '<button type="button" class="btn btn-sm btn-blue btn-win-pwd">🔑 '.__('btn_pwd', 'MDP').'</button>' ?></td>
<td><button type="button" class="btn btn-sm btn-blue btn-test-conn"><?= __('btn_test', 'Tester') ?></button></td>
<td class="text-center"><button type="button" class="btn-order btn-move-top" title="Tout en haut">▲▲</button><button type="button" class="btn-order btn-move-up" title="<?= __('action_move_up','Monter') ?>">▲</button><button type="button" class="btn-order btn-move-down" title="<?= __('action_move_down','Descendre') ?>">▼</button><button type="button" class="btn-order btn-move-bottom" title="Tout en bas">▼▼</button><button type="button" class="btn-trash btn-delete-srv" title="<?= __('action_delete', 'Supprimer') ?>">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" id="btnAddServer" class="btn btn-blue">+ <?= __('btn_add_server', 'Ajouter un serveur') ?></button>
<div class="section-header-actions">
<button type="button" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" class="btn btn-red btnSaveServers">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
</div>
</div>
<div id="view-pcs" class="view-section param-view <?= $activeTab === 'pcs' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('tab_computers', 'Ordinateurs') ?></h1>
<div class="section-header-actions">
<button type="button" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" id="btnSavePcs" class="btn btn-red" onclick="savePcs()">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
<p><?= __('computers_desc', 'Ajoutez, modifiez ou supprimez les ordinateurs.') ?></p>
<table class="table-servers-config" id="tablePcs">
<thead><tr><th><?= __('col_computer', 'Ordinateur') ?></th><th><?= __('col_user', 'Utilisateur') ?></th><th><?= __('col_site', 'Site') ?></th><th><?= __('col_details', 'Détails') ?></th><th><?= __('col_mac', 'Adresse MAC') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody id="pcs-tbody">
<?php if (!empty($pcsList)): ?>
<?php foreach ($pcsList as $computerName => $pc): ?>
<tr class="pc-row" data-original-name="<?= htmlspecialchars((string)$computerName, ENT_QUOTES, 'UTF-8') ?>">
<td><input type="text" class="table-input pc-input-computer" value="<?= htmlspecialchars((string)$computerName) ?>" placeholder="ex: BELAP275"></td>
<td><input type="text" class="table-input pc-input-user" value="<?= htmlspecialchars($pc['user'] ?? '') ?>" placeholder="ex: Reserve"></td>
<td><input type="text" class="table-input pc-input-site" value="<?= htmlspecialchars($pc['site'] ?? '') ?>" placeholder="ex: Siege"></td>
<td><input type="text" class="table-input pc-input-details" value="<?= htmlspecialchars($pc['detail'] ?? '') ?>" placeholder="ex: Bureau"></td>
<td><input type="text" class="table-input pc-input-mac" value="<?= htmlspecialchars($pc['mac'] ?? '') ?>" placeholder="ex: a8:2b:dd:61:67:d1"></td>
<td class="text-center"><button type="button" class="btn-order btn-move-top" title="Tout en haut">▲▲</button><button type="button" class="btn-order btn-move-up" title="<?= __('action_move_up','Monter') ?>">▲</button><button type="button" class="btn-order btn-move-down" title="<?= __('action_move_down','Descendre') ?>">▼</button><button type="button" class="btn-order btn-move-bottom" title="Tout en bas">▼▼</button><button type="button" class="btn-trash btn-delete-device" title="<?= __('action_delete', 'Supprimer') ?>">🗑️</button></td>
</tr>
<?php endforeach; ?>
<?php endif; ?>
</tbody>
</table>
<button type="button" class="btn btn-blue" onclick="addPcRow()">➕ <?= __('btn_add_pc', 'Ajouter un ordinateur') ?></button>
<div class="section-header-actions">
<button type="button" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" class="btn btn-red" onclick="savePcs()">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div></div>
</div>
<div id="view-wifis" class="view-section param-view <?= $activeTab === 'wifis' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('tab_wifi', 'Bornes Wifi') ?></h1>
<div class="section-header-actions">
<button type="button" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" id="btnSaveWifis" class="btn btn-red" onclick="saveDevices('wifis')">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
<p><?= __('wifis_desc', 'Configuration et gestion des bornes Wifi supervisées.') ?></p>
<table class="table-servers-config" id="tableWifis">
<thead><tr><th><?= __('col_device_name', 'Nom de la borne') ?></th><th><?= __('col_ip_address', 'Adresse IP') ?></th><th><?= __('col_site', 'Site') ?></th><th><?= __('col_test', 'Test') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody>
<?php foreach ($wifis as $w): ?>
<tr class="device-row" data-original-name="<?= htmlspecialchars($w['name'] ?? '') ?>">
<td><input type="text" class="input-device-name" value="<?= htmlspecialchars($w['name'] ?? '') ?>" placeholder="ex: WIFI-SIEGE-01"></td>
<td><input type="text" class="input-device-ip" value="<?= htmlspecialchars($w['ip'] ?? '') ?>" placeholder="ex: 10.111.0.100"></td>
<td><input type="text" class="input-device-site" value="<?= htmlspecialchars($w['site'] ?? '') ?>" placeholder="ex: Siege"></td>
<td class="text-center"><button type="button" class="btn btn-sm btn-blue btn-test-device"><?= __('btn_test', 'Tester') ?></button></td>
<td class="text-center"><button type="button" class="btn-order btn-move-top" title="Tout en haut">▲▲</button><button type="button" class="btn-order btn-move-up" title="<?= __('action_move_up','Monter') ?>">▲</button><button type="button" class="btn-order btn-move-down" title="<?= __('action_move_down','Descendre') ?>">▼</button><button type="button" class="btn-order btn-move-bottom" title="Tout en bas">▼▼</button><button type="button" class="btn-trash btn-delete-device" title="<?= __('action_delete', 'Supprimer') ?>">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" id="btnAddWifi" class="btn btn-blue" onclick="addDeviceRow('wifis')">+ <?= __('btn_add_device', 'Ajouter une borne') ?></button>
<div class="section-header-actions">
<button type="button" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" class="btn btn-red" onclick="saveDevices('wifis')">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
</div>
</div>
<div id="view-switchs" class="view-section param-view <?= $activeTab === 'switchs' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('tab_switchs', 'Switchs') ?></h1>
<div class="section-header-actions">
<button type="button" id="btnCancelSwitchs" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" id="btnSaveSwitchs" class="btn btn-red" onclick="saveDevices('switchs')">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
<p><?= __('switchs_desc', 'Configuration et gestion des switchs supervisés.') ?></p>
<table class="table-servers-config" id="tableSwitchs">
<thead><tr><th><?= __('col_device_name', 'Nom du switch') ?></th><th><?= __('col_ip_address', 'Adresse IP') ?></th><th><?= __('col_site', 'Site') ?></th><th><?= __('col_test', 'Test') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody>
<?php foreach ($switchs as $s): ?>
<tr class="device-row" data-original-name="<?= htmlspecialchars($s['name'] ?? '') ?>">
<td><input type="text" class="input-device-name" value="<?= htmlspecialchars($s['name'] ?? '') ?>" placeholder="ex: SW-SIEGE-01"></td>
<td><input type="text" class="input-device-ip" value="<?= htmlspecialchars($s['ip'] ?? '') ?>" placeholder="ex: 10.111.0.124"></td>
<td><input type="text" class="input-device-site" value="<?= htmlspecialchars($s['site'] ?? '') ?>" placeholder="ex: Siege"></td>
<td class="text-center"><button type="button" class="btn btn-sm btn-blue btn-test-device"><?= __('btn_test', 'Tester') ?></button></td>
<td class="text-center"><button type="button" class="btn-order btn-move-top" title="Tout en haut">▲▲</button><button type="button" class="btn-order btn-move-up" title="<?= __('action_move_up','Monter') ?>">▲</button><button type="button" class="btn-order btn-move-down" title="<?= __('action_move_down','Descendre') ?>">▼</button><button type="button" class="btn-order btn-move-bottom" title="Tout en bas">▼▼</button><button type="button" class="btn-trash btn-delete-device" title="<?= __('action_delete', 'Supprimer') ?>">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" id="btnAddSwitch" class="btn btn-blue" onclick="addDeviceRow('switchs')">+ <?= __('btn_add_device', 'Ajouter un switch') ?></button>
<div class="section-header-actions">
<button type="button" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" class="btn btn-red" onclick="saveDevices('switchs')">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
</div>
</div>
<div id="view-others" class="view-section param-view <?= $activeTab === 'others' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('tab_others', 'Autres Équipements') ?></h1>
<div class="section-header-actions">
<button type="button" id="btnCancelOthers" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" id="btnSaveOthers" class="btn btn-red" onclick="saveDevices('others')">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
<p><?= __('others_desc', 'Configuration et gestion des autres équipements supervisés.') ?></p>
<table class="table-servers-config" id="tableOthers">
<thead><tr><th><?= __('col_device_name', 'Nom de l\'équipement') ?></th><th><?= __('col_ip_address', 'Adresse IP') ?></th><th><?= __('col_site', 'Site') ?></th><th><?= __('col_type', 'Type') ?></th><th><?= __('col_snmp', 'SNMP') ?></th><th><?= __('col_test', 'Test') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody>
<?php foreach ($others as $o): ?>
<tr class="device-row" data-original-name="<?= htmlspecialchars($o['name'] ?? '') ?>">
<td><input type="text" class="input-device-name" value="<?= htmlspecialchars($o['name'] ?? '') ?>" placeholder="ex: UPS-SIEGE-01"></td>
<td><input type="text" class="input-device-ip" value="<?= htmlspecialchars($o['ip'] ?? '') ?>" placeholder="ex: 10.101.0.200"></td>
<td><input type="text" class="input-device-site" value="<?= htmlspecialchars($o['site'] ?? '') ?>" placeholder="ex: Siege"></td>
<td><select class="input-device-type"><option value="">--</option><option value="interface" <?= ($o['type'] ?? '') === 'interface' ? 'selected' : '' ?>>Interface</option><option value="snmp" <?= ($o['type'] ?? '') === 'snmp' ? 'selected' : '' ?>>SNMP</option></select></td>
<td class="text-center">
<button type="button" class="btn-snmp-config btn-sm btn-blue <?= ($o['type'] ?? '') === 'snmp' ? '' : 'view-hidden' ?>" data-version="<?= htmlspecialchars($o['snmp_version'] ?? '1') ?>" data-community="<?= htmlspecialchars($o['community'] ?? 'public') ?>" data-username="<?= htmlspecialchars($o['username'] ?? '') ?>" data-auth-protocol="<?= htmlspecialchars($o['auth_protocol'] ?? 'SHA') ?>" data-priv-protocol="<?= htmlspecialchars($o['priv_protocol'] ?? 'AES') ?>" data-oid="<?= htmlspecialchars($o['oid'] ?? '') ?>">⚙️ SNMP</button>
</td>
<td class="text-center"><button type="button" class="btn btn-sm btn-blue btn-test-device"><?= __('btn_test', 'Tester') ?></button></td>
<td class="text-center"><button type="button" class="btn-order btn-move-top" title="Tout en haut">▲▲</button><button type="button" class="btn-order btn-move-up" title="<?= __('action_move_up','Monter') ?>">▲</button><button type="button" class="btn-order btn-move-down" title="<?= __('action_move_down','Descendre') ?>">▼</button><button type="button" class="btn-order btn-move-bottom" title="Tout en bas">▼▼</button><button type="button" class="btn-trash btn-delete-device" title="<?= __('action_delete', 'Supprimer') ?>">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" id="btnAddOther" class="btn btn-blue" onclick="addDeviceRow('others')">+ <?= __('btn_add_device', 'Ajouter un équipement') ?></button>
<div class="section-header-actions">
<button type="button" class="btn btn-gray" onclick="location.reload();"><?= __('btn_cancel', 'Annuler') ?></button>
<button type="button" class="btn btn-red" onclick="saveDevices('others')">💾 <?= __('btn_save', 'Enregistrer') ?></button>
</div>
</div>
</div>
<div id="view-wol" class="view-section param-view <?= $activeTab === 'wol' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('wol_relays_title', 'Relais Wake-on-LAN') ?></h1>
<div class="section-header-actions">
<button type="button" class="btn btn-blue" id="btnOpenAddWolModal">➕ <?= __('btn_add_relay', 'Ajouter un relais') ?></button>
</div>
<p><?= __('wol_relays_desc', 'Définissez les passerelles / machines Linux locales servant de relais Wake-on-LAN pour réveiller les postes situés sur des sous-réseaux distants.') ?></p>
<table class="table-servers-config" id="tableWolRelays">
<thead><tr><th><?= __('col_relay_name_site', 'Nom du relais / Site') ?></th><th><?= __('col_gateway_ip', 'IP de la passerelle') ?></th><th><?= __('col_subnets', 'Sous-réseaux desservis (CIDR)') ?></th><th><?= __('col_remote_user', 'Utilisateur distant') ?></th><th><?= __('col_action', 'Action') ?></th></tr></thead>
<tbody>
<?php if (empty($wolRelays)): ?>
<tr id="noWolRow"><td colspan="5"><?= __('no_wol_relay', 'Aucun relais configuré (les paquets sont envoyés depuis le serveur local).') ?></td></tr>
<?php else: ?>
<?php foreach ($wolRelays as $relay): ?>
<tr data-alias="<?= htmlspecialchars($relay['alias'] ?? '') ?>">
<td><strong><?= htmlspecialchars($relay['name'] ?? '') ?></strong></td>
<td><?= htmlspecialchars($relay['ip'] ?? '') ?></td>
<td><code><?= htmlspecialchars(implode(', ', $relay['subnets'] ?? [])) ?></code></td>
<td><?= htmlspecialchars($relay['remote_user'] ?? '') ?></td>
<td class="text-center"><button type="button" class="btn btn-red btn-sm" onclick="deleteWolRelay(<?= htmlspecialchars(json_encode($relay['alias'] ?? ''), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($relay['name'] ?? ''), ENT_QUOTES) ?>)">🗑️</button></td>
</tr>
<?php endforeach; ?>
<?php endif; ?>
</tbody>
</table>
</div>
</div>
<?php
$smtpError='';
try{$smtpConfig=cvSmtpLoad();}catch(Throwable $e){$smtpConfig=cvSmtpDefaults();$smtpError=$e->getMessage();}
?>
<div id="view-smtp" class="view-section param-view <?= $activeTab === 'smtp' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1>Emails / SMTP</h1>
<?php if($smtpError!==''): ?><p role="alert"><?= htmlspecialchars($smtpError,ENT_QUOTES,'UTF-8') ?></p><?php endif; ?>
<div class="modal-section"><label><input id="smtpEnabled" type="checkbox" <?= $smtpConfig['enabled']?'checked':'' ?>> Activer les mails SMTP</label></div>
<div class="modal-section"><label>Serveur SMTP</label><input id="smtpHost" class="field-input" value="<?= htmlspecialchars($smtpConfig['host'],ENT_QUOTES,'UTF-8') ?>"></div>
<div class="modal-section"><label>Port</label><input id="smtpPort" type="number" min="1" max="65535" class="field-input" value="<?= (int)$smtpConfig['port'] ?>"></div>
<div class="modal-section"><label>Chiffrement</label><select id="smtpEncryption" class="field-input"><option value="none" <?= $smtpConfig['encryption']==='none'?'selected':'' ?>>Aucun</option><option value="starttls" <?= $smtpConfig['encryption']==='starttls'?'selected':'' ?>>STARTTLS</option><option value="implicit" <?= $smtpConfig['encryption']==='implicit'?'selected':'' ?>>SSL/TLS</option></select></div>
<div class="modal-section"><label><input id="smtpAuth" type="checkbox" <?= $smtpConfig['auth']?'checked':'' ?>> Authentification SMTP</label></div>
<div class="modal-section"><label>Utilisateur</label><input id="smtpUsername" class="field-input" autocomplete="off" value="<?= htmlspecialchars($smtpConfig['username'],ENT_QUOTES,'UTF-8') ?>"></div>
<div class="modal-section"><label>Mot de passe</label><input id="smtpPassword" type="password" class="field-input" autocomplete="new-password" placeholder="Laisser vide pour conserver"></div>
<div class="modal-section"><label>Adresse expéditeur</label><input id="smtpFromEmail" type="email" class="field-input" value="<?= htmlspecialchars($smtpConfig['from_email'],ENT_QUOTES,'UTF-8') ?>"></div>
<div class="modal-section"><label>Nom expéditeur</label><input id="smtpFromName" class="field-input" value="<?= htmlspecialchars($smtpConfig['from_name'],ENT_QUOTES,'UTF-8') ?>"></div>
<button id="btnSaveSmtp" type="button" class="btn btn-red">Enregistrer</button>
</div>
</div>
<script>
(()=>{
const sidebar=document.querySelector('#sidebar .sidebar-servers-container');
if(sidebar){const b=document.createElement('button');b.type='button';b.className='btn btn-blue all-disks-link param-nav-btn';b.dataset.param='smtp';b.textContent='Emails / SMTP';sidebar.appendChild(b);}
document.getElementById('btnSaveSmtp').addEventListener('click',async()=>{
const b=document.getElementById('btnSaveSmtp'),fd=new FormData();
fd.append('action','save_smtp');
fd.append('csrf_token',document.querySelector('meta[name="csrf-token"]').content);
fd.append('enabled',document.getElementById('smtpEnabled').checked?'1':'0');
fd.append('auth',document.getElementById('smtpAuth').checked?'1':'0');
for(const [key,id] of Object.entries({host:'smtpHost',port:'smtpPort',encryption:'smtpEncryption',username:'smtpUsername',password:'smtpPassword',from_email:'smtpFromEmail',from_name:'smtpFromName'}))fd.append(key,document.getElementById(id).value);
b.disabled=true;
try{
const response=await fetch(window.location.href,{method:'POST',body:fd}),data=await response.json();
if(!data.success)throw new Error(data.error||'Enregistrement impossible');
alert('Configuration SMTP enregistrée');
location.reload();
}catch(e){alert(e.message);}finally{b.disabled=false;}
});
})();
</script>
<?php
$authCfgFile='/var/www/common/auth_config.json';
$authCfg=file_exists($authCfgFile)?(json_decode((string)file_get_contents($authCfgFile),true)?:[]):[];
$authMode=$authCfg['auth_mode']??(!empty($authCfg['local_admin']['enabled'])?'local':'ldap');
$localUsers=$authCfg['local_users']??[];
if(empty($localUsers)&&!empty($authCfg['local_admin']['username'])){$localUsers=[['username'=>$authCfg['local_admin']['username'],'password_hash'=>$authCfg['local_admin']['password_hash']??'']];}
$ldapCfg=$authCfg['ldap']??[];
?>
<div id="view-admin" class="view-section param-view <?= $activeTab === 'admin' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1>Admin - Accès Supervision</h1>
<h3>Comptes locaux</h3>
<table class="table-servers-config" id="tableAdminUsers">
<thead><tr><th>Utilisateur</th><th>Mot de passe</th><th>Action</th></tr></thead>
<tbody>
<?php foreach($localUsers as $lu): ?>
<tr class="admin-user-row">
<td><input type="text" class="table-input admin-username" value="<?= htmlspecialchars((string)($lu['username']??''),ENT_QUOTES,'UTF-8') ?>" placeholder="ex: admin"></td>
<td><input type="password" class="table-input admin-password" placeholder="•••••••• (inchangé)"></td>
<td class="text-center"><button type="button" class="btn-trash" onclick="this.closest('tr').remove()">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" id="btnAddAdminUser" class="btn btn-blue">+ Ajouter un compte local</button>
<hr class="section-divider">
<h3>Paramètres Active Directory / LDAP</h3>
<div class="modal-section"><label>Domaine AD</label><input id="adminLdapDomain" class="field-input" value="<?= htmlspecialchars((string)($ldapCfg['domain']??''),ENT_QUOTES,'UTF-8') ?>" placeholder="ex: exemple.local"></div>
<div class="modal-section"><label>Port</label><input id="adminLdapPort" type="number" min="1" max="65535" class="field-input" value="<?= (int)($ldapCfg['port']??389) ?>"></div>
<?php $ldapAllowed=$ldapCfg['allowed_users']??(!empty($ldapCfg['user_group'])?[$ldapCfg['user_group']]:[]); ?>
<h3>Utilisateurs / Groupes AD autorisés</h3>
<table class="table-servers-config" id="tableLdapAllowed">
<thead><tr><th>Utilisateur ou Groupe AD</th><th>Action</th></tr></thead>
<tbody>
<?php foreach($ldapAllowed as $la): ?>
<tr class="ldap-allowed-row">
<td><input type="text" class="table-input ldap-allowed-input" value="<?= htmlspecialchars((string)$la,ENT_QUOTES,'UTF-8') ?>" placeholder="ex: GG_Supervision ou jdupont"></td>
<td class="text-center"><button type="button" class="btn-trash" onclick="this.closest('tr').remove()">🗑️</button></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<button type="button" id="btnAddLdapAllowed" class="btn btn-blue">+ Ajouter un utilisateur / groupe AD</button>
<hr class="section-divider">
<button id="btnSaveAdminAuth" type="button" class="btn btn-red">Enregistrer</button>
</div>
</div>
<script>
(()=>{
const sidebar=document.querySelector('#sidebar .sidebar-servers-container');
if(sidebar){const b=document.createElement('button');b.type='button';b.className='btn btn-blue all-disks-link param-nav-btn';b.dataset.param='admin';b.textContent='Admin';sidebar.appendChild(b);}
document.getElementById('btnAddAdminUser').addEventListener('click',()=>{
const tr=document.createElement('tr');tr.className='admin-user-row';
tr.innerHTML='<td><input type="text" class="table-input admin-username" placeholder="ex: admin2"></td><td><input type="password" class="table-input admin-password" placeholder="Mot de passe"></td><td class="text-center"><button type="button" class="btn-trash" onclick="this.closest(\'tr\').remove()">🗑️</button></td>';
document.querySelector('#tableAdminUsers tbody').appendChild(tr);
});
document.getElementById('btnAddLdapAllowed').addEventListener('click',()=>{
const tr=document.createElement('tr');tr.className='ldap-allowed-row';
tr.innerHTML='<td><input type="text" class="table-input ldap-allowed-input" placeholder="ex: GG_Supervision ou jdupont"></td><td class="text-center"><button type="button" class="btn-trash" onclick="this.closest(\'tr\').remove()">🗑️</button></td>';
document.querySelector('#tableLdapAllowed tbody').appendChild(tr);
});
document.getElementById('btnSaveAdminAuth').addEventListener('click',async()=>{
const b=document.getElementById('btnSaveAdminAuth'),fd=new FormData(),users=[],ldapAllowed=[];
document.querySelectorAll('#tableAdminUsers tbody tr').forEach(tr=>{
const u=tr.querySelector('.admin-username').value.trim(),p=tr.querySelector('.admin-password').value;
if(u!=='')users.push({username:u,password:p});
});
document.querySelectorAll('#tableLdapAllowed tbody tr').forEach(tr=>{
const v=tr.querySelector('.ldap-allowed-input').value.trim();
if(v!=='')ldapAllowed.push(v);
});
fd.append('action','save_admin_auth');
fd.append('csrf_token',document.querySelector('meta[name="csrf-token"]').content);
fd.append('local_users',JSON.stringify(users));
fd.append('ldap_allowed',JSON.stringify(ldapAllowed));
fd.append('ldap_server',document.getElementById('adminLdapServer')?.value||'');
fd.append('ldap_port',document.getElementById('adminLdapPort')?.value||'389');
fd.append('ldap_domain',document.getElementById('adminLdapDomain')?.value||'');
fd.append('ldap_base_dn',document.getElementById('adminLdapBaseDn')?.value||'');
b.disabled=true;
try{
const r=await fetch(window.location.href,{method:'POST',body:fd}),d=await r.json();
if(!d.success)throw new Error(d.error||'Enregistrement impossible');
alert('Accès enregistrés');location.reload();
}catch(e){alert(e.message);}finally{b.disabled=false;}
});
})();
</script>
<div id="view-langue" class="view-section param-view <?= $activeTab === 'langue' ? '' : 'view-hidden' ?>">
<div class="stat-card">
<h1><?= __('lang_settings_title', 'Langue') ?></h1>
<p><?= __('lang_settings_desc', "Choisir la langue de l'interface.") ?></p>
<div class="lang-selector-vertical">
<a href="?lang=de" class="btn btn-lang <?= ($currentLang === 'de') ? 'btn-blue' : 'btn-gray' ?>">🇩🇪 &nbsp;&nbsp;Deutsch</a>
<a href="?lang=en" class="btn btn-lang <?= ($currentLang === 'en') ? 'btn-blue' : 'btn-gray' ?>">🇬🇧 &nbsp;&nbsp;English</a>
<a href="?lang=es" class="btn btn-lang <?= ($currentLang === 'es') ? 'btn-blue' : 'btn-gray' ?>">🇪🇸 &nbsp;&nbsp;Español</a>
<a href="?lang=fr" class="btn btn-lang <?= ($currentLang === 'fr') ? 'btn-blue' : 'btn-gray' ?>">🇫🇷 &nbsp;&nbsp;Français</a>
<a href="?lang=it" class="btn btn-lang <?= ($currentLang === 'it') ? 'btn-blue' : 'btn-gray' ?>">🇮🇹 &nbsp;&nbsp;Italiano</a>
<a href="?lang=nl" class="btn btn-lang <?= ($currentLang === 'nl') ? 'btn-blue' : 'btn-gray' ?>">🇳🇱 &nbsp;&nbsp;Nederlands</a>
<a href="?lang=pt" class="btn btn-lang <?= ($currentLang === 'pt') ? 'btn-blue' : 'btn-gray' ?>">🇵🇹 &nbsp;&nbsp;Português</a>
</div>
</div>
</div>

<div id="snmpModal" class="modal-overlay modal-overlay-snmp view-hidden" role="dialog" aria-modal="true">
<div class="modal-card modal-card-snmp">
<div class="modal-header">
<h2><?= __('snmp_config_title', 'Configuration SNMP') ?></h2>
<button type="button" id="btnCloseSnmpX" class="modal-close-btn" aria-label="Fermer">✕</button>
</div>
<div class="modal-section">
<label><strong><?= __('label_snmp_version', 'Version SNMP') ?></strong></label>
<select id="snmpInputVersion" class="field-select">
<option value="1">SNMP v1</option>
<option value="2c">SNMP v2c</option>
<option value="3">SNMP v3</option>
</select>
</div>
<div class="modal-section">
<label><strong><?= __('label_snmp_community', 'Community / Mot de passe') ?></strong></label>
<input type="text" id="snmpInputCommunity" class="field-input" placeholder="ex: public">
</div>
<div id="snmpV3Fields" class="view-hidden">
<div class="modal-section">
<label><strong>Nom d’utilisateur SNMPv3</strong></label>
<input type="text" id="snmpInputUsername" class="field-input" autocomplete="off">
</div>
<div class="modal-section">
<label><strong>Mot de passe d'authentification SNMPv3</strong></label>
<input type="password" id="snmpInputAuthPassword" class="field-input" autocomplete="new-password" placeholder="laisser vide pour conserver">
</div>
<div class="modal-section">
<label><strong>Mot de passe de confidentialité (optionnel)</strong></label>
<input type="password" id="snmpInputPrivacyPassword" class="field-input" autocomplete="new-password" placeholder="laisser vide pour conserver">
</div>
<div class="modal-section">
<label><strong>Protocole d'authentification</strong></label>
<select id="snmpInputAuthProto" class="field-input"><option value="MD5">MD5</option><option value="SHA" selected>SHA</option><option value="SHA-224">SHA-224</option><option value="SHA-256">SHA-256</option><option value="SHA-384">SHA-384</option><option value="SHA-512">SHA-512</option></select>
</div>
<div class="modal-section">
<label><strong>Protocole de confidentialité</strong></label>
<select id="snmpInputPrivProto" class="field-input"><option value="DES">DES</option><option value="AES" selected>AES</option><option value="AES-192">AES-192</option><option value="AES-256">AES-256</option></select>
</div>
</div>
<div class="modal-section">
<label><strong><?= __('label_snmp_oid', 'OID') ?></strong></label>
<input type="text" id="snmpInputOid" class="field-input" placeholder="ex: 1.3.6.1.2.1.1.1.1.0">
</div>
<div class="modal-grid-gap">
<button type="button" id="btnApplySnmp" class="modal-btn modal-btn-apply">Appliquer</button>
<button type="button" id="btnCloseSnmp" class="modal-btn modal-btn-cancel">Annuler</button>
</div>
</div>
</div>
<div id="wolModal" class="modal-overlay modal-overlay-wol view-hidden" role="dialog" aria-modal="true">
<div class="modal-card modal-card-wol">
<div class="modal-header">
<h2><?= __('wol_modal_title', 'Nouveau Relais Wake-on-LAN') ?></h2>
<button type="button" id="btnCloseWolModalX" class="modal-close-btn" aria-label="Fermer">✕</button>
</div>
<div class="modal-grid">
<div>
<div class="modal-section">
<label><strong><?= __('label_relay_name_site', 'Nom du relais / Site') ?></strong></label>
<input type="text" id="wolInputName" class="field-input" placeholder="ex: Relais Charleroi">
</div>
<div class="modal-section">
<label><strong><?= __('label_remote_linux_ip', 'IP de la machine Linux') ?></strong></label>
<input type="text" id="wolInputIp" class="field-input" placeholder="ex: 10.102.0.50">
</div>
<div class="modal-section">
<label><strong><?= __('label_subnets_served', 'Sous-réseaux desservis (CIDR)') ?></strong></label>
<input type="text" id="wolInputSubnets" class="field-input" placeholder="ex: 10.102.0.0/24, 10.102.10.0/24">
</div>
<div class="modal-section">
<label><strong><?= __('label_remote_linux_user', 'Utilisateur Linux') ?></strong></label>
<input type="text" id="wolInputUser" value="user" class="field-input" placeholder="ex: user">
</div>
<div class="modal-section">
<label><strong><?= __('label_remote_sudo_pass', 'Mot de passe sudo') ?></strong></label>
<input type="password" id="wolInputPassword" class="field-input" placeholder="">
</div>
</div>
<div>
<label class="modal-label-strong">Console :</label>
<div id="wolConsole" class="field-input-mono ssh-console-output">Prêt...</div>
</div>
</div>
<div class="modal-grid-gap">
<button type="button" id="btnDeployWol" class="modal-btn modal-btn-wol-deploy">🚀 Déployer le relais</button>
<button type="button" id="btnCloseWolModal" class="modal-btn modal-btn-cancel">Annuler</button>
</div>
</div>
</div>
<div id="sshModal" class="modal-overlay modal-overlay-wol view-hidden">
<div class="modal-card modal-card-wol"><div class="modal-header">
<h2>Déploiement Clé SSH : <span id="sshModalTarget"></span></h2>
<button type="button" id="btnHeaderCloseSsh" class="modal-close-btn">✕</button></div>
<div class="modal-grid"><div><div class="modal-section">
<label><strong>IP distante :</strong></label>
<input type="text" id="sshInputIp" class="field-input" readonly></div>
<div class="modal-section"><label><strong>Profil SSH :</strong></label>
<select id="sshProfileSelect" class="field-input"><option value="">-- Choisir un compte --</option>
<?php foreach ($sshAccounts as $ssh): ?><option value="<?= htmlspecialchars($ssh['user'] ?? '') ?>"><?= htmlspecialchars($ssh['name'] ?? $ssh['user']) ?></option><?php endforeach; ?></select></div>
<input type="hidden" id="sshInputLocalUser" value="neovision"><div class="modal-section">
<label><strong>Utilisateur distant :</strong></label>
<input type="text" id="sshInputUser" class="field-input"></div><div class="modal-section">
<label><strong>Mot de passe distant :</strong></label>
<input type="password" id="sshInputPassword" class="field-input"></div></div>
<div class="flex-col"><label class="modal-label-strong"><strong>Console :</strong></label>
<div id="sshConsole" class="field-input-mono ssh-console-output">Prêt...</div></div></div>
<div class="modal-grid-gap">
<button type="button" id="btnRunSsh" class="modal-btn modal-btn-wol-deploy">🚀 Déployer la clé</button>
<button type="button" id="btnCloseSsh" class="modal-btn modal-btn-cancel">Fermer</button></div></div></div>
<div id="winModal" class="modal-overlay view-hidden"><div class="modal-card"><div class="modal-header"><h2>Compte Windows : <span id="winModalTarget"></span></h2><button type="button" id="btnHeaderCloseWin" class="modal-close-btn">✕</button></div><div class="modal-grid"><div class="modal-section"><label>Profil enregistré :</label><select id="winAccountSelect" class="field-input"><option value="">-- Saisie manuelle --</option><?php foreach ($winrmAccounts as $win): ?><option value="<?= htmlspecialchars($win['id'] ?? '') ?>" data-user="<?= htmlspecialchars(($win['domain'] ? $win['domain'] . '\\' : '') . $win['user']) ?>" data-enc="<?= htmlspecialchars($win['enc_password'] ?? '') ?>"><?= htmlspecialchars($win['name'] ?? $win['user']) ?></option><?php endforeach; ?></select></div><div class="modal-section"><label>Utilisateur (domaine\user) :</label><input type="text" id="winInputUser" class="field-input"></div><div class="modal-section"><label>Mot de passe :</label><input type="password" id="winInputPassword" class="field-input"></div></div><div class="modal-grid-gap"><button type="button" id="btnApplyWin" class="modal-btn modal-btn-wol-deploy">Appliquer</button><button type="button" id="btnCloseWinModal" class="modal-btn modal-btn-cancel">Fermer</button></div></div></div>
<button type="button" id="backToTop" aria-label="Retour en haut"><span>↑</span></button>
<script src="/assets/darkmode.js"></script>
<script src="/assets/js/param-ui.js"></script>
<script src="/assets/js/param-servers.js?v=<?= time() ?>"></script>
</body>
</html>
