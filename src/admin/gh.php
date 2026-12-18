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
@ini_set('memory_limit', '512M'); // загрузка большой картинки или видео: тело запроса проверяется целиком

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

// Что можно менять через админку: только тексты сайта и загруженные картинки (dm_path_ok).
// Код сайта, PHP и настройки сервера — только разработчик через git: взлом аккаунта редактора не даст доступа к хостингу.
$deny = static function (string $why) use ($user): void {
    dm_log('отказ: ' . $why, ['login' => $user['login']]);
    dm_json(403, ['message' => $why]);
};
$denyPath = static function (string $p) use ($deny): void {
    $deny('Через админку меняются только тексты и картинки сайта (jpg, png, webp, gif, avif, pdf, mp4, webm), а не «' . mb_substr($p, 0, 120) . '»');
};
if ($graphql) {
    $j = json_decode((string)$body, true);
    if (!is_array($j) || array_is_list($j) || !is_string($j['query'] ?? null)) {
        dm_json(400, ['message' => 'Bad Request']);
    }
    // строки и комментарии GraphQL — не код: убираем, чтобы проверять только сам запрос
    $q = (string)preg_replace_callback('/"""[\s\S]*?"""|"(?:[^"\\\\\r\n]|\\\\.)*"|#[^\r\n]*/', static fn($m) => $m[0][0] === '#' ? ' ' : '""', $j['query']);
    if (preg_match('/(?<![A-Za-z0-9_])mutation(?![A-Za-z0-9_])/', $q)) {
        // единственная разрешённая запись — createCommitOnBranch(input: $переменная), ровно как шлют Sveltia и конструктор
        $flat = (string)preg_replace('/[\s,\x{FEFF}]+/u', '', $q);
        if (!preg_match('/^mutation(?:[A-Za-z_]\w*)?\(\$([A-Za-z_]\w*):CreateCommitOnBranchInput!\)\{createCommitOnBranch\(input:\$\1\)\{(.*)\}\}$/s', $flat, $m)) {
            $deny('Админка умеет только сохранять правки');
        }
        $inner = (string)preg_replace('/[A-Za-z_]\w*:file\(path:""\)/', '', $m[2]); // Sveltia спрашивает id сохранённых файлов
        $depth = 0;
        $okSel = (bool)preg_match('/^[A-Za-z0-9_{}]*$/', $inner);
        for ($i = 0, $n = strlen($inner); $okSel && $i < $n; $i++) {
            $depth += $inner[$i] === '{' ? 1 : ($inner[$i] === '}' ? -1 : 0);
            $okSel = $depth >= 0;
        }
        if (!$okSel || $depth !== 0) {
            $deny('Админка умеет только сохранять правки');
        }
        $input = $j['variables'][$m[1]] ?? null;
        $br = is_array($input) ? ($input['branch'] ?? null) : null;
        if (!is_array($br) || isset($br['id']) || strcasecmp((string)($br['repositoryNameWithOwner'] ?? ''), DM_REPO) !== 0) {
            $deny('Сохранять можно только в репозиторий сайта');
        }
        $paths = [];
        dm_gql_paths($input, $paths);
        foreach ($paths as $p) {
            if (!dm_path_ok($p, $user['role'])) {
                $denyPath($p);
            }
        }
    }
    unset($j, $q, $flat, $inner, $input, $br, $paths); // картинки приходят base64 — не держать в памяти копии
    $obj = json_decode((string)$body);
    $body = (string)json_encode($obj, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); // GitHub получит ровно то, что проверили
    unset($obj);
} elseif (!in_array($method, ['GET', 'HEAD'], true)) {
    $repo = '/repos/' . DM_REPO;
    $sub = strncmp($api, $repo . '/', strlen($repo) + 1) === 0 ? substr($api, strlen($repo)) : '';
    if (($method === 'PUT' || $method === 'DELETE') && strncmp($sub, '/contents/', 10) === 0) {
        if (!dm_path_ok(substr($sub, 10), $user['role'])) {
            $denyPath(substr($sub, 10));
        }
    } elseif ($method === 'POST' && in_array($sub, ['/git/blobs', '/git/trees', '/git/commits'], true)) {
        // новые объекты git сами ничего не меняют — проверка будет, когда на них переводят ветку (ниже)
    } elseif ($method === 'PATCH' && preg_match('~^/git/refs/heads/([A-Za-z0-9._-]+)$~', $sub, $rm)) {
        // откат из журнала: смотрим, какие файлы изменятся на ветке, — все должны быть из разрешённых
        $b = json_decode((string)$body, true);
        $sha = is_array($b) ? (string)($b['sha'] ?? '') : '';
        if (!preg_match('/^[0-9a-f]{40}$/', $sha) || !empty($b['force'])) {
            $deny('Перезапись истории через админку запрещена');
        }
        [$code, $c] = dm_gh($cfg['github_token'], 'GET', $repo . '/compare/' . $rm[1] . '...' . $sha);
        $files = is_array($c) ? (array)($c['files'] ?? []) : [];
        if ($code !== 200 || !in_array($c['status'] ?? '', ['ahead', 'identical'], true) || count($files) >= 300) {
            $deny('Не получилось проверить откат — попробуйте ещё раз');
        }
        foreach ($files as $f) {
            foreach ([$f['filename'] ?? '', $f['previous_filename'] ?? null] as $p) {
                if ($p !== null && !dm_path_ok((string)$p, $user['role'])) {
                    $denyPath((string)$p);
                }
            }
        }
        $body = (string)json_encode(['sha' => $sha, 'force' => false]);
    } else {
        $deny('Этого админка не делает');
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
