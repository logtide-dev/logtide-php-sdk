<?php

// a page of an application whose log server accepts and never answers
require __DIR__ . '/../../../../../../vendor/autoload.php';

use LogTide\Enum\LogLevel;

$page = $_GET['page'] ?? 'end';
$hub = \LogTide\init([
    'api_url' => (string) getenv('LOGTIDE_SILENT'),
    'api_key' => 'key',
    'service' => 'web',
    'flush_interval' => $page === 'open' ? 100 : 60000,
]);
$span = $hub->startSpan('request');
$hub->captureLog(LogLevel::INFO, 'hello');
if ($page === 'end') {
    $hub->finishSpan($span);
}
if ($page === 'open') {
    usleep(150000);
}
echo 'started';
if ($page === 'fatal') {
    ini_set('display_errors', '0');
    this_function_does_not_exist();
}
