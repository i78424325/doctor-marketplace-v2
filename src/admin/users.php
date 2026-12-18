<?php
declare(strict_types=1);
// Пользователи админки (только владелец): пригласить, выдать новую ссылку, удалить, сменить свой пароль, журнал входов и правок.
require __DIR__ . '/_inc/lib.php';

if (!dm_config()) {
    dm_redirect('setup.php');
}
$me = dm_user();
if (!$me) {
    dm_redirect('login.php?next=' . rawurlencode('/admin/users.php'));
}
if ($me['role'] !== 'owner') {
    dm_page('Нет доступа', '<p>Раздел «Пользователи» открыт только владельцу сайта.</p><p><a class="btn" href="./">В админку</a></p>', 403);
}
$base = 'https://' . preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'doctormarketplace.ru')) . '/admin/';
$msg = isset($_GET['first']) ? 'Админка настроена. Теперь пригласите тех, кто будет её вести.' : '';
$err = '';
$link = '';
$linkFor = '';

if (dm_is_post()) {
    dm_csrf_check();
    $act = (string)($_POST['act'] ?? '');
    $login = dm_norm_login((string)($_POST['login'] ?? ''));
    $users = dm_users()['users'];
    if ($act === 'invite' || $act === 'reset') {
        $name = trim(mb_substr((string)($_POST['name'] ?? ''), 0, 60));
        $role = ($_POST['role'] ?? '') === 'owner' ? 'owner' : 'editor';
        if ($act === 'reset') {
            if (!isset($users[$login])) {
                $err = 'Нет такого пользователя.';
            } elseif ($login === $me['login']) {
                $err = 'Свой пароль меняйте в форме ниже.';
            } else {
                $name = (string)$users[$login]['name'];
                $role = (string)$users[$login]['role'];
            }
        } elseif (!dm_valid_login($login)) {
            $err = 'Логин: от 3 до 32 латинских букв и цифр, можно точку, дефис и подчёркивание.';
        } elseif (isset($users[$login])) {
            $err = 'Такой логин уже есть. Если человек забыл пароль — нажмите «Новая ссылка» у него в списке.';
        } elseif ($name === '') {
            $err = 'Укажите имя.';
        }
        if ($err === '') {
            $tok = rtrim(strtr(base64_encode(random_bytes(24)), '+/', '-_'), '=');
            dm_change('users.json', ['users' => [], 'invites' => []], static function (array &$d) use ($tok, $login, $name, $role, $act, $me) {
                foreach ((array)$d['invites'] as $k => $i) { // одна живая ссылка на логин, просроченные — долой
                    if (($i['login'] ?? '') === $login || (int)($i['expires'] ?? 0) < time()) {
                        unset($d['invites'][$k]);
                    }
                }
                $d['invites'][hash('sha256', $tok)] = ['login' => $login, 'name' => $name, 'role' => $role, 'expires' => time() + DM_INVITE_TTL, 'by' => $me['login']];
                if ($act === 'reset' && isset($d['users'][$login])) { // старый пароль и все входы этого человека больше не действуют
                    $d['users'][$login]['hash'] = '';
                    $d['users'][$login]['pwv'] = (int)($d['users'][$login]['pwv'] ?? 0) + 1;
                }
            });
            $link = $base . 'invite.php?t=' . $tok;
            $linkFor = $name . ' (' . $login . ')';
            dm_log($act === 'reset' ? 'новая ссылка для входа' : 'приглашение', ['target' => $login]);
        }
    } elseif ($act === 'remove') {
        if ($login === $me['login']) {
            $err = 'Себя удалить нельзя.';
        } elseif (!isset($users[$login])) {
            $err = 'Нет такого пользователя.';
        } else {
            dm_change('users.json', ['users' => [], 'invites' => []], static function (array &$d) use ($login) {
                unset($d['users'][$login]);
                foreach ((array)$d['invites'] as $k => $i) {
                    if (($i['login'] ?? '') === $login) {
                        unset($d['invites'][$k]);
                    }
                }
            });
            dm_log('пользователь удалён', ['target' => $login]);
            $msg = 'Доступ ' . $login . ' закрыт: войти он больше не сможет, открытые сессии закрыты.';
        }
    } elseif ($act === 'cancel') {
        dm_change('users.json', ['users' => [], 'invites' => []], static function (array &$d) use ($login) {
            foreach ((array)$d['invites'] as $k => $i) {
                if (($i['login'] ?? '') === $login) {
                    unset($d['invites'][$k]);
                }
            }
        });
        $msg = 'Ссылка для ' . $login . ' отменена.';
    } elseif ($act === 'password') {
        $cur = (string)($_POST['current'] ?? '');
        $p1 = (string)($_POST['password'] ?? '');
        $p2 = (string)($_POST['password2'] ?? '');
        $hash = (string)($users[$me['login']]['hash'] ?? '');
        if ($hash === '' || !password_verify($cur, $hash)) {
            dm_fail('login:' . $me['login']);
            $err = 'Текущий пароль указан неверно.';
        } elseif ($p1 !== $p2) {
            $err = 'Новые пароли не совпадают.';
        } elseif (($w = dm_weak_password($p1, $me['login'])) !== null) {
            $err = $w;
        } else {
            $pwv = dm_change('users.json', ['users' => [], 'invites' => []], static function (array &$d) use ($me, $p1) {
                $d['users'][$me['login']]['hash'] = password_hash($p1, PASSWORD_DEFAULT);
                $d['users'][$me['login']]['pwv'] = (int)($d['users'][$me['login']]['pwv'] ?? 0) + 1;
                return $d['users'][$me['login']]['pwv'];
            });
            dm_start_session_for($me['login'], (int)$pwv); // этот вход остаётся, остальные устройства выйдут
            dm_log('пароль изменён');
            $msg = 'Пароль изменён. На других устройствах нужно войти заново.';
        }
    }
}

