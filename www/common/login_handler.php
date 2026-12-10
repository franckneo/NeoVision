<?php
function ldapLogin(string $username, string $password): bool {
    if ($username === '' || $password === '') { return false; }
    $cfgFile = '/var/www/common/auth_config.json';
    $cfg = file_exists($cfgFile) ? json_decode((string)file_get_contents($cfgFile), true) : [];
    $localUsers = is_array($cfg['local_users'] ?? null) ? $cfg['local_users'] : [];
    if (empty($localUsers) && !empty($cfg['local_admin']['enabled'])) { $localUsers = [$cfg['local_admin']]; }
    foreach ($localUsers as $u) {
        if (hash_equals((string)($u['username'] ?? ''), $username) && password_verify($password, (string)($u['password_hash'] ?? ''))) { return true; }
    }
    $ldap = $cfg['ldap'] ?? [];
    if (empty($ldap['enabled']) && empty($ldap['domain'])) { return false; }
    $ldap_domain = trim((string)($ldap['domain'] ?? ''));
    if ($ldap_domain === '') { return false; }
    $ldap_dn = trim((string)($ldap['base_dn'] ?? ''));
    if ($ldap_dn === '') { $ldap_dn = implode(',', array_map(fn($p) => 'DC=' . $p, explode('.', $ldap_domain))); }
    $ldap_server = trim((string)($ldap['server'] ?? ''));
    $ldap_port = (int)($ldap['port'] ?? 389);
    $allowed = is_array($ldap['allowed_users'] ?? null) ? $ldap['allowed_users'] : [];
    if (empty($allowed) && !empty($ldap['user_group'])) { $allowed = [(string)$ldap['user_group']]; }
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
        if (empty($allowed)) { ldap_close($conn); return true; }
        $safe_user = ldap_escape($username, '', LDAP_ESCAPE_FILTER);
        foreach ($allowed as $entry) {
            $entry = trim((string)$entry);
            if ($entry === '') { continue; }
            if (strcasecmp($entry, $username) === 0) { ldap_close($conn); return true; }
            if (str_contains($entry, '=')) {
                $groupDn = preg_match('/,?\s*DC=/i', $entry) ? $entry : $entry . ',' . $ldap_dn;
                $safe_group = ldap_escape($groupDn, '', LDAP_ESCAPE_FILTER);
                $search = @ldap_search($conn, $ldap_dn, '(&(sAMAccountName=' . $safe_user . ')(memberOf:1.2.840.113556.1.4.1941:=' . $safe_group . '))');
                $entries = $search ? @ldap_get_entries($conn, $search) : false;
                if (is_array($entries) && ($entries['count'] ?? 0) > 0) { ldap_close($conn); return true; }
            } else {
                $safe_entry = ldap_escape($entry, '', LDAP_ESCAPE_FILTER);
                $gSearch = @ldap_search($conn, $ldap_dn, '(&(objectClass=group)(sAMAccountName=' . $safe_entry . '))', ['distinguishedname']);
                $gEntries = $gSearch ? @ldap_get_entries($conn, $gSearch) : false;
                if (is_array($gEntries) && ($gEntries['count'] ?? 0) > 0 && !empty($gEntries[0]['distinguishedname'][0])) {
                    $safe_group = ldap_escape($gEntries[0]['distinguishedname'][0], '', LDAP_ESCAPE_FILTER);
                    $search = @ldap_search($conn, $ldap_dn, '(&(sAMAccountName=' . $safe_user . ')(memberOf:1.2.840.113556.1.4.1941:=' . $safe_group . '))');
                    $entries = $search ? @ldap_get_entries($conn, $search) : false;
                    if (is_array($entries) && ($entries['count'] ?? 0) > 0) { ldap_close($conn); return true; }
                }
            }
        }
        ldap_close($conn);
        return false;
    }
    return false;
}
