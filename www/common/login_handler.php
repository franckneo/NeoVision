<?php
function ldapLogin(string $username, string $password): bool {
    if ($username === '' || $password === '') { return false; }
    $cfgFile = '/var/www/common/auth_config.json';
    $cfg = file_exists($cfgFile) ? json_decode((string)file_get_contents($cfgFile), true) : [];
    if (!empty($cfg['local_admin']['enabled'])) {
        return hash_equals((string)($cfg['local_admin']['username'] ?? ''), $username) && password_verify($password, (string)($cfg['local_admin']['password_hash'] ?? ''));
    }
    $ldap_domain = (string)($cfg['ldap']['domain'] ?? 'domain.local');
    $ldap_user_group = (string)($cfg['ldap']['user_group'] ?? '');
    $ldap_dn = (string)($cfg['ldap']['base_dn'] ?? '');
    $ldap_server = (string)($cfg['ldap']['server'] ?? '');
    $ldap_port = (int)($cfg['ldap']['port'] ?? 389);
    if ($ldap_domain === '' || $ldap_dn === '') { return false; }
    $targets = [];
    if ($ldap_server !== '') {
        $targets[] = ['host' => $ldap_server, 'port' => $ldap_port > 0 ? $ldap_port : 389];
    } else {
        $records = @dns_get_record('_ldap._tcp.dc._msdcs.' . $ldap_domain, DNS_SRV);
        if (!$records) { return false; }
        usort($records, fn($a, $b) => ($a['pri'] ?? 0) <=> ($b['pri'] ?? 0));
        foreach ($records as $r) {
            $h = rtrim((string)($r['target'] ?? ''), '.');
            $p = (int)($r['port'] ?? 389);
            if ($h !== '' && $p > 0) { $targets[] = ['host' => $h, 'port' => $p]; }
        }
    }
    foreach ($targets as $t) {
        $conn = @ldap_connect('ldap://' . $t['host'] . ':' . $t['port']);
        if (!$conn) { continue; }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, 5);
        if (!@ldap_start_tls($conn) || !@ldap_bind($conn, $username . '@' . $ldap_domain, $password)) {
            ldap_close($conn);
            continue;
        }
        if ($ldap_user_group === '') { ldap_close($conn); return true; }
        $safe_user = ldap_escape($username, '', LDAP_ESCAPE_FILTER);
        $safe_group = ldap_escape($ldap_user_group, '', LDAP_ESCAPE_FILTER);
        $search = @ldap_search($conn, $ldap_dn, '(&(sAMAccountName=' . $safe_user . ')(memberOf:1.2.840.113556.1.4.1941:=' . $safe_group . '))');
        $entries = $search ? @ldap_get_entries($conn, $search) : false;
        ldap_close($conn);
        return is_array($entries) && ($entries['count'] ?? 0) > 0;
    }
    return false;
}
