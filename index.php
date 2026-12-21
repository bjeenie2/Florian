<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'none'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
const BASE='https://games.floriandesmet.be/index.php';
const COOKIE='fg_remember';
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
ini_set('session.use_strict_mode','1');session_start();
function e($s){return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function token(){return bin2hex(random_bytes(32));}
function digest($s){return hash('sha256',$s);}
function go($p=''){header('Location: '.BASE.$p, true,303);exit;}
function cookie($v,$t){setcookie(COOKIE,$v,['expires'=>$t,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);}
function q($sql,$args=[]){global $db;$s=$db->prepare($sql);$s->execute($args);return $s;}
function row($sql,$args=[]){return q($sql,$args)->fetch(PDO::FETCH_ASSOC)?:null;}
function mailLink($email,$subject,$url){return @mail($email,$subject,"Open deze persoonlijke link:\n".$url."\nDeel deze link niet met anderen.",'From: Florian Games <no-reply@floriandesmet.be>');}
function fail($s){throw new RuntimeException($s);}
function email($s){$s=strtolower(trim($s));if(!filter_var($s,FILTER_VALIDATE_EMAIL)||strlen($s)>254)fail('Ongeldig e-mailadres.');return $s;}
function password($s){if(strlen($s)<12||strlen($s)>72)fail('Gebruik 12 tot 72 tekens voor je wachtwoord.');return password_hash($s,PASSWORD_DEFAULT);}
function role($s){if(!in_array($s,['member','beta','admin'],true))fail('Ongeldige rol.');return $s;}
function login($u,$remember=false){session_regenerate_id(true);$_SESSION['uid']=$u['id'];$_SESSION['version']=$u['version'];if($remember){$t=token();q('INSERT INTO remember VALUES(?,?,?)',[digest($t),$u['id'],time()+2592000]);cookie($t,time()+2592000);}}
function revoke($id){q('DELETE FROM remember WHERE uid=?',[$id]);q('UPDATE users SET version=version+1 WHERE id=?',[$id]);}
function rate($key,$max=8){$k=digest($key);$now=time();q('DELETE FROM limits WHERE until_time<?',[$now]);q('INSERT INTO limits VALUES(?,1,?) ON CONFLICT(k) DO UPDATE SET hits=hits+1',[$k,$now+900]);if((int)row('SELECT hits FROM limits WHERE k=?',[$k])['hits']>$max)fail('Te veel pogingen. Probeer over 15 minuten opnieuw.');}
function issue($kind,$email,$role='member',$uid=null){$t=token();q('INSERT INTO links VALUES(?,?,?,?,?,?)',[digest($t),$kind,$email,$role,$uid,time()+($kind==='reset'?3600:604800)]);return BASE.'?page='.$kind.'&token='.$t;}
try{
$root=realpath($_SERVER['DOCUMENT_ROOT']??__DIR__);
$dir=dirname($root).'/.florian-games-private';
if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new Exception('storage');
if(!is_writable($dir))throw new Exception('storage');
$db=new PDO('sqlite:'.$dir.'/portal.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS users(id INTEGER PRIMARY KEY,email TEXT UNIQUE NOT NULL,name TEXT NOT NULL,pass TEXT NOT NULL,role TEXT NOT NULL,active INTEGER DEFAULT 1,version INTEGER DEFAULT 1);
CREATE TABLE IF NOT EXISTS remember(hash TEXT PRIMARY KEY,uid INTEGER REFERENCES users(id) ON DELETE CASCADE,expires INTEGER);
CREATE TABLE IF NOT EXISTS links(hash TEXT PRIMARY KEY,kind TEXT,email TEXT,role TEXT,uid INTEGER,expires INTEGER);
CREATE TABLE IF NOT EXISTS limits(k TEXT PRIMARY KEY,hits INTEGER,until_time INTEGER);
CREATE TABLE IF NOT EXISTS games(id INTEGER PRIMARY KEY,title TEXT NOT NULL,description TEXT NOT NULL,filename TEXT NOT NULL,visibility TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS game_scores(id INTEGER PRIMARY KEY,uid INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,slug TEXT NOT NULL,score INTEGER NOT NULL,played_at INTEGER NOT NULL);
CREATE TABLE IF NOT EXISTS player_streaks(uid INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,current_streak INTEGER NOT NULL DEFAULT 0,best_streak INTEGER NOT NULL DEFAULT 0,last_play_date TEXT);');
$guestEmail='public-player@floriandesmet.be';
$guest=row('SELECT * FROM users WHERE email=?',[$guestEmail]);
if(!$guest){
 q('INSERT INTO users(email,name,pass,role,active) VALUES(?,?,?,?,1)',[$guestEmail,'floriandesmet.be',password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT),'member']);
}
}catch(Throwable $ex){http_response_code(503);exit('Portalconfiguratie vereist. Controleer PHP PDO SQLite en de schrijfbare privemap buiten de documentroot.');}
$_SESSION['csrf']??=token();
$u=null;$msg='';$error='';$link='';
if(isset($_SESSION['uid'])){$u=row('SELECT * FROM users WHERE id=? AND active=1 AND version=?',[$_SESSION['uid'],$_SESSION['version']??0]);if(!$u){unset($_SESSION['uid'],$_SESSION['version']);}}
if(!$u&&!empty($_COOKIE[COOKIE])){$u=row('SELECT users.* FROM remember JOIN users ON users.id=remember.uid WHERE hash=? AND expires>? AND active=1',[digest($_COOKIE[COOKIE]),time()]);if($u){q('DELETE FROM remember WHERE hash=?',[digest($_COOKIE[COOKIE])]);login($u,true);}else cookie('',1);}
$admin=$u&&$u['role']==='admin';
$page=$_GET['page']??($u?'home':'login');
$empty=!row('SELECT id FROM users LIMIT 1');
if($page==='play'){
 if(!$u){http_response_code(403);exit('Log eerst in.');}
 if(isset($_GET['slug'])){
  $slug=(string)$_GET['slug'];
  if(!preg_match('/^[a-z0-9_-]{1,60}$/D',$slug)){http_response_code(404);exit('Game niet beschikbaar.');}
  $library=realpath(__DIR__.'/game-library');
  $folder=$library?realpath($library.'/'.$slug):false;
  $manifestFile=$folder?$folder.'/game.json':'';
  $meta=$manifestFile&&is_file($manifestFile)?json_decode((string)file_get_contents($manifestFile),true):null;
  $visibility=is_array($meta)?($meta['visibility']??'member'):'draft';
  if(!$library||!$folder||!str_starts_with($folder,$library.DIRECTORY_SEPARATOR)||!is_array($meta)||!in_array($visibility,['member','beta','draft'],true)||($visibility==='beta'&&!in_array($u['role'],['admin','beta'],true))||($visibility==='draft'&&!$admin)){http_response_code(404);exit('Game niet beschikbaar.');}
  $file=realpath($folder.'/index.html');
  if(!$file||!str_starts_with($file,$folder.DIRECTORY_SEPARATOR)||!is_file($file)){http_response_code(404);exit('Gamebestand ontbreekt.');}
 }else{
  $g=row('SELECT * FROM games WHERE id=?',[(int)($_GET['id']??0)]);
  if(!$g||($g['visibility']==='beta'&&!in_array($u['role'],['admin','beta'],true))||($g['visibility']==='draft'&&!$admin)){http_response_code(404);exit('Game niet beschikbaar.');}
  $base=realpath($dir.'/games');$file=$base?realpath($base.'/'.$g['filename']):false;
  if(!$file||!str_starts_with($file,$base.DIRECTORY_SEPARATOR)||!is_file($file)){http_response_code(404);exit('Gamebestand ontbreekt.');}
 }
 header("Content-Security-Policy: sandbox allow-scripts allow-same-origin allow-pointer-lock allow-forms; default-src 'none'; script-src 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'unsafe-inline'; img-src data:; media-src data:; frame-src 'self' about:blank; connect-src https://cdn.jsdelivr.net; form-action 'self'");
 header('Content-Type: text/html; charset=utf-8');
 $html=(string)file_get_contents($file);
 $slug=isset($_GET['slug'])?(string)$_GET['slug']:'legacy-'.$g['id'];
 $html=str_replace('</body>', '<iframe name="score_sink" hidden></iframe><form id="score_submit" method="post" action="'.e(BASE).'" target="score_sink"><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'"><input type="hidden" name="action" value="save_score"><input type="hidden" name="slug" value="'.e($slug).'"><input type="hidden" name="score" id="score_value"></form><script>window.addEventListener("message",function(ev){if(ev.source!==window||!ev.data||ev.data.type!=="florian-game-score")return;var n=Math.max(0,Math.min(1000000,Math.floor(Number(ev.data.score)||0)));document.getElementById("score_value").value=n;document.getElementById("score_submit").submit();});</script></body>', $html);
 echo $html;exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
 try{
 if(!hash_equals($_SESSION['csrf'],(string)($_POST['csrf']??'')))fail('Formulier verlopen. Vernieuw de pagina.');
 $a=$_POST['action']??'';$ip=$_SERVER['REMOTE_ADDR']??'unknown';
 if($a==='setup'){
  rate('setup:'.$ip);$secret=@file_get_contents($dir.'/setup.key');
  if(!$empty||!$secret||strlen(trim($secret))<32||!hash_equals(trim($secret),(string)($_POST['key']??'')))fail('Ongeldige installatiecode.');
  $em=email($_POST['email']);$pw=password($_POST['password']);$name=trim($_POST['name'])?:'Admin';
  $db->exec('BEGIN IMMEDIATE');
  try{if(row('SELECT id FROM users LIMIT 1'))fail('Al ingesteld.');q('INSERT INTO users(email,name,pass,role) VALUES(?,?,?,?)',[$em,$name,$pw,'admin']);$db->exec('COMMIT');}catch(Throwable $x){$db->exec('ROLLBACK');throw $x;}
  @unlink($dir.'/setup.key');login(row('SELECT * FROM users WHERE email=?',[$em]));go();
 }elseif($a==='guest_login'){
  rate('guest:'.$ip,30);$guest=row('SELECT * FROM users WHERE email=? AND active=1 AND role=?',['public-player@floriandesmet.be','member']);
  if(!$guest)fail('De openbare spelersaccount is niet beschikbaar.');
  login($guest);go();
 }elseif($a==='login'){
  rate('login:'.$ip,15);$em=email($_POST['email']);rate('login:'.$em);
  $user=row('SELECT * FROM users WHERE email=? AND active=1',[$em]);
  if(!$user||!password_verify($_POST['password']??'',$user['pass']))fail('E-mailadres of wachtwoord onjuist.');
  login($user,isset($_POST['remember']));go();
 }elseif($a==='logout'){
  if(!empty($_COOKIE[COOKIE]))q('DELETE FROM remember WHERE hash=?',[digest($_COOKIE[COOKIE])]);cookie('',1);$_SESSION=[];session_destroy();go();
 }elseif($a==='forgot'){
  rate('forgot:'.$ip,5);$em=email($_POST['email']);$user=row('SELECT * FROM users WHERE email=? AND active=1',[$em]);
  if($user){q('DELETE FROM links WHERE kind=? AND uid=?',['reset',$user['id']]);$url=issue('reset',$em,'member',$user['id']);mailLink($em,'Florian Games wachtwoordherstel',$url);}
  $msg='Als dit account bestaat, ontvang je een herstellink.';
 }elseif($a==='invite'||$a==='reset'){
  rate('redeem:'.$ip,15);$h=digest($_POST['token']??'');$pw=password($_POST['password']??'');
  $db->exec('BEGIN IMMEDIATE');
  try{$l=row('SELECT * FROM links WHERE hash=? AND kind=? AND expires>?',[$h,$a,time()]);if(!$l)fail('Deze link is ongeldig of verlopen.');
  if($a==='invite'){if(row('SELECT id FROM users WHERE email=?',[$l['email']]))fail('Dit account bestaat al.');$name=trim($_POST['name']??'');if(!$name||strlen($name)>100)fail('Vul een geldige naam in.');q('INSERT INTO users(email,name,pass,role) VALUES(?,?,?,?)',[$l['email'],$name,$pw,$l['role']]);}
  else{$target=row('SELECT id FROM users WHERE id=? AND email=? AND active=1',[$l['uid'],$l['email']]);if(!$target)fail('Account niet beschikbaar.');q('UPDATE users SET pass=? WHERE id=?',[$pw,$l['uid']]);revoke($l['uid']);q('DELETE FROM links WHERE kind=? AND uid=?',['reset',$l['uid']]);}
  q('DELETE FROM links WHERE hash=?',[$h]);$db->exec('COMMIT');}catch(Throwable $x){$db->exec('ROLLBACK');throw $x;}go('?page=login&done=1');
 }elseif($a==='save_score'&&$u){
  $slug=(string)($_POST['slug']??'');$score=filter_var($_POST['score']??null,FILTER_VALIDATE_INT);
  if(!preg_match('/^(neon-racer|ninja-dash|bubbel-chaos|pixel-quest|sky-island|lava-run|star-arena|sky-flyers)$/D',$slug)||$score===false||$score<0||$score>1000000)fail('Ongeldige score.');
  q('INSERT INTO game_scores(uid,slug,score,played_at) VALUES(?,?,?,?)',[$u['id'],$slug,$score,time()]);
  $today=gmdate('Y-m-d');$st=row('SELECT * FROM player_streaks WHERE uid=?',[$u['id']]);
  if(!$st)q('INSERT INTO player_streaks(uid,current_streak,best_streak,last_play_date) VALUES(?,1,1,?)',[$u['id'],$today]);
  elseif($st['last_play_date']!==$today){$yesterday=gmdate('Y-m-d',time()-86400);$cur=$st['last_play_date']===$yesterday?(int)$st['current_streak']+1:1;$best=max((int)$st['best_streak'],$cur);q('UPDATE player_streaks SET current_streak=?,best_streak=?,last_play_date=? WHERE uid=?',[$cur,$best,$today,$u['id']]);}
  exit('OK');
 }elseif($a==='change'&&$u){
  if($u['email']==='public-player@floriandesmet.be')fail('De gedeelde spelersaccount heeft geen wijzigbaar wachtwoord.');
  if(!password_verify($_POST['current']??'',$u['pass']))fail('Huidig wachtwoord onjuist.');q('UPDATE users SET pass=? WHERE id=?',[password($_POST['password']),$u['id']]);revoke($u['id']);cookie('',1);login(row('SELECT * FROM users WHERE id=?',[$u['id']]));$msg='Wachtwoord gewijzigd.';
 }elseif($admin){
  if($a==='newinvite'){
   $em=email($_POST['email']);$r=role($_POST['role']);if(row('SELECT id FROM users WHERE email=?',[$em]))fail('Gebruiker bestaat al.');
   q('DELETE FROM links WHERE kind=? AND email=?',['invite',$em]);$link=issue('invite',$em,$r);
   $msg=isset($_POST['send'])?(mailLink($em,'Uitnodiging Florian Games',$link)?'Uitnodiging aangeboden aan mailserver.':'Mail verzenden mislukt; kopieer de link.'):'Uitnodigingslink aangemaakt.';
  }elseif($a==='edit'){
   $id=(int)$_POST['id'];$target=row('SELECT * FROM users WHERE id=?',[$id]);if(!$target)fail('Gebruiker ontbreekt.');
   $r=role($_POST['role']);$active=isset($_POST['active'])?1:0;$em=email($_POST['email']);$name=trim($_POST['name']);if(!$name||strlen($name)>100)fail('Ongeldige naam.');
   if($id===$u['id']&&($r!=='admin'||!$active))fail('Je eigen beheerrechten moeten actief blijven.');
   q('UPDATE users SET name=?,email=?,role=?,active=? WHERE id=?',[$name,$em,$r,$active,$id]);revoke($id);q('DELETE FROM links WHERE uid=?',[$id]);if($id===$u['id'])login(row('SELECT * FROM users WHERE id=?',[$id]));$msg='Gebruiker gewijzigd.';
  }elseif($a==='cancelinvite'){q('DELETE FROM links WHERE hash=? AND kind=?',[$_POST['hash'],'invite']);$msg='Uitnodiging ingetrokken.';
  }elseif($a==='uploadgame'){
   if(!isset($_FILES['gamezip'])||$_FILES['gamezip']['error']!==UPLOAD_ERR_OK)fail('Kies een geldige ZIP en probeer opnieuw.');
   $f=$_FILES['gamezip'];if((int)$f['size']<1||(int)$f['size']>25*1024*1024)fail('Een game-zip mag maximaal 25 MB zijn.');
   if(!class_exists(ZipArchive::class))fail('PHP ZIP-extensie ontbreekt op de hosting.');
   if(!is_uploaded_file($f['tmp_name']))fail('Ongeldige upload.');
   $slug=trim((string)($_POST['slug']??''));if(!preg_match('/^[a-z0-9_-]{2,60}$/D',$slug))fail('Ongeldige game-id.');
   $zip=new ZipArchive();if($zip->open($f['tmp_name'])!==true)fail('Dit is geen geldige ZIP.');
   if($zip->numFiles<2||$zip->numFiles>300){$zip->close();fail('De ZIP moet 2 tot 300 bestanden bevatten.');}
   $prefix=null;$names=[];$total=0;
   for($i=0;$i<$zip->numFiles;$i++){
    $st=$zip->statIndex($i);$n=$st['name']??'';
    if(!$n||str_contains($n,'\\')||str_starts_with($n,'/')||preg_match('~(^|/)\\.\\.?(/|$)~',$n)||preg_match('/^[A-Za-z]:/',$n)){$zip->close();fail('Onveilig bestandspad in ZIP.');}
    $mode=(($st['external_attributes']??0)>>16)&0170000;if($mode===0120000){$zip->close();fail('Snelkoppelingen zijn niet toegestaan.');}
    $total+=(int)($st['size']??0);if($total>100*1024*1024){$zip->close();fail('Uitgepakte game mag maximaal 100 MB zijn.');}
    if(str_ends_with($n,'/'))continue;$parts=explode('/',$n);
    if(count($parts)>2){if($prefix===null)$prefix=$parts[0];if($parts[0]!==$prefix||count($parts)!==2){$zip->close();fail('Gebruik één hoofdmap of plaats de gamebestanden direct in de ZIP.');}}
    $names[]=$n;
   }
   if($prefix!==null)$names=array_map(fn($n)=>str_starts_with($n,$prefix.'/')?substr($n,strlen($prefix)+1):$n,$names);
   if(!in_array('game.json',$names,true)||!in_array('index.html',$names,true)){$zip->close();fail('ZIP moet game.json en index.html bevatten.');}
   $library=realpath(__DIR__.'/game-library');if(!$library||!is_dir($library)){$zip->close();fail('Gamebibliotheek niet beschikbaar.');}
   $dest=$library.'/'.$slug;if(file_exists($dest)){$zip->close();fail('Deze game-id bestaat al.');}
   if(!mkdir($dest,0755)){$zip->close();fail('Gamemap kon niet worden aangemaakt.');}
   $ok=true;
   for($i=0;$i<$zip->numFiles;$i++){
    $st=$zip->statIndex($i);$n=$st['name']??'';if(!$n||str_ends_with($n,'/'))continue;
    if($prefix!==null){if(!str_starts_with($n,$prefix.'/'))continue;$n=substr($n,strlen($prefix)+1);}
    $target=$dest.'/'.$n;$parent=dirname($target);
    if(!is_dir($parent)&&!mkdir($parent,0755,true)){$ok=false;break;}
    $in=$zip->getStream($st['name']);$out=$in?fopen($target,'xb'):false;
    if(!$in||!$out){if($in)fclose($in);$ok=false;break;}
    $copied=stream_copy_to_stream($in,$out);fclose($in);fclose($out);if($copied===false){$ok=false;break;}
   }
   $zip->close();$metaFile=$dest.'/game.json';$meta=is_file($metaFile)?json_decode((string)file_get_contents($metaFile),true):null;
   if(!$ok||!is_array($meta)||!is_file($dest.'/index.html')){
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dest,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);foreach($it as $item){$item->isDir()?@rmdir($item->getPathname()):@unlink($item->getPathname());}@rmdir($dest);fail('Uitpakken mislukt of game.json/index.html ontbreekt.');
   }
   $meta['visibility']='member';$meta['title']=substr((string)($meta['title']??$slug),0,120);$meta['description']=substr((string)($meta['description']??''),0,1000);
   if(file_put_contents($metaFile,json_encode($meta,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))===false)fail('Game kon niet worden gepubliceerd.');
   $msg='Game geüpload! Ze is nu zichtbaar voor alle vrienden.';
  }elseif($a==='game'){
   $title=trim($_POST['title']);$desc=trim($_POST['description']);$filename=trim($_POST['filename']);$vis=$_POST['visibility'];
   if(!$title||strlen($title)>120||strlen($desc)>1000||!preg_match('/^[a-zA-Z0-9_-]+\.html$/D',$filename)||!in_array($vis,['member','beta','draft'],true))fail('Ongeldige gamegegevens.');
   $id=(int)($_POST['id']??0);if($id)q('UPDATE games SET title=?,description=?,filename=?,visibility=? WHERE id=?',[$title,$desc,$filename,$vis,$id]);else q('INSERT INTO games(title,description,filename,visibility) VALUES(?,?,?,?)',[$title,$desc,$filename,$vis]);$msg='Game opgeslagen.';
  }elseif($a==='deletegame'){q('DELETE FROM games WHERE id=?',[(int)$_POST['id']]);$msg='Game verwijderd uit de bibliotheek.';}else fail('Onbekende actie.');
 }else fail('Geen toegang.');
 }catch(PDOException $x){$error='Opslaan mislukt. Controleer of het e-mailadres al bestaat.';}catch(RuntimeException $x){$error=$x->getMessage();}catch(Throwable $x){$error='Er ging iets mis. Probeer opnieuw.';}
}
function form($a){echo '<form method="post"'.($a==='uploadgame'?' enctype="multipart/form-data"':'').'><input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'"><input type="hidden" name="action" value="'.e($a).'">';}
function field($name,$label,$type='text',$value=''){echo '<label>'.e($label).'<input required type="'.e($type).'" name="'.e($name).'" value="'.e($value).'"></label>';}
function roles($v='member'){echo '<label>Rol<select name="role">';foreach(['member'=>'Vriend','beta'=>'Bèta-tester','admin'=>'Beheerder'] as $k=>$label)echo '<option value="'.$k.'"'.($v===$k?' selected':'').'>'.$label.'</option>';echo '</select></label>';}
function vis($v='draft'){echo '<label>Zichtbaarheid<select name="visibility">';foreach(['draft'=>'Concept','beta'=>'Bèta','member'=>'Alle vrienden'] as $k=>$label)echo '<option value="'.$k.'"'.($v===$k?' selected':'').'>'.$label.'</option>';echo '</select></label>';}
?><!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Florian Games</title><style>
*{box-sizing:border-box}body{margin:0;background:radial-gradient(ellipse at 85% 0%,#352350,transparent 55%),#101225;color:#f5f6ff;font:16px/1.5 system-ui,sans-serif;min-height:100vh}a{color:#51e6ff}header{border-bottom:1px solid #ffffff20}nav,main{max-width:1120px;margin:auto;padding:20px 24px}nav{display:flex;align-items:center;gap:18px;flex-wrap:wrap}nav a{text-decoration:none}.brand{font-weight:900;font-size:25px;letter-spacing:-.05em;color:white;margin-right:auto}.brand span,.tag{color:#51e6ff}.tag{font-size:12px;letter-spacing:.13em;font-weight:800}h1{font-size:clamp(34px,6vw,65px);letter-spacing:-.05em;line-height:1.1}h2{margin-top:0}p{color:#a9afca}.panel{background:#191c35;border:1px solid #ffffff20;padding:24px;border-radius:16px;margin:18px 0}.narrow{max-width:480px;margin:40px auto}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:16px}label{display:block;margin:10px 0;color:#d9dcf1}input:not([type=checkbox]),select,textarea{width:100%;padding:12px;border:1px solid #555b80;background:#101225;color:white;border-radius:8px;font:inherit}button,.button{display:inline-block;background:#51e6ff;color:#101225;font:inherit;font-weight:800;padding:10px 18px;border:0;border-radius:8px;text-decoration:none;cursor:pointer;margin:8px 0}.secondary{background:#343957;color:white}.error{color:#ffb4b4}.notice{color:#b4ffd8}nav form{margin:0}nav button{margin:0}code{overflow-wrap:anywhere}footer{padding:24px;text-align:center;color:#a9afca}a:focus-visible,button:focus-visible,input:focus-visible{outline:2px solid #a98bff;outline-offset:3px}
</style></head><body><header><nav><a class="brand" href="index.php">FLORIAN<span>GAMES.</span></a><?php if($u):?><a href="?page=home">Games</a><form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><input type="hidden" name="action" value="guest_login"><button class="secondary">Speel als floriandesmet.be</button></form><?php if($u['email']!=='public-player@floriandesmet.be'):?><a href="?page=account">Account</a><?php endif;?><?php if($admin):?><a href="?page=admin">Beheer</a><?php endif;form('logout');?><button class="secondary">Uitloggen</button></form><?php endif;?></nav></header><main>
<?php if($error):?><p class="panel error" role="alert"><?=e($error)?></p><?php endif;if($msg):?><p class="panel notice" role="status"><?=e($msg)?></p><?php endif;if($link):?><div class="panel"><label>Persoonlijke uitnodigingslink<input readonly value="<?=e($link)?>"></label></div><?php endif;
if(!$u):
 if($page==='setup'&&$empty):?><section class="panel narrow"><h2>Beheerder activeren</h2><?php form('setup');field('key','Installatiecode','password');field('name','Naam');field('email','E-mailadres','email');field('password','Wachtwoord (min. 12 tekens)','password');?><button>Activeren</button></form></section>
 <?php elseif(in_array($page,['invite','reset'],true)):?><section class="panel narrow"><h2><?=$page==='invite'?'Welkom bij Florian Games':'Nieuw wachtwoord'?></h2><?php form($page);?><input type="hidden" name="token" value="<?=e($_GET['token']??$_POST['token']??'')?>"><?php if($page==='invite')field('name','Naam');field('password','Wachtwoord (min. 12 tekens)','password');?><button>Opslaan</button></form></section>
 <?php elseif($page==='forgot'):?><section class="panel narrow"><h2>Wachtwoord vergeten?</h2><?php form('forgot');field('email','E-mailadres','email');?><button>Stuur herstellink</button></form><a href="?page=login">Terug naar inloggen</a></section>
 <?php else:?><section class="panel narrow"><div class="tag">PRIVATE GAME CLUB</div><h1>Ready to play?</h1><p>Vrienden kunnen met hun eigen account inloggen, of samen de openbare spelersaccount gebruiken. Iedereen kan daarop gewoon games spelen.</p><form method="post"><input type="hidden" name="csrf" value="<?=e($_SESSION['csrf'])?>"><input type="hidden" name="action" value="guest_login"><button>Speel als floriandesmet.be →</button></form><p>Of log in met je persoonlijke vriendenaccount:</p><?php if(isset($_GET['done'])):?><p class="notice">Gelukt! Je kunt nu inloggen.</p><?php endif;form('login');field('email','E-mailadres','email');field('password','Wachtwoord','password');?><label><input type="checkbox" name="remember"> Onthoud mij 30 dagen</label><button>Inloggen →</button></form><a href="?page=forgot">Wachtwoord vergeten?</a></section><?php endif;
elseif($page==='admin'&&$admin):?><div class="tag">ADMIN CONTROL</div><h1>Beheer</h1><section class="panel"><h2>Game uploaden voor alle vrienden</h2><p>Upload een ZIP met <code>game.json</code> en <code>index.html</code>. De game wordt automatisch beschikbaar voor alle vrienden. Alleen beheerders zien dit formulier.</p><?php form('uploadgame');?><label>Game-id<input required name="slug" pattern="[a-z0-9_-]{2,60}" maxlength="60" placeholder="mijn-nieuwe-game"></label><label>Game als ZIP-bestand<input required type="file" name="gamezip" accept=".zip,application/zip"></label><button>Upload game →</button></form></section><section class="panel"><h2>Vriend uitnodigen / account aanmaken</h2><?php form('newinvite');field('email','E-mailadres','email');roles();?><label><input type="checkbox" name="send"> Verstuur uitnodiging per e-mail</label><button>Maak uitnodiging</button></form><p>De link is eenmalig bruikbaar gedurende zeven dagen.</p></section><h2>Gebruikers</h2><div class="grid"><?php foreach(q('SELECT * FROM users ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $v):?><section class="panel"><?php form('edit');?><input type="hidden" name="id" value="<?=e($v['id'])?>"><?php field('name','Naam','text',$v['name']);field('email','E-mailadres','email',$v['email']);roles($v['role']);?><label><input type="checkbox" name="active" <?=$v['active']?'checked':''?>> Actief</label><button>Wijzigingen opslaan</button></form></section><?php endforeach;?></div><h2>Open uitnodigingen</h2><?php foreach(q('SELECT * FROM links WHERE kind=? AND expires>?',['invite',time()])->fetchAll(PDO::FETCH_ASSOC) as $v):?><div class="panel"><?=e($v['email'])?> · <?=e($v['role'])?><?php form('cancelinvite');?><input type="hidden" name="hash" value="<?=e($v['hash'])?>"><button class="secondary">Intrekken</button></form></div><?php endforeach;?><h2>Games beheren</h2><p>Nieuwe games verschijnen automatisch: plaats een map met <code>game.json</code> en <code>index.html</code> in <code>game-library/</code>. De map wordt door PHP ingelezen; rechtstreekse publieke toegang tot de bestanden is geblokkeerd. Bèta-games zijn enkel toegankelijk voor testers en beheerders. De onderstaande lijst beheert oudere, handmatig geregistreerde games.</p><?php $games=q('SELECT * FROM games ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);$games[]=['id'=>0,'title'=>'','description'=>'','filename'=>'','visibility'=>'draft'];foreach($games as $g):?><section class="panel"><h2><?=$g['id']?'Game wijzigen':'Game toevoegen'?></h2><?php form('game');?><input type="hidden" name="id" value="<?=e($g['id'])?>"><?php field('title','Titel','text',$g['title']);field('description','Beschrijving','text',$g['description']);field('filename','HTML-bestandsnaam','text',$g['filename']);vis($g['visibility']);?><button>Opslaan</button></form><?php if($g['id']):form('deletegame');?><input type="hidden" name="id" value="<?=e($g['id'])?>"><button class="secondary">Verwijderen</button></form><?php endif;?></section><?php endforeach;
elseif($page==='account'&&$u['email']!=='public-player@floriandesmet.be'):?><section class="panel narrow"><h2>Mijn account</h2><p><?=e($u['name'])?> · <?=e($u['email'])?></p><?php form('change');field('current','Huidig wachtwoord','password');field('password','Nieuw wachtwoord (min. 12 tekens)','password');?><button>Wachtwoord wijzigen</button></form></section>
<?php else:?><div class="tag">LEVEL 01 / WELKOM</div><h1>Ready to play, <?=e($u['name'])?>?</h1><p><?=in_array($u['role'],['beta','admin'],true)?'Je hebt toegang tot de nieuwste bèta-games.':'Ontdek de games die klaar zijn om te spelen.'?></p><section class="panel"><h2>🏆 Puntenklassement</h2><p>Je punten en dagelijkse speelreeks.</p><?php $yesterday=gmdate('Y-m-d',time()-86400);$leaders=q('SELECT u.name,COALESCE(SUM(s.score),0) points,CASE WHEN p.last_play_date>=? THEN COALESCE(p.current_streak,0) ELSE 0 END streak FROM users u LEFT JOIN game_scores s ON s.uid=u.id LEFT JOIN player_streaks p ON p.uid=u.id WHERE u.active=1 AND u.role IN (\'member\',\'beta\',\'admin\') GROUP BY u.id ORDER BY points DESC,u.name LIMIT 10',[$yesterday])->fetchAll(PDO::FETCH_ASSOC);?><div class="grid"><div><div class="tag">MIJN STREAK</div><h2>🔥 <?=(int)((($streakRow=row('SELECT current_streak,last_play_date FROM player_streaks WHERE uid=?',[$u['id']]))&&$streakRow['last_play_date']>=gmdate('Y-m-d',time()-86400))?$streakRow['current_streak']:0)?> dagen</h2></div><div><div class="tag">MIJN PUNTEN</div><h2>⭐ <?= (int)(row('SELECT COALESCE(SUM(score),0) total FROM game_scores WHERE uid=?',[$u['id']])['total']??0)?></h2></div></div><ol><?php foreach($leaders as $rank=>$leader):?><li><?=e($leader['name'])?> — <?=number_format((int)$leader['points'],0,',','.')?> punten · 🔥 <?= (int)$leader['streak']?> dagen</li><?php endforeach;?></ol></section><h2>Mijn games</h2><div class="grid"><?php
$games=q("SELECT * FROM games WHERE visibility='member' OR (visibility='beta' AND ? IN ('admin','beta')) OR (visibility='draft' AND ?='admin') ORDER BY id",[$u['role'],$u['role']])->fetchAll(PDO::FETCH_ASSOC);
$autoGames=[];$library=realpath(__DIR__.'/game-library');
if($library&&is_dir($library)){
 foreach(scandir($library) as $slug){
  if($slug==='.'||$slug==='..'||!preg_match('/^[a-z0-9_-]{1,60}$/D',$slug))continue;
  $folder=realpath($library.'/'.$slug);if(!$folder||!str_starts_with($folder,$library.DIRECTORY_SEPARATOR)||!is_dir($folder))continue;
  $manifest=$folder.'/game.json';$meta=is_file($manifest)?json_decode((string)file_get_contents($manifest),true):null;
  if(!is_array($meta))continue;
  $visibility=$meta['visibility']??'member';
  if(!in_array($visibility,['member','beta','draft'],true)||($visibility==='beta'&&!in_array($u['role'],['admin','beta'],true))||($visibility==='draft'&&!$admin))continue;
  if(!is_file($folder.'/index.html'))continue;
  $autoGames[]=['slug'=>$slug,'title'=>(string)($meta['title']??$slug),'description'=>(string)($meta['description']??''),'visibility'=>$visibility];
 }
}
foreach($games as $g):?><article class="panel"><div class="tag"><?=e(strtoupper($g['visibility']))?></div><h2><?=e($g['title'])?></h2><p><?=e($g['description'])?></p><a class="button" href="?page=play&amp;id=<?=e($g['id'])?>">Speel →</a></article><?php endforeach;
foreach($autoGames as $g):?><article class="panel"><div class="tag"><?=e(strtoupper($g['visibility']))?></div><h2><?=e($g['title'])?></h2><p><?=e($g['description'])?></p><a class="button" href="?page=play&amp;slug=<?=e($g['slug'])?>">Speel →</a></article><?php endforeach;
if(!$games&&!$autoGames):?><article class="panel"><div class="tag">BINNENKORT</div><h2>Nieuwe games onderweg</h2><p>Nieuwe spellen verschijnen hier automatisch.</p></article><?php endif;?></div><?php endif;?></main><footer>© Florian Games · Private game club.</footer></body></html>