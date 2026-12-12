<?php
/* VHS – jednorazowa konfiguracja hasła administratora. Po użyciu usuwa się sama. */
ini_set('display_errors', '0');
$KEY = '__SETUP_KEY__'; // podmieniany przy wdrożeniu przez GitHub Actions (secret SETUP_KEY)
$keyOk = (strlen($KEY) >= 8 && strpos($KEY, '__') === false);
$data = __DIR__ . '/data';
$adminf = $data . '/admin.php';
$msg = '';
$done = false;
$deleted = false;

function h($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

if (is_file($adminf)) {
    $msg = 'Panel jest już skonfigurowany. Usuń plik setup.php z serwera (przez FTP).';
    $done = 'already';
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $k = isset($_POST['key']) ? trim($_POST['key']) : '';
    $p1 = isset($_POST['p1']) ? $_POST['p1'] : '';
    $p2 = isset($_POST['p2']) ? $_POST['p2'] : '';
    if (!$keyOk) $msg = 'Brak kodu instalacyjnego na serwerze. Dodaj w GitHubie secret SETUP_KEY i wdróż stronę ponownie.';
    elseif (!hash_equals(strtoupper($KEY), strtoupper($k))) $msg = 'Nieprawidłowy kod instalacyjny.';
    elseif (strlen($p1) < 12) $msg = 'Hasło musi mieć co najmniej 12 znaków.';
    elseif ($p1 !== $p2) $msg = 'Hasła nie są takie same.';
    elseif (version_compare(PHP_VERSION, '7.3.0', '<')) $msg = 'Serwer ma PHP ' . PHP_VERSION . ' – potrzebne jest 7.3 lub nowsze (zmień w panelu nazwa.pl).';
    else {
        if (!is_dir($data)) @mkdir($data, 0755);
        if (!is_dir(__DIR__ . '/uploads')) @mkdir(__DIR__ . '/uploads', 0755);
        $code = "<?php\nreturn " . var_export(['hash' => password_hash($p1, PASSWORD_DEFAULT)], true) . ";\n";
        if (@file_put_contents($adminf, $code) === false) {
            $msg = 'Nie mogę zapisać do folderu data/. Ustaw dla niego uprawnienia 755 lub 775 i spróbuj ponownie.';
        } else {
            $done = 'ok';
            $deleted = @unlink(__FILE__);
        }
    }
}
if (!$keyOk && !$done && !$msg) $msg = 'Brak kodu instalacyjnego na serwerze. Dodaj w GitHubie secret SETUP_KEY i wdróż stronę ponownie.';
?><!DOCTYPE html>
<html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>VHS – konfiguracja</title>
<style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#14145a linear-gradient(90deg,#000,#14145a 40%,#3333cc);font-family:system-ui,Segoe UI,Arial,sans-serif;color:#fff;padding:20px}
.c{width:min(440px,100%);background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.25);border-radius:20px;padding:26px}
h1{margin:0 0 6px;font-size:1.4rem}p{color:rgba(255,255,255,.75);font-size:.92rem;line-height:1.5}
label{display:block;margin:14px 0 4px;font-size:.85rem}
input{width:100%;box-sizing:border-box;padding:11px 14px;border-radius:12px;border:1px solid rgba(255,255,255,.3);background:rgba(0,0,0,.35);color:#fff;font-size:1rem}
button{margin-top:18px;width:100%;padding:12px;border-radius:999px;border:0;background:#fff;color:#14145a;font-weight:700;font-size:1rem;cursor:pointer}
.e{background:rgba(255,59,92,.2);border:1px solid #ff3b5c;border-radius:12px;padding:10px 14px;margin-top:14px;font-size:.9rem}
.o{background:rgba(80,220,140,.18);border:1px solid #50dc8c;border-radius:12px;padding:12px 14px;margin-top:14px;font-size:.92rem;line-height:1.5}
</style></head><body><div class="c">
<h1>VHS – ustaw hasło administratora</h1>
<?php if ($done === 'ok'): ?>
  <div class="o">✅ Hasło zapisane.<br>
  <?php if ($deleted): ?>Plik setup.php został automatycznie usunięty z serwera.<?php else: ?><b>Teraz koniecznie usuń plik setup.php z serwera przez FTP.</b><?php endif; ?></div>
  <p>Wejdź na stronę główną i kliknij „🔒 panel” w stopce (albo dodaj do adresu <b>#admin</b>), aby się zalogować.</p>
  <p><a href="./" style="color:#fff">→ Przejdź do strony</a></p>
<?php elseif ($done === 'already'): ?>
  <div class="e"><?php echo h($msg); ?></div>
<?php else: ?>
  <p>Wpisz kod instalacyjny (dostałeś go w rozmowie z Claude) i wymyśl hasło, którym będziesz się logować do panelu.</p>
  <?php if ($msg): ?><div class="e"><?php echo h($msg); ?></div><?php endif; ?>
  <form method="post" autocomplete="off">
    <label>Kod instalacyjny</label><input name="key" required>
    <label>Hasło administratora (min. 12 znaków)</label><input type="password" name="p1" required minlength="12" autocomplete="new-password">
    <label>Powtórz hasło</label><input type="password" name="p2" required minlength="12" autocomplete="new-password">
    <button type="submit">Zapisz hasło</button>
  </form>
<?php endif; ?>
</div></body></html>
