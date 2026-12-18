<?php
declare(strict_types=1);
// Приглашение в админку: человек сам придумывает пароль. Ссылка одноразовая и действует 3 дня.
require __DIR__ . '/_inc/lib.php';

if (!dm_config()) {
    dm_redirect('setup.php');
}
$ipKey = 'invite:ip:' . dm_ip();
if (dm_blocked($ipKey) > 0) {
    dm_page('Слишком много попыток', '<p>Попробуйте через 15 минут.</p>', 429);
}
$t = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$key = hash('sha256', $t);
$inv = $t !== '' ? (dm_users()['invites'][$key] ?? null) : null;
if (!$inv || (int)($inv['expires'] ?? 0) < time()) {
    dm_fail($ipKey);
    dm_page('Ссылка недействительна', '<p>Ссылка устарела или уже использована. Попросите владельца сайта прислать новую.</p><p><a class="btn ghost" href="login.php">Ко входу</a></p>', 410);
}
$err = '';
if (dm_is_post()) {
    dm_csrf_check();
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if ($p1 !== $p2) {
        $err = 'Пароли не совпадают.';
    } elseif (($w = dm_weak_password($p1, (string)$inv['login'])) !== null) {
        $err = $w;
    } else {
        $res = dm_change('users.json', ['users' => [], 'invites' => []], static function (array &$d) use ($key, $p1) {
            $i = $d['invites'][$key] ?? null;
            if (!$i || (int)($i['expires'] ?? 0) < time()) {
                return null;
            }
            $login = (string)$i['login'];
            $old = (array)($d['users'][$login] ?? []);
            $pwv = (int)($old['pwv'] ?? 0) + 1;
            $d['users'][$login] = array_merge($old, [
                'name' => (string)$i['name'], 'role' => (string)$i['role'], 'hash' => password_hash($p1, PASSWORD_DEFAULT),
                'pwv' => $pwv, 'created' => $old['created'] ?? date('Y-m-d H:i:s'),
            ]);
            unset($d['invites'][$key]);
            return [$login, $pwv];
        });
        if (!$res) {
            dm_page('Ссылка недействительна', '<p>Ссылка устарела или уже использована. Попросите владельца сайта прислать новую.</p>', 410);
        }
        [$login, $pwv] = $res;
        dm_start_session_for($login, $pwv);
        dm_log('пароль задан по приглашению', ['login' => $login]);
        dm_redirect('/admin/');
    }
}
dm_page('Вход в админку сайта',
    ($err !== '' ? '<p class="err" role="alert">' . dm_h($err) . '</p>' : '')
    . '<p>Здравствуйте, ' . dm_h((string)$inv['name']) . '! Ваш логин: <b>' . dm_h((string)$inv['login']) . '</b>. Придумайте пароль — дальше входите с ним на странице <b>' . dm_h((string)($_SERVER['HTTP_HOST'] ?? '')) . '/admin</b>.</p>'
    . '<form method="post" autocomplete="off">' . dm_csrf_field() . '<input type="hidden" name="t" value="' . dm_h($t) . '">'
    . '<input type="text" name="username" value="' . dm_h((string)$inv['login']) . '" autocomplete="username" hidden>'
    . '<label>Пароль (не короче ' . DM_MIN_PASS . ' символов)<input type="password" name="password" autocomplete="new-password" maxlength="200" required autofocus></label>'
    . '<label>Пароль ещё раз<input type="password" name="password2" autocomplete="new-password" maxlength="200" required></label>'
    . '<button class="btn" type="submit">Сохранить и войти</button></form>');
