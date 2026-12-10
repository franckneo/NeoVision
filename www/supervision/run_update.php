<?php
require_once '/var/www/common/init.php';
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
header('Content-Type: application/json');
if(empty($_SESSION['loggedin'])){http_response_code(403);exit(json_encode(['success'=>false,'error'=>'unauthorized']));}
check_csrf();
$command='/usr/bin/sudo -n -H -u neovision /opt/supervision/venv/bin/python /opt/supervision/scripts/update_lstatus.py';
shell_exec("nohup $command > /dev/null 2>&1 < /dev/null &");
echo json_encode(['success'=>true]);
