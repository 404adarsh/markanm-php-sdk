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

echo "PHP SDK checks passed: Event mapping, webhook signature, tamper/expiry rejection, and credential validation.\n";
