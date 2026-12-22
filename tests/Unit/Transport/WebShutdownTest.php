<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Transport;

use PHPUnit\Framework\TestCase;

/** A real web request (the built in server is a web SAPI) against a log server that never answers. */
final class WebShutdownTest extends TestCase
{
    /** @return array<string, array{0: string}> */
    public static function pages(): array
    {
        return [
            'logs and spans left at the end' => ['end'],
            'a span still open, with the interval passed' => ['open'],
            'after a fatal error' => ['fatal'],
        ];
    }

    /** @dataProvider pages */
    public function testTheShutdownCostsOneTimeLimit(string $page): void
    {
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $log = (string) tempnam(sys_get_temp_dir(), 'logtide-web');
        $process = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/Fixtures/web.php'],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            null,
            ['LOGTIDE_SILENT' => 'http://' . stream_socket_get_name($silent, false)] + getenv(),
        );
        try {
            [$host, $port] = explode(':', $address);
            for ($i = 0; $i < 200 && !($socket = @fsockopen($host, (int) $port)); $i++) {
                usleep(25000);
            }
            fclose($socket);

            $start = microtime(true);
            $body = @file_get_contents("http://{$address}/?page={$page}", false, stream_context_create([
                'http' => ['timeout' => 40, 'ignore_errors' => true],
            ]));
            $seconds = microtime(true) - $start;

            $this->assertStringContainsString('started', (string) $body, (string) file_get_contents($log));
            $this->assertGreaterThan(4.0, $seconds, 'it did try');
            $this->assertLessThan(6.5, $seconds);
        } finally {
            proc_terminate($process);
            proc_close($process);
            fclose($silent);
            @unlink($log);
        }
    }
}
