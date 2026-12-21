<?php
declare(strict_types=1);
session_start();

$privateDir = __DIR__ . '/.florian_upload_private';
$uploadDir = __DIR__ . '/uploads';
$configFile = $privateDir . '/config.php';
$setupKey = 'a94d7e3c1f8b62d0e5a9137bc4f026d8';
$maxBytes = 10 * 1024 * 1024;
$allowed = ['pdf','png','jpg','jpeg','gif','webp','txt','doc','docx','xls','xlsx','ppt','pptx','zip'];

if (!is_dir($privateDir)) { @mkdir($privateDir, 0700, true); }
if (!is_dir($uploadDir)) { @mkdir($uploadDir, 0755, true); }
if (!file_exists($privateDir . '/.htaccess')) { @file_put_contents($privateDir . '/.htaccess', "Require all denied\n"); }
if (!file_exists($privateDir . '/index.php')) { @file_put_contents($privateDir . '/index.php', "<?php http_response_code(404); exit;"); }
if (!file_exists($uploadDir . '/.htaccess')) {
    @file_put_contents($uploadDir . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php[0-9]?|phtml|phar|cgi|pl|py|sh|htaccess)$\">\nRequire all denied\n</FilesMatch>\n");
}

$configured = is_file($configFile);
$config = $configured ? require $configFile : [];
$notice = '';
$error = '';

