<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Rasuvaeff\OpenApiContract\Contract;
use Rasuvaeff\OpenApiContract\ValidationResultFormatter;

// OpenAPI 3.2 describes a stream by its items. The body is judged as a whole
// message, so this fits recorded or finite streams, not an open connection.
$contract = Contract::fromArray([
    'openapi' => '3.2.0',
    'paths' => ['/orders' => [
        'get' => ['responses' => ['200' => ['content' => ['text/event-stream' => ['itemSchema' => [
            'type' => 'object',
            'required' => ['event', 'data'],
            'properties' => ['event' => ['enum' => ['created', 'paid']], 'data' => ['type' => 'string', 'minLength' => 1]],
        ]]]]]],
        'post' => [
            'requestBody' => ['content' => ['application/jsonl' => ['itemSchema' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => ['type' => 'integer']],
            ]]]],
            'responses' => ['204' => []],
        ],
    ]],
]);
$formatter = new ValidationResultFormatter();

$events = new Response(200, ['Content-Type' => 'text/event-stream'], ": keep-alive\n\nevent: created\ndata: 1\n\nevent: refunded\ndata: 1\n\n");
echo "Event stream:\n", $formatter->format($contract->validateResponse('GET /orders', $events)), "\n\n";

$upload = new ServerRequest('POST', '/orders', ['Content-Type' => 'application/jsonl'], "{\"id\":1}\n{\"id\":\"two\"}\n");
echo "JSON Lines upload:\n", $formatter->format($contract->validateRequest($upload)), "\n\n";

$valid = new ServerRequest('POST', '/orders', ['Content-Type' => 'application/jsonl'], "{\"id\":1}\n{\"id\":2}\n");
echo 'Valid upload: ', $contract->validateRequest($valid)->isValid() ? 'yes' : 'no', "\n";
