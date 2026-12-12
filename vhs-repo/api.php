<?php
/*
 * VHS – backend strony (PHP 7.3+). Dane trzymane w plikach w folderze data/.
 * Publicznie: odczyt treści i uczestników + oddawanie głosów.
 * Tylko po zalogowaniu (admin): wszystkie zmiany, punkty jury, zdjęcia.
 */
ini_set('display_errors', '0');
error_reporting(E_ALL);

define('DATA', __DIR__ . '/data');
define('UPL', __DIR__ . '/uploads');
define('STORE', DATA . '/store.php');
define('ADMINF', DATA . '/admin.php');
define('RATEF', DATA . '/rate.php');
define('GUARD', "<?php http_response_code(404); exit; ?>\n");

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out($d, $code = 200) {
    http_response_code($code);
    echo json_encode($d, JSON_UNESCAPED_UNICODE);
    exit;
}
function err($m, $code = 400) { out(['error' => $m], $code); }

/* ---------- pliki z danymi ---------- */
function jread($f) {
    if (!is_file($f)) return [];
    $raw = @file_get_contents($f);
    if ($raw === false) return [];
    $p = strpos($raw, "\n");
    if ($p === false) return [];
    $d = json_decode(substr($raw, $p + 1), true);
    return is_array($d) ? $d : [];
}
function jwrite($f, $d) {
    $tmp = $f . '.tmp';
    if (@file_put_contents($tmp, GUARD . json_encode($d, JSON_UNESCAPED_UNICODE)) === false) {
        err('Serwer nie może zapisać danych. Ustaw uprawnienia folderu data/ na 755 lub 775.', 500);
    }
    if (!@rename($tmp, $f)) err('Nie udało się zapisać danych.', 500);
}
function with_lock($fn) {
    $h = @fopen(DATA . '/.lock', 'c');
    if (!$h) err('Serwer nie może zapisać danych. Ustaw uprawnienia folderu data/ na 755 lub 775.', 500);
    flock($h, LOCK_EX);
    $r = $fn();
    flock($h, LOCK_UN);
    fclose($h);
    return $r;
}
function sdefault() { return ['site' => [], 'entries' => [], 'scores' => [], 'votes' => []]; }

/* proste ograniczanie liczby prób: true = wolno */
function rate($key, $max, $win, $hit) {
    return with_lock(function () use ($key, $max, $win, $hit) {
        $d = jread(RATEF);
        $now = time();
        $a = [];
        foreach ((isset($d[$key]) ? $d[$key] : []) as $t) { if ($t > $now - $win) $a[] = $t; }
        $ok = count($a) < $max;
        if ($hit) { $a[] = $now; }
        foreach ($d as $k => $v) {           // sprzątanie starych wpisów
            if ($k !== $key) {
                $keep = [];
                foreach ($v as $t) { if ($t > $now - 3600) $keep[] = $t; }
                if ($keep) $d[$k] = $keep; else unset($d[$k]);
            }
        }
        $d[$key] = $a;
        jwrite(RATEF, $d);
        return $ok;
    });
}

/* ---------- sesja, tożsamość ---------- */
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
      || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);

