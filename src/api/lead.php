<?php
declare(strict_types=1);
/*
 * Приём заявок с сайта: формы заявки, чат «Напишите нам», бриф.
 * Заявка сохраняется на сервере (dm-private/leads.jsonl — в России, вне сайта; видна в админке на странице «Заявки»)
 * и уходит письмом на почту сайта. Ответ «принято» — только после записи: если сохранить не вышло,
 * посетитель увидит ошибку и номер телефона, а не ложное «Отправлено».
 */
require dirname(__DIR__) . '/admin/_inc/lib.php';

const DM_LEAD_EMAIL = '{{lead_email}}'; // почта из «Контактов» админки — подставляет build.py
const DM_LEAD_MAX = 8;                  // не больше 8 отправок с одного IP за 10 минут
const DM_LEAD_WINDOW = 600;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    dm_json(405, ['ok' => false]);
}
$raw = (string)file_get_contents('php://input', false, null, 0, 60000);
$in = json_decode($raw, true);
if (!is_array($in)) {
    dm_json(400, ['ok' => false, 'error' => 'bad request']);
}

$limit = dm_limit_file('lead:' . dm_ip());
$prev = json_decode((string)@file_get_contents($limit), true);
$now = time();
$times = array_values(array_filter(is_array($prev) ? (array)($prev['t'] ?? []) : [], static fn($t) => (int)$t > $now - DM_LEAD_WINDOW));
if (count($times) >= DM_LEAD_MAX) {
    dm_json(429, ['ok' => false, 'error' => 'too many']);
}
$times[] = $now;
@file_put_contents($limit, json_encode(['t' => $times]), LOCK_EX);

$s = static function ($v, int $max): string {
    $v = is_scalar($v) ? (string)$v : '';
    $v = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v);
    return mb_substr(trim($v), 0, $max);
};
$type = in_array($in['type'] ?? '', ['lead', 'chat', 'brief'], true) ? (string)$in['type'] : 'lead';
$lead = [
    't' => date('Y-m-d H:i:s'),
    'type' => $type,
    'id' => (string)preg_replace('/[^A-Za-z0-9]/', '', $s($in['lead_id'] ?? '', 40)) ?: bin2hex(random_bytes(6)),
    'name' => $s($in['name'] ?? '', 100),
    'contact' => $s($in['contact'] ?? '', 120),
    'store' => $s($in['store'] ?? '', 200),
    'service' => $s($in['service'] ?? '', 80),
    'message' => $s($in['comment'] ?? ($in['message'] ?? ''), 3000),
    'messages' => array_slice(array_map(static fn($m) => $s($m, 1000), array_values((array)($in['messages'] ?? []))), 0, 40),
    'text' => $type === 'brief' ? $s($in['text'] ?? '', 30000) : '',
    'page' => $s($in['page'] ?? '', 200),
    'source' => $s($in['source'] ?? '', 200),
    'campaign' => $s($in['campaign'] ?? '', 200),
    'consent_pd' => !empty($in['consent_pd']),
    'consent_ads' => !empty($in['consent_ads']),
    'ip' => dm_ip(),
    'ua' => $s($_SERVER['HTTP_USER_AGENT'] ?? '', 300),
    // скрытое поле-ловушка заполнено — скорее всего бот; сохраняем с пометкой (вдруг автозаполнение браузера), но без письма
    'spam' => trim((string)(is_scalar($in['website'] ?? null) ? $in['website'] : '')) !== '',
];
$empty = $type === 'brief' ? $lead['text'] === '' : ($lead['name'] === '' && $lead['contact'] === '' && !$lead['messages']);
if ($empty) {
    dm_json(400, ['ok' => false, 'error' => 'empty']);
}

$saved = @file_put_contents(dm_priv() . '/leads.jsonl', json_encode($lead, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
if ($saved === false) {
    dm_json(500, ['ok' => false, 'error' => 'storage']);
}

// Письмо на почту сайта — по возможности; заявка уже сохранена и видна в админке.
$to = (string)(dm_load('config.json')['lead_email'] ?? '') ?: DM_LEAD_EMAIL;
if (!$lead['spam'] && filter_var($to, FILTER_VALIDATE_EMAIL)) {
    $kind = ['lead' => 'Заявка с сайта', 'chat' => 'Сообщение в чате сайта', 'brief' => 'Бриф с сайта'][$type];
    $subject = $kind . ($lead['name'] !== '' ? ': ' . $lead['name'] : '') . ($lead['service'] !== '' ? ' — ' . $lead['service'] : '');
    $lines = [$kind, 'Время (МСК): ' . $lead['t']];
    foreach (['name' => 'Имя', 'contact' => 'Контакт', 'store' => 'Магазин', 'service' => 'Услуга', 'message' => 'Комментарий', 'page' => 'Страница', 'source' => 'Откуда пришёл', 'campaign' => 'Метка'] as $k => $label) {
        if ($lead[$k] !== '') {
            $lines[] = $label . ': ' . $lead[$k];
        }
    }
    if ($lead['messages']) {
        $lines[] = "\nСообщения:\n" . implode("\n", array_map(static fn($m) => '— ' . $m, $lead['messages']));
    }
    if ($lead['text'] !== '') {
        $lines[] = "\n" . $lead['text'];
    }
    $lines[] = "\nСогласие на обработку ПД: " . ($lead['consent_pd'] ? 'да' : 'нет') . '; на рекламу: ' . ($lead['consent_ads'] ? 'да' : 'нет');
    $lines[] = 'Все заявки: https://' . preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'doctormarketplace.ru')) . '/admin/leads.php';
    $headers = ['MIME-Version: 1.0', 'Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit'];
    if (filter_var($lead['contact'], FILTER_VALIDATE_EMAIL)) {
        $headers[] = 'Reply-To: ' . $lead['contact'];
    }
    @mail($to, '=?UTF-8?B?' . base64_encode(mb_substr($subject, 0, 150)) . '?=', implode("\n", $lines), implode("\r\n", $headers));
}
dm_json(200, ['ok' => true, 'id' => $lead['id']]);
