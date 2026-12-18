<?php
declare(strict_types=1);
/*
 * Прокси админки к GitHub. Админка (Sveltia, конструктор, журнал) ходит не в api.github.com, а сюда:
 *   /admin/gh/api/v3/…     → https://api.github.com/…
 *   /admin/gh/api/graphql  → https://api.github.com/graphql
 * Пускаем только вошедших в админку и только к репозиторию сайта; ключ GitHub подставляет сервер,
 * в браузер он не попадает. Каждая правка сайта записывается в закрытый журнал: кто, когда, с какого IP, какие файлы.
 */
require __DIR__ . '/_inc/lib.php';

$user = dm_user();
session_write_close(); // не держать сессию, пока ждём GitHub: админка шлёт много запросов сразу
if (!$user) {
    dm_json(401, ['message' => 'Требуется вход в админку', 'dm' => 'login']);
}
// Наша админка всегда шлёт заголовок Authorization; чужой сайт не может отправить его вместе с нашими куками.
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($auth === '') {
    dm_json(403, ['message' => 'Forbidden']);
}
$cfg = dm_config();
if (!$cfg) {
    dm_json(503, ['message' => 'Админка ещё не настроена']);
}

$uri = (string)($_SERVER['REQUEST_URI'] ?? '');
$path = rawurldecode((string)parse_url($uri, PHP_URL_PATH));
$query = (string)(parse_url($uri, PHP_URL_QUERY) ?? '');
$prefix = '/admin/gh';
if (strncmp($path, $prefix . '/', strlen($prefix) + 1) !== 0) {
    dm_json(404, ['message' => 'Not Found']);
}
$rest = substr($path, strlen($prefix));
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$graphql = false;
if ($rest === '/api/graphql') {
    if ($method !== 'POST') {
        dm_json(405, ['message' => 'Method Not Allowed']);
    }
    $graphql = true;
    $target = 'https://api.github.com/graphql';
} elseif (strncmp($rest, '/api/v3/', 8) === 0) {
    $api = substr($rest, 7); // «/user» или «/repos/…»
    $repo = '/repos/' . DM_REPO;
    $allowed = $api === '/user' || $api === $repo || strncmp($api, $repo . '/', strlen($repo) + 1) === 0;
    if (!$allowed || strpos($api, '..') !== false || preg_match('/[\x00-\x1f]/', $api)) {
        dm_json(403, ['message' => 'Этот адрес GitHub админке не нужен']);
    }
    $target = 'https://api.github.com' . implode('/', array_map('rawurlencode', explode('/', $api))) . ($query !== '' ? '?' . $query : '');
} else {
    dm_json(404, ['message' => 'Not Found']);
}
if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    dm_json(405, ['message' => 'Method Not Allowed']);
}

$body = null;
if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $body = (string)file_get_contents('php://input');
    if (strlen($body) > 50 * 1024 * 1024) {
        dm_json(413, ['message' => 'Слишком большой файл']);
    }
}

// Что меняется — для закрытого журнала (правки через GraphQL createCommitOnBranch и через REST).
$change = null;
if ($graphql && $body !== null && strpos($body, 'createCommitOnBranch') !== false) {
    $j = json_decode($body, true);
    $in = is_array($j) ? ($j['variables']['input'] ?? null) : null;
    if (is_array($in)) {
        $fc = (array)($in['fileChanges'] ?? []);
        $files = array_merge(
            array_map(static fn($x) => (string)($x['path'] ?? ''), (array)($fc['additions'] ?? [])),
            array_map(static fn($x) => '− ' . (string)($x['path'] ?? ''), (array)($fc['deletions'] ?? []))
        );
        $change = ['what' => 'правка: ' . mb_substr((string)($in['message']['headline'] ?? ''), 0, 200), 'files' => array_slice($files, 0, 60)];
    }
} elseif (!$graphql && (in_array($method, ['PUT', 'PATCH', 'DELETE'], true) || ($method === 'POST' && preg_match('~/git/(commits|refs)~', $rest)))) {
    $change = ['what' => 'правка через GitHub API: ' . $method . ' ' . mb_substr(substr($rest, 7), 0, 200), 'files' => []];
}

$headers = [
    'Authorization: Bearer ' . $cfg['github_token'],
    'User-Agent: doctormarketplace-admin',
    'X-GitHub-Api-Version: 2022-11-28',
];
foreach (['HTTP_ACCEPT' => 'Accept', 'CONTENT_TYPE' => 'Content-Type', 'HTTP_IF_NONE_MATCH' => 'If-None-Match', 'HTTP_IF_MODIFIED_SINCE' => 'If-Modified-Since'] as $k => $name) {
    if (!empty($_SERVER[$k])) {
        $headers[] = $name . ': ' . str_replace(["\r", "\n"], '', (string)$_SERVER[$k]);
    }
}

$ch = curl_init($target);
curl_setopt_array($ch, [
    CURLOPT_CUSTOMREQUEST => $method,
    CURLOPT_HTTPHEADER => $headers,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 15,
    CURLOPT_TIMEOUT => 120,
    CURLOPT_ENCODING => '', // GitHub отдаёт сжатым — curl распакует
]);
if ($method === 'HEAD') {
    curl_setopt($ch, CURLOPT_NOBODY, true);
}
if ($body !== null) {
    curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
}
$resp = curl_exec($ch);
if ($resp === false) {
    $err = curl_error($ch);
    dm_log('GitHub недоступен', ['login' => $user['login'], 'error' => $err]);
    dm_json(502, ['message' => 'GitHub не ответил, попробуйте ещё раз']);
}
$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$hsize = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
curl_close($ch);
$blocks = preg_split("/\r\n\r\n/", rtrim(substr($resp, 0, $hsize)));
$rawHeaders = (string)end($blocks); // последний блок — заголовки итогового ответа
$out = (string)substr($resp, $hsize);

if ($change !== null) {
    $extra = ['login' => $user['login'], 'files' => $change['files'], 'status' => $status];
    if (preg_match('/"oid"\s*:\s*"([0-9a-f]{40})"/', $out, $m)) {
        $extra['commit'] = $m[1];
    }
    dm_log($change['what'], $extra);
}

http_response_code($status);
dm_headers();
$self = 'https://' . preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'doctormarketplace.ru')) . $prefix . '/api/v3';
$pass = ['content-type', 'etag', 'last-modified', 'link', 'retry-after', 'x-ratelimit-limit', 'x-ratelimit-remaining', 'x-ratelimit-reset', 'x-ratelimit-used', 'x-github-request-id'];
foreach (explode("\r\n", $rawHeaders) as $line) {
    $pos = strpos($line, ':');
    if ($pos === false) {
        continue;
    }
    $name = trim(substr($line, 0, $pos));
    $value = trim(substr($line, $pos + 1));
    if (!in_array(strtolower($name), $pass, true)) {
        continue;
    }
    if (strtolower($name) === 'link') { // ссылки на следующие страницы — тоже через прокси
        $value = str_replace('https://api.github.com', $self, $value);
    }
    header($name . ': ' . $value, true);
}
echo $out;
