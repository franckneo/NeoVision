<?php
const CV_SMTP_CONFIG='/opt/supervision/data/mail_config.json';
function cvSmtpDefaults(){
return ['enabled'=>false,'host'=>'','port'=>587,'encryption'=>'starttls','auth'=>false,'username'=>'','password'=>'','from_email'=>'supervision@domain.com','from_name'=>'Supervision Domain'];
}
function cvSmtpValidate($c){
$c=array_merge(cvSmtpDefaults(),$c);
foreach(['enabled','auth'] as $key)$c[$key]=filter_var($c[$key],FILTER_VALIDATE_BOOLEAN);
foreach(['host','username','from_email','from_name','encryption'] as $key)$c[$key]=trim((string)$c[$key]);
$c['password']=(string)$c['password'];
$c['port']=filter_var($c['port'],FILTER_VALIDATE_INT);
if($c['port']===false||$c['port']<1||$c['port']>65535)throw new RuntimeException('Port SMTP invalide');
if(!in_array($c['encryption'],['none','starttls','implicit'],true))throw new RuntimeException('Chiffrement SMTP invalide');
if(!filter_var($c['from_email'],FILTER_VALIDATE_EMAIL))throw new RuntimeException('Adresse expéditeur invalide');
foreach(['host','username','password','from_email','from_name'] as $key)if(preg_match('/[\r\n]/',$c[$key]))throw new RuntimeException('Champ SMTP invalide');
if($c['host']!==''&&!filter_var($c['host'],FILTER_VALIDATE_IP)&&!preg_match('/\A[a-z0-9.-]+\z/i',$c['host']))throw new RuntimeException('Hôte SMTP invalide');
if($c['enabled']&&$c['host']==='')throw new RuntimeException('Hôte SMTP obligatoire');
if($c['enabled']&&$c['auth']&&($c['username']===''||$c['password']===''))throw new RuntimeException('Identifiants SMTP obligatoires');
if($c['enabled']&&$c['auth']&&$c['encryption']==='none')throw new RuntimeException('Activez TLS pour utiliser une authentification SMTP');
return $c;
}
function cvSmtpKey(){
if(!extension_loaded('openssl'))throw new RuntimeException('Extension PHP OpenSSL absente');
$raw=@file_get_contents('/opt/supervision/secret.key');
if($raw===false)throw new RuntimeException('Lecture de la clé principale impossible');
$key=base64_decode(strtr(trim($raw),'-_','+/'),true);
if($key===false||strlen($key)!==32)throw new RuntimeException('Clé principale invalide');
return hash_hkdf('sha256',$key,32,'neovision-smtp-aes256gcm-v1');
}
function cvSmtpEncrypt($password){
if($password==='')return '';
$key=cvSmtpKey();
$iv=random_bytes(12);
$tag='';
$encrypted=openssl_encrypt($password,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'neovision-smtp',16);
if($encrypted===false)throw new RuntimeException('Chiffrement du mot de passe SMTP impossible');
return 'enc:v1:'.base64_encode($iv.$tag.$encrypted);
}
function cvSmtpDecrypt($password){
if($password==='')return '';
if(strncmp($password,'enc:v1:',7)!==0)return $password;
$data=base64_decode(substr($password,7),true);
if($data===false||strlen($data)<29)throw new RuntimeException('Mot de passe SMTP chiffré invalide');
$key=cvSmtpKey();
$plain=openssl_decrypt(substr($data,28),'aes-256-gcm',$key,OPENSSL_RAW_DATA,substr($data,0,12),substr($data,12,16),'neovision-smtp');
if($plain===false)throw new RuntimeException('Déchiffrement SMTP impossible : clé incorrecte ou données altérées');
return $plain;
}
function cvSmtpLoad(){
if(!is_file(CV_SMTP_CONFIG))return cvSmtpDefaults();
$raw=file_get_contents(CV_SMTP_CONFIG);
if($raw===false)throw new RuntimeException('Lecture du JSON SMTP impossible');
$c=json_decode($raw,true);
if(json_last_error()!==JSON_ERROR_NONE||!is_array($c))throw new RuntimeException('JSON SMTP invalide');
$c['password']=cvSmtpDecrypt((string)($c['password']??''));
return cvSmtpValidate($c);
}
function cvSmtpSave($c){
$c=cvSmtpValidate($c);
$c['password']=cvSmtpEncrypt($c['password']);
$json=json_encode($c,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
$tmp=tempnam(dirname(CV_SMTP_CONFIG),'.smtp-');
if($tmp===false)throw new RuntimeException('Création du JSON SMTP impossible');
try{
if(!chmod($tmp,0640)||file_put_contents($tmp,$json,LOCK_EX)===false||!rename($tmp,CV_SMTP_CONFIG))throw new RuntimeException('Enregistrement du JSON SMTP impossible');
}finally{if(is_file($tmp))unlink($tmp);}
}
function cvSmtpWrite($s,$data){
$length=strlen($data);
for($offset=0;$offset<$length;){
$n=fwrite($s,substr($data,$offset));
if($n===false||$n===0)throw new RuntimeException('Écriture SMTP impossible');
$offset+=$n;
}
}
function cvSmtpReply($s,$expected){
$first=null;
for($i=0;$i<100;$i++){
$line=fgets($s,4096);
if($line===false)throw new RuntimeException('Connexion SMTP interrompue ou délai dépassé');
if(!preg_match('/^(\d{3})([ -])/',$line,$m))throw new RuntimeException('Réponse SMTP invalide');
$code=(int)$m[1];
if($first===null)$first=$code;
if($first!==$code)throw new RuntimeException('Réponse SMTP incohérente');
if($m[2]===' '){
if(!in_array($code,$expected,true))throw new RuntimeException('Refus SMTP : '.trim($line));
return;
}
}
throw new RuntimeException('Réponse SMTP trop longue');
}
function cvSmtpCommand($s,$command,$expected){
if(preg_match('/[\r\n]/',$command))throw new RuntimeException('Commande SMTP invalide');
cvSmtpWrite($s,$command."\r\n");
cvSmtpReply($s,$expected);
}
function cvSmtpSend($recipient,$subject,$message){
$c=cvSmtpLoad();
if(!$c['enabled'])throw new RuntimeException('Envoi SMTP désactivé');
if(!filter_var($recipient,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n]/',$recipient))throw new RuntimeException('Destinataire invalide');
$host=$c['host'];
$address=filter_var($host,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)?'['.$host.']':$host;
$context=stream_context_create(['ssl'=>['peer_name'=>$host,'verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]]);
$scheme=$c['encryption']==='implicit'?'ssl://':'tcp://';
$errno=0;$errstr='';
$s=@stream_socket_client($scheme.$address.':'.$c['port'],$errno,$errstr,15,STREAM_CLIENT_CONNECT,$context);
if(!$s)throw new RuntimeException('Connexion SMTP impossible : erreur '.$errno);
stream_set_timeout($s,20);
try{
cvSmtpReply($s,[220]);
$ehlo=gethostname()?:'localhost';
if(!preg_match('/\A[a-z0-9.-]+\z/i',$ehlo))$ehlo='localhost';
cvSmtpCommand($s,'EHLO '.$ehlo,[250]);
if($c['encryption']==='starttls'){
cvSmtpCommand($s,'STARTTLS',[220]);
if(stream_socket_enable_crypto($s,true,STREAM_CRYPTO_METHOD_TLS_CLIENT)!==true)throw new RuntimeException('Négociation TLS impossible');
cvSmtpCommand($s,'EHLO '.$ehlo,[250]);
}
if($c['auth']){
cvSmtpCommand($s,'AUTH LOGIN',[334]);
cvSmtpCommand($s,base64_encode($c['username']),[334]);
cvSmtpCommand($s,base64_encode($c['password']),[235]);
}
cvSmtpCommand($s,'MAIL FROM:<'.$c['from_email'].'>',[250]);
cvSmtpCommand($s,'RCPT TO:<'.$recipient.'>',[250,251]);
cvSmtpCommand($s,'DATA',[354]);
$name=$c['from_name']!==''?'=?UTF-8?B?'.base64_encode($c['from_name']).'?= ':'';
$headers='From: '.$name.'<'.$c['from_email'].">\r\n";
$headers.='Reply-To: '.$c['from_email']."\r\nTo: ".$recipient."\r\n";
$headers.='Subject: =?UTF-8?B?'.base64_encode($subject)."?=\r\n";
$headers.='Date: '.date(DATE_RFC2822)."\r\n";
$headers.="MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
$body=chunk_split(base64_encode(preg_replace('/\r\n|\r|\n/',"\r\n",$message)),76,"\r\n");
cvSmtpWrite($s,$headers."\r\n".$body.".\r\n");
cvSmtpReply($s,[250]);
try{cvSmtpCommand($s,'QUIT',[221]);}catch(Throwable $e){}
return true;
}finally{fclose($s);}
}
