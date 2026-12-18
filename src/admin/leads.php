<?php
declare(strict_types=1);
// Заявки с сайта (формы, чат, бриф) — только владельцам. Хранятся на сервере, в репозиторий не попадают.
require __DIR__ . '/_inc/lib.php';

if (!dm_config()) {
    dm_redirect('setup.php');
}
$me = dm_user();
if (!$me) {
    dm_redirect('login.php?next=' . rawurlencode('/admin/leads.php'));
}
session_write_close();
if ($me['role'] !== 'owner') {
    dm_page('Нет доступа', '<p>Заявки видит только владелец сайта: в них личные данные клиентов.</p><p><a class="btn" href="./">В админку</a></p>', 403);
}

$byId = [];
$lines = @file(dm_priv() . '/leads.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
foreach (array_slice($lines, -2000) as $line) {
    $r = json_decode($line, true);
    if (!is_array($r)) {
        continue;
    }
    $id = (string)($r['id'] ?? '');
    if ($id !== '' && isset($byId[$id])) { // тот же разговор в чате или повтор заявки — дополняем
        $old = $byId[$id];
        foreach ($r as $k => $v) {
            if ($v !== '' && $v !== [] && $v !== false) {
                $old[$k] = $v;
            }
        }
        $old['first'] = $byId[$id]['first'];
        $byId[$id] = $old;
    } else {
        $byId[$id !== '' ? $id : bin2hex(random_bytes(4))] = $r + ['first' => $r['t'] ?? ''];
    }
}
$all = array_reverse(array_values($byId));
$kinds = ['lead' => 'Заявка', 'chat' => 'Чат', 'brief' => 'Бриф'];
$cards = '';
foreach (array_slice($all, 0, 300) as $r) {
    $contact = (string)($r['contact'] ?? '');
    $digits = preg_replace('/\D/', '', $contact);
    $links = '';
    if (!preg_match('/[a-zа-яё@]/iu', $contact) && strlen($digits) >= 10) {
        $links .= ' <a class="btn small" href="tel:+' . dm_h(strlen($digits) === 11 && $digits[0] === '8' ? '7' . substr($digits, 1) : $digits) . '">Позвонить</a>';
    }
    if (preg_match('/^@?([A-Za-z][A-Za-z0-9_]{4,31})$/', $contact, $m) || preg_match('~t\.me/([A-Za-z][A-Za-z0-9_]{4,})~', $contact, $m)) {
        $links .= ' <a class="btn small ghost" href="https://t.me/' . dm_h($m[1]) . '" target="_blank" rel="noopener noreferrer">Telegram</a>';
    }
    if (filter_var($contact, FILTER_VALIDATE_EMAIL)) {
        $links .= ' <a class="btn small ghost" href="mailto:' . dm_h($contact) . '">Написать</a>';
    }
    $rows = '';
    foreach (['name' => 'Имя', 'store' => 'Магазин', 'service' => 'Услуга', 'message' => 'Комментарий', 'page' => 'Страница', 'source' => 'Откуда', 'campaign' => 'Метка'] as $k => $label) {
        if (!empty($r[$k])) {
            $rows .= '<tr><th>' . $label . '</th><td>' . nl2br(dm_h((string)$r[$k])) . '</td></tr>';
        }
    }
    if (!empty($r['messages'])) {
        $rows .= '<tr><th>Сообщения</th><td>' . implode('<br>', array_map(static fn($m) => '— ' . dm_h((string)$m), (array)$r['messages'])) . '</td></tr>';
    }
    $text = !empty($r['text']) ? '<details><summary>Ответы брифа</summary><div class="log">' . dm_h((string)$r['text']) . '</div></details>' : '';
    $cards .= '<section style="border-top:1px solid rgba(16,32,24,.1);padding:16px 0">'
        . '<p class="row"><span class="tag">' . dm_h($kinds[$r['type'] ?? 'lead'] ?? 'Заявка') . '</span>' . (!empty($r['spam']) ? '<span class="tag" style="background:#fde2e2;color:#8a1c1c">Похоже на спам</span>' : '') . '<b>' . dm_h((string)($r['t'] ?? '')) . '</b>'
        . '<span class="muted">' . dm_h($contact !== '' ? $contact : 'без контакта') . '</span>' . $links . '</p>'
        . ($rows !== '' ? '<table>' . $rows . '</table>' : '') . $text
        . '<p class="muted" style="margin-top:8px">Согласие на обработку ПД: ' . (!empty($r['consent_pd']) ? 'да' : 'нет') . ' · на рекламу: ' . (!empty($r['consent_ads']) ? 'да' : 'нет') . ' · IP ' . dm_h((string)($r['ip'] ?? '')) . '</p></section>';
}
dm_page('Заявки с сайта',
    '<p class="row"><a class="btn small dark" href="./">← В админку</a><a class="btn small ghost" href="users.php">Пользователи</a><a class="btn small ghost" href="logout.php">Выйти</a></p>'
    . '<p class="muted">Время московское. Копия каждой заявки приходит письмом на почту сайта. Показаны последние ' . min(300, count($all)) . ' из ' . count($all) . '.</p>'
    . ($cards !== '' ? $cards : '<p>Заявок пока нет.</p>'),
    200, true);
