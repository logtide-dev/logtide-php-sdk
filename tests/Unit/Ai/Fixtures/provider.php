<?php

// Fake model provider for `php -S`: answers with the queued responses, in order, and logs what it received.
$dir = (string) getenv('LOGTIDE_FAKE_DIR');
$queue = json_decode((string) file_get_contents($dir . '/queue.json'), true);
$next = count($queue) > 1 ? array_shift($queue) : $queue[0];
file_put_contents($dir . '/queue.json', json_encode($queue));
file_put_contents($dir . '/requests.jsonl', json_encode([
    'uri' => $_SERVER['REQUEST_URI'],
    'body' => file_get_contents('php://input'),
]) . "\n", FILE_APPEND);

http_response_code($next['status']);
foreach ($next['headers'] as $name => $value) {
    header("{$name}: {$value}");
}
echo $next['body'];
