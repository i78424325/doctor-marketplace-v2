<?php
declare(strict_types=1);
/*
 * Первый запуск админки: ключ GitHub (хранится только на сервере) и вход владельца.
 * Настроить можно только ключом с правом записи в репозиторий сайта — посторонний не настроит админку под себя.
 * После настройки страница больше не открывается.
 */
require __DIR__ . '/_inc/lib.php';

if (dm_config()) {
    dm_page('Админка уже настроена', '<p><a class="btn" href="login.php">Войти</a></p>', 404);
}

/** Ключ годится? null — да, иначе текст ошибки. Проверяем доступ к репозиторию и право записи (пустой blob ничего не меняет на сайте). */
function dm_check_token(string $token): ?string
{
    $call = static function (string $method, string $url, ?string $body = null) use ($token): array {
        $ch = curl_init('https://api.github.com' . $url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'User-Agent: doctormarketplace-admin', 'Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$code, is_string($out) ? (json_decode($out, true) ?: []) : []];
    };
    [$code, $repo] = $call('GET', '/repos/' . DM_REPO);
    if ($code === 401) {
        return 'GitHub не принял ключ: проверьте, что скопировали его целиком.';
    }
    if ($code !== 200 || empty($repo['permissions']['push'])) {
        return 'У этого ключа нет доступа к репозиторию сайта.';
    }
    [$code] = $call('POST', '/repos/' . DM_REPO . '/git/blobs', json_encode(['content' => 'admin setup check', 'encoding' => 'utf-8']));
    if ($code !== 201) {
        return 'Ключ не даёт права записи: при создании выберите Contents — Read and write.';
    }
    return null;
}

$err = '';
$v = ['name' => '', 'login' => ''];
if (dm_is_post()) {
    dm_csrf_check();
    $ipKey = 'setup:ip:' . dm_ip();
    $token = trim((string)($_POST['token'] ?? ''));
    $v['name'] = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 60));
    $v['login'] = dm_norm_login((string)($_POST['login'] ?? ''));
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (dm_blocked($ipKey) > 0) {
        $err = 'Слишком много попыток. Попробуйте через 15 минут.';
    } elseif ($v['name'] === '') {
        $err = 'Укажите имя.';
    } elseif (!dm_valid_login($v['login'])) {
        $err = 'Логин: от 3 до 32 латинских букв и цифр, можно точку, дефис и подчёркивание.';
    } elseif ($p1 !== $p2) {
        $err = 'Пароли не совпадают.';
    } elseif (($w = dm_weak_password($p1, $v['login'])) !== null) {
        $err = $w;
    } elseif (preg_match('/^gh[opsu]_/', $token)) {
        $err = 'Это классический ключ — он открывает все ваши репозитории. Нужен ключ «Fine-grained» только для репозитория сайта: он начинается с github_pat_.';
    } elseif (!preg_match('/^github_pat_[A-Za-z0-9_]{20,}$/', $token)) {
        $err = 'Это не похоже на ключ GitHub: он начинается с github_pat_.';
    } elseif (($check = dm_check_token($token)) !== null) {
        dm_fail($ipKey);
        $err = $check;
    } else {
        $done = dm_change('config.json', [], static function (array &$c) use ($token) {
            if (!empty($c['github_token'])) {
                return false;
            }
            $c = ['github_token' => $token, 'created' => date('Y-m-d H:i:s')];
            return true;
        });
        if (!$done) {
            dm_page('Админка уже настроена', '<p><a class="btn" href="login.php">Войти</a></p>', 409);
        }
        dm_change('users.json', ['users' => [], 'invites' => []], static function (array &$d) use ($v, $p1) {
            $d['users'][$v['login']] = ['name' => $v['name'], 'role' => 'owner', 'hash' => password_hash($p1, PASSWORD_DEFAULT), 'pwv' => 1, 'created' => date('Y-m-d H:i:s')];
        });
        dm_start_session_for($v['login'], 1);
        dm_log('админка настроена, владелец создан', ['login' => $v['login']]);
        dm_redirect('users.php?first=1');
    }
}

dm_page('Первый запуск админки',
    ($err !== '' ? '<p class="err" role="alert">' . dm_h($err) . '</p>' : '')
    . '<p>Ключ GitHub останется только на сервере: в браузер и в ссылки он больше не попадает.</p>'
    . '<ol class="muted" style="padding-left:18px;margin:0 0 16px"><li>Откройте <b>github.com → Settings → Developer settings → Fine-grained tokens → Generate new token</b>.</li>'
    . '<li>Repository access: <b>Only select repositories → doctor-marketplace-v2</b>.</li><li>Permissions: <b>Contents — Read and write</b>. Срок — 1 год.</li>'
    . '<li>Нажмите Generate token и вставьте ключ сюда.</li></ol>'
    . '<form method="post" autocomplete="off">' . dm_csrf_field()
    . '<label>Ключ GitHub<input name="token" type="password" autocomplete="off" spellcheck="false" required></label>'
    . '<label>Ваше имя<input name="name" value="' . dm_h($v['name']) . '" maxlength="60" required></label>'
    . '<label>Логин для входа<input name="login" value="' . dm_h($v['login']) . '" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="32" required></label>'
    . '<label>Пароль (не короче ' . DM_MIN_PASS . ' символов)<input type="password" name="password" autocomplete="new-password" maxlength="200" required></label>'
    . '<label>Пароль ещё раз<input type="password" name="password2" autocomplete="new-password" maxlength="200" required></label>'
    . '<button class="btn" type="submit">Настроить админку</button></form>');
