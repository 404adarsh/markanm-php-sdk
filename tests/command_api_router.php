<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input'), true);
$request = [
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'path' => $path,
    'authorization' => $_SERVER['HTTP_AUTHORIZATION'] ?? '',
    'body' => is_array($body) ? $body : [],
];
$logFile = getenv('MARKANM_TEST_REQUESTS_FILE');
if ($logFile) {
    file_put_contents($logFile, json_encode($request, JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND | LOCK_EX);
}

header('Content-Type: application/json');
if ($path === '/api/bot/v1/commands' && $request['method'] === 'GET') {
    echo json_encode(['success' => true, 'commands' => [['command' => 'hello', 'description' => 'Say hello']]]);
} elseif ($path === '/api/bot/v1/commands') {
    echo json_encode(['success' => true, 'saved' => count($request['body']['commands'] ?? [])]);
} elseif ($path === '/api/bot/v1/polling') {
    echo json_encode(['success' => true, 'events' => [['event_type' => 'test.stop', 'payload' => []]]]);
} else {
    http_response_code(404);
    echo json_encode(['error' => ['code' => 'not_found', 'message' => 'Unknown test route']]);
}