function sess() {
    global $https;
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('vhs_s');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

$admin = false;
if (isset($_COOKIE['vhs_s'])) {
    sess();
    $admin = !empty($_SESSION['adm']) && (time() - (isset($_SESSION['t']) ? $_SESSION['t'] : 0) < 28800);
    if ($admin) $_SESSION['t'] = time();
}

$vid = isset($_COOKIE['vhs_v']) ? $_COOKIE['vhs_v'] : '';
if (!preg_match('/^[a-f0-9]{32}$/', $vid)) {
    $vid = bin2hex(random_bytes(16));
    setcookie('vhs_v', $vid, ['expires' => time() + 31536000, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
}
$ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '0';

/* ---------- ochrona przed CSRF dla zapytań POST ---------- */
$post = ($_SERVER['REQUEST_METHOD'] === 'POST');
if ($post) {
    if (!isset($_SERVER['HTTP_X_VHS']) || $_SERVER['HTTP_X_VHS'] !== '1') err('Odrzucono.', 403);
    if (!empty($_SERVER['HTTP_ORIGIN'])) {
        $oh = strtolower((string)parse_url($_SERVER['HTTP_ORIGIN'], PHP_URL_HOST));
        $hh = strtolower(preg_replace('/:\d+$/', '', isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : ''));
        if ($oh !== $hh) err('Odrzucono.', 403);
    }
}
function body() {
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) err('Nieprawidłowe dane.');
    return $in;
}

/* ---------- walidacja ---------- */
function okid($s) { return is_string($s) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $s); }
function txt($v, $max) {
    if (!is_string($v)) err('Nieprawidłowe dane.');
    $v = trim($v);
    if ($v === '' || mb_strlen($v) > $max) err('Pole jest puste lub za długie.');
    return $v;
}
function clean_votes($data) {
    $o = [];
    foreach (['libya', 'cyprus'] as $c) {
        if (isset($data[$c])) {
            if (!okid($data[$c])) err('Nieprawidłowy głos.');
            $o[$c] = $data[$c];
        }
    }
    return $o;
}

$a = isset($_GET['a']) ? $_GET['a'] : '';

/* ---------- stan strony ---------- */
if ($a === 'state') {
    $d = jread(STORE) + sdefault();
    $site = $d['site'];
    if (isset($site['content']) && is_array($site['content'])) {
        // puste obiekty {} wracają z JSON-a jako [] – przywracamy je, bo strona na nich pracuje
        foreach (['results', 'vote', 't'] as $k) {
            if (isset($site['content'][$k]) && $site['content'][$k] === []) $site['content'][$k] = new stdClass();
        }
    }
    $data = ['site' => $site, 'entries' => $d['entries'], 'scores' => [], 'votes' => []];
    if ($admin) {
        $data['scores'] = $d['scores'];
        $data['votes'] = $d['votes'];
    } elseif (isset($d['votes'][$vid])) {
        $data['votes'] = [$vid => $d['votes'][$vid]];
    }
    out(['admin' => $admin, 'uid' => $vid, 'data' => $data]);
}

/* ---------- logowanie / wylogowanie ---------- */
if ($a === 'login' && $post) {
    $in = body();
    if (!rate('login:' . $ip, 5, 900, false)) err('Za dużo prób logowania. Spróbuj za 15 minut.', 429);
    $cfg = is_file(ADMINF) ? include ADMINF : null;
    if (!is_array($cfg) || empty($cfg['hash'])) err('Panel nie jest jeszcze skonfigurowany. Otwórz setup.php.', 503);
    $pw = isset($in['password']) && is_string($in['password']) ? $in['password'] : '';
    if (!password_verify($pw, $cfg['hash'])) {
        rate('login:' . $ip, 5, 900, true);
        usleep(500000);
        err('Nieprawidłowe hasło.', 401);
    }
    sess();
    session_regenerate_id(true);
    $_SESSION['adm'] = 1;
    $_SESSION['t'] = time();
    out(['ok' => true]);
}
if ($a === 'logout' && $post) {
    if (isset($_COOKIE['vhs_s'])) {
        sess();
        $_SESSION = [];
        session_destroy();
    }
    out(['ok' => true]);
}

/* ---------- zapis danych ---------- */
if ($a === 'write' && $post) {
    $in = body();
    $op = isset($in['op']) ? $in['op'] : '';
    $path = isset($in['path']) && is_string($in['path']) ? $in['path'] : '';
    $data = isset($in['data']) ? $in['data'] : null;
    $parts = explode('/', $path);
    $colname = $parts[0];
    $id = isset($parts[1]) ? $parts[1] : '';
    if (!in_array($colname, ['site', 'entries', 'scores', 'votes'], true)) err('Nieznana kolekcja.');

    if (!$admin && $colname === 'votes' && $op === 'set') {
        if (!rate('vote:' . $ip, 60, 3600, true)) err('Za dużo głosów z tego adresu. Spróbuj później.', 429);
    }

    $result = with_lock(function () use ($op, $colname, $id, $data, $admin, $vid, $ip) {
        $d = jread(STORE) + sdefault();
        $newId = null;

        if ($colname === 'site') {
            if (!$admin) err('Brak uprawnień.', 403);
            if ($op !== 'set' || $id !== 'content' || !is_array($data)) err('Nieprawidłowe dane.');
            if (strlen(json_encode($data)) > 400000) err('Treść jest za duża.');
            $d['site']['content'] = $data;

        } elseif ($colname === 'entries') {
            if (!$admin) err('Brak uprawnień.', 403);
            if ($op === 'add') {
                if (!is_array($data)) err('Nieprawidłowe dane.');
                $c = isset($data['country']) ? $data['country'] : '';
                if ($c !== 'libya' && $c !== 'cyprus') err('Nieprawidłowy kraj.');
                $newId = 'e' . bin2hex(random_bytes(7));
                $d['entries'][$newId] = [
                    'country' => $c,
                    'artist' => txt(isset($data['artist']) ? $data['artist'] : null, 60),
                    'song' => txt(isset($data['song']) ? $data['song'] : null, 80),
                ];
            } elseif ($op === 'delete') {
                if (!okid($id)) err('Nieprawidłowy identyfikator.');
                unset($d['entries'][$id]);
            } else err('Nieobsługiwana operacja.');

        } elseif ($colname === 'scores') {
            if (!$admin) err('Brak uprawnień.', 403);
            if (!okid($id)) err('Nieprawidłowy identyfikator.');
            if ($op === 'set') {
                if (!is_array($data)) err('Nieprawidłowe dane.');
                $j = isset($data['jury']) ? (int)$data['jury'] : 0;
                $d['scores'][$id] = ['jury' => max(0, min(100, $j)), 'scored' => !empty($data['scored'])];
            } elseif ($op === 'delete') {
                unset($d['scores'][$id]);
            } else err('Nieobsługiwana operacja.');

        } elseif ($colname === 'votes') {
            if (!preg_match('/^[a-f0-9]{32}$/', $id)) err('Nieprawidłowy identyfikator.');
            if ($op === 'delete') {
                if (!$admin) err('Brak uprawnień.', 403);
                unset($d['votes'][$id]);
            } elseif ($op === 'set') {
                if (!is_array($data)) err('Nieprawidłowe dane.');
                $new = clean_votes($data);
                if ($admin) {
                    if ($new) $d['votes'][$id] = $new; else unset($d['votes'][$id]);
                } else {
                    if ($id !== $vid) err('Brak uprawnień.', 403);
                    $cur = isset($d['votes'][$vid]) ? $d['votes'][$vid] : [];
                    $content = isset($d['site']['content']) ? $d['site']['content'] : [];
                    $changed = false;
                    foreach (['libya', 'cyprus'] as $c) {
                        $n = isset($new[$c]) ? $new[$c] : null;
                        $o = isset($cur[$c]) ? $cur[$c] : null;
                        if ($n === $o) continue;
                        if ($n === null) err('Nie można wycofać głosu.', 403);
                        if (empty($content['vote'][$c])) err('Głosowanie jest zamknięte.', 403);
                        if (!isset($d['entries'][$n]) || $d['entries'][$n]['country'] !== $c) err('Nie ma takiego uczestnika.');
                        $changed = true;
                    }
                    if ($changed) {
                        $d['votes'][$vid] = $new + $cur;
                    }
                }
            } else err('Nieobsługiwana operacja.');
        }

        jwrite(STORE, $d);
        return ['ok' => true, 'id' => $newId];
    });
    out($result);
}

/* ---------- zdjęcia (tylko admin) ---------- */
if ($a === 'upload' && $post) {
    if (!$admin) err('Brak uprawnień.', 403);
    if (empty($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) err('Nie udało się odebrać pliku.');
    $f = $_FILES['file'];
    if ($f['size'] > 4 * 1024 * 1024) err('Zdjęcie jest za duże (max 4 MB).');
    $info = @getimagesize($f['tmp_name']);
    $map = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif'];
    if (defined('IMAGETYPE_WEBP')) $map[IMAGETYPE_WEBP] = 'webp';
    if (!$info || !isset($map[$info[2]])) err('To nie jest obsługiwany obraz (JPG, PNG, GIF, WebP).');
    if (!is_dir(UPL) && !@mkdir(UPL, 0755)) err('Brak folderu uploads/.', 500);
    $name = bin2hex(random_bytes(10)) . '.' . $map[$info[2]];
    if (!@move_uploaded_file($f['tmp_name'], UPL . '/' . $name)) err('Nie udało się zapisać zdjęcia (uprawnienia folderu uploads/).', 500);
    out(['id' => $name]);
}

err('Nieznane polecenie.', 404);
