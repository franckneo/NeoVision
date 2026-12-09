<?php
function ldapLogin(string $username,string $password): bool
{
    $ldap_domain='domain.local';
    $ldap_user_group='CN=IT,OU=Groups,DC=domain,DC=local';
    $ldap_dn='DC=domain,DC=local';
    if($username===''||$password===''){return false;}
    $records=@dns_get_record('_ldap._tcp.dc._msdcs.'.$ldap_domain,DNS_SRV);
    if(!$records){return false;}
    usort($records,fn($a,$b)=>($a['pri']??0)<=>($b['pri']??0));
    foreach($records as $record){
        $host=rtrim((string)($record['target']??''),'.');
        $port=(int)($record['port']??389);
        if($host===''||$port<1){continue;}
        $conn=@ldap_connect('ldap://'.$host.':'.$port);
        if(!$conn){continue;}
        ldap_set_option($conn,LDAP_OPT_PROTOCOL_VERSION,3);
        ldap_set_option($conn,LDAP_OPT_REFERRALS,0);
        ldap_set_option($conn,LDAP_OPT_NETWORK_TIMEOUT,5);
        if(!@ldap_start_tls($conn)){
            ldap_close($conn);
            continue;
        }
        if(!@ldap_bind($conn,$username.'@'.$ldap_domain,$password)){
            ldap_close($conn);
            continue;
        }
        $safe_username=ldap_escape($username,'',LDAP_ESCAPE_FILTER);
        $safe_group=ldap_escape($ldap_user_group,'',LDAP_ESCAPE_FILTER);
        $search=@ldap_search($conn,$ldap_dn,'(&(sAMAccountName='.$safe_username.')(memberOf:1.2.840.113556.1.4.1941:='.$safe_group.'))');
        $entries=$search?@ldap_get_entries($conn,$search):false;
        ldap_close($conn);
        return is_array($entries)&&($entries['count']??0)>0;
    }
    return false;
}
