<?php

// Minimal IdeiaBugCatcher for ConnectCommandTest (php -S). The PIN chooses the answer; each
// request is appended to the log file in IBC_STUB_LOG.
$body = file_get_contents('php://input');
if (($_SERVER['HTTP_CONTENT_ENCODING'] ?? '') === 'gzip') {
    $body = gzdecode($body);
}
$data = json_decode($body, true) ?: [];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
file_put_contents(getenv('IBC_STUB_LOG'), json_encode(['path' => $path, 'key' => $_SERVER['HTTP_X_IDEIABUG_KEY'] ?? null, 'data' => $data])."\n", FILE_APPEND);

$answer = static function (int $status, array $json): void {
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($json);
};

if (str_starts_with($path, '/moved/')) {
    http_response_code(301);
    header('Location: '.substr($path, strlen('/moved')));
} elseif ($path === '/api/v1/events') {
    $answer(202, ['status' => 'accepted']);
} elseif ($path === '/api/v1/connect' && ($data['pin'] ?? '') === 'GOOD-2345') {
    $answer(201, ['api_key' => 'abcdef0123456789abcdef0123456789', 'project' => ['name' => 'Loja', 'slug' => 'loja']]);
} elseif ($path === '/api/v1/connect' && ($data['pin'] ?? '') === 'EVIL-2345') {
    $answer(201, ['api_key' => "abcdef0123456789\nAPP_DEBUG=true", 'project' => ['name' => 'Loja']]);
} elseif ($path === '/api/v1/connect') {
    $answer(422, ['message' => 'PIN inválido, expirado ou já usado.']);
} else {
    $answer(404, ['message' => 'Not found']);
}
