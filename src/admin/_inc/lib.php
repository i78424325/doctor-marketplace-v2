<?php
declare(strict_types=1);
/*
 * Вход в админку «Доктор Маркетплейс»: общие функции для страниц admin/*.php.
 *
 * Закрытые данные — ключ GitHub, пользователи, сессии, журнал входов — лежат в папке dm-private
 * в домашней папке хостинга, рядом с папкой сайтов: из браузера она недоступна, выкладка сайта её не трогает.
 * Сам этот файл из браузера тоже не открывается: папка admin/_inc закрыта в .htaccess.
 */

date_default_timezone_set('Europe/Moscow');

const DM_REPO = 'i78424325/doctor-marketplace-v2';
const DM_IDLE = 8 * 3600;           // без действий — выход через 8 часов
const DM_MAX_AGE = 7 * 24 * 3600;   // вход живёт не дольше недели
const DM_FAILS = 5;                 // 5 неверных паролей за 15 минут —
const DM_WINDOW = 15 * 60;          // — вход для этого логина и этого IP закрыт на 15 минут
const DM_MIN_PASS = 10;
const DM_INVITE_TTL = 72 * 3600;    // ссылка-приглашение действует 3 дня

/* ---------- закрытая папка и файлы в ней ---------- */

function dm_priv(): string
{
    static $dir = null;
    if ($dir === null) {
        // admin/_inc → admin → папка сайта → www → домашняя папка хостинга
        $dir = dirname(__DIR__, 4) . '/dm-private';
        $docroot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($docroot !== '' && strpos($dir . '/', $docroot . '/') === 0) {
            http_response_code(500);
            exit('dm-private не должна лежать внутри сайта');
        }
        foreach (['', '/sessions', '/limits'] as $sub) {
            if (!is_dir($dir . $sub)) {
                @mkdir($dir . $sub, 0700, true);
            }
        }
    }
    return $dir;
}

function dm_load(string $name, array $default = []): array
{
    $raw = @file_get_contents(dm_priv() . '/' . $name);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($data) ? $data : $default;
}

function dm_save(string $name, array $data): void
{
    $file = dm_priv() . '/' . $name;
    $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
        throw new RuntimeException('Не удалось сохранить ' . $name);
    }
    @chmod($tmp, 0600);
    rename($tmp, $file);
}

