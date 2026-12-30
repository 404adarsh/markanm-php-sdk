<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/Bot.php';

use MarkanM\Bot\AI;
use MarkanM\Bot\Bot;
use MarkanM\Bot\Event;
use MarkanM\Bot\MarkanMException;
use MarkanM\Bot\Webhook;
use MarkanM\Bot\WebhookException;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function readMockRequests(string $path): array
{
    $contents = file_get_contents($path);
    if ($contents === false || trim($contents) === '') return [];
    return array_map(
        static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
        array_filter(explode(PHP_EOL, trim($contents)))
    );
}

$event = new Event([
    'event_id' => 'evt_test',
    'event_type' => 'message.created',
    'payload' => ['room_id' => 'room_1', 'text' => 'hello'],
]);
check($event->id === 'evt_test' && $event->type === 'message.created', 'Event fields should map from API data.');
check($event->payload['room_id'] === 'room_1', 'Event payload should remain accessible.');

$secret = 'local-test-secret';
$timestamp = time();
$body = '{"event_id":"evt_signed","event_type":"message.created"}';
$digest = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
$signedEvent = Webhook::verify($body, "t={$timestamp},v1={$digest}", $secret);
check($signedEvent->id === 'evt_signed', 'A valid raw-body signature should produce an Event.');

foreach ([
    fn() => Webhook::verify($body . ' ', "t={$timestamp},v1={$digest}", $secret),
    fn() => Webhook::verify($body, 't=1,v1=bad', $secret, 10),
] as $invalidWebhook) {
    try {
        $invalidWebhook();
        throw new RuntimeException('Invalid webhook should be rejected.');
    } catch (WebhookException) {
        // Expected for tampered bodies and expired signatures.
    }
}

foreach ([fn() => new Bot(''), fn() => new AI('')] as $invalidCredential) {
    try {
        $invalidCredential();
        throw new RuntimeException('Empty credentials should be rejected.');
    } catch (MarkanMException) {
        // Expected validation behavior.
    }
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($socket === false) throw new RuntimeException("Could not reserve a test port: {$error}");
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int)substr(strrchr((string)$address, ':'), 1);
$requestLog = tempnam(sys_get_temp_dir(), 'markanm-php-sdk-');
if ($requestLog === false) throw new RuntimeException('Could not create a temporary request log.');
$previousRequestLog = getenv('MARKANM_TEST_REQUESTS_FILE');
putenv('MARKANM_TEST_REQUESTS_FILE=' . $requestLog);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/command_api_router.php'],
    [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', '/dev/null', 'a'],
        2 => ['file', '/dev/null', 'a'],
    ],
    $serverPipes,
    __DIR__
);
if (!is_resource($server)) {
    if ($previousRequestLog === false) putenv('MARKANM_TEST_REQUESTS_FILE');
    else putenv('MARKANM_TEST_REQUESTS_FILE=' . $previousRequestLog);
    unlink($requestLog);
    throw new RuntimeException('Could not start the local command API test server.');
}

try {
    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $connection = @stream_socket_client("tcp://127.0.0.1:{$port}", $connectError, $connectMessage, 0.1);
        if ($connection !== false) {
            fclose($connection);
            $ready = true;
            break;
        }
        usleep(20_000);
    }
    check($ready, 'The local command API test server should start.');
    $baseUrl = "http://127.0.0.1:{$port}/api/bot/v1";

    $manual = new Bot('test-token', baseUrl: $baseUrl, syncCommandsOnStart: false);
    check($manual->getMyCommands() === [['command' => 'hello', 'description' => 'Say hello']], 'getMyCommands should return catalog entries.');
    check($manual->setMyCommands([['command' => 'welcome', 'description' => 'Greet a user']])['saved'] === 1, 'setMyCommands should publish the supplied commands.');
    $manual->deleteMyCommands(['welcome']);
    $manualRequests = readMockRequests($requestLog);
    check(
        array_column($manualRequests, 'method') === ['GET', 'POST', 'DELETE'],
        'Command catalog methods should use GET, POST, and DELETE.'
    );
    check(
        array_unique(array_column($manualRequests, 'path')) === ['/api/bot/v1/commands'],
        'Command catalog methods should use the bot command endpoint.'
    );
    check($manualRequests[1]['body'] === ['commands' => [['command' => 'welcome', 'description' => 'Greet a user']]], 'setMyCommands should send the command list in the API body.');
    check($manualRequests[2]['body'] === ['commands' => ['welcome']], 'deleteMyCommands should send command names in the API body.');
    check($manualRequests[0]['authorization'] === 'Bearer test-token', 'Command catalog requests should authenticate with the bot token.');

    $auto = new Bot('test-token', baseUrl: $baseUrl);
    $auto->command('/welcome', static fn() => null, 'Greet a user');
    $auto->command('help', static fn() => null);
    $auto->on('test.stop', static function () use ($auto): void { $auto->stop(); });
    $auto->runPolling(1);
    $autoRequests = array_slice(readMockRequests($requestLog), count($manualRequests));
    check(
        array_column($autoRequests, 'path') === ['/api/bot/v1/commands', '/api/bot/v1/polling'],
        'Polling startup should sync commands before polling.'
    );
    check(
        $autoRequests[0]['body'] === ['commands' => [
            ['command' => 'welcome', 'description' => 'Greet a user'],
            ['command' => 'help', 'description' => 'Help'],
        ]],
        'Polling startup should publish registered names and descriptions.'
    );

    $optedOut = new Bot('test-token', baseUrl: $baseUrl, syncCommandsOnStart: false);
    $optedOut->command('welcome', static fn() => null, 'Greet a user');
    $optedOut->on('test.stop', static function () use ($optedOut): void { $optedOut->stop(); });
    $beforeOptOut = count(readMockRequests($requestLog));
    $optedOut->runPolling(1);
    $optOutRequests = array_slice(readMockRequests($requestLog), $beforeOptOut);
    check(
        array_column($optOutRequests, 'path') === ['/api/bot/v1/polling'],
        'syncCommandsOnStart=false should skip startup synchronization.'
    );

    $invalid = new Bot('test-token');
    $invalid->command('bad-name', static fn() => null);
    try {
        $invalid->syncMyCommands();
        throw new RuntimeException('Invalid command names should be rejected before API requests.');
    } catch (MarkanMException $error) {
        check(str_contains($error->getMessage(), 'Invalid bot command name'), 'Invalid command errors should identify the name.');
    }

    $overLimit = new Bot('test-token');
    for ($index = 0; $index < 101; $index++) {
        $overLimit->command('action_' . $index, static fn() => null);
    }
    try {
        $overLimit->syncMyCommands();
        throw new RuntimeException('More than 100 commands should be rejected before API requests.');
    } catch (MarkanMException $error) {
        check(str_contains($error->getMessage(), 'no more than 100'), 'Command limit errors should explain the limit.');
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    if ($previousRequestLog === false) putenv('MARKANM_TEST_REQUESTS_FILE');
    else putenv('MARKANM_TEST_REQUESTS_FILE=' . $previousRequestLog);
    if (is_file($requestLog)) unlink($requestLog);
}

echo "PHP SDK checks passed: webhooks, credentials, command APIs, startup sync, opt-out, name validation, and command limit.\n";
