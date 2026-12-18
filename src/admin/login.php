<?php
declare(strict_types=1);
// Вход в админку по логину и паролю.
require __DIR__ . '/_inc/lib.php';

if (!dm_config()) {
    dm_redirect('setup.php');
}
$next = dm_next((string)($_POST['next'] ?? $_GET['next'] ?? '/admin/'));
if (dm_user()) {
    dm_redirect($next);
}
$err = '';
$login = '';
if (dm_is_post()) {
    dm_csrf_check();
    $login = dm_norm_login((string)($_POST['login'] ?? ''));
    $err = dm_login($login, (string)($_POST['password'] ?? '')) ?? '';
    if ($err === '') {
        dm_redirect($next);
    }
}
dm_page('Вход в админку',
    ($err !== '' ? '<p class="err" role="alert">' . dm_h($err) . '</p>' : '')
    . '<form method="post" autocomplete="on">' . dm_csrf_field()
    . '<input type="hidden" name="next" value="' . dm_h($next) . '">'
    . '<label>Логин<input name="login" value="' . dm_h($login) . '" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="32" required autofocus></label>'
    . '<label>Пароль<input type="password" name="password" autocomplete="current-password" maxlength="200" required></label>'
    . '<button class="btn" type="submit">Войти</button></form>'
    . '<p class="muted" style="margin-top:16px">Забыли пароль? Попросите владельца сайта прислать новую ссылку для входа.</p>');