/** Изменить файл под блокировкой: $fn получает данные по ссылке и возвращает результат. */
function dm_change(string $name, array $default, callable $fn)
{
    $lock = fopen(dm_priv() . '/' . $name . '.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $data = dm_load($name, $default);
        $result = $fn($data);
        dm_save($name, $data);
        return $result;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function dm_config(): ?array
{
    $c = dm_load('config.json');
    return !empty($c['github_token']) ? $c : null;
}

function dm_users(): array
{
    $u = dm_load('users.json', ['users' => [], 'invites' => []]);
    $u['users'] = (array)($u['users'] ?? []);
    $u['invites'] = (array)($u['invites'] ?? []);
    return $u;
}

/** Журнал входов и правок (закрытый, на сервере): время по Москве, IP, кто, что. */
function dm_log(string $what, array $extra = []): void
{
    $who = $extra['login'] ?? ($_SESSION['u']['login'] ?? null);
    unset($extra['login']);
    $row = ['t' => date('Y-m-d H:i:s'), 'ip' => dm_ip(), 'who' => $who, 'what' => $what] + $extra;
    @file_put_contents(dm_priv() . '/journal.log', json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

/* ---------- что можно менять через админку ---------- */

/**
 * Через админку меняются только тексты сайта (content/*.json) и загруженные файлы (src/img/uploads: картинки, pdf, видео).
 * Код сайта — build.py, шаблоны, PHP, .htaccess — только разработчик через git: так взлом аккаунта редактора
 * не превратится в доступ к хостингу.
 */
function dm_path_ok(string $p, string $role): bool
{
    $p = ltrim(str_replace('\\', '/', $p), '/');
    if ($p === '' || strpos($p, '..') !== false || preg_match('~(^|/)\.~', $p) || preg_match('/[\x00-\x1f]/', $p)) {
        return false;
    }
    if (strncmp($p, 'content/', 8) === 0) {
        return (bool)preg_match('~\.json$~i', $p);
    }
    if (strncmp($p, 'src/img/uploads/', 16) === 0) {
        return (bool)preg_match('~^src/img/uploads/[^/]+\.(webp|png|jpe?g|gif|avif|pdf|mp4|webm)$~i', $p);
    }
    return $p === 'src/admin/journal-key.json' && $role === 'owner';
}

/** Все пути из fileChanges (additions/deletions) в переменных GraphQL — где бы они ни лежали. */
function dm_gql_paths($v, array &$out): void
{
    if (!is_array($v)) {
        return;
    }
    foreach ($v as $k => $x) {
        if (($k === 'additions' || $k === 'deletions') && is_array($x)) {
            foreach ($x as $f) {
                $out[] = is_array($f) ? (string)($f['path'] ?? '') : '';
            }
        } else {
            dm_gql_paths($x, $out);
        }
    }
}

/** Запрос к GitHub с ключом сервера: [код ответа, разобранный JSON или null]. */
function dm_gh(string $token, string $method, string $path, ?string $body = null): array
{
    $ch = curl_init('https://api.github.com' . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $token,
            'User-Agent: doctormarketplace-admin',
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
        ],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $out = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$code, is_string($out) ? json_decode($out, true) : null];
}

/* ---------- кто пришёл ---------- */

function dm_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $public = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    if (!$public) { // запрос пришёл через nginx хостинга — настоящий адрес в его заголовке
        foreach (['HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
            $v = trim(explode(',', (string)($_SERVER[$h] ?? ''))[0]);
            if ($v !== '' && filter_var($v, FILTER_VALIDATE_IP)) {
                return $v;
            }
        }
    }
    return $ip;
}

function dm_norm_login(string $login): string
{
    return strtolower(trim($login));
}

function dm_valid_login(string $login): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9._-]{2,31}$/', $login);
}

/** Пароль годится? Возвращает текст ошибки или null. */
function dm_weak_password(string $pass, string $login): ?string
{
    if (mb_strlen($pass) < DM_MIN_PASS) {
        return 'Пароль должен быть не короче ' . DM_MIN_PASS . ' символов.';
    }
    if ($login !== '' && stripos($pass, $login) !== false) {
        return 'Пароль не должен содержать логин.';
    }
    if (preg_match('/^(.)\1+$/u', $pass) || in_array(strtolower($pass), ['1234567890', 'qwertyuiop', 'password12', 'йцукенгшщз'], true)) {
        return 'Слишком простой пароль.';
    }
    return null;
}

/* ---------- сессия ---------- */

function dm_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', (string)DM_MAX_AGE);
    ini_set('session.gc_probability', '0'); // старые сессии чистим сами (ниже), без системного крона
    session_save_path(dm_priv() . '/sessions');
    session_name('dm_admin');
    session_set_cookie_params([
        'lifetime' => 0, 'path' => '/admin', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    session_start();
    if (random_int(1, 100) === 1) {
        foreach (glob(dm_priv() . '/sessions/sess_*') ?: [] as $f) {
            if (@filemtime($f) < time() - DM_MAX_AGE) {
                @unlink($f);
            }
        }
    }
}

/** Вошедший пользователь или null. Сессия кончается без действий, по сроку, при смене пароля и удалении пользователя. */
function dm_user(): ?array
{
    dm_session();
    $s = $_SESSION['u'] ?? null;
    if (!is_array($s) || empty($s['login'])) {
        return null;
    }
    $now = time();
    $rec = dm_users()['users'][$s['login']] ?? null;
    if (!$rec || empty($rec['hash']) || (int)($rec['pwv'] ?? 0) !== (int)($s['pwv'] ?? -1)
        || $now - (int)($s['seen'] ?? 0) > DM_IDLE || $now - (int)($s['since'] ?? 0) > DM_MAX_AGE) {
        dm_logout();
        return null;
    }
    if ($now - (int)$s['seen'] > 60) {
        $_SESSION['u']['seen'] = $now;
    }
    return ['login' => (string)$s['login'], 'name' => (string)($rec['name'] ?? $s['login']), 'role' => (string)($rec['role'] ?? 'editor')];
}

function dm_start_session_for(string $login, int $pwv): void
{
    dm_session();
    session_regenerate_id(true);
    $_SESSION['u'] = ['login' => $login, 'pwv' => $pwv, 'since' => time(), 'seen' => time()];
}

function dm_logout(): void
{
    dm_session();
    $_SESSION = [];
    session_regenerate_id(true);
}

/* ---------- защита от подбора пароля ---------- */

function dm_limit_file(string $key): string
{
    return dm_priv() . '/limits/' . hash('sha256', $key) . '.json';
}

/** Сколько секунд ещё закрыт вход для ключа (логин или IP). */
function dm_blocked(string $key): int
{
    $d = json_decode((string)@file_get_contents(dm_limit_file($key)), true);
    return is_array($d) ? max(0, (int)($d['until'] ?? 0) - time()) : 0;
}

function dm_fail(string $key): void
{
    $file = dm_limit_file($key);
    $d = json_decode((string)@file_get_contents($file), true);
    $d = is_array($d) ? $d : [];
    $now = time();
    $fails = array_values(array_filter((array)($d['fails'] ?? []), static fn($t) => (int)$t > $now - DM_WINDOW));
    $fails[] = $now;
    $until = (int)($d['until'] ?? 0);
    if (count($fails) >= DM_FAILS) {
        $until = $now + DM_WINDOW;
        $fails = [];
    }
    @file_put_contents($file, json_encode(['fails' => $fails, 'until' => $until]), LOCK_EX);
}

function dm_unblock(string $key): void
{
    @unlink(dm_limit_file($key));
}

/** Вход по логину и паролю. Возвращает null при успехе или текст ошибки. */
function dm_login(string $login, string $pass): ?string
{
    $login = dm_norm_login($login);
    $keys = ['ip:' . dm_ip(), 'login:' . $login];
    foreach ($keys as $k) {
        $wait = dm_blocked($k);
        if ($wait > 0) {
            return 'Слишком много неудачных попыток. Попробуйте через ' . (int)ceil($wait / 60) . ' мин.';
        }
    }
    $rec = dm_users()['users'][$login] ?? null;
    if (!$rec || empty($rec['hash'])) {
        password_hash($pass, PASSWORD_DEFAULT); // ответ идёт столько же, сколько с настоящим логином
        $ok = false;
    } else {
        $ok = password_verify($pass, (string)$rec['hash']);
    }
    if (!$ok) {
        foreach ($keys as $k) {
            dm_fail($k);
        }
        dm_log('вход: неверный логин или пароль', ['login' => $login]);
        return 'Неверный логин или пароль.';
    }
    foreach ($keys as $k) {
        dm_unblock($k);
    }
    dm_change('users.json', ['users' => [], 'invites' => []], static function (array &$d) use ($login, $pass) {
        if (!isset($d['users'][$login])) {
            return;
        }
        $d['users'][$login]['last_login'] = date('Y-m-d H:i:s');
        if (password_needs_rehash((string)$d['users'][$login]['hash'], PASSWORD_DEFAULT)) {
            $d['users'][$login]['hash'] = password_hash($pass, PASSWORD_DEFAULT);
        }
    });
    dm_start_session_for($login, (int)($rec['pwv'] ?? 0));
    dm_log('вход', ['login' => $login]);
    return null;
}

/* ---------- формы ---------- */

function dm_csrf(): string
{
    dm_session();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return (string)$_SESSION['csrf'];
}

function dm_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . dm_h(dm_csrf()) . '">';
}

function dm_csrf_check(): void
{
    dm_session();
    $t = (string)($_POST['csrf'] ?? '');
    if ($t === '' || !hash_equals((string)($_SESSION['csrf'] ?? ''), $t)) {
        dm_page('Форма устарела', '<p>Страница была открыта слишком давно. Обновите её и попробуйте ещё раз.</p>', 400);
    }
}

function dm_is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

/** Куда вернуть после входа: только страницы админки этого сайта. */
function dm_next(string $next): string
{
    return preg_match('~^/admin/[A-Za-z0-9._/?=&%-]*$~', $next) && strpos($next, '//') === false ? $next : '/admin/';
}

function dm_redirect(string $to): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

/* ---------- ответы ---------- */

function dm_h(?string $s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function dm_headers(): void
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
}

function dm_json(int $code, array $data): never
{
    http_response_code($code);
    dm_headers();
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

const DM_CSS = <<<'CSS'
*{box-sizing:border-box}html{-webkit-text-size-adjust:100%}
body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px 16px;background:#F4F3EF;color:#121C16;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Arial,sans-serif}
.box{width:100%;max-width:440px;background:#fff;border-radius:20px;padding:28px 24px;box-shadow:0 0 0 1px rgba(16,32,24,.08),0 24px 60px -30px rgba(16,32,24,.35)}
.box.wide{max-width:860px}
.brand{display:inline-flex;align-items:center;gap:10px;color:#0F3B2A;font-weight:800;text-decoration:none;margin-bottom:14px}
.brand i{width:28px;height:28px;border-radius:8px;background:#4EB679;display:inline-block}
h1{font-size:24px;line-height:1.25;margin:0 0 16px}h2{font-size:18px;margin:26px 0 10px}
p{margin:0 0 12px}.muted{color:#56625C;font-size:14px}
label{display:block;font-weight:600;font-size:14px;margin:0 0 12px}
input,select{display:block;width:100%;margin-top:6px;padding:12px 14px;border:1px solid rgba(16,32,24,.22);border-radius:12px;font:inherit;background:#fff;color:inherit}
input:focus,select:focus{outline:3px solid rgba(78,182,121,.45);border-color:#4EB679}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:48px;padding:12px 22px;border:0;border-radius:999px;background:#4EB679;color:#0B1A12;font:inherit;font-weight:700;cursor:pointer;text-decoration:none}
.btn:hover{background:#45A96E}.btn.dark{background:#0F3B2A;color:#fff}.btn.ghost{background:transparent;box-shadow:inset 0 0 0 1.5px rgba(16,32,24,.25);color:#121C16}
.btn.small{min-height:36px;padding:6px 14px;font-size:14px}.btn.danger{background:#FDECEC;color:#A4161A}
.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.err{background:#FDECEC;color:#8A1116;border-radius:12px;padding:10px 14px}
.ok{background:#EAF7EF;color:#0E5A34;border-radius:12px;padding:10px 14px}
.link{word-break:break-all;background:#F4F3EF;border-radius:12px;padding:12px;font:14px/1.4 Menlo,Consolas,monospace}
table{width:100%;border-collapse:collapse;font-size:14px}th,td{text-align:left;padding:10px 8px;border-bottom:1px solid rgba(16,32,24,.08);vertical-align:top}th{color:#56625C;font-weight:600}
td form{display:inline}.tag{display:inline-block;padding:2px 8px;border-radius:999px;background:#EAF7EF;color:#0E5A34;font-size:12px;font-weight:700}
.log{max-height:320px;overflow:auto;font:13px/1.5 Menlo,Consolas,monospace;background:#F4F3EF;border-radius:12px;padding:10px 12px;white-space:pre-wrap}
@media (max-width:640px){.box{padding:22px 16px}table,thead,tbody,tr,td,th{display:block}thead{display:none}td{border:0;padding:4px 0}tr{padding:10px 0;border-bottom:1px solid rgba(16,32,24,.08)}}
CSS;

/** Простая страница админки (вход, приглашение, пользователи) и выход из скрипта. */
function dm_page(string $title, string $body, int $code = 200, bool $wide = false): never
{
    http_response_code($code);
    dm_headers();
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
    echo '<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex,nofollow"><title>' . dm_h($title) . ' — Доктор Маркетплейс</title>'
        . '<style>' . DM_CSS . '</style></head><body><main class="box' . ($wide ? ' wide' : '') . '">'
        . '<a class="brand" href="/"><i aria-hidden="true"></i>Доктор Маркетплейс</a><h1>' . dm_h($title) . '</h1>' . $body
        . '</main></body></html>';
    exit;
}

/**
 * Страница админки (Sveltia, конструктор, журнал) — только после входа.
 * Сама страница лежит в закрытой папке admin/_app; ключ GitHub в браузер не попадает:
 * админка ходит к GitHub через admin/gh (gh.php), а там сервер подставляет ключ сам.
 */
function dm_gate(string $file, bool $ownerOnly = false): never
{
    if (!dm_config()) {
        dm_redirect('setup.php');
    }
    $u = dm_user();
    if (!$u) {
        dm_redirect('login.php?next=' . rawurlencode((string)($_SERVER['REQUEST_URI'] ?? '/admin/')));
    }
    session_write_close();
    if ($ownerOnly && $u['role'] !== 'owner') {
        dm_page('Нет доступа', '<p>Этот раздел открыт только владельцу сайта.</p><p><a class="btn" href="./">В админку</a></p>', 403);
    }
    $html = (string)@file_get_contents(dirname(__DIR__) . '/_app/' . basename($file));
    if ($html === '') {
        dm_page('Ошибка', '<p>Не найдена страница админки.</p>', 500);
    }
    dm_headers();
    header('Content-Type: text/html; charset=utf-8');
    $me = $u + ['ip' => dm_ip()];
    $flags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $boot = '<script>window.DM_USER=' . json_encode($me, $flags) . ';try{var k="sveltia-cms.user",o=JSON.parse(localStorage.getItem(k)||"null");'
        . 'if(!o||o.token!=="dm-session"){localStorage.setItem(k,JSON.stringify({backendName:"github",token:"dm-session"}))}}catch(e){}</script>';
    echo preg_replace('~<head>~i', '<head>' . $boot, $html, 1);
    exit;
}