function esc(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrf(): string {
    if (empty($_SESSION['upload_csrf'])) $_SESSION['upload_csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['upload_csrf'];
}
function checkCsrf(): bool {
    return isset($_POST['csrf'], $_SESSION['upload_csrf']) && hash_equals($_SESSION['upload_csrf'], (string)$_POST['csrf']);
}

if (!$configured && isset($_GET['setup']) && hash_equals($setupKey, (string)$_GET['setup'])) {
    $_SESSION['upload_setup_allowed'] = true;
}
$setupAllowed = !$configured && !empty($_SESSION['upload_setup_allowed']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!checkCsrf()) {
        $error = 'Je sessie is verlopen. Vernieuw de pagina en probeer opnieuw.';
    } elseif (!$configured && $setupAllowed && ($_POST['action'] ?? '') === 'setup') {
        $password = (string)($_POST['password'] ?? '');
        if (strlen($password) < 12) {
            $error = 'Kies een wachtwoord van minstens 12 tekens.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $payload = "<?php\nreturn " . var_export(['password_hash' => $hash], true) . ";\n";
            if (@file_put_contents($configFile, $payload, LOCK_EX) === false) {
                $error = 'Instellen is niet gelukt. Controleer de schrijfrechten van de websitebestanden.';
            } else {
                @chmod($configFile, 0600);
                $config = ['password_hash' => $hash];
                $configured = true;
                unset($_SESSION['upload_setup_allowed']);
                $_SESSION['upload_logged_in'] = true;
                $notice = 'Je uploadpagina is ingesteld. Je bent nu ingelogd.';
            }
        }
    } elseif ($configured && ($_POST['action'] ?? '') === 'login') {
        if (password_verify((string)($_POST['password'] ?? ''), (string)($config['password_hash'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['upload_logged_in'] = true;
            $notice = 'Je bent ingelogd.';
        } else {
            $error = 'Dat wachtwoord klopt niet.';
        }
    } elseif (!empty($_SESSION['upload_logged_in']) && ($_POST['action'] ?? '') === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        $notice = 'Je bent uitgelogd.';
    } elseif (!empty($_SESSION['upload_logged_in']) && ($_POST['action'] ?? '') === 'upload') {
        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            $error = 'Upload mislukt. Kies een bestand en probeer opnieuw.';
        } else {
            $file = $_FILES['file'];
            $original = basename(str_replace('\\', '/', (string)$file['name']));
            $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
            if ((int)$file['size'] > $maxBytes) $error = 'Het bestand is groter dan 10 MB.';
            elseif (!in_array($ext, $allowed, true)) $error = 'Dit bestandstype is niet toegestaan.';
            elseif (!is_uploaded_file($file['tmp_name'])) $error = 'Ongeldig bestand.';
            else {
                $clean = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $original);
                $clean = trim((string)$clean, '.-_');
                if ($clean === '') $clean = 'bestand.' . $ext;
                $name = bin2hex(random_bytes(8)) . '-' . $clean;
                if (move_uploaded_file($file['tmp_name'], $uploadDir . '/' . $name)) $notice = 'Bestand succesvol geüpload.';
                else $error = 'Opslaan is niet gelukt. Controleer de schrijfrechten van de map uploads.';
            }
        }
    } elseif (!empty($_SESSION['upload_logged_in']) && ($_POST['action'] ?? '') === 'delete') {
        $name = basename((string)($_POST['name'] ?? ''));
        if ($name !== '' && is_file($uploadDir . '/' . $name) && !is_link($uploadDir . '/' . $name)) {
            if (@unlink($uploadDir . '/' . $name)) $notice = 'Bestand verwijderd.';
            else $error = 'Verwijderen is niet gelukt.';
        } else $error = 'Bestand niet gevonden.';
    }
}

$loggedIn = !empty($_SESSION['upload_logged_in']);
$files = [];
if ($loggedIn && is_dir($uploadDir)) {
    foreach (new DirectoryIterator($uploadDir) as $entry) {
        if ($entry->isFile() && $entry->getFilename() !== '.htaccess') {
            $files[] = ['name' => $entry->getFilename(), 'size' => $entry->getSize(), 'time' => $entry->getMTime()];
        }
    }
    usort($files, fn($a, $b) => $b['time'] <=> $a['time']);
}
?>
<!doctype html>
<html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Bestanden beheren — Florian</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f5f7fb;color:#17243a;font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}.wrap{width:min(760px,calc(100% - 32px));margin:55px auto}.top{display:flex;justify-content:space-between;align-items:center;margin-bottom:25px}.brand{font-weight:850;font-size:20px;text-decoration:none;color:#17243a}.brand span{color:#2764d8}.back{color:#2764d8;text-decoration:none;font-weight:650;font-size:14px}.box{background:#fff;border:1px solid #e3e9f2;border-radius:18px;padding:28px;box-shadow:0 10px 35px #263b5709}h1{font-size:29px;letter-spacing:-1px;margin:0 0 7px}p{color:#68778d;margin:0 0 22px}.field{display:block;width:100%;padding:13px 14px;border:1px solid #dce3ed;border-radius:10px;font:inherit;margin:10px 0 15px}.btn{border:0;border-radius:10px;padding:12px 17px;background:#2764d8;color:white;font:700 14px system-ui;cursor:pointer}.btn.secondary{background:#edf3ff;color:#2459b5}.btn.danger{background:#fff0f0;color:#a52b2b;padding:8px 11px}.notice,.error{padding:12px 14px;border-radius:10px;margin:0 0 17px;font-size:14px}.notice{background:#eaf8f0;color:#17633a}.error{background:#fff0f0;color:#a52b2b}.row{display:flex;align-items:center;justify-content:space-between;gap:14px;padding:14px 0;border-top:1px solid #edf0f5}.file{min-width:0;overflow-wrap:anywhere;font-weight:650}.meta{font-size:12px;color:#7a8798;font-weight:400}.upload{padding:18px;background:#f7f9fd;border:1px dashed #cbd6e5;border-radius:13px;margin:20px 0}.small{font-size:12px;color:#7a8798;margin:10px 0 0}.logout{margin-top:22px}@media(max-width:520px){.wrap{margin:25px auto}.box{padding:21px}.row{align-items:flex-start}.top{align-items:flex-start}}
</style></head><body><main class="wrap"><div class="top"><a class="brand" href="/">Florian<span>.</span></a><a class="back" href="/">← Naar de website</a></div><section class="box">
<?php if ($notice): ?><div class="notice"><?=esc($notice)?></div><?php endif; ?>
<?php if ($error): ?><div class="error"><?=esc($error)?></div><?php endif; ?>
<?php if (!$configured && $setupAllowed): ?>
<h1>Uploadbeheer instellen</h1><p>Kies een privéwachtwoord. Gebruik minstens 12 tekens en bewaar het goed.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="setup"><label for="password">Nieuw wachtwoord</label><input class="field" id="password" type="password" name="password" minlength="12" autocomplete="new-password" required><button class="btn">Wachtwoord instellen</button></form>
<?php elseif (!$configured): ?>
<h1>Uploadbeheer</h1><p>De beheerpagina is nog niet ingesteld. Open de persoonlijke instellink die bij de website-instructies hoort.</p>
<?php elseif (!$loggedIn): ?>
<h1>Mijn bestanden</h1><p>Log in om bestanden te uploaden en te beheren.</p><form method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="login"><label for="password">Wachtwoord</label><input class="field" id="password" type="password" name="password" autocomplete="current-password" required><button class="btn">Inloggen</button></form>
<?php else: ?>
<h1>Mijn bestanden</h1><p>Alleen jij kunt deze bestanden beheren. Maximumgrootte: 10 MB per bestand.</p>
<form class="upload" method="post" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="upload"><label for="file"><strong>Bestand kiezen</strong></label><input class="field" id="file" type="file" name="file" required><button class="btn">Uploaden</button><div class="small">Toegestaan: afbeeldingen, pdf, Office-documenten, tekstbestanden en zip.</div></form>
<h2>Geüploade bestanden</h2>
<?php if (!$files): ?><p>Er staan nog geen bestanden in je map.</p><?php else: foreach ($files as $f): ?>
<div class="row"><div class="file"><?=esc(substr($f['name'], 17))?><div class="meta"><?=number_format($f['size']/1024, 1, ',', '.')?> KB · <?=date('d-m-Y H:i', $f['time'])?></div><a class="meta" href="<?= 'uploads/' . rawurlencode($f['name']) ?>" target="_blank" rel="noopener">Bestand openen ↗</a></div><form method="post" onsubmit="return confirm('Dit bestand verwijderen?')"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="name" value="<?=esc($f['name'])?>"><button class="btn danger">Verwijderen</button></form></div>
<?php endforeach; endif; ?>
<form class="logout" method="post"><input type="hidden" name="csrf" value="<?=esc(csrf())?>"><input type="hidden" name="action" value="logout"><button class="btn secondary">Uitloggen</button></form>
<?php endif; ?>
</section></main></body></html>