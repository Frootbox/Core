<?php

// Core/FrootboxDe: the hub client without cURL, over the stream wrapper of PHP.

$base = dirname(__DIR__) . '/cms/extensions/Core/FrootboxDe/classes/';
require $base . 'Hub/HubException.php';
require $base . 'Hub/StandardWebhooks.php';
require $base . 'Hub/HubAddress.php';
require $base . 'Hub/HubClient.php';

use Frootbox\Ext\Core\FrootboxDe\Hub\HubClient;
use Frootbox\Ext\Core\FrootboxDe\Hub\HubException;

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class StreamHubClient extends HubClient
{
    public function __construct() {}

    protected function useCurl(): bool
    {
        return false;
    }
}

$dir = sys_get_temp_dir() . '/frootbox-de-client-' . bin2hex(random_bytes(4));
mkdir($dir);
file_put_contents($dir . '/router.php', <<<'PHP'
<?php
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/echo') {
    echo json_encode([
        'method' => $_SERVER['REQUEST_METHOD'],
        'type' => $_SERVER['CONTENT_TYPE'] ?? null,
        'accept' => $_SERVER['HTTP_ACCEPT'] ?? null,
        'id' => $_SERVER['HTTP_WEBHOOK_ID'] ?? null,
        'body' => file_get_contents('php://input'),
    ]);
} elseif ($path === '/refused') {
    http_response_code(409);
    echo json_encode(['detail' => 'Schon gesehen']);
} elseif ($path === '/moved') {
    header('Location: /echo', true, 302);
} else {
    echo 'kein JSON';
}
PHP);

$port = random_int(20000, 40000);
$server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'], [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']], $pipes);

try {
    $url = 'http://127.0.0.1:' . $port;

    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
        usleep(100_000);
    }

    $client = new StreamHubClient();

    check(HubClient::canRequest(), 'PHP here can reach the hub.');

    $answer = $client->form($url . '/echo', ['code' => 'ABCD-EFGH']);
    check($answer['method'] === 'POST' && $answer['type'] === 'application/x-www-form-urlencoded', 'A form is posted.');
    check($answer['body'] === 'code=ABCD-EFGH' && $answer['accept'] === 'application/json', 'With its body and Accept.');

    $pair = Frootbox\Ext\Core\FrootboxDe\Hub\StandardWebhooks::keyPair();
    $answer = $client->send($pair['secret'], $url, 'PUT', '/echo', ['a' => 1]);
    check($answer['method'] === 'PUT' && $answer['body'] === '{"a":1}' && str_starts_with((string) $answer['id'], 'msg_'), 'A signed request carries method, body and headers.');

    check($client->json($url . '/echo')['method'] === 'GET', 'JSON is read with GET.');

    try {
        $client->json($url . '/refused');
        check(false, 'A refusal throws.');
    } catch (HubException $exception) {
        check(str_contains($exception->getMessage(), 'Schon gesehen'), 'The reason of a refusal is read from the body: ' . $exception->getMessage());
    }

    foreach (['/moved', '/other'] as $path) {
        try {
            $client->json($url . $path);
            check(false, 'No redirect and no other answer than JSON: ' . $path);
        } catch (HubException $exception) {
            check(!str_contains($exception->getMessage(), 'nicht erreichbar'), 'The hub answered on ' . $path . ': ' . $exception->getMessage());
        }
    }

    try {
        $client->json('http://127.0.0.1:1/echo');
        check(false, 'A closed port throws.');
    } catch (HubException $exception) {
        check(str_contains($exception->getMessage(), 'nicht erreichbar'), 'A closed port is unreachable: ' . $exception->getMessage());
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob($dir . '/*'));
    rmdir($dir);
}

echo "frootbox_de_client_test: OK\n";