$data = dm_users();
$rows = '';
foreach ($data['users'] as $login => $u) {
    $isMe = $login === $me['login'];
    $actions = $isMe ? '<span class="muted">это вы</span>' :
        '<form method="post">' . dm_csrf_field() . '<input type="hidden" name="act" value="reset"><input type="hidden" name="login" value="' . dm_h((string)$login) . '"><button class="btn small ghost" type="submit">Новая ссылка</button></form> '
        . '<form method="post">' . dm_csrf_field() . '<input type="hidden" name="act" value="remove"><input type="hidden" name="login" value="' . dm_h((string)$login) . '"><button class="btn small danger" type="submit">Удалить</button></form>';
    $rows .= '<tr><td><b>' . dm_h((string)($u['name'] ?? '')) . '</b><br><span class="muted">' . dm_h((string)$login) . '</span></td>'
        . '<td>' . (($u['role'] ?? '') === 'owner' ? '<span class="tag">владелец</span>' : 'редактор') . (empty($u['hash']) ? '<br><span class="muted">ждёт новый пароль</span>' : '') . '</td>'
        . '<td>' . dm_h((string)($u['last_login'] ?? '—')) . '</td><td>' . $actions . '</td></tr>';
}
$pending = '';
foreach ($data['invites'] as $i) {
    if ((int)($i['expires'] ?? 0) < time()) {
        continue;
    }
    $pending .= '<li>' . dm_h((string)$i['name']) . ' (' . dm_h((string)$i['login']) . ') — до ' . date('d.m H:i', (int)$i['expires'])
        . ' <form method="post" style="display:inline">' . dm_csrf_field() . '<input type="hidden" name="act" value="cancel"><input type="hidden" name="login" value="' . dm_h((string)$i['login']) . '"><button class="btn small ghost" type="submit">Отменить</button></form></li>';
}
$log = '';
$lines = @file(dm_priv() . '/journal.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
foreach (array_reverse(array_slice($lines, -60)) as $line) {
    $r = json_decode($line, true);
    if (!is_array($r)) {
        continue;
    }
    $files = !empty($r['files']) ? ' — ' . implode(', ', array_slice((array)$r['files'], 0, 4)) . (count((array)$r['files']) > 4 ? '…' : '') : '';
    $log .= dm_h(($r['t'] ?? '') . '  ' . ($r['who'] ?? '—') . '  ' . ($r['what'] ?? '') . (isset($r['target']) ? ': ' . $r['target'] : '') . $files . '  [' . ($r['ip'] ?? '') . ']') . "\n";
}

dm_page('Пользователи админки',
    '<p class="row"><a class="btn small dark" href="./">← В админку</a><a class="btn small ghost" href="leads.php">Заявки</a><a class="btn small ghost" href="logout.php">Выйти</a></p>'
    . ($msg !== '' ? '<p class="ok" role="status">' . dm_h($msg) . '</p>' : '')
    . ($err !== '' ? '<p class="err" role="alert">' . dm_h($err) . '</p>' : '')
    . ($link !== '' ? '<div class="ok"><p><b>Ссылка для ' . dm_h($linkFor) . '</b> — отправьте её этому человеку. Она одноразовая, действует 3 дня, второй раз здесь не покажется:</p><p class="link">' . dm_h($link) . '</p></div>' : '')
    . '<table><thead><tr><th>Кто</th><th>Роль</th><th>Последний вход</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table>'
    . ($pending !== '' ? '<h2>Ждут, пока зададут пароль</h2><ul>' . $pending . '</ul>' : '')
    . '<h2>Пригласить</h2><p class="muted">Редактор правит сайт. Владелец ещё и управляет пользователями и видит журнал.</p>'
    . '<form method="post" autocomplete="off">' . dm_csrf_field() . '<input type="hidden" name="act" value="invite">'
    . '<label>Имя<input name="name" maxlength="60" required placeholder="Например: Артём"></label>'
    . '<label>Логин (латиницей)<input name="login" maxlength="32" required placeholder="artem" autocapitalize="none" spellcheck="false"></label>'
    . '<label>Роль<select name="role"><option value="editor">Редактор</option><option value="owner">Владелец</option></select></label>'
    . '<button class="btn" type="submit">Создать ссылку-приглашение</button></form>'
    . '<h2>Сменить свой пароль</h2><form method="post" autocomplete="off">' . dm_csrf_field() . '<input type="hidden" name="act" value="password">'
    . '<input type="text" name="username" value="' . dm_h($me['login']) . '" autocomplete="username" hidden>'
    . '<label>Текущий пароль<input type="password" name="current" autocomplete="current-password" required></label>'
    . '<label>Новый пароль<input type="password" name="password" autocomplete="new-password" required></label>'
    . '<label>Новый пароль ещё раз<input type="password" name="password2" autocomplete="new-password" required></label>'
    . '<button class="btn ghost" type="submit">Сменить пароль</button></form>'
    . '<h2>Журнал входов и правок</h2><p class="muted">Время московское. Видит только владелец; хранится на сервере, в репозиторий не попадает.</p>'
    . '<div class="log">' . ($log !== '' ? $log : 'Пока пусто.') . '</div>',
    200, true);
