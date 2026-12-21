<?php

declare(strict_types=1);

namespace LogTide\Tests\Unit\Ai;

/** One `php -S` process for the whole test run, fed through files. */
final class FakeProvider
{
    private static ?self $instance = null;

    /** @param resource $process */
    private function __construct(private $process, private readonly string $dir, public readonly string $url)
    {
    }

    public static function start(): self
    {
        if (self::$instance === null) {
            $dir = sys_get_temp_dir() . '/logtide-ai-' . bin2hex(random_bytes(6));
            mkdir($dir);
            $probe = stream_socket_server('tcp://127.0.0.1:0');
            $address = (string) stream_socket_get_name($probe, false);
            fclose($probe);

            $process = proc_open(
                [PHP_BINARY, '-S', $address, __DIR__ . '/Fixtures/provider.php'],
                [1 => ['file', $dir . '/server.log', 'a'], 2 => ['file', $dir . '/server.log', 'a']],
                $pipes,
                null,
                ['LOGTIDE_FAKE_DIR' => $dir] + getenv(),
            );
            [$host, $port] = explode(':', $address);
            for ($i = 0; $i < 200 && !($socket = @fsockopen($host, (int) $port)); $i++) {
                usleep(25000);
            }
            if (!empty($socket)) {
                fclose($socket);
            }
            self::$instance = new self($process, $dir, "http://{$address}");
            register_shutdown_function(static function () use ($process, $dir): void {
                proc_terminate($process);
                proc_close($process);
                array_map('unlink', glob($dir . '/*') ?: []);
                @rmdir($dir);
            });
        }

        self::$instance->reset();

        return self::$instance;
    }

    public function reset(): void
    {
        file_put_contents($this->dir . '/queue.json', '[]');
        file_put_contents($this->dir . '/requests.jsonl', '');
    }

    /** @param array<string, string> $headers */
    public function push(string $body, int $status = 200, array $headers = ['Content-Type' => 'application/json']): void
    {
        $queue = json_decode((string) file_get_contents($this->dir . '/queue.json'), true);
        $queue[] = ['status' => $status, 'headers' => $headers, 'body' => $body];
        file_put_contents($this->dir . '/queue.json', json_encode($queue));
    }

    public function json(array $body, int $status = 200, array $headers = []): void
    {
        $this->push((string) json_encode($body), $status, ['Content-Type' => 'application/json'] + $headers);
    }

    /** @param list<array<string, mixed>|string> $events */
    public function sse(array $events): void
    {
        $body = '';
        foreach ($events as $event) {
            if (is_string($event)) {
                $body .= "data: {$event}\n\n";
                continue;
            }
            if (isset($event['type'])) {
                $body .= "event: {$event['type']}\n";
            }
            $body .= 'data: ' . json_encode($event) . "\n\n";
        }
        $this->push($body, 200, ['Content-Type' => 'text/event-stream']);
    }

    /** @return list<array<string, mixed>> the decoded bodies received */
    public function requests(): array
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->dir . '/requests.jsonl')));

        return array_values(array_map(static fn (string $line): array => (array) json_decode(json_decode($line, true)['body'], true), $lines));
    }
}
